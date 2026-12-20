<?php

namespace App\Http\Controllers;

use App\Concerns\InteractsWithCurrentUser;
use App\Jobs\RunAssistantTurn;
use App\Models\AssistantAction;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Email;
use App\Models\MailFolder;
use App\Services\Assistant\AssistantModel;
use App\Services\Assistant\AssistantPresenter;
use App\Support\AppTimezone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The JSON the assistant panel runs on. The panel polls show() while a turn
 * is running; everything that starts a turn returns the new state at once.
 */
class AssistantController extends Controller
{
    use InteractsWithCurrentUser;

    public const MAX_MESSAGE = 4000;

    public function __construct(
        protected AssistantPresenter $presenter,
    ) {}

    public function index(AssistantModel $model): JsonResponse
    {
        return response()->json([
            'configured' => $model->configured(),
            'conversations' => AssistantConversation::where('user_id', $this->currentUser()->id)
                ->orderByDesc('updated_at')
                ->limit(20)
                ->get(['id', 'title', 'updated_at'])
                ->map(fn (AssistantConversation $c): array => ['id' => $c->id, 'title' => $c->title ?: 'Conversation'])
                ->values(),
        ]);
    }

    public function show(AssistantConversation $conversation): JsonResponse
    {
        $this->authorizeConversation($conversation);

        return response()->json($this->presenter->present($conversation));
    }

    /** Starts a conversation with its first message. */
    public function store(Request $request): JsonResponse
    {
        $text = $this->validatedText($request);

        $conversation = AssistantConversation::create([
            'user_id' => $this->currentUser()->id,
            'title' => Str::limit(Str::squish($text), 60),
        ]);

        return $this->send($conversation, $request, $text);
    }

    public function message(Request $request, AssistantConversation $conversation): JsonResponse
    {
        $this->authorizeConversation($conversation);
        $text = $this->validatedText($request);

        abort_if(in_array($conversation->status, [AssistantConversation::WORKING, AssistantConversation::AWAITING_APPROVAL], true), 409, 'Wait for Claude, or decide on its changes first.');

        return $this->send($conversation, $request, $text);
    }

    public function approve(AssistantAction $action): JsonResponse
    {
        return $this->decide($action, AssistantAction::APPROVED);
    }

    public function decline(AssistantAction $action): JsonResponse
    {
        return $this->decide($action, AssistantAction::DECLINED);
    }

    /** Runs a turn that failed again, from where it stopped. */
    public function retry(AssistantConversation $conversation): JsonResponse
    {
        $this->authorizeConversation($conversation);
        abort_unless($conversation->status === AssistantConversation::FAILED, 409);

        return $this->start($conversation);
    }

    protected function decide(AssistantAction $action, string $status): JsonResponse
    {
        $conversation = $action->conversation;
        abort_unless($conversation !== null, 404);
        $this->authorizeConversation($conversation);
        abort_unless($action->status === AssistantAction::PENDING, 409, 'That change was already decided.');

        $action->update(['status' => $status]);

        $stillPending = AssistantAction::where('assistant_message_id', $action->assistant_message_id)
            ->where('status', AssistantAction::PENDING)
            ->exists();

        return $stillPending
            ? response()->json($this->presenter->present($conversation))
            : $this->start($conversation);
    }

    protected function send(AssistantConversation $conversation, Request $request, string $text): JsonResponse
    {
        $blocks = [
            ['type' => 'text', 'text' => $this->context($request)],
            ['type' => 'text', 'text' => $text],
        ];

        $last = AssistantMessage::where('assistant_conversation_id', $conversation->id)->orderByDesc('id')->first();

        // Tool calls must be answered before anything else is said; retry()
        // finishes them.
        abort_if($last !== null && $last->role === 'assistant' && $last->toolUses() !== [], 409, 'Retry the last step first.');

        // A turn that failed before Claude answered leaves the user's last
        // message unanswered; the new words join it rather than making two
        // user turns in a row.
        if ($last !== null && $last->role === 'user') {
            $last->update(['content' => [...$last->blocks(), ...$blocks]]);
        } else {
            AssistantMessage::create(['assistant_conversation_id' => $conversation->id, 'role' => 'user', 'content' => $blocks]);
        }

        return $this->start($conversation);
    }

    protected function start(AssistantConversation $conversation): JsonResponse
    {
        $conversation->update(['status' => AssistantConversation::WORKING, 'error' => null]);
        $conversation->touch();

        RunAssistantTurn::dispatch($conversation);

        return response()->json($this->presenter->present($conversation->refresh()));
    }

    /**
     * What the user has open, from the panel's own report of the page, checked
     * against their accounts so the context never names someone else's mail.
     */
    protected function context(Request $request): string
    {
        $user = $this->currentUser();
        $lines = ['Now: '.now()->timezone(AppTimezone::display())->format('l j F Y, H:i')];

        $accountId = $request->integer('account_id') ?: null;
        $account = $accountId ? $user->mailAccounts()->whereKey($accountId)->first() : null;
        $folder = $request->string('folder')->toString();

        if ($account) {
            $lines[] = "Viewing account {$account->email_address} (account_id {$account->id})"
                .($folder !== '' ? ', folder "'.MailFolder::displayName($folder).'" (name "'.$folder.'")' : '');
        } elseif ($folder !== '') {
            $lines[] = 'Viewing the "'.MailFolder::displayName($folder).'" folder across all accounts';
        }

        $emailId = $request->integer('email_id') ?: null;
        $email = $emailId
            ? Email::whereIn('mail_account_id', $user->mailAccounts()->select('id'))->whereKey($emailId)->with('mailAccount')->first()
            : null;

        if ($email) {
            $lines[] = sprintf(
                'Open conversation: email_id %d, "%s" from %s, in %s on %s',
                $email->id,
                Str::limit((string) $email->subject, 150),
                $email->from_name ?: $email->from_address,
                MailFolder::displayName($email->folder),
                $email->mailAccount?->email_address,
            );
        }

        return "<context>\n".implode("\n", $lines)."\n</context>";
    }

    protected function validatedText(Request $request): string
    {
        $request->validate(['message' => ['required', 'string', 'max:'.self::MAX_MESSAGE]]);

        return trim($request->string('message')->toString());
    }

    protected function authorizeConversation(AssistantConversation $conversation): void
    {
        abort_unless($conversation->user_id === $this->currentUser()->id, 404);
    }
}
