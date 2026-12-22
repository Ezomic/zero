@extends('layouts.app')

@section('title', 'Inbox')

@section('content')
    <div class="inbox-shell">
        <div class="inbox-toolbar">
            <form method="GET" action="{{ route('inbox.index') }}" class="inbox-search">
                <svg class="ic-sm"><use href="#i-search"/></svg>
                <input type="text" name="q" value="{{ request('q') }}" placeholder="Search all mail&hellip;">
                @if ($selectedAccountId)<input type="hidden" name="account" value="{{ $selectedAccountId }}">@endif
                @if ($showArchived)<input type="hidden" name="archived" value="1">@endif
                @if ($showLabel)<input type="hidden" name="label" value="{{ $showLabel->value }}">@endif
            </form>
            {{-- Only offered once there is a query to save, since the scope on
                 its own is already a folder in the rail (ZERO-120). --}}
            @if (request()->filled('q'))
                <form method="POST" action="{{ route('savedSearches.store') }}" class="save-search"
                      x-data="{ naming: false }" x-on:submit="if (! naming) { naming = true; $nextTick(() => $refs.name.focus()); return false }">
                    @csrf
                    <input type="hidden" name="query" value="{{ request('q') }}">
                    @if ($selectedAccountId)<input type="hidden" name="account" value="{{ $selectedAccountId }}">@endif
                    @if (! $showArchived && ! $showStarred && ! $showLabel)<input type="hidden" name="folder" value="{{ $folder }}">@endif
                    @if ($showArchived)<input type="hidden" name="archived" value="1">@endif
                    @if ($showStarred)<input type="hidden" name="starred" value="1">@endif
                    @if ($showLabel)<input type="hidden" name="label" value="{{ $showLabel->value }}">@endif
                    <input type="text" name="name" x-ref="name" x-show="naming" x-cloak maxlength="60"
                           placeholder="Name this search&hellip;" aria-label="Name for this saved search"
                           value="{{ Str::limit(request('q'), 55, '') }}">
                    <button class="btn sm ghost" title="Save this search">
                        <svg class="ic-sm"><use href="#i-star"/></svg><span x-text="naming ? 'Save' : 'Save search'"></span>
                    </button>
                </form>
            @endif
            {{-- One pill per account. Clicking the selected one again goes back to
                 every account together, which is also where the rail's Unified
                 inbox leads. --}}
            <nav class="account-pills" aria-label="Accounts">
                @foreach ($accounts as $acc)
                    @php
                        $isSelected = $selectedAccountId === $acc->id;
                        $unread = $accountUnread[$acc->id] ?? 0;
                    @endphp
                    <a href="{{ route('inbox.index', array_filter(['account' => $isSelected ? null : $acc->id, 'archived' => $showArchived ? 1 : null, 'label' => $showLabel?->value])) }}"
                       class="account-pill {{ $isSelected ? 'active' : '' }}"
                       @if ($isSelected) aria-current="page" @endif
                       title="{{ $acc->email_address }}{{ $unread ? ' · '.$unread.' unread' : '' }}{{ $isSelected ? ' · click again for all accounts' : '' }}">
                        <span class="acct-dot" style="background:{{ $acc->color }}"></span>
                        <span class="account-pill-name">{{ $acc->display_name ?: $acc->email_address }}</span>
                        @if ($unread > 0)
                            <span class="account-pill-badge" aria-label="{{ $unread }} unread">{{ $unread > 99 ? '99+' : $unread }}</span>
                        @endif
                    </a>
                @endforeach
            </nav>
            <form method="POST" action="{{ route('accounts.syncAll') }}">
                @csrf
                @if ($selectedAccountId)<input type="hidden" name="account" value="{{ $selectedAccountId }}">@endif
                <button class="btn sm tb-sync" title="{{ $selectedAccountId ? 'Sync this account now' : 'Sync all accounts now' }}">
                    <svg class="ic-sm"><use href="#i-refresh"/></svg><span>Sync</span>
                </button>
            </form>
        </div>

        <div class="inbox-grid {{ $openThread ? 'has-open-thread' : '' }}">
            <div class="pane rail-pane">
                @include('components.folder-nav')
            </div>

            <div class="pane list-pane">
                @php $selectedAccount = $selectedAccountId ? $accounts->firstWhere('id', $selectedAccountId) : null; @endphp
                <div class="pane-head">
                    <div>
                        <h2>{{ match (true) { $showUnread => 'Unread', $showStarred => 'Starred', $showArchived => 'Archived', $showLabel !== null => $showLabel->title(), default => \App\Models\MailFolder::displayName($folder) } }}</h2>
                        <div class="sub">
                            {{ $emails->total() }} {{ Str::plural('conversation', $emails->total()) }}
                            @if ($selectedAccount)
                                · <span style="color:{{ $selectedAccount->color }}">●</span> {{ $selectedAccount->email_address }}
                            @else
                                · all accounts
                            @endif
                        </div>
                    </div>
                    <div class="sort">Newest <svg class="ic-sm"><use href="#i-chev"/></svg></div>
                </div>

                <form method="POST" action="{{ route('inbox.bulk') }}" id="bulk-form">
                    @csrf
                    <div class="toolbar">
                        <input type="checkbox" id="select-all" title="Select all">
                        <div class="sep"></div>
                        @unless ($showArchived)
                            <button type="submit" name="action" value="archive" class="icon-btn" title="Archive"><svg class="ic-sm"><use href="#i-archive"/></svg></button>
                        @else
                            <button type="submit" name="action" value="unarchive" class="icon-btn" title="Move to inbox"><svg class="ic-sm"><use href="#i-archive"/></svg></button>
                        @endunless
                        <button type="submit" name="action" value="read" class="icon-btn" title="Mark read"><svg class="ic-sm"><use href="#i-check"/></svg></button>
                        <button type="submit" name="action" value="unread" class="icon-btn" title="Mark unread"><svg class="ic-sm"><use href="#i-unread"/></svg></button>
                        <button type="submit" name="action" value="delete" class="icon-btn" title="Delete" style="color:var(--danger);" onclick="return confirm('Delete selected conversations?')"><svg class="ic-sm"><use href="#i-trash"/></svg></button>
                    </div>
                </form>

                <div id="email-list" class="thread-list" data-newest-id="{{ $newestId }}" @if ($pollParams !== null) data-poll-params="{{ json_encode((object) $pollParams) }}" @endif>
                    @forelse ($emails as $email)
                        @include('inbox._email_row', ['email' => $email, 'threadCounts' => $threadCounts, 'openEmailId' => $openThread['email']->id ?? null])
                    @empty
                        <p class="empty-hint" id="empty-state">No emails yet. Connect an account and click "Sync".</p>
                    @endforelse
                    @if ($emails->hasMorePages())
                        <a id="load-more" class="load-more" href="{{ $emails->nextPageUrl() }}">Load more</a>
                    @endif
                </div>
            </div>

            <div class="pane reading-pane" id="reading-pane">
                @if ($openThread)
                    @include('inbox._reading_pane', $openThread)
                @else
                    <p class="empty-hint">Select a conversation to read it here.</p>
                @endif
            </div>
        </div>
    </div>
