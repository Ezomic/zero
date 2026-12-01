<?php

namespace App\Support;

use Dom\Element;
use Dom\HTMLDocument;

/**
 * Prepares untrusted mail HTML for the sandboxed frame it is shown in, so that
 * following a link leaves the frame instead of replacing the mail (ZERO-137).
 */
final class MailFrameDocument
{
    /**
     * The frame lets links open tabs that are not sandboxed, so script has to be
     * refused by the document itself too: a javascript: address that gets past
     * the rewrite below, or one set later by an SVG animation, must not run.
     */
    private const POLICY = "script-src 'none'; frame-src 'none'; object-src 'none'; form-action 'none'";

    private const LINK_SCHEMES = ['http', 'https', 'mailto', 'tel', 'sms'];

    public static function fromHtml(string $html): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');

        self::removeNavigatingContent($document);

        foreach ($document->querySelectorAll('a, area') as $link) {
            self::rewriteLink($link);
        }

        self::prependDefaults($document);

        return $document->saveHtml();
    }

    /**
     * Nested documents and declarative shadow roots hold links the rewrite
     * cannot reach, and a refresh navigates without being a link at all.
     */
    private static function removeNavigatingContent(HTMLDocument $document): void
    {
        foreach ($document->querySelectorAll('iframe, frame, object, embed, template, meta[http-equiv]') as $element) {
            if ($element->localName !== 'meta' || strcasecmp(trim((string) $element->getAttribute('http-equiv')), 'refresh') === 0) {
                $element->remove();
            }
        }
    }

    private static function rewriteLink(Element $link): void
    {
        $link->removeAttribute('download');

        foreach (['href', 'xlink:href'] as $attribute) {
            $address = $link->getAttribute($attribute);

            if ($address !== null && ! self::isAllowed($address)) {
                $link->removeAttribute($attribute);
            }
        }

        $attribute = $link->hasAttribute('href') ? 'href' : 'xlink:href';
        $address = self::normalise((string) $link->getAttribute($attribute));

        // A bare fragment would resolve against the app's own address (or the
        // mail's base) and load that page; spelled out it only scrolls.
        if (str_starts_with($address, '#')) {
            $link->setAttribute($attribute, 'about:srcdoc'.$address);
            $link->setAttribute('target', '_self');
            $link->removeAttribute('rel');

            return;
        }

        $link->setAttribute('target', '_blank');
        $link->setAttribute('rel', 'noopener noreferrer');
    }

    private static function isAllowed(string $address): bool
    {
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', self::normalise($address), $matches) !== 1) {
            return true;
        }

        return in_array(strtolower($matches[1]), self::LINK_SCHEMES, true);
    }

    /** Mirrors what a browser strips from an address before reading its scheme. */
    private static function normalise(string $address): string
    {
        return trim(str_replace(["\t", "\n", "\r"], '', $address), "\x00..\x20");
    }

    /**
     * Both go first in the head: a policy only governs what follows it, and the
     * first base with a target wins over any the mail brings.
     */
    private static function prependDefaults(HTMLDocument $document): void
    {
        $policy = $document->createElement('meta');
        $policy->setAttribute('http-equiv', 'Content-Security-Policy');
        $policy->setAttribute('content', self::POLICY);

        $base = $document->createElement('base');
        $base->setAttribute('target', '_blank');

        $document->head?->prepend($policy, $base);
    }
}
