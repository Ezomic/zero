@php
    use App\Models\Email;
    use App\Models\MailFolder;
    use App\Services\Mail\SavedSearchCounts;
    use App\Support\MailLabel;
    use App\Support\MailScope;

    $navUser = auth()->user();
    $navAccounts = $navUser->mailAccounts()->with('folders')->orderBy('id')->get();
    $draftsCount = $navUser->drafts()->count();

    // The account pills above the list pick the account, and the Mail and More
    // links keep it, so the rail always talks about the same mail as the list.
    $selectedAccountId = request()->filled('account') ? request()->integer('account') : null;
    $selectedAccount = $selectedAccountId ? $navAccounts->firstWhere('id', $selectedAccountId) : null;
    $scopedIds = $selectedAccount ? [$selectedAccount->id] : $navAccounts->pluck('id')->all();
    $withAccount = fn (array $params = []): array => array_filter([...$params, 'account' => $selectedAccount?->id]);

    // A search of all mail is not in any one of these lists.
    $onIndex = request()->routeIs('inbox.index');
    $onList = $onIndex && ! MailScope::searchesEverywhere(request());
    $selectedFolder = request()->get('folder', 'INBOX');
    $activeLabel = $onList ? MailScope::labelFrom(request()) : null;
    $isPlainFolder = $onList && ! request()->boolean('archived') && ! request()->boolean('starred') && ! request()->boolean('unread') && $activeLabel === null;

    $isInbox = (request()->routeIs('inbox.show') || $isPlainFolder) && $selectedFolder === 'INBOX';
    $isUnread = $onList && request()->boolean('unread');
    $isStarred = $onList && request()->boolean('starred');
    $isArchived = $onList && request()->boolean('archived');
    $isSent = $isPlainFolder && $selectedFolder === 'SENT';
    $isDrafts = request()->routeIs('drafts.index');
    $isTrash = $isPlainFolder && $selectedFolder === 'TRASH';

    // Unread per account and folder in one grouped query, no N+1.
    $unreadByFolder = Email::query()
        ->whereIn('mail_account_id', $navAccounts->pluck('id'))
        ->where('is_read', false)
        ->where('is_archived', false)
        ->where('is_deleted', false)
        ->notSnoozed()
        ->selectRaw('mail_account_id, folder, COUNT(*) as c')
        ->groupBy('mail_account_id', 'folder')
        ->get()
        ->groupBy('mail_account_id')
        ->map(fn ($rows) => $rows->pluck('c', 'folder'));

    $scopedUnread = $unreadByFolder->only($scopedIds);
    $inboxUnread = $scopedUnread->sum(fn ($folders) => $folders['INBOX'] ?? 0);
    // Summed per account first: flattening would merge the accounts' folder
    // keys, so one account's INBOX count would overwrite another's.
    $unreadCount = $scopedUnread->sum(fn ($folders) => $folders->filter(fn ($c, $folder) => MailScope::countsTowardUnread((string) $folder))->sum());

    // One indexed count for the whole rail, in the same spirit as the grouped
    // unread query above: no per-account or per-view query (ZERO-113).
    $starredCount = Email::query()
        ->whereIn('mail_account_id', $scopedIds)
        ->where('is_starred', true)
        ->where('is_deleted', false)
        ->count();

    $snoozedCount = Email::query()
        ->whereIn('mail_account_id', $navAccounts->pluck('id'))
        ->where('is_deleted', false)
        ->snoozed()
        ->distinct()
        ->count('thread_id');

    $showLabels = $activeLabel !== null || $navAccounts->contains(fn ($account) => $account->smart_labels);
    $needsReplyCount = $showLabels
        ? app(\App\Actions\Mail\BuildScopedEmailQuery::class)
            ->handle($navUser, new MailScope(accountId: $selectedAccount?->id, label: MailLabel::NeedsReply))
            ->distinct()
            ->count('thread_id')
        : 0;

    // Unlike the counts above, one of these is a full FTS query rather than an
    // indexed column filter, so they come back as one cached map instead of a
    // search per saved view on every render (ZERO-120).
    $savedSearches = $navUser->savedSearches;
    $savedCounts = app(SavedSearchCounts::class)->forUser($navUser, $savedSearches);
    $activeSavedId = $onIndex
        ? $savedSearches->first(fn ($s) => MailScope::fromSavedSearch($s)->matchesRequest(request()))?->id
        : null;

    // The accounts' own folders. Inbox, Sent, Drafts and Trash are left out:
    // they have one place each, under Mail and More.
    $folderGroups = ($selectedAccount ? collect([$selectedAccount]) : $navAccounts)
        ->map(fn ($account) => [
            'account' => $account,
            'folders' => $account->folders
                ->reject(fn ($folder) => in_array($folder->local_name, ['INBOX', 'SENT', 'DRAFTS', 'TRASH'], true))
                ->sortBy(fn ($folder) => mb_strtolower(MailFolder::listedPath($folder->local_name)))
                ->values(),
        ])
        ->filter(fn ($group) => $group['folders']->isNotEmpty())
        ->values();
    $folderTotal = $folderGroups->sum(fn ($group) => $group['folders']->count());
    $showAccountHeads = ! $selectedAccount && $folderGroups->count() > 1;
    $count = fn (int $n): string => $n > 99 ? '99+' : (string) $n;
    $inMore = $isSent || $isDrafts || $isArchived || $isTrash;
