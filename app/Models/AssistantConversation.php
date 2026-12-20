<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One chat with the assistant. `status` says what the panel should show:
 * idle (waiting for the user), working (a turn is running), awaiting_approval
 * (Claude asked for changes the user has not decided on) or failed.
 *
 * @property int $id
 * @property int $user_id
 * @property ?string $title
 * @property string $status
 * @property ?string $error
 */
class AssistantConversation extends Model
{
    public const IDLE = 'idle';

    public const WORKING = 'working';

    public const AWAITING_APPROVAL = 'awaiting_approval';

    public const FAILED = 'failed';

    protected $fillable = ['user_id', 'title', 'status', 'error'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<AssistantMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(AssistantMessage::class)->orderBy('id');
    }

    /** @return HasMany<AssistantAction, $this> */
    public function actions(): HasMany
    {
        return $this->hasMany(AssistantAction::class)->orderBy('id');
    }

    public function requireUser(): User
    {
        return $this->user ?? throw new \RuntimeException("Conversation {$this->id} has no user.");
    }
}