@endsection

@section('scripts')
    <script>
        document.getElementById('select-all')?.addEventListener('change', function () {
            document.querySelectorAll('.row-checkbox').forEach((cb) => { cb.checked = this.checked; });
        });

        (function () {
            const pane = document.getElementById('reading-pane');
            const list = document.getElementById('email-list');
            if (!pane || !list) return;

            function markSelected(emailId) {
                list.querySelectorAll('.trow.selected').forEach((row) => row.classList.remove('selected'));
                const row = list.querySelector(`[data-email-id="${emailId}"]`);
                row?.classList.add('selected');
            }

            function openThread(emailId, href, pushUrl) {
                fetch(`/emails/${emailId}/panel`, { headers: { 'Accept': 'text/html' } })
                    .then((r) => {
                        if (!r.ok) throw new Error('panel fetch failed');
                        return r.text();
                    })
                    .then((html) => {
                        pane.innerHTML = html;
                        markSelected(emailId);
                        // On mobile the panes stack; this reveals the reading card.
                        pane.closest('.inbox-grid')?.classList.add('has-open-thread');
                        if (pushUrl) {
                            history.pushState({ emailId }, '', href);
                        }
                    })
                    .catch(() => {
                        location.href = href;
                    });
            }

            function closeThread() {
                pane.innerHTML = '<p class="empty-hint">Select a conversation to read it here.</p>';
                list.querySelectorAll('.trow.selected').forEach((row) => row.classList.remove('selected'));
                pane.closest('.inbox-grid')?.classList.remove('has-open-thread');
            }

            // Delegated, because the live inbox prepends rows after load and a
            // listener bound per row would miss them (ZERO-145).
            list.addEventListener('click', (e) => {
                const link = e.target.closest('.trow-main');
                const row = link?.closest('[data-email-id]');
                if (!row) return;
                e.preventDefault();
                openThread(row.dataset.emailId, link.href, true);
            });

            window.__openInboxThread = function (row) {
                const link = row?.querySelector('.trow-main');
                if (link) openThread(row.dataset.emailId, link.href, true);
            };

            history.replaceState({ emailId: @json($openThread['email']->id ?? null) }, '', location.href);

            window.addEventListener('popstate', (e) => {
                if (!e.state || !('emailId' in e.state)) {
                    location.reload();
                } else if (e.state.emailId) {
                    openThread(e.state.emailId, location.href, false);
                } else {
                    closeThread();
                }
            });

            let loadingMore = false;

            function loadMore() {
                const more = document.getElementById('load-more');
                if (!more || loadingMore) return;
                loadingMore = true;
                more.textContent = 'Loading…';

                fetch(more.href, { headers: { 'Accept': 'text/html' } })
                    .then((r) => {
                        if (!r.ok) throw new Error('page fetch failed');
                        return r.text();
                    })
                    .then((html) => {
                        const next = new DOMParser().parseFromString(html, 'text/html');
                        // Offset pages shift when mail arrives, so a row can
                        // come back twice.
                        next.querySelectorAll('#email-list > [data-email-id]').forEach((row) => {
                            if (!list.querySelector(`[data-email-id="${row.dataset.emailId}"]`)) {
                                list.insertBefore(document.importNode(row, true), more);
                            }
                        });

                        const nextMore = next.getElementById('load-more');
                        if (nextMore) {
                            more.href = nextMore.getAttribute('href');
                            more.textContent = 'Load more';
                        } else {
                            more.remove();
                        }
                    })
                    .then(() => {
                        loadingMore = false;
                        // A short batch can leave the link in view, and the
                        // observer only fires when visibility changes.
                        const link = document.getElementById('load-more');
                        if (link && link.getBoundingClientRect().top < list.getBoundingClientRect().bottom + 300) loadMore();
                    })
                    .catch(() => {
                        // No automatic retry: the link stays for a manual one.
                        loadingMore = false;
                        more.textContent = 'Load more';
                    });
            }

            const firstMore = document.getElementById('load-more');
            if (firstMore) {
                firstMore.addEventListener('click', (e) => {
                    e.preventDefault();
                    loadMore();
                });
                new IntersectionObserver((entries) => {
                    if (entries.some((entry) => entry.isIntersecting)) loadMore();
                }, { root: list, rootMargin: '0px 0px 300px 0px' }).observe(firstMore);
            }
        })();
    </script>
@endsection
