<?php

namespace App\Models;

use App\Support\Payload;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One turn of a conversation, in the shape the Messages API takes it back.
 *
 * @property int $id
 * @property int $assistant_conversation_id
 * @property string $role
 * @property mixed $content decoded JSON: a string or a list of blocks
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
     * @return list<array<mixed>>
     */
    public function blocks(): array
    {
        $content = $this->content;

        if (is_string($content)) {
            return [['type' => 'text', 'text' => $content]];
        }

        return array_values(array_filter(Payload::arr($content), 'is_array'));
    }

    /** @return list<array<mixed>> */
    public function toolUses(): array
    {
        return array_values(array_filter($this->blocks(), fn (array $block): bool => Payload::str($block, 'type') === 'tool_use'));
    }

    /**
     * For the API. Stored JSON loses the difference between an empty object
     * and an empty list, and the API wants a tool call's input as an object.
     *
     * @return array{role: string, content: mixed}
     */
    public function toApi(): array
    {
        if (is_string($this->content)) {
            return ['role' => $this->role, 'content' => $this->content];
        }

        $content = array_map(function (array $block): array {
            if (Payload::str($block, 'type') === 'tool_use' && Payload::arr($block, 'input') === []) {
                $block['input'] = new \stdClass;
            }

            return $block;
        }, $this->blocks());

        return ['role' => $this->role, 'content' => $content];
    }
}
