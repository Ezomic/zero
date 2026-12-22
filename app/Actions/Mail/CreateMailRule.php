<?php

namespace App\Actions\Mail;

use App\Models\MailFolder;
use App\Models\MailRule;
use App\Models\User;
use App\Support\MailLabel;
use App\Support\MailRules\RuleMatcher;
use App\Support\Payload;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidationValidator;

/**
 * The one definition of what makes a valid rule, shared by the rules page and
 * the assistant, so a rule the assistant adds is one the page would have
 * accepted.
 */
class CreateMailRule
{
    /** @param  array<mixed>  $input */
    public function validator(User $user, array $input): ValidatorContract
    {
        $ownAccounts = $user->mailAccounts()->pluck('id')->all();

        $validator = Validator::make($input, [
            'field' => ['required', Rule::in(MailRule::FIELDS)],
            'operator' => ['required', Rule::in(MailRule::OPERATORS)],
            'value' => ['required', 'string', 'max:'.MailRule::MAX_PATTERN],
            'action' => ['required', Rule::in(MailRule::ACTIONS)],
            'mail_account_id' => ['nullable', 'integer', Rule::in($ownAccounts)],
            'folder' => ['nullable', 'string', 'max:255'],
        ]);

        $validator->after(function (ValidationValidator $validator) use ($input): void {
            $value = mb_strtolower(RuleMatcher::clean($this->string($input, 'value')));

            if ($value === '') {
                $validator->errors()->add('value', 'Enter something to match.');
            }

            // Lowercasing can lengthen a string (a dotted capital I becomes two
            // characters), so the stored form is checked, not just the typed one.
            if (mb_strlen($value) > MailRule::MAX_PATTERN) {
                $validator->errors()->add('value', 'That is too long.');
            }

            if ($this->string($input, 'field') === MailRule::SUBJECT && $this->string($input, 'operator') === MailRule::DOMAIN) {
                $validator->errors()->add('operator', 'A subject has no domain.');
            }

            if ($this->string($input, 'field') === MailRule::LABEL) {
                if ($this->string($input, 'operator') !== MailRule::IS) {
                    $validator->errors()->add('operator', 'A label can only be matched exactly.');
                }

                if (MailLabel::tryFrom($value) === null) {
                    $validator->errors()->add('value', 'Pick a label.');
                }
            }

            if ($this->string($input, 'action') !== MailRule::FILE || $validator->errors()->isNotEmpty()) {
                return;
            }

            if (blank($input['mail_account_id'] ?? null)) {
                $validator->errors()->add('mail_account_id', 'Pick the account whose folder this files into.');

                return;
            }

            $folder = $this->string($input, 'folder');

            $accountFolders = MailFolder::query()
                ->where('mail_account_id', Payload::int($input, 'mail_account_id'))
                ->get(['local_name'])
                ->map(fn (MailFolder $row): string => $row->local_name)
                ->all();

            // Compared exactly: a database collation that ignores case would let
            // "WORK" through for a folder called "Work", and the rule would then
            // never fire because the sync matches names exactly.
            if (! in_array($folder, $accountFolders, true) || in_array(strtoupper($folder), MailRule::UNFILEABLE, true)) {
                $validator->errors()->add('folder', 'Pick a folder on that account.');
            }
        });

        return $validator;
    }

    /**
     * What is wrong with a value the validator lets through but the operator
     * cannot use, or null when nothing is.
     *
     * @param  array<mixed>  $input
     */
    public function problem(array $input): ?string
    {
        $field = $this->string($input, 'field');
        $operator = $this->string($input, 'operator');
        $value = $this->value($input);

        if ($operator === MailRule::IS && in_array($field, [MailRule::FROM, MailRule::TO], true) && ! filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return 'That is not an email address.';
        }

        if ($operator === MailRule::DOMAIN && ! preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $value)) {
            return 'That is not a domain.';
        }

        return null;
    }

    /**
     * Stores input that has passed validator() and problem(). Adding a rule
     * that already exists returns that rule.
     *
     * @param  array<mixed>  $input
     */
    public function create(User $user, array $input): MailRule
    {
        $action = $this->string($input, 'action');

        return MailRule::firstOrCreate([
            'user_id' => $user->id,
            'mail_account_id' => blank($input['mail_account_id'] ?? null) ? null : Payload::int($input, 'mail_account_id'),
            'field' => $this->string($input, 'field'),
            'operator' => $this->string($input, 'operator'),
            'value' => $this->value($input),
            'action' => $action,
            'folder' => $action === MailRule::FILE ? $this->string($input, 'folder') : null,
        ], [
            'position' => (MailRule::where('user_id', $user->id)->orderByDesc('position')->first()->position ?? 0) + 1,
            'stop_on_match' => filter_var($input['stop_on_match'] ?? false, FILTER_VALIDATE_BOOL),
        ]);
    }

    /**
     * validator(), problem() and create() in one, for callers without a form
     * to redirect back to.
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationException
     */
    public function handle(User $user, array $input): MailRule
    {
        $this->validator($user, $input)->validate();

        $problem = $this->problem($input);

        if ($problem !== null) {
            throw ValidationException::withMessages(['value' => $problem]);
        }

        return $this->create($user, $input);
    }

    /** @param  array<mixed>  $input */
    protected function value(array $input): string
    {
        return mb_strtolower(RuleMatcher::clean($this->string($input, 'value')));
    }

    /** @param  array<mixed>  $input */
    protected function string(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }
}