@endphp

<div class="rail-scroll">
    <div class="nav-label">Mail</div>
    <div class="nav-section">
        <a href="{{ route('inbox.index', $withAccount()) }}" class="nav-item {{ $isInbox ? 'active' : '' }}">
            <svg class="ic"><use href="#i-inbox"/></svg>Inbox
            @if ($inboxUnread > 0)<span class="count">{{ $count($inboxUnread) }}</span>@endif
        </a>
        <a href="{{ route('inbox.index', $withAccount(['unread' => 1])) }}" class="nav-item {{ $isUnread ? 'active' : '' }}">
            <svg class="ic"><use href="#i-unread"/></svg>Unread
            @if ($unreadCount > 0)<span class="count">{{ $count($unreadCount) }}</span>@endif
        </a>
        <a href="{{ route('inbox.index', $withAccount(['starred' => 1])) }}" class="nav-item {{ $isStarred ? 'active' : '' }}">
            <svg class="ic"><use href="#i-star"/></svg>Starred
            @if ($starredCount > 0)<span class="count">{{ $count($starredCount) }}</span>@endif
        </a>
        <a href="{{ route('snoozed.index') }}" class="nav-item {{ request()->routeIs('snoozed.index') ? 'active' : '' }}">
            <svg class="ic"><use href="#i-calendar"/></svg>Snoozed
            @if ($snoozedCount > 0)<span class="count">{{ $count($snoozedCount) }}</span>@endif
        </a>
    </div>

    @if ($showLabels)
        <div class="nav-label">Labels</div>
        <div class="nav-section">
            @foreach (MailLabel::cases() as $label)
                <a href="{{ route('inbox.index', $withAccount(['label' => $label->value])) }}" class="nav-item {{ $activeLabel === $label && ! $activeSavedId ? 'active' : '' }}">
                    <span class="label-dot label-{{ $label->value }}"></span>{{ $label->title() }}
                    @if ($label === MailLabel::NeedsReply && $needsReplyCount > 0)<span class="count">{{ $count($needsReplyCount) }}</span>@endif
                </a>
            @endforeach
        </div>
    @endif

    @if ($savedSearches->isNotEmpty())
        <div class="nav-label saved-label">
            Saved
            <a href="{{ route('savedSearches.index') }}" title="Manage saved searches">Manage</a>
        </div>
        <div class="nav-section">
            @foreach ($savedSearches as $saved)
                @php $savedMissing = $saved->accountIsMissing($navUser); @endphp
                <a href="{{ route('inbox.index', MailScope::fromSavedSearch($saved)->toQueryParams()) }}"
                   class="nav-item {{ $activeSavedId === $saved->id ? 'active' : '' }}"
                   title="{{ $savedMissing ? 'The account this view was saved against no longer exists' : $saved->query }}">
                    <svg class="ic"><use href="#i-search"/></svg>{{ $saved->name }}
                    @if ($savedMissing)
                        <span class="count saved-gone" title="Account removed">!</span>
                    @elseif (($savedCounts[$saved->id] ?? 0) > 0)
                        <span class="count">{{ $count($savedCounts[$saved->id]) }}</span>
                    @endif
                </a>
            @endforeach
        </div>
    @endif

    <div class="rail-folders" x-data="{
        filter: '',
        matches(name) { return ! this.filter.length || name.toLowerCase().includes(this.filter.toLowerCase()) }
    }">
        <div class="nav-label">Folders</div>

        @if ($folderTotal > 8)
            <div class="rail-filter">
                <svg class="ic-sm"><use href="#i-search"/></svg>
                <input type="text" placeholder="Filter folders&hellip;" x-model="filter" aria-label="Filter folders">
            </div>
        @endif

        @foreach ($folderGroups as $group)
            @if ($showAccountHeads)
                <div class="rail-acct-sub">
                    <span class="acct-dot" style="background:{{ $group['account']->color }}"></span>
                    <span class="acct-em">{{ $group['account']->display_name ?: $group['account']->email_address }}</span>
                </div>
            @endif

            <div class="folders folders-flat">
                @foreach ($group['folders'] as $folder)
                    @php
                        $label = MailFolder::displayName($folder->local_name);
                        $depth = min(substr_count(MailFolder::listedPath($folder->local_name), '/'), 2);
                        // Spam is a folder like any other, but its unread mail
                        // is not mail waiting for you, so it gets no badge.
                        $unread = MailScope::countsTowardUnread($folder->local_name)
                            ? ($unreadByFolder[$group['account']->id][$folder->local_name] ?? 0)
                            : 0;
                        $active = $isPlainFolder && $selectedFolder === $folder->local_name && $selectedAccountId === $group['account']->id;
                    @endphp
                    <a href="{{ route('inbox.index', ['account' => $group['account']->id, 'folder' => $folder->local_name]) }}"
                       class="folder-item depth-{{ $depth }} {{ $active ? 'active' : '' }}"
                       x-show="matches(@js($label))">
                        <svg class="fico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 7h6l2 2h10v9H3z"/></svg>
                        <span class="n">{{ $label }}</span>
                        @if ($unread > 0)
                            <span class="unreadct">{{ $count($unread) }}</span>
                        @endif
                    </a>
                @endforeach
            </div>
        @endforeach

        @if ($folderGroups->isEmpty())
            <div class="folder-empty">No folders yet</div>
        @endif

        @if ($selectedAccount)
            <div class="folder-new" x-data="{ adding: {{ $errors->has('name') ? 'true' : 'false' }} }">
                <button type="button" class="folder-item folder-new-toggle" x-show="! adding" x-on:click="adding = true; $nextTick(() => $refs.folderName.focus())">
                    <svg class="fico"><use href="#i-plus"/></svg>
                    <span class="n">New folder</span>
                </button>
                <form method="POST" action="{{ route('folders.store', $selectedAccount) }}" x-show="adding" x-cloak class="folder-new-form" x-on:keydown.escape="adding = false">
                    @csrf
                    <input type="text" name="name" x-ref="folderName" value="{{ old('name') }}" maxlength="100" placeholder="Folder name" aria-label="New folder name" required>
                    <button type="submit" class="btn sm">Add</button>
                </form>
                @error('name')
                    <div class="folder-empty" style="font-style:normal; color:var(--danger);">{{ $message }}</div>
                @enderror
            </div>
        @endif
    </div>

    {{-- Sent, Drafts, Archived and Trash, folded away. Open while one of them
         is showing; otherwise as it was last left. No unread badges here:
         unread mail in Trash is not mail waiting for you. --}}
    <div class="rail-more" x-data="{ open: @js($inMore) || localStorage.getItem('zero.rail.more') === '1' }">
        <button type="button" class="nav-label rail-more-toggle" :aria-expanded="open"
                x-on:click="open = ! open; localStorage.setItem('zero.rail.more', open ? '1' : '0')">
            More
            <svg class="ic-sm rail-more-chev" :class="open && 'open'"><use href="#i-chev"/></svg>
        </button>
        <div class="nav-section" x-show="open" x-cloak>
            <a href="{{ route('inbox.index', $withAccount(['folder' => 'SENT'])) }}" class="nav-item {{ $isSent ? 'active' : '' }}">
                <svg class="ic"><use href="#i-sent"/></svg>Sent
            </a>
            <a href="{{ route('drafts.index') }}" class="nav-item {{ $isDrafts ? 'active' : '' }}">
                <svg class="ic"><use href="#i-draft"/></svg>Drafts
                @if ($draftsCount > 0)<span class="count">{{ $draftsCount }}</span>@endif
            </a>
            <a href="{{ route('inbox.index', $withAccount(['archived' => 1])) }}" class="nav-item {{ $isArchived ? 'active' : '' }}">
                <svg class="ic"><use href="#i-archive"/></svg>Archived
            </a>
            <a href="{{ route('inbox.index', $withAccount(['folder' => 'TRASH'])) }}" class="nav-item {{ $isTrash ? 'active' : '' }}">
                <svg class="ic"><use href="#i-trash"/></svg>Trash
            </a>
        </div>
    </div>

    <div class="rail-tools">
        <a href="{{ route('mailRules.index') }}" class="{{ request()->routeIs('mailRules.*') ? 'active' : '' }}">
            <svg class="ic-sm"><use href="#i-sparkle"/></svg>Rules
        </a>
        <a href="{{ route('attachments.index') }}" class="{{ request()->routeIs('attachments.index') ? 'active' : '' }}">
            <svg class="ic-sm"><use href="#i-clip"/></svg>Attachments
        </a>
    </div>
</div>
