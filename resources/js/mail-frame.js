// The server puts mail HTML in its frame unread: parsing hostile markup there
// could hold or crash a request. The frame cannot run script, so the page that
// holds it makes the links safe, working on the document the browser parsed.

const ALLOWED_SCHEMES = ['http', 'https', 'mailto', 'tel', 'sms', 'webcal'];
const MATHML = 'http://www.w3.org/1998/Math/MathML';
const FRAGMENT = 'about:srcdoc#';
const CANDIDATES = 'a, area, base, iframe, frame, animate, set, math, math *';

// A mail can name an element "URL" or "querySelectorAll" and so replace that
// property on its document, which is why the originals are borrowed.
const read = (doc, property) => Reflect.get(Document.prototype, property, doc);
const findAll = (doc, selector) => Document.prototype.querySelectorAll.call(doc, selector);

// Mirrors what a browser strips from an address before reading its scheme.
const normalise = (address) => address.replace(/[\t\n\r]/g, '').replace(/^[\u0000- ]+|[\u0000- ]+$/g, '');

const isAllowed = (address) => {
    const url = normalise(address);
    const scheme = url.match(/^([a-z][a-z0-9+.-]*):/i);

    return url.startsWith(FRAGMENT) || !scheme || ALLOWED_SCHEMES.includes(scheme[1].toLowerCase());
};

const makeLinkSafe = (link) => {
    link.removeAttribute('download');
    link.removeAttribute('ping');

    for (const attribute of ['href', 'xlink:href']) {
        if (link.hasAttribute(attribute) && !isAllowed(link.getAttribute(attribute))) {
            link.removeAttribute(attribute);
        }
    }

    const attribute = link.hasAttribute('href') ? 'href' : 'xlink:href';
    const address = normalise(link.getAttribute(attribute) ?? '');

    // A bare fragment resolves against the app's address (or the mail's base)
    // and would load that page. Spelled out it only scrolls.
    if (address.startsWith('#') || address.startsWith(FRAGMENT)) {
        link.setAttribute(attribute, address.startsWith('#') ? `about:srcdoc${address}` : address);
        link.setAttribute('target', '_self');
        link.removeAttribute('rel');

        return;
    }

    link.setAttribute('target', '_blank');
    link.setAttribute('rel', 'noopener noreferrer');
};

const neutralise = (element) => {
    const name = element.localName;

    if (name === 'a' || name === 'area') {
        makeLinkSafe(element);
    } else if (name === 'base') {
        // Relative links take their scheme from here.
        if (element.hasAttribute('href') && !isAllowed(element.getAttribute('href'))) {
            element.removeAttribute('href');
        }
    } else if (name === 'iframe' || name === 'frame') {
        element.remove();
    } else if (name === 'animate' || name === 'set') {
        // An animated href or target changes where a link goes without
        // changing the attribute checked above.
        if (/(href|target)\s*$/i.test(element.getAttribute('attributeName') ?? '')) {
            element.remove();
        }
    } else if (element.namespaceURI === MATHML && (element.hasAttribute('href') || element.hasAttribute('xlink:href'))) {
        makeLinkSafe(element);
    }
};

export const guardMailDocument = (doc) => {
    const sweep = () => findAll(doc, CANDIDATES).forEach(neutralise);

    // One sweep per batch rather than per added node: walking each added
    // subtree would be quadratic for a deeply nested mail.
    new MutationObserver(sweep).observe(doc, { childList: true, subtree: true });

    // Checked again when a link is used, so nothing depends on the observer
    // having run first.
    for (const type of ['click', 'auxclick', 'keydown']) {
        EventTarget.prototype.addEventListener.call(
            doc,
            type,
            (event) => event.composedPath().forEach((node) => node.localName && neutralise(node)),
            true,
        );
    }

    sweep();

    return sweep;
};

const REMOTE_URL = /(^|[\s,])(https?:)?\/\//i;
const REMOTE_CSS = /url\(\s*['"]?\s*(https?:)?\/\/|@import/i;
const URL_ATTRIBUTES = ['src', 'srcset', 'background', 'poster', 'href'];

// Only decides whether to offer "Load them"; the frame's CSP is what blocks.
export const hasRemoteContent = (doc) =>
    [...findAll(doc, '[src], [srcset], [background], [poster], link[href], image[href]')].some((element) =>
        URL_ATTRIBUTES.some((attribute) => REMOTE_URL.test(element.getAttribute(attribute) ?? '')),
    ) ||
    [...findAll(doc, 'style, [style]')].some((element) =>
        REMOTE_CSS.test((element.localName === 'style' ? element.textContent : element.getAttribute('style')) ?? ''),
    );

const watchFrame = (frame) => {
    const sweeps = new WeakMap();
    const notice = frame.previousElementSibling?.hasAttribute('data-mail-remote') ? frame.previousElementSibling : null;
    let remoteLoaded = false;

    const offerRemote = (doc) => {
        if (notice && !remoteLoaded) {
            notice.hidden = !hasRemoteContent(doc);
        }
    };

    // The policy is the first thing in srcdoc, written by the server, so the
    // first match is that one and never something in the mail.
    notice?.querySelector('button')?.addEventListener('click', () => {
        remoteLoaded = true;
        notice.hidden = true;
        frame.setAttribute('inert', '');
        frame.srcdoc = frame.srcdoc.replace(`content="${frame.dataset.policy}"`, `content="${frame.dataset.remotePolicy}"`);
    });

    // The frame starts inert and stays so until its mail is guarded.
    const attach = () => {
        const doc = frame.contentDocument;

        if (!doc || !read(doc, 'URL').startsWith('about:srcdoc')) {
            return null;
        }

        if (!sweeps.has(doc)) {
            sweeps.set(doc, guardMailDocument(doc));
            frame.removeAttribute('inert');
        }

        return doc;
    };

    // A hidden frame has no layout to measure, as when this runs before Alpine
    // has revealed the page, so measuring waits until it is shown.
    let shown;
    const fit = (doc) => {
        if (frame.offsetWidth === 0) {
            shown ??= new ResizeObserver(() => {
                if (frame.offsetWidth > 0) {
                    shown.disconnect();
                    fit(frame.contentDocument);
                }
            });
            shown.observe(frame);

            return;
        }

        frame.style.height = `${read(doc, 'documentElement').scrollHeight + 16}px`;
    };

    frame.addEventListener('load', () => {
        const doc = attach();

        if (doc) {
            sweeps.get(doc)();
            offerRemote(doc);
            fit(doc);
        }
    });

    // load waits for every image, so the document is picked up as soon as it
    // exists: on the first animation frame that finds it, before it is painted.
    const poll = () => {
        const doc = attach();

        if (!doc) {
            if (frame.isConnected) {
                requestAnimationFrame(poll);
            }
        } else if (read(doc, 'readyState') === 'complete') {
            offerRemote(doc);
            fit(doc);
        }
    };

    poll();
};

export const watchMailFrames = (page = document) => {
    const watched = new WeakSet();

    const scan = () => {
        for (const frame of page.querySelectorAll('iframe[data-mail-frame]')) {
            if (!watched.has(frame)) {
                watched.add(frame);
                watchFrame(frame);
            }
        }
    };

    // The reading pane is swapped in by fetch, so frames arrive at any time.
    new MutationObserver(scan).observe(page.documentElement, { childList: true, subtree: true });
    scan();
};
