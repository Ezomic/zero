import { describe, expect, it } from 'vitest';
import { pageContext, renderMarkdown } from '../../resources/js/assistant';

describe('renderMarkdown', () => {
    it('escapes everything before formatting it', () => {
        expect(renderMarkdown('<img src=x onerror=alert(1)> **bold**')).toBe('<p>&lt;img src=x onerror=alert(1)&gt; <strong>bold</strong></p>');
    });

    it('keeps paragraphs, line breaks and lists apart', () => {
        expect(renderMarkdown('Two alerts:\n- **shop** errors\n- `cms`\n\nThat is all.\nReally.'))
            .toBe('<p>Two alerts:</p><ul><li><strong>shop</strong> errors</li><li><code>cms</code></li></ul><p>That is all.<br>Really.</p>');
    });

    it('renders numbered lists and drops heading marks', () => {
        expect(renderMarkdown('## Steps\n1. one\n2) two')).toBe('<p>Steps</p><ol><li>one</li><li>two</li></ol>');
    });

    it('leaves links as text', () => {
        expect(renderMarkdown('[click](javascript:alert(1))')).toBe('<p>[click](javascript:alert(1))</p>');
    });
});

describe('pageContext', () => {
    const at = (url) => new URL(url, 'https://zero.test');

    it('reads an opened conversation and the account and folder', () => {
        expect(pageContext(at('/emails/42?account=3&folder=Flare'), document)).toEqual({ email_id: 42, account_id: 3, folder: 'Flare' });
    });

    it('falls back to the selected row in the list', () => {
        document.body.innerHTML = '<div class="trow selected" data-email-id="7"></div>';
        expect(pageContext(at('/?folder=INBOX'), document)).toEqual({ email_id: 7, folder: 'INBOX' });
    });
});
