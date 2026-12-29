<?php

namespace App\Services\Assistant;

use Anthropic\Beta\Messages\BetaTool;
use App\Actions\Mail\ApplyRuleToExistingMail;
use App\Actions\Mail\BuildScopedEmailQuery;
use App\Actions\Mail\CreateMailFolder;
use App\Actions\Mail\CreateMailRule;
use App\Actions\Mail\MoveThread;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailRule;
use App\Models\User;
use App\Services\Mail\GraphMailSyncService;
use App\Services\Mail\ImapSyncService;
use App\Support\AppTimezone;
use App\Support\Payload;
use App\Support\SearchableBody;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What the assistant can do in zero, as tools for the Messages API.
 *
 * Reading tools run as soon as Claude calls them. Changing tools only describe
 * what they would do until the user approves; none of them deletes or sends
 * anything. Every tool is scoped to the user's own accounts, whatever ids
 * Claude passes.
 */
class AssistantTools
{
    /** Tools whose effects the user approves first. */
    public const CHANGES = ['create_folder', 'move_mail', 'create_rule', 'apply_rule'];

    protected const SEARCH_LIMIT = 50;

    protected const SENDER_LIMIT = 100;

    protected const MOVE_LIMIT = 200;

    protected const BODY_CHARS = 8000;

    protected const THREAD_CHARS = 40000;

    /** How many stretches of existing mail apply_rule works through in one go. */
    protected const APPLY_WINDOWS = 40;

    public function __construct(
        protected BuildScopedEmailQuery $scopedQuery,
        protected CreateMailFolder $createFolder,
        protected CreateMailRule $createRule,
        protected ApplyRuleToExistingMail $applyRule,
        protected MoveThread $moveThread,
        protected ImapSyncService $imap,
        protected GraphMailSyncService $graph,
    ) {}

    public function isChange(string $tool): bool
    {
        return in_array($tool, self::CHANGES, true);
    }

    /** @return list<BetaTool> */
    public function definitions(): array
    {
        return array_map(
            fn (array $tool): BetaTool => BetaTool::with(inputSchema: $tool['inputSchema'], name: $tool['name'], description: $tool['description']),
            $this->tools(),
        );
    }

