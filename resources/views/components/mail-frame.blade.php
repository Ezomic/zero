@props(['html'])

@php
    // Nothing outside the mail loads by default: not a tracking pixel, and not
    // a URL on this app, which the browser would request with the owner's
    // session (ZERO-141). "Load images" swaps in the second policy.
    $policy = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src data:; form-action 'none'";
    $remotePolicy = "default-src 'none'; img-src data: https: http:; style-src 'unsafe-inline' https: http:; font-src data: https: http:; media-src https: http:; form-action 'none'";

    // Closed before the mail starts, so nothing in it can come first.
    $head = '<!DOCTYPE html><html><head>'
        .'<meta http-equiv="Content-Security-Policy" content="'.$policy.'">'
        .'<meta name="referrer" content="no-referrer">'
        .'<base target="_blank">'
        .'</head><body>';

    // Plain renames, so that three things in a mail do nothing: a shadow root,
    // which would hide links from the page, and its own meta tags and
    // referrerpolicy attributes, which apply while it loads and could send the
    // app's address to a remote image.
    // The last pair gives SVG its metadata element back: renamed, it would
    // never close and would swallow the drawing after it.
    $mail = str_ireplace(
        ['shadowrootmode', '<meta', 'referrerpolicy', '<data-metadata'],
        ['data-shadowrootmode', '<data-meta', 'data-referrerpolicy', '<metadata'],
        $html,
    );
@endphp

{{-- The only place mail HTML is rendered. The server never parses it.
     resources/js/mail-frame.js makes its links safe and only then lifts
     "inert". Never add allow-scripts: next to allow-same-origin it would let a
     mail act as the signed-in user. --}}
<div data-mail-remote hidden style="padding:4px 0 8px; font-size:12px; color:var(--text-faint);">
    Images and styles from the web are not loaded.
    <button type="button" class="btn sm ghost" style="margin-left:6px;">Load them</button>
</div>
<iframe
    data-mail-frame
    data-policy="{{ $policy }}"
    data-remote-policy="{{ $remotePolicy }}"
    inert
    srcdoc="{{ $head }}{{ $mail }}"
    sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"
    referrerpolicy="no-referrer"
    style="width:100%; border:none; min-height:120px;"
></iframe>
