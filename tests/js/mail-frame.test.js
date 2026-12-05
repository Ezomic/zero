import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { guardMailDocument, hasRemoteContent, watchMailFrames } from '../../resources/js/mail-frame';

const mail = (html) => {
    const doc = document.implementation.createHTMLDocument('mail');
    doc.body.innerHTML = html;

    return doc;
};

const guarded = (html) => {
    const doc = mail(html);
    guardMailDocument(doc);

    return doc;
};

const tick = () => new Promise((resolve) => setTimeout(resolve));

describe('links in a mail', () => {
    it('open outside the frame whatever the mail asked for', () => {
        const doc = guarded(`
            <a href="https://example.test/a">a</a>
            <a href="https://example.test/b" target="_self" rel="opener">b</a>
            <a href="https://example.test/c" target="_top" download ping="https://example.test/p">c</a>
            <map name="m"><area href="https://example.test/d" target="_parent"></map>
            <svg><a href="https://example.test/e"><text>e</text></a></svg>
            <svg><a xlink:href="https://example.test/f"><text>f</text></a></svg>
            <math><mi href="https://example.test/g" target="_self">g</mi></math>
        `);
        const links = [...doc.querySelectorAll('a, area, mi')];

        expect(links).toHaveLength(7);

        for (const link of links) {
            expect(link.getAttribute('target')).toBe('_blank');
            expect(link.getAttribute('rel')).toBe('noopener noreferrer');
            expect(link.hasAttribute('download')).toBe(false);
            expect(link.hasAttribute('ping')).toBe(false);
        }
    });

    it.each(['http://x.test/', 'https://x.test/', 'mailto:a@x.test', 'tel:+31200000000', 'sms:+31200000000', 'webcal://x.test/c.ics', '//x.test/', 'page?q=1'])(
        'keep the address %s',
        (address) => {
            expect(guarded(`<a href="${address}">x</a>`).querySelector('a').getAttribute('href')).toBe(address);
        },
    );

    it.each([
        'javascript:alert(1)',
        '  JaVa&#9;Script:alert(1)',
        '&#1;javascript:alert(1)',
        '&#106;avascript&colon;alert(1)',
        'vbscript:msgbox(1)',
        'data:text/html,x',
        'file:///etc/passwd',
        'zoommtg://x.test/',
        'about:blank',
    ])('lose the address %s', (address) => {
        const doc = guarded(`
            <a href="${address}">a</a>
            <svg><a href="https://x.test/" xlink:href="${address}"><text>b</text></a></svg>
            <math><mi href="${address}">c</mi></math>
        `);
        const [plain, svg] = doc.querySelectorAll('a');

        expect(plain.hasAttribute('href')).toBe(false);
        expect(svg.hasAttribute('xlink:href')).toBe(false);
        expect(doc.querySelector('mi').hasAttribute('href')).toBe(false);
    });

    it('keep in-mail anchors inside the frame', () => {
        const link = guarded('<a href="#terms" target="_blank" rel="opener">terms</a>').querySelector('a');

        expect(link.getAttribute('href')).toBe('about:srcdoc#terms');
        expect(link.getAttribute('target')).toBe('_self');
        expect(link.hasAttribute('rel')).toBe(false);
    });

    it('are made safe when they arrive after the document is guarded', async () => {
        const doc = guarded('');

        doc.body.innerHTML = '<div><p><a href="javascript:alert(1)" target="_self">late</a></p></div>';
        await tick();

        const link = doc.querySelector('a');
        expect(link.hasAttribute('href')).toBe(false);
        expect(link.getAttribute('target')).toBe('_blank');
    });

    it.each(['click', 'auxclick', 'keydown'])('are made safe again at the moment of a %s', (type) => {
        const doc = guarded('<a href="https://x.test/"><span>x</span></a><a href="#top">top</a>');
        const [link, anchor] = doc.querySelectorAll('a');
        link.setAttribute('target', '_self');
        link.setAttribute('rel', 'opener');
        let seen;
        link.addEventListener(type, () => (seen = [link.target, link.rel]));

        link.querySelector('span').dispatchEvent(new Event(type, { bubbles: true }));
        anchor.dispatchEvent(new Event(type, { bubbles: true }));

        expect(seen).toEqual(['_blank', 'noopener noreferrer']);
        expect(anchor.getAttribute('href')).toBe('about:srcdoc#top');
    });
});