    /**
     * @return list<array{name: string, description: string, inputSchema: array{type: 'object', properties: array<string, mixed>, required?: list<string>}}>
     */
    protected function tools(): array
    {
        $accountId = ['type' => 'integer', 'description' => 'An account id from list_accounts.'];
        $after = ['type' => 'string', 'description' => 'Only mail from this moment on: an ISO date (2026-01-31, that day included) or date and time.'];
        $before = ['type' => 'string', 'description' => 'Only mail from before this moment: an ISO date (2026-02-01, that day not included) or date and time.'];
        $offset = ['type' => 'integer', 'description' => 'How many results to skip: next_offset from the previous page. 0 when left out.'];

        return [
            [
                'name' => 'list_accounts',
                'description' => 'Lists the mail accounts in zero: id, address, name and provider.',
                'inputSchema' => ['type' => 'object', 'properties' => []],
            ],
            [
                'name' => 'list_folders',
                'description' => 'Lists the folders of one account, or of every account, with how many messages each holds and how many are unread. Folder names are exact and case-sensitive; use them as listed. importing: true means older mail is still coming in, so the counts and any search or rule cover only part of that folder for now; say so to the user.',
                'inputSchema' => ['type' => 'object', 'properties' => ['account_id' => $accountId]],
            ],
            [
                'name' => 'search_mail',
                'description' => 'Finds messages. Every filter is optional and they combine. Returns the total number of matches and one page of them, newest first unless sort is oldest (one row per message, with its email_id). When has_more is true, call again with offset set to next_offset and the same filters; start again at 0 after moving mail, because the results shift. after and before narrow by date and combine with everything else. To learn what a large folder holds, don\'t page through all of it: use count_by_sender. query is full text over subject, sender name and address, body and, for sent mail, the recipients: every word must appear. from matches the sender address or name, subject_contains a piece of the subject, both case-insensitively. Without folder it searches every folder except Trash; archived mail is included unless include_archived is false.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string'],
                    'from' => ['type' => 'string'],
                    'subject_contains' => ['type' => 'string'],
                    'account_id' => $accountId,
                    'folder' => ['type' => 'string', 'description' => 'An exact folder name from list_folders.'],
                    'unread_only' => ['type' => 'boolean'],
                    'include_archived' => ['type' => 'boolean'],
                    'after' => $after,
                    'before' => $before,
                    'sort' => ['type' => 'string', 'enum' => ['newest', 'oldest'], 'description' => 'newest when left out.'],
                    'limit' => ['type' => 'integer', 'description' => 'At most 50; 20 when left out.'],
                    'offset' => $offset,
                ]],
            ],
            [
                'name' => 'count_by_sender',
                'description' => 'Counts messages per sender, largest first, over every message that matches and not only the newest. Use it whenever the question is who sends the mail in a folder, or to sort a large folder: call count_by_sender first, then create rules for the biggest senders. group_by domain adds up all addresses at one domain, which shows whether a rule on the domain would cover them; check who else is on a domain before making a rule for it, since many people share the big mail providers. Returns how many messages and senders there are in total, and one page of senders; when has_more is true, call again with offset set to next_offset. Without folder it covers every folder except Trash; archived mail is included unless include_archived is false. Rules only act on the inbox and skip archived mail, so for planning rules use folder INBOX and include_archived false.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'group_by' => ['type' => 'string', 'enum' => ['address', 'domain'], 'description' => 'address when left out.'],
                    'account_id' => $accountId,
                    'folder' => ['type' => 'string', 'description' => 'An exact folder name from list_folders.'],
                    'unread_only' => ['type' => 'boolean'],
                    'include_archived' => ['type' => 'boolean'],
                    'after' => $after,
                    'before' => $before,
                    'limit' => ['type' => 'integer', 'description' => 'At most 100; 50 when left out.'],
                    'offset' => $offset,
                ]],
            ],
            [
                'name' => 'read_thread',
                'description' => 'Reads a whole conversation: every message with its sender, recipients, date and text.',
                'inputSchema' => ['type' => 'object', 'properties' => ['email_id' => ['type' => 'integer']], 'required' => ['email_id']],
            ],
            [
                'name' => 'list_rules',
                'description' => 'Lists the mail rules, in the order they run.',
                'inputSchema' => ['type' => 'object', 'properties' => []],
            ],
            [
                'name' => 'create_folder',
                'description' => 'Creates a top-level folder on an account (on the mail server too). Needs the user\'s approval. Creating a folder that exists returns it.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'account_id' => $accountId,
                    'name' => ['type' => 'string'],
                ], 'required' => ['account_id', 'name']],
            ],
            [
                'name' => 'move_mail',
                'description' => 'Moves conversations into a folder of their own account (on the mail server too). Give the email_id of any message in each conversation; the whole conversation moves. At most 200 per call. Needs the user\'s approval. To file mail as it keeps arriving, create a rule instead.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'email_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'folder' => ['type' => 'string', 'description' => 'The exact folder name. A folder created earlier in the same reply can be used.'],
                ], 'required' => ['email_ids', 'folder']],
            ],
            [
                'name' => 'create_rule',
                'description' => 'Adds a rule that acts on mail as it arrives. field: from, to, subject or label (what smart labels say a message is: needs_reply, fyi, receipt or newsletter; operator must be is, and it only acts on accounts with smart labels switched on). operator: contains, is (exact address or subject) or domain (sender or recipient domain; not for subject). action: file (into folder, which then needs account_id), archive, star or mark_read. apply_to_existing_mail also runs it over the mail already there; if the result says the inbox is still importing, it covered only part of the mail, and apply_rule has to run again later. Needs the user\'s approval.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'field' => ['type' => 'string', 'enum' => MailRule::FIELDS],
                    'operator' => ['type' => 'string', 'enum' => MailRule::OPERATORS],
                    'value' => ['type' => 'string'],
                    'action' => ['type' => 'string', 'enum' => MailRule::ACTIONS],
                    'account_id' => ['type' => 'integer', 'description' => 'Limits the rule to one account; required for file.'],
                    'folder' => ['type' => 'string', 'description' => 'For file: the exact folder name. A folder created earlier in the same reply can be used.'],
                    'stop_on_match' => ['type' => 'boolean'],
                    'apply_to_existing_mail' => ['type' => 'boolean'],
                ], 'required' => ['field', 'operator', 'value', 'action']],
            ],
            [
                'name' => 'apply_rule',
                'description' => 'Runs an existing rule over the mail already in the account. Needs the user\'s approval.',
                'inputSchema' => ['type' => 'object', 'properties' => ['rule_id' => ['type' => 'integer']], 'required' => ['rule_id']],
            ],
        ];
    }

    /**
     * Runs a tool. Returns the result for Claude; throws ToolFailed for a
     * result that is an error.
     *
     * @param  array<mixed>  $input
     * @return array<string, mixed>|list<mixed>
     */
    public function run(User $user, string $tool, array $input): array
    {
        try {
            return match ($tool) {
                'list_accounts' => $this->listAccounts($user),
                'list_folders' => $this->listFolders($user, $input),
                'search_mail' => $this->searchMail($user, $input),
                'count_by_sender' => $this->countBySender($user, $input),
                'read_thread' => $this->readThread($user, $input),
                'list_rules' => $this->listRules($user),
                'create_folder' => $this->doCreateFolder($user, $input),
                'move_mail' => $this->doMoveMail($user, $input),
                'create_rule' => $this->doCreateRule($user, $input),
                'apply_rule' => $this->doApplyRule($user, $input),
                default => throw new ToolFailed("There is no tool called {$tool}."),
            };
        } catch (ValidationException $e) {
            throw new ToolFailed(implode(' ', $e->validator->errors()->all()));
        }
    }

    /**
     * One line for the approval card. Throws ToolFailed when the input could
     * never work, so Claude hears it at once instead of the user approving
     * something that fails.
     *
     * @param  array<mixed>  $input
     */
    public function describe(User $user, string $tool, array $input): string
    {
        return match ($tool) {
            'create_folder' => sprintf('Create folder “%s” on %s', $this->str($input, 'name'), $this->account($user, $input['account_id'] ?? null)->email_address),
            'move_mail' => $this->describeMove($user, $input),
            'create_rule' => $this->describeRule($user, $input),
            'apply_rule' => 'Apply this rule to existing mail: '.$this->ruleSentence($this->rule($user, $input['rule_id'] ?? null)),
            default => throw new ToolFailed("There is no tool called {$tool}."),
        };
    }

    /** @return list<array<string, mixed>> */
    protected function listAccounts(User $user): array
    {
        return array_values($user->mailAccounts()->orderBy('id')->get()->map(fn (MailAccount $account): array => [
            'id' => $account->id,
            'address' => $account->email_address,
            'name' => $account->display_name,
            'provider' => $account->provider,
        ])->all());
    }

    /**
     * @param  array<mixed>  $input
     * @return list<array<string, mixed>>
     */
    protected function listFolders(User $user, array $input): array
    {
        $accounts = isset($input['account_id'])
            ? collect([$this->account($user, $input['account_id'])])
            : $user->mailAccounts()->orderBy('id')->get();

        return array_values($accounts->map(function (MailAccount $account): array {
            $counts = Email::query()
                ->where('mail_account_id', $account->id)
                ->where('is_deleted', false)
                ->selectRaw('folder, COUNT(*) as total, SUM(CASE WHEN is_read THEN 0 ELSE 1 END) as unread')
                ->groupBy('folder')
                ->get()
                ->mapWithKeys(fn (Email $row): array => [$row->folder => $row->getAttributes()]);

            return [
                'account_id' => $account->id,
                'address' => $account->email_address,
                'folders' => MailFolder::where('mail_account_id', $account->id)->orderBy('local_name')->get()
                    ->map(fn (MailFolder $folder): array => [
                        'name' => $folder->local_name,
                        'messages' => Payload::int($counts->get($folder->local_name), 'total'),
                        'unread' => Payload::int($counts->get($folder->local_name), 'unread'),
                    ] + ($folder->isImporting($account) ? ['importing' => true] : []))->values()->all(),
            ];
        })->all());
    }

    /**
     * The messages search_mail and count_by_sender look at.
     *
     * @param  array<mixed>  $input
     * @return Builder<Email>
     */
    protected function matchingMail(User $user, array $input): Builder
    {
        $query = Email::query()
            ->whereIn('mail_account_id', $user->mailAccounts()->select('id'))
            ->where('is_deleted', false);

        if (isset($input['account_id'])) {
            $query->where('mail_account_id', $this->account($user, $input['account_id'])->id);
        }

        $folder = $this->str($input, 'folder');
        $folder !== '' ? $query->where('folder', $folder) : $query->where('folder', '!=', 'TRASH');

        if (($input['include_archived'] ?? true) === false) {
            $query->where('is_archived', false);
        }

        if (($input['unread_only'] ?? false) === true) {
            $query->where('is_read', false);
        }

        if (($from = $this->str($input, 'from')) !== '') {
            $query->where(fn (Builder $q) => $q->whereLike('from_address', "%{$from}%", caseSensitive: false)
                ->orWhereLike('from_name', "%{$from}%", caseSensitive: false));
        }

        if (($subject = $this->str($input, 'subject_contains')) !== '') {
            $query->whereLike('subject', "%{$subject}%", caseSensitive: false);
        }

        if (($words = $this->str($input, 'query')) !== '') {
            $this->scopedQuery->applySearch($query, $words);
        }

        if (($after = $this->moment($input, 'after')) !== null) {
            $query->where('sent_at', '>=', $after);
        }

        if (($before = $this->moment($input, 'before')) !== null) {
            $query->where('sent_at', '<', $before);
        }

        return $query;
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    protected function searchMail(User $user, array $input): array
    {
        $query = $this->matchingMail($user, $input);
        $limit = max(1, min(self::SEARCH_LIMIT, Payload::int($input, 'limit') ?: 20));
        $offset = max(0, Payload::int($input, 'offset'));
        $direction = $this->choice($input, 'sort', ['newest', 'oldest']) === 'oldest' ? 'asc' : 'desc';
        $total = (clone $query)->count();

        $results = $query->with('mailAccount')->orderBy('sent_at', $direction)->orderBy('id', $direction)->offset($offset)->limit($limit)->get()
            ->map(fn (Email $email): array => [
                'email_id' => $email->id,
                'account' => $email->mailAccount?->email_address,
                'folder' => $email->folder,
                'archived' => (bool) $email->is_archived,
                'from' => trim(($email->from_name ? $email->from_name.' ' : '').'<'.$email->from_address.'>'),
                'subject' => $email->subject,
                'date' => $email->sent_at?->timezone(AppTimezone::display())->format('Y-m-d H:i'),
                'unread' => ! $email->is_read,
            ])->values()->all();

        return ['total' => $total, 'shown' => count($results)] + $this->page($offset, count($results), $total) + ['results' => $results];
    }

    /**
     * Counted in the database: a folder can hold tens of thousands of
     * messages, and only one page of senders is wanted.
     *
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    protected function countBySender(User $user, array $input): array
    {
        $matching = $this->matchingMail($user, $input);
        $isPostgres = $matching->getModel()->getConnection()->getDriverName() === 'pgsql';
        $query = $matching->toBase();
        $byDomain = $this->choice($input, 'group_by', ['address', 'domain']) === 'domain';
        $limit = max(1, min(self::SENDER_LIMIT, Payload::int($input, 'limit') ?: 50));
        $offset = max(0, Payload::int($input, 'offset'));

        $address = "LOWER(COALESCE(from_address, ''))";
        $domain = $isPostgres
            ? "SUBSTRING({$address} FROM '[^@]*$')"
            : "SUBSTR({$address}, INSTR({$address}, '@') + 1)";
        $group = $byDomain ? $domain : $address;

        $totals = (clone $query)->selectRaw("COUNT(*) as messages, COUNT(DISTINCT {$group}) as senders")->first();
        $senders = Payload::int((array) $totals, 'senders');

        $rows = $query
            ->selectRaw("{$group} as sender, COUNT(*) as messages, SUM(CASE WHEN is_read THEN 0 ELSE 1 END) as unread")
            ->selectRaw($byDomain ? "COUNT(DISTINCT {$address}) as addresses" : 'MAX(from_name) as name')
            ->groupByRaw($group)
            ->orderByDesc('messages')
            ->orderBy('sender')
            ->offset($offset)
            ->limit($limit)
            ->get()
            ->map(function (object $row) use ($byDomain): array {
                $row = (array) $row;
                $sender = Payload::str($row, 'sender');
                $counts = ['messages' => Payload::int($row, 'messages'), 'unread' => Payload::int($row, 'unread')];

                return $byDomain
                    ? ['domain' => $sender, 'addresses' => Payload::int($row, 'addresses')] + $counts
                    : ['address' => $sender, 'domain' => Str::afterLast($sender, '@'), 'name' => Payload::nullableStr($row, 'name')] + $counts;
            })->values()->all();

        return [
            'total_messages' => Payload::int((array) $totals, 'messages'),
            $byDomain ? 'total_domains' : 'total_senders' => $senders,
            'shown' => count($rows),
        ] + $this->page($offset, count($rows), $senders) + ['results' => $rows];
    }

    /** @return array{has_more: bool, next_offset?: int} */
    protected function page(int $offset, int $shown, int $total): array
    {
        // An offset past the end shows nothing, and there is nothing after it.
        return $shown > 0 && $offset + $shown < $total
            ? ['has_more' => true, 'next_offset' => $offset + $shown]
            : ['has_more' => false];
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    protected function readThread(User $user, array $input): array
    {
        $email = $this->email($user, $input['email_id'] ?? null);
        $messages = $email->threadMessages()->get();
        $sync = $email->requireMailAccount()->provider === MailAccount::PROVIDER_OUTLOOK ? $this->graph : $this->imap;
        $budget = self::THREAD_CHARS;

        $read = $messages->map(function (Email $message) use ($sync, &$budget): array {
            if ($message->body_html === null && $message->body_text === null) {
                try {
                    $sync->fetchBody($message);
                    $message->refresh();
                } catch (\Throwable) {
                    // Read what there is: the headers still say a lot.
                }
            }

            $text = trim((string) ($message->body_text ?: SearchableBody::fromHtml($message->body_html)));
            $text = Str::limit($text, max(0, min(self::BODY_CHARS, $budget)), ' […cut short]');
            $budget -= mb_strlen($text);

            return [
                'email_id' => $message->id,
                'folder' => $message->folder,
                'from' => trim(($message->from_name ? $message->from_name.' ' : '').'<'.$message->from_address.'>'),
                'to' => $this->addresses($message->to_addresses),
                'cc' => $this->addresses($message->cc_addresses),
                'date' => $message->sent_at?->timezone(AppTimezone::display())->format('Y-m-d H:i'),
                'subject' => $message->subject,
                'attachments' => $message->attachments->pluck('filename')->filter()->values()->all(),
                'text' => $text,
            ];
        })->values()->all();

        return ['account' => $email->mailAccount?->email_address, 'messages' => $read];
    }

    /** @return list<array<string, mixed>> */
    protected function listRules(User $user): array
    {
        return array_values(MailRule::where('user_id', $user->id)->orderBy('position')->orderBy('id')->get()
            ->map(fn (MailRule $rule): array => ['rule_id' => $rule->id, 'rule' => $this->ruleSentence($rule)])
            ->all());
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    protected function doCreateFolder(User $user, array $input): array
    {
        $folder = $this->createFolder->handle($this->account($user, $input['account_id'] ?? null), $this->str($input, 'name'));

        return ['created' => true, 'folder' => $folder->local_name];
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    protected function doMoveMail(User $user, array $input): array
    {
        $folder = $this->str($input, 'folder');
        $moved = 0;
        $messages = 0;

        foreach ($this->threadsToMove($user, $input) as $email) {
            $this->requireFolder($email->mail_account_id, $folder);
            $messages += $this->moveThread->handle($email, $folder);
            $moved++;
        }

        return ['moved_conversations' => $moved, 'moved_messages' => $messages, 'folder' => $folder];
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    protected function doCreateRule(User $user, array $input): array
    {
        $rule = $this->createRule->handle($user, $this->ruleInput($input));
        $result = ['rule_id' => $rule->id, 'rule' => $this->ruleSentence($rule)];

        if (($input['apply_to_existing_mail'] ?? false) === true) {
            $result['existing_mail'] = $this->applyToExisting($rule);
        }

        return $result;
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    protected function doApplyRule(User $user, array $input): array
    {
        $rule = $this->rule($user, $input['rule_id'] ?? null);

        return ['rule_id' => $rule->id, 'existing_mail' => $this->applyToExisting($rule)];
    }

    /** @return array<string, mixed> */
    protected function applyToExisting(MailRule $rule): array
    {
        $matched = 0;
        $scanned = 0;
        $before = null;

        for ($i = 0; $i < self::APPLY_WINDOWS; $i++) {
            $window = $this->applyRule->apply($rule, $before);
            $matched += $window->matched;
            $scanned += $window->scanned;
            $before = $window->nextBefore;

            if ($before === null) {
                break;
            }
        }

        $result = ['checked' => $scanned, 'matched' => $matched, 'all_done' => $before === null];

        // Rules skip old mail as an import brings it in, so whatever was not
        // here yet stays where it is unless this runs again.
        return $this->inboxIsImporting($rule)
            ? $result + ['note' => 'The inbox is still importing older mail, so this covered only what is here now. Run apply_rule again once list_folders no longer says importing.']
            : $result;
    }

    protected function inboxIsImporting(MailRule $rule): bool
    {
        return MailAccount::query()
            ->where('user_id', $rule->user_id)
            ->when($rule->mail_account_id !== null, fn (Builder $query) => $query->whereKey($rule->mail_account_id))
            ->get()
            ->contains(fn (MailAccount $account): bool => MailFolder::where('mail_account_id', $account->id)
                ->where('local_name', 'INBOX')
                ->get()
                ->contains(fn (MailFolder $folder): bool => $folder->isImporting($account)));
    }

    /** @param  array<mixed>  $input */
    protected function describeMove(User $user, array $input): string
    {
        $threads = $this->threadsToMove($user, $input);
        $folder = $this->str($input, 'folder');

        if ($threads->isEmpty()) {
            throw new ToolFailed('None of those email_ids are messages in the user\'s accounts.');
        }

        $accounts = $threads->map(fn (Email $email) => $email->mailAccount?->email_address)->unique()->implode(', ');
        $count = $threads->count();

        return sprintf('Move %d %s to “%s” on %s', $count, Str::plural('conversation', $count), MailFolder::displayName($folder), $accounts);
    }

    /** @param  array<mixed>  $input */
    protected function describeRule(User $user, array $input): string
    {
        $data = $this->ruleInput($input);

        if ($data['mail_account_id'] !== null) {
            $this->account($user, $data['mail_account_id']);
        }

        $rule = new MailRule([
            'mail_account_id' => $data['mail_account_id'],
            'field' => $data['field'],
            'operator' => $data['operator'],
            'value' => mb_strtolower($this->str($input, 'value')),
            'action' => $data['action'],
            'folder' => $data['folder'],
        ]);

        $sentence = 'Add rule: '.$this->ruleSentence($rule);

        return ($input['apply_to_existing_mail'] ?? false) === true ? $sentence.', and apply it to existing mail' : $sentence;
    }

    public function ruleSentence(MailRule $rule): string
    {
        $field = ['from' => 'the sender', 'to' => 'a recipient', 'subject' => 'the subject', 'label' => 'the label'][$rule->field] ?? $rule->field;
        $match = match ($rule->operator) {
            MailRule::IS => "is “{$rule->valueTitle()}”",
            MailRule::DOMAIN => "is at {$rule->value}",
            default => "contains “{$rule->value}”",
        };
        $action = match ($rule->action) {
            MailRule::FILE => 'file it into “'.MailFolder::displayName((string) $rule->folder).'”',
            MailRule::ARCHIVE => 'archive it',
            MailRule::STAR => 'star it',
            MailRule::MARK_READ => 'mark it read',
            default => $rule->action,
        };
        $account = $rule->mail_account_id ? MailAccount::find($rule->mail_account_id) : null;
        $scope = $account ? ' on '.$account->email_address : '';

        return "when {$field} {$match}, {$action}{$scope}";
    }

    /**
     * @param  array<mixed>  $input
     * @return array{field: string, operator: string, value: string, action: string, mail_account_id: ?int, folder: ?string, stop_on_match: bool}
     */
    protected function ruleInput(array $input): array
    {
        $action = $this->str($input, 'action');

        return [
            'field' => $this->str($input, 'field'),
            'operator' => $this->str($input, 'operator'),
            'value' => $this->str($input, 'value'),
            'action' => $action,
            'mail_account_id' => isset($input['account_id']) && is_numeric($input['account_id']) ? (int) $input['account_id'] : null,
            'folder' => $action === MailRule::FILE ? $this->str($input, 'folder') : null,
            'stop_on_match' => ($input['stop_on_match'] ?? false) === true,
        ];
    }

    /**
     * One message per conversation, from the ids given.
     *
     * @param  array<mixed>  $input
     * @return Collection<int, Email>
     */
    protected function threadsToMove(User $user, array $input): Collection
    {
        $ids = array_values(array_filter(is_array($input['email_ids'] ?? null) ? $input['email_ids'] : [], 'is_int'));

        if (count($ids) > self::MOVE_LIMIT) {
            throw new ToolFailed('At most '.self::MOVE_LIMIT.' conversations per move. Split it up, or use a rule.');
        }

        if ($this->str($input, 'folder') === '' || in_array(strtoupper($this->str($input, 'folder')), ['TRASH'], true)) {
            throw new ToolFailed('Name a folder to move into. Moving to Trash is deleting, which the assistant does not do.');
        }

        return Email::query()
            ->with('mailAccount')
            ->whereIn('mail_account_id', $user->mailAccounts()->select('id'))
            ->whereIn('id', $ids)
            ->where('is_deleted', false)
            ->get()
            ->unique(fn (Email $email): string => $email->mail_account_id.'|'.$email->thread_id)
            ->values();
    }

    protected function requireFolder(int $accountId, string $folder): void
    {
        if (! MailFolder::where('mail_account_id', $accountId)->where('local_name', $folder)->exists()) {
            throw new ToolFailed("The account has no folder called “{$folder}”. Check list_folders, or create it first.");
        }
    }

    protected function account(User $user, mixed $id): MailAccount
    {
        $account = is_numeric($id) ? $user->mailAccounts()->whereKey((int) $id)->first() : null;

        return $account ?? throw new ToolFailed('That account_id is not one of the user\'s accounts. Use list_accounts.');
    }

    protected function email(User $user, mixed $id): Email
    {
        $email = is_numeric($id)
            ? Email::whereIn('mail_account_id', $user->mailAccounts()->select('id'))->whereKey((int) $id)->first()
            : null;

        return $email ?? throw new ToolFailed('There is no message with that email_id. Use search_mail.');
    }

    protected function rule(User $user, mixed $id): MailRule
    {
        $rule = is_numeric($id) ? MailRule::where('user_id', $user->id)->whereKey((int) $id)->first() : null;

        return $rule ?? throw new ToolFailed('There is no rule with that rule_id. Use list_rules.');
    }

    /** @return list<string> */
    protected function addresses(mixed $list): array
    {
        // Stored as "Name <address>" strings by both sync services.
        return array_values(array_filter(Payload::arr($list), 'is_string'));
    }

    /**
     * A date as the user would mean it: in their own time zone, unless it
     * names another. Refused rather than ignored when it is not a date, since
     * a filter that quietly does nothing gives a wrong answer.
     *
     * @param  array<mixed>  $input
     */
    protected function moment(array $input, string $key): ?CarbonImmutable
    {
        $value = $this->str($input, $key);

        if ($value === '') {
            return null;
        }

        $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);

        try {
            return $valid ? CarbonImmutable::parse($value, AppTimezone::display())->utc() : throw new ToolFailed("{$key} must be an ISO date like 2026-01-31.");
        } catch (InvalidFormatException) {
            throw new ToolFailed("{$key} must be an ISO date like 2026-01-31.");
        }
    }

    /**
     * @param  array<mixed>  $input
     * @param  list<string>  $options
     */
    protected function choice(array $input, string $key, array $options): string
    {
        $value = $this->str($input, $key);

        if ($value !== '' && ! in_array($value, $options, true)) {
            throw new ToolFailed("{$key} must be one of: ".implode(', ', $options).'.');
        }

        return $value !== '' ? $value : $options[0];
    }

    /** @param  array<mixed>  $input */
    protected function str(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
