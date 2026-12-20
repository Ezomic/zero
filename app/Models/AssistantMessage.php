<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One turn of a conversation, in the shape the Messages API takes it back.
 *
 * @property int $id
 * @property int $assistant_conversation_id
 * @property string $role
 * @property string|array<int, array<string, mixed>> $content
 * @property ?string $stop_reason
 */
class AssistantMessage extends Model
{
    protected $fillable = ['assistant_conversation_id', 'role', 'content', 'stop_reason', 'input_tokens', 'output_tokens'];

    protected $casts = ['content' => 'json'];

    /** @return BelongsTo<AssistantConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'assistant_conversation_id');
    }

    /**
     * The content's blocks, whether it was stored as a plain string or a list.
     *
     * @return list<array<string, mixed>>
     */
    public function blocks(): array
    {
        $content = $this->content;

        if (is_string($content)) {
            return [['type' => 'text', 'text' => $content]];
        }

        return array_values(array_filter(is_array($content) ? $content : [], 'is_array'));
    }

    /** @return list<array<string, mixed>> */
    public function toolUses(): array
    {
        return array_values(array_filter($this->blocks(), fn (array $block): bool => ($block['type'] ?? null) === 'tool_use'));
    }

    /**
     * For the API. Stored JSON loses the difference between an empty object
     * and an empty list, and the API wants a tool call's input as an object.
     *
     * @return array{role: string, content: mixed}
     */
    public function toApi(): array
    {
        $content = $this->content;

        if (is_array($content)) {
            $content = array_map(function (mixed $block): mixed {
                if (is_array($block) && ($block['type'] ?? null) === 'tool_use' && ($block['input'] ?? null) === []) {
                    $block['input'] = new \stdClass;
                }

                return $block;
            }, $content);
        }

        return ['role' => $this->role, 'content' => $content];
    }
}