describe('the rest of a mail', () => {
    it('loses frames and animations that retarget a link', () => {
        const doc = guarded(`
            <iframe srcdoc="x"></iframe>
            <svg><a href="https://x.test/">
                <set attributeName="target" to="_self"></set>
                <animate attributeName="xlink:href" values="https://y.test/"></animate>
                <animate attributeName="opacity" values="0;1"></animate>
            </a></svg>
        `);

        expect(doc.querySelectorAll('iframe, set')).toHaveLength(0);
        expect([...doc.querySelectorAll('animate')].map((a) => a.getAttribute('attributeName'))).toEqual(['opacity']);
    });

    it('cannot give relative links a disallowed scheme through a base', () => {
        const doc = guarded('<base href="zoommtg://x.test/"><base href="https://x.test/mail/"><a href="join">x</a>');

        expect([...doc.querySelectorAll('base')].map((b) => b.getAttribute('href'))).toEqual([null, 'https://x.test/mail/']);
    });

    it('cannot hide the document methods behind element names', () => {
        const doc = mail('<a href="https://x.test/" target="_self">x</a>');
        for (const name of ['querySelectorAll', 'addEventListener', 'URL']) {
            Object.defineProperty(doc, name, { value: doc.createElement('img') });
        }

        guardMailDocument(doc);

        expect(doc.body.firstElementChild.getAttribute('target')).toBe('_blank');
    });
});

