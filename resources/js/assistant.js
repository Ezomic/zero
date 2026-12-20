// The Claude panel. The server owns the conversation; this only shows it,
// polls while a turn runs and sends what the user types or decides.

const STORAGE_KEY = 'zero.assistant';
const POLL_MS = 1500;

const escapeHtml = (text) => text
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');

const inline = (text) => escapeHtml(text)
    .replace(/`([^`]+)`/g, '<code>$1</code>')
    .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
    .replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<em>$2</em>');

/**
 * The little Markdown Claude writes in a chat: paragraphs, bullet and
 * numbered lists, bold, italics and inline code. Everything is escaped
 * first, so mail text quoted back can never become markup; links stay text.
 */
export function renderMarkdown(text) {
    const html = [];

    for (const block of String(text).trim().split(/\n{2,}/)) {
        let list = null;
        let paragraph = [];

        const flushParagraph = () => {
            if (paragraph.length) html.push(`<p>${paragraph.join('<br>')}</p>`);
            paragraph = [];
        };
        const closeList = () => {
            if (list) html.push(`</${list}>`);
            list = null;
        };

        for (const line of block.split('\n')) {
            const bullet = line.match(/^\s*[-*•]\s+(.*)$/);
            const numbered = line.match(/^\s*\d+[.)]\s+(.*)$/);
            const kind = bullet ? 'ul' : numbered ? 'ol' : null;

            if (kind) {
                flushParagraph();
                if (list !== kind) {
                    closeList();
                    html.push(`<${kind}>`);
                    list = kind;
                }
                html.push(`<li>${inline((bullet ?? numbered)[1])}</li>`);
            } else if (line.trim() !== '') {
                closeList();
                paragraph.push(inline(line.replace(/^#+\s*/, '')));
            }
        }

        flushParagraph();
        closeList();
    }

    return html.join('');
}

/** What the user has open, for the context Claude is given. */
export function pageContext(location = window.location, doc = document) {
    const params = new URLSearchParams(location.search);
    const context = {};
    const opened = location.pathname.match(/^\/emails\/(\d+)/);
    const selected = doc.querySelector('.trow.selected[data-email-id]');

    if (opened) {
        context.email_id = Number(opened[1]);
    } else if (params.get('open')) {
        context.email_id = Number(params.get('open'));
    } else if (selected) {
        context.email_id = Number(selected.dataset.emailId);
    }

    if (params.get('account')) context.account_id = Number(params.get('account'));
    if (params.get('folder')) context.folder = params.get('folder');

    return context;
}

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

async function request(method, url, body) {
    const response = await fetch(url, {
        method,
        headers: {
            'Accept': 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrf(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: body ? JSON.stringify(body) : undefined,
    });

    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new Error(data.message || 'Something went wrong. Try again.');
    }

    return data;
}

export function assistant() {
    return {
        open: false,
        configured: true,
        conversations: [],
        conversation: null,
        draft: '',
        sending: false,
        problem: '',
        changed: false,
        timer: null,

        init() {
            const saved = JSON.parse(localStorage.getItem(STORAGE_KEY) || '{}');
            this.open = Boolean(saved.open);
            document.body.classList.toggle('assistant-open', this.open);

            if (saved.conversationId) {
                this.load(saved.conversationId);
            }

            if (this.open) {
                this.refreshList();
            }

            window.addEventListener('assistant:ask', (event) => this.ask(event.detail?.message ?? '', event.detail?.context));
            window.addEventListener('assistant:toggle', () => this.toggle());
            window.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && this.open) this.toggle(false);
            });
        },

        get busy() {
            return this.sending || ['working', 'awaiting_approval'].includes(this.conversation?.status);
        },

        get pending() {
            return (this.conversation?.items ?? []).filter((item) => item.kind === 'action' && item.status === 'pending');
        },

        get placeholder() {
            if (this.conversation?.status === 'awaiting_approval') return 'Approve or decline the changes first…';
            if (this.conversation?.status === 'working') return 'Claude is working…';

            return 'Ask about your mail, or ask Claude to sort it…';
        },

        remember() {
            document.body.classList.toggle('assistant-open', this.open);
            localStorage.setItem(STORAGE_KEY, JSON.stringify({ open: this.open, conversationId: this.conversation?.id ?? null }));
        },

        toggle(open = !this.open) {
            this.open = open;
            this.remember();

            if (open) {
                this.refreshList();
                this.$nextTick(() => this.$refs.input?.focus());
            }
        },

        async refreshList() {
            try {
                const data = await request('GET', '/assistant');
                this.configured = data.configured;
                this.conversations = data.conversations;
            } catch {
                // The list is a convenience; the panel works without it.
            }
        },

        startNew() {
            this.stopPolling();
            this.conversation = null;
            this.problem = '';
            this.changed = false;
            this.remember();
            this.$nextTick(() => this.$refs.input?.focus());
        },

        async load(id) {
            try {
                this.show(await request('GET', `/assistant/${id}`));
            } catch {
                this.conversation = null;
                this.remember();
            }
        },

        show(state) {
            const before = this.conversation;
            const doneBefore = new Set((before?.id === state.id ? before.items : [])
                .filter((item) => item.kind === 'action' && item.status === 'done').map((item) => item.id));

            if (state.items.some((item) => item.kind === 'action' && item.status === 'done' && !doneBefore.has(item.id)) && before?.id === state.id) {
                this.changed = true;
            }

            const grew = (before?.items?.length ?? 0) !== state.items.length;
            this.conversation = state;
            this.remember();

            if (grew) this.$nextTick(() => this.scrollDown());

            state.status === 'working' ? this.poll() : this.stopPolling();
        },

        poll() {
            if (this.timer) return;

            this.timer = setTimeout(async () => {
                this.timer = null;

                if (this.conversation) {
                    await this.load(this.conversation.id);
                }
            }, POLL_MS);
        },

        stopPolling() {
            clearTimeout(this.timer);
            this.timer = null;
        },

        scrollDown() {
            const log = this.$refs.log;
            if (log) log.scrollTop = log.scrollHeight;
        },

        // A quick action from elsewhere on the page starts a fresh conversation.
        async ask(message, context = null) {
            if (!message) return;

            if (!this.open) this.toggle(true);
            this.startNew();
            this.draft = message;
            await this.send(context);
        },

        async send(context = null) {
            const message = this.draft.trim();
            if (!message || this.busy) return;

            this.sending = true;
            this.problem = '';
            const body = { message, ...(context ?? pageContext()) };

            try {
                const state = this.conversation
                    ? await request('POST', `/assistant/${this.conversation.id}/messages`, body)
                    : await request('POST', '/assistant', body);

                this.draft = '';
                this.show(state);
                this.refreshList();
            } catch (error) {
                this.problem = error.message;
            } finally {
                this.sending = false;
            }
        },

        keydown(event) {
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                event.preventDefault();
                this.send();
            }
        },

        async decide(item, verdict) {
            try {
                this.show(await request('POST', `/assistant/actions/${item.id}/${verdict}`));
            } catch (error) {
                this.problem = error.message;
            }
        },

        async approveAll() {
            for (const item of this.pending) {
                await this.decide(item, 'approve');
            }
        },

        async retry() {
            try {
                this.show(await request('POST', `/assistant/${this.conversation.id}/retry`));
            } catch (error) {
                this.problem = error.message;
            }
        },

        markdown: renderMarkdown,
    };
}
