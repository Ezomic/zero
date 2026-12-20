<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change Claude asked to make. Nothing happens until the user approves it;
 * a declined action is reported back to Claude as declined.
 *
 * @property int $id
 * @property int $assistant_conversation_id
 * @property int $assistant_message_id
 * @property string $tool_use_id
 * @property string $tool
 * @property array<string, mixed> $input
 * @property string $summary
 * @property string $status
 * @property ?string $result
 */
class AssistantAction extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const DONE = 'done';

    public const FAILED = 'failed';

    protected $fillable = ['assistant_conversation_id', 'assistant_message_id', 'tool_use_id', 'tool', 'input', 'summary', 'status', 'result'];

    protected $casts = ['input' => 'array'];

    /** @return BelongsTo<AssistantConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'assistant_conversation_id');
    }
}
