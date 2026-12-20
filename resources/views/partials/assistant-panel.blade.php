{{-- The Claude panel. State lives on the server; resources/js/assistant.js shows it. --}}
<aside class="assistant" x-data="assistant" x-show="open" x-cloak x-transition.opacity
       role="dialog" aria-label="Claude" aria-modal="false">
    <header class="assistant-head">
        <svg class="ic"><use href="#i-sparkle"/></svg>
        <select class="assistant-history" aria-label="Earlier conversations"
                x-on:change="$event.target.value ? load($event.target.value) : startNew()">
            <option value="">New conversation</option>
            <template x-for="c in conversations" :key="c.id">
                <option :value="c.id" x-text="c.title" :selected="conversation && conversation.id === c.id"></option>
            </template>
        </select>
        <button type="button" class="icon-btn" title="New conversation" aria-label="New conversation" x-on:click="startNew()">
            <svg class="ic"><use href="#i-plus"/></svg>
        </button>
        <button type="button" class="icon-btn" title="Close" aria-label="Close Claude" x-on:click="toggle(false)">
            <svg class="ic"><use href="#i-x"/></svg>
        </button>
    </header>

    <div class="assistant-log" x-ref="log">
        <template x-if="! configured">
            <p class="assistant-note">Claude is not set up on this server: it needs an Anthropic API key (ANTHROPIC_API_KEY).</p>
        </template>

        <template x-if="! conversation">
            <div class="assistant-empty">
                <p>Ask about your mail, or ask Claude to organise it. It can search and read mail, and propose folders, moves and rules, which you approve first.</p>
                <button type="button" class="assistant-chip" x-on:click="draft = 'Summarize this conversation'; send()">Summarize this conversation</button>
                <button type="button" class="assistant-chip" x-on:click="draft = 'What needs my attention today?'; send()">What needs my attention today?</button>
            </div>
        </template>

        <template x-for="(item, index) in (conversation ? conversation.items : [])" :key="index">
            <div class="assistant-item">
                <template x-if="item.kind === 'user'">
                    <div class="assistant-msg user" x-text="item.text"></div>
                </template>
                <template x-if="item.kind === 'assistant'">
                    <div class="assistant-msg claude" x-html="markdown(item.text)"></div>
                </template>
                <template x-if="item.kind === 'lookup'">
                    <div class="assistant-lookup"><svg class="ic-sm"><use href="#i-search"/></svg><span x-text="item.text"></span></div>
                </template>
                <template x-if="item.kind === 'action'">
                    <div class="assistant-action" :class="item.status">
                        <div class="assistant-action-summary" x-text="item.summary"></div>
                        <template x-if="item.status === 'pending'">
                            <div class="assistant-action-buttons">
                                <button type="button" class="btn primary sm" x-on:click="decide(item, 'approve')">Approve</button>
                                <button type="button" class="btn ghost sm" x-on:click="decide(item, 'decline')">Decline</button>
                            </div>
                        </template>
                        <template x-if="item.status !== 'pending'">
                            <div class="assistant-action-status" x-text="{ approved: 'Approved, working…', declined: 'Declined', done: 'Done', failed: 'Failed' + (item.result ? ': ' + item.result : '') }[item.status]"></div>
                        </template>
                    </div>
                </template>
            </div>
        </template>

        <template x-if="pending.length > 1">
            <button type="button" class="btn primary sm assistant-approve-all" x-on:click="approveAll()" x-text="'Approve all ' + pending.length"></button>
        </template>

        <template x-if="conversation && conversation.status === 'working'">
            <div class="assistant-working"><span></span><span></span><span></span> Claude is working…</div>
        </template>

        <template x-if="conversation && conversation.error">
            <div class="assistant-note error">
                <span x-text="conversation.error"></span>
                <template x-if="conversation.status === 'failed'">
                    <button type="button" class="btn sm" x-on:click="retry()">Try again</button>
                </template>
            </div>
        </template>

        <template x-if="changed">
            <div class="assistant-note">Your mail changed. <a href="#" x-on:click.prevent="window.location.reload()">Reload</a> to see it.</div>
        </template>

        <template x-if="problem">
            <div class="assistant-note error" x-text="problem"></div>
        </template>
    </div>

    <form class="assistant-compose" x-on:submit.prevent="send()">
        <textarea x-ref="input" x-model="draft" rows="2" maxlength="4000" :placeholder="placeholder" :disabled="busy"
                  x-on:keydown="keydown($event)" aria-label="Message to Claude"></textarea>
        <button type="submit" class="btn primary sm" :disabled="busy || ! draft.trim()" aria-label="Send">
            <svg class="ic-sm"><use href="#i-sent"/></svg>
        </button>
    </form>
</aside>
