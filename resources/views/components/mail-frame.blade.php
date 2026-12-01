@props(['html'])

{{-- The only place mail HTML is rendered. Never add allow-scripts: next to
     allow-same-origin it would let a mail act as the signed-in user. --}}
<iframe
    srcdoc="{{ \App\Support\MailFrameDocument::fromHtml($html) }}"
    sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"
    referrerpolicy="no-referrer"
    style="width:100%; border:none; min-height:120px;"
    onload="this.style.height = (this.contentDocument.documentElement.scrollHeight + 16) + 'px'"
></iframe>
