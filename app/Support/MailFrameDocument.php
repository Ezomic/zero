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

    private const LINK_SCHEMES = ['http', 'https', 'mailto', 'tel', 'sms', 'webcal'];

    private const MATHML_NAMESPACE = 'http://www.w3.org/1998/Math/MathML';

    /**
     * The parser's work grows with the square of the nesting depth, and of the
     * attribute count on one element, so a small hostile mail can hold a request
     * for minutes. Real mail stays far below all three limits.
     */
    private const MAX_TAGS = 30_000;

    private const MAX_TAG_ATTRIBUTES = 256;

    /** Every repeated html or body tag adds its attributes to the same element. */
    private const MAX_ROOT_TAGS = 64;

    public static function fromHtml(string $html): string
    {
        if (self::isTooCostlyToParse($html)) {
            return self::unparsed($html);
        }

        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');

        self::removeNavigatingContent($document);

        foreach ($document->querySelectorAll('*') as $element) {
            if ($element->namespaceURI === self::MATHML_NAMESPACE) {
                self::removeUnsafeAddresses($element);
            }
        }

        foreach ($document->querySelectorAll('a, area') as $link) {
            self::rewriteLink($link);
        }

        self::prependDefaults($document);

        return $document->saveHtml();
    }

    private static function isTooCostlyToParse(string $html): bool
    {
        if (preg_match_all('~</?[a-z]~i', $html) > self::MAX_TAGS) {
            return true;
        }

        if (preg_match_all('~<(?:html|body)(?![^\t\n\f\r />])~i', $html) > self::MAX_ROOT_TAGS) {
            return true;
        }

        $attribute = '[\t\n\f\r /]*+[^\t\n\f\r />][^\t\n\f\r />=]*+'
            .'(?:[\t\n\f\r ]*+=[\t\n\f\r ]*+(?:"[^"]*+"|\'[^\']*+\'|[^\t\n\f\r >]*+))?+';

        // (*SKIP) keeps this linear: no new attempt starts inside a tag name.
        // Anything but a clean "no match", errors included, counts as too costly.
        return preg_match(
            '~<[a-z][^\t\n\f\r />]*+(*SKIP)(?:'.$attribute.'){'.(self::MAX_TAG_ATTRIBUTES + 1).'}~i',
            $html,
        ) !== 0;
    }

    /**
     * The mail goes in untouched, after a closed head: nothing in it can come
     * before the policy or take over the default target. Links keep their own
     * attributes here, so one naming its own target is not redirected, and one
     * asking for an opener or a referrer gets it.
     */
    private static function unparsed(string $html): string
    {
        return '<!DOCTYPE html><html><head>'
            .'<meta http-equiv="Content-Security-Policy" content="'.self::POLICY.'">'
            .'<meta name="referrer" content="no-referrer">'
            .'<base target="_blank">'
            .'</head><body>'.$html;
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

        self::removeUnsafeAddresses($link);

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

    private static function removeUnsafeAddresses(Element $element): void
    {
        foreach (['href', 'xlink:href'] as $attribute) {
            $address = $element->getAttribute($attribute);

            if ($address !== null && ! self::isAllowed($address)) {
                $element->removeAttribute($attribute);
            }
        }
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
