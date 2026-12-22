<?php

namespace App\Services\Assistant;

use App\Models\AssistantAction;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Support\Payload;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns the stored API transcript into what the panel shows: the user's own
 * words, Claude's text, a line per lookup and a card per change. Tool results
 * and context blocks are the API's business and stay out of sight.
 */
class AssistantPresenter
{
    /** @return array<string, mixed> */
    public function present(AssistantConversation $conversation): array
    {
        $actions = AssistantAction::where('assistant_conversation_id', $conversation->id)->get()->keyBy('tool_use_id');
        $items = [];

        foreach (AssistantMessage::where('assistant_conversation_id', $conversation->id)->orderBy('id')->get() as $message) {
            foreach ($message->blocks() as $block) {
                $item = $message->role === 'user'
                    ? $this->userItem($block)
                    : $this->assistantItem($block, $actions);

                if ($item !== null) {
                    $items[] = $item;
                }
            }
        }

        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'status' => $conversation->status,
            'error' => $conversation->error,
            'items' => $items,
        ];
    }

    /**
     * @param  array<mixed>  $block
     * @return array<string, mixed>|null
     */
    protected function userItem(array $block): ?array
    {
        $text = Payload::str($block, 'type') === 'text' ? Payload::str($block, 'text') : '';

        if ($text === '' || str_starts_with($text, '<context>')) {
            return null;
        }

        return ['kind' => 'user', 'text' => $text];
    }

    /**
     * @param  array<mixed>  $block
     * @param  Collection<string, AssistantAction>  $actions
     * @return array<string, mixed>|null
     */
    protected function assistantItem(array $block, $actions): ?array
    {
        $type = Payload::str($block, 'type');

        if ($type === 'text' && trim(Payload::str($block, 'text')) !== '') {
            return ['kind' => 'assistant', 'text' => Payload::str($block, 'text')];
        }

        if ($type !== 'tool_use') {
            return null;
        }

        $action = $actions->get(Payload::str($block, 'id'));

        if ($action !== null) {
            return [
                'kind' => 'action',
                'id' => $action->id,
                'summary' => $action->summary,
                'status' => $action->status,
                'result' => $action->status === AssistantAction::FAILED ? $action->result : null,
            ];
        }

        return ['kind' => 'lookup', 'text' => $this->lookupLabel(Payload::str($block, 'name'), Payload::arr($block, 'input'))];
    }

    /** @param  array<mixed>  $input */
    protected function lookupLabel(string $tool, array $input): string
    {
        $terms = collect(['query', 'from', 'subject_contains', 'folder'])
            ->map(fn (string $key): string => trim(Payload::str($input, $key)))
            ->filter()
            ->map(fn (string $term): string => '“'.Str::limit($term, 40).'”')
            ->implode(', ');

        return match ($tool) {
            'list_accounts' => 'Looked up your accounts',
            'list_folders' => 'Looked at your folders',
            'search_mail' => $terms !== '' ? "Searched mail for {$terms}" : 'Searched your mail',
            'count_by_sender' => $terms !== '' ? "Counted senders in {$terms}" : 'Counted your senders',
            'read_thread' => 'Read a conversation',
            'list_rules' => 'Looked at your rules',
            default => 'Used '.$tool,
        };
    }
}
