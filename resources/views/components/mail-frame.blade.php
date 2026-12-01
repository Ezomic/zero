@props(['html'])

@php
    // Closed before the mail starts, so nothing in it can come first.
    $head = '<!DOCTYPE html><html><head>'
        .'<meta http-equiv="Content-Security-Policy" content="script-src \'none\'; frame-src \'none\'; object-src \'none\'; form-action \'none\'">'
        .'<meta name="referrer" content="no-referrer">'
        .'<base target="_blank">'
        .'</head><body>';

    // A shadow root declared in the mail would hide links from the page.
    $mail = str_ireplace('shadowroot', 'data-shadowroot', $html);
@endphp

{{-- The only place mail HTML is rendered. The server never parses it.
     resources/js/mail-frame.js makes its links safe and only then lifts
     "inert". Never add allow-scripts: next to allow-same-origin it would let a
     mail act as the signed-in user. --}}
<iframe
    data-mail-frame
    inert
    srcdoc="{{ $head }}{{ $mail }}"
    sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"
    referrerpolicy="no-referrer"
    style="width:100%; border:none; min-height:120px;"
></iframe>
