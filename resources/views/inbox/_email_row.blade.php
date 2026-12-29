@php
    $rowParty = $email->isOutgoing() ? $email->recipientSummary() : ($email->from_name ?: $email->from_address);
    $rowLabel = $email->isOutgoing() ? 'To: '.$rowParty : $rowParty;
    $initials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $rowParty), 0, 2)) ?: '??';
@endphp
<div class="email-row trow {{ $email->is_read ? '' : 'unread' }} {{ $email->id === ($openEmailId ?? null) ? 'selected' : '' }}" data-email-id="{{ $email->id }}">
    <input type="checkbox" name="ids[]" value="{{ $email->id }}" class="row-checkbox" form="bulk-form">
    <form method="POST" action="{{ route('inbox.toggleStar', $email) }}" class="star-form" data-action="star">
        @csrf
        <button type="submit" class="star-toggle {{ $email->is_starred ? 'on' : '' }}"
                aria-pressed="{{ $email->is_starred ? 'true' : 'false' }}"
                title="{{ $email->is_starred ? 'Remove star' : 'Star this message' }}">
            <svg class="ic-sm"><use href="#i-star"/></svg>
        </button>
    </form>
    <div class="avatar" style="background:{{ $email->mailAccount->color }}">{{ $initials }}</div>
    <a href="{{ route('inbox.show', $email) }}" class="trow-main">
        <div class="trow-top">
            <span class="trow-from">{{ $rowLabel }}</span>
            <span class="trow-time">{{ \App\Support\AppTimezone::local($email->sent_at)?->format('M j, g:i A') }}</span>
        </div>
        <div class="trow-subject">
            <span class="trow-label-slot">@include('inbox._label')</span>
            {{ $email->subject }}
            @if (($threadCounts[$email->thread_id] ?? 1) > 1)
                <span class="trow-badge">{{ $threadCounts[$email->thread_id] }}</span>
            @endif
        </div>
        <div class="trow-snippet">{{ Str::limit(strip_tags($email->body_text ?: $email->body_html), 120) }}</div>
        <div class="trow-account">
            <span class="acct-dot" style="background:{{ $email->mailAccount->color }}"></span>
            <span class="trow-account-name">{{ $email->mailAccount->email_address }}</span>
            @if ($showFolder ?? false)
                <span class="trow-folder" title="{{ $email->folder }}">{{ \App\Models\MailFolder::displayName($email->folder) }}</span>
                @if ($email->is_archived)<span class="trow-folder">Archived</span>@endif
            @endif
        </div>
    </a>
    {{-- Hidden per-row action forms for keyboard shortcuts --}}
    <div class="hidden">
        <form method="POST" action="{{ route('inbox.archive', $email) }}" data-action="archive">@csrf</form>
        <form method="POST" action="{{ route('inbox.markUnread', $email) }}" data-action="unread">@csrf</form>
        <form method="POST" action="{{ route('inbox.destroy', $email) }}" data-action="delete">@csrf @method('DELETE')</form>
        <a href="{{ route('compose.reply', $email) }}" data-action="reply"></a>
    </div>
</div>