describe('mail frames on the page', () => {
    const frame = () => {
        const element = document.createElement('iframe');
        element.setAttribute('data-mail-frame', '');
        element.setAttribute('inert', '');

        return element;
    };

    const load = (element, doc, url = 'about:srcdoc') => {
        vi.spyOn(Document.prototype, 'URL', 'get').mockImplementation(function () {
            return this === doc ? url : 'about:blank';
        });
        Object.defineProperty(element, 'contentDocument', { configurable: true, get: () => doc });
        element.dispatchEvent(new Event('load'));
    };

    let shown;

    // jsdom lays nothing out: every frame is zero wide and ResizeObserver is missing.
    beforeEach(() => {
        vi.stubGlobal(
            'ResizeObserver',
            class {
                constructor(callback) {
                    shown = callback;
                }

                observe() {}

                disconnect() {}
            },
        );
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('stay unusable until their mail is guarded, including frames added later', async () => {
        watchMailFrames();
        const element = frame();
        document.body.appendChild(element);
        await tick();

        expect(element.hasAttribute('inert')).toBe(true);

        const doc = mail('<a href="https://x.test/" target="_self">x</a>');
        load(element, doc);

        expect(element.hasAttribute('inert')).toBe(false);
        expect(doc.querySelector('a').getAttribute('target')).toBe('_blank');
    });

    it('are sized once they are shown when their mail loads while hidden', async () => {
        watchMailFrames();
        const element = frame();
        let width = 0;
        Object.defineProperty(element, 'offsetWidth', { get: () => width });
        document.body.appendChild(element);
        await tick();

        const doc = mail('');
        Object.defineProperty(doc.documentElement, 'scrollHeight', { get: () => 500 });
        load(element, doc);

        expect(element.style.height).toBe('');

        width = 300;
        shown();

        expect(element.style.height).toBe('516px');
    });

    it('stay unusable when they hold something other than the mail', async () => {
        watchMailFrames();
        const element = frame();
        document.body.appendChild(element);
        await tick();

        load(element, mail(''), 'https://x.test/');

        expect(element.hasAttribute('inert')).toBe(true);
    });
});

describe('remote content in a mail', () => {
    it.each([
        '<img src="https://tracker.example/p.gif">',
        '<img src="//tracker.example/p.gif">',
        '<img srcset="a.png 1x, https://x.test/b.png 2x">',
        '<table background="http://x.test/bg.png"></table>',
        '<video poster="https://x.test/p.png"></video>',
        '<link rel="stylesheet" href="https://x.test/s.css">',
        '<svg><image href="https://x.test/i.png"></image></svg>',
        '<p style="background: url( \'https://x.test/bg.png\')">x</p>',
        '<style>@import "https://x.test/s.css";</style>',
        '<style>p { background: url(//x.test/bg.png) }</style>',
    ])('is noticed in %s', (html) => {
        expect(hasRemoteContent(mail(html))).toBe(true);
    });

    it.each([
        '<p>Plain text with a link to <a href="https://x.test/">x</a></p>',
        '<img src="data:image/png;base64,AAAA">',
        '<p style="color: red">x</p>',
        '<style>p { color: red }</style>',
    ])('is not claimed for %s', (html) => {
        expect(hasRemoteContent(mail(html))).toBe(false);
    });
});

describe('loading remote content', () => {
    const POLICY = "default-src 'none'; img-src data:";
    const REMOTE = "default-src 'none'; img-src https: data:";

    const setUp = (html) => {
        const notice = document.createElement('div');
        notice.setAttribute('data-mail-remote', '');
        notice.hidden = true;
        notice.appendChild(document.createElement('button'));

        const element = document.createElement('iframe');
        element.setAttribute('data-mail-frame', '');
        element.setAttribute('inert', '');
        element.dataset.policy = POLICY;
        element.dataset.remotePolicy = REMOTE;
        element.setAttribute('srcdoc', `<meta http-equiv="Content-Security-Policy" content="${POLICY}">${html}`);
        document.body.append(notice, element);

        const doc = mail(html);
        vi.spyOn(Document.prototype, 'URL', 'get').mockImplementation(function () {
            return this === doc ? 'about:srcdoc' : 'about:blank';
        });
        Object.defineProperty(element, 'contentDocument', { configurable: true, get: () => doc });

        return { notice, element };
    };

    beforeEach(() => {
        vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} });
    });

    afterEach(() => {
        vi.restoreAllMocks();
        document.body.replaceChildren();
    });

    it('is offered only when the mail has some', async () => {
        watchMailFrames();
        const plain = setUp('<p>hi</p>');
        const remote = setUp('<img src="https://x.test/p.gif"><p content="' + POLICY + '">x</p>');
        await tick();

        plain.element.dispatchEvent(new Event('load'));
        remote.element.dispatchEvent(new Event('load'));

        expect(plain.notice.hidden).toBe(true);
        expect(remote.notice.hidden).toBe(false);
    });

    it('re-renders the frame under the remote policy, swapping only the policy the server wrote', async () => {
        watchMailFrames();
        const { notice, element } = setUp('<p data-x="content=&quot;' + POLICY + '&quot;"><img src="https://x.test/p.gif"></p>');
        await tick();
        element.dispatchEvent(new Event('load'));
        const before = element.srcdoc;

        notice.querySelector('button').click();

        expect(notice.hidden).toBe(true);
        expect(element.hasAttribute('inert')).toBe(true);
        expect(element.srcdoc).toBe(before.replace(`content="${POLICY}"`, `content="${REMOTE}"`));
        expect(element.srcdoc.startsWith(`<meta http-equiv="Content-Security-Policy" content="${REMOTE}">`)).toBe(true);
        expect(element.srcdoc.split(POLICY)).toHaveLength(2);

        element.dispatchEvent(new Event('load'));

        expect(notice.hidden).toBe(true);
    });
});
