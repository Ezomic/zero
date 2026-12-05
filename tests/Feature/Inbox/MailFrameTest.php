<?php

namespace Tests\Feature\Inbox;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What the server sends. Making links safe happens in the browser, covered by
 * tests/js/mail-frame.test.js.
 */
class MailFrameTest extends TestCase
{
    use RefreshDatabase;

    private const POLICY = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src data:; form-action 'none'";

    private const REMOTE_POLICY = "default-src 'none'; img-src data: https: http:; style-src 'unsafe-inline' https: http:; font-src data: https: http:; media-src https: http:; form-action 'none'";

    private const HEAD = '<!DOCTYPE html><html><head>'
        .'<meta http-equiv="Content-Security-Policy" content="'.self::POLICY.'">'
        .'<meta name="referrer" content="no-referrer">'
        .'<base target="_blank">'
        .'</head><body>';

    /** @return array<string, array{string}> */
    public static function views(): array
    {
        return [
            'reading pane page' => ['inbox.show'],
            'reading pane fragment' => ['inbox.panel'],
            'triage' => ['triage.index'],
        ];
    }

    #[DataProvider('views')]
    public function test_the_frame_starts_inert_in_a_sandbox_that_only_adds_new_tabs(string $view): void
    {
        $frame = $this->frame($view, '<p>Hi</p>');

        $this->assertSame(
            'allow-same-origin allow-popups allow-popups-to-escape-sandbox',
            $frame->getAttribute('sandbox'),
        );
        $this->assertTrue($frame->hasAttribute('inert'));
        $this->assertTrue($frame->hasAttribute('data-mail-frame'));
        $this->assertFalse($frame->hasAttribute('onload'));
        $this->assertSame('no-referrer', $frame->getAttribute('referrerpolicy'));
    }

    /**
     * A relative or absolute URL on this app would be requested with the
     * owner's session cookie (ZERO-141), and a remote one tells the sender the
     * mail was opened. Neither loads until the person asks.
     */
    #[DataProvider('views')]
    public function test_nothing_outside_the_mail_loads_until_asked(string $view): void
    {
        $frame = $this->frame($view, '<img src="/emails/1/panel"><p style="background:url(/compose?restore=1)">x</p>');

        $this->assertSame(self::POLICY, $frame->getAttribute('data-policy'));
        $this->assertSame(self::REMOTE_POLICY, $frame->getAttribute('data-remote-policy'));
        $this->assertStringStartsWith(self::HEAD, $frame->getAttribute('srcdoc'));

        foreach (['img-src', 'style-src', 'font-src'] as $directive) {
            preg_match("/{$directive} ([^;]*)/", self::POLICY, $sources);
            $this->assertDoesNotMatchRegularExpression("/'self'|https?:|\*/", $sources[1], $directive);
        }

        $notice = $frame->previousElementSibling;
        $this->assertTrue($notice?->hasAttribute('data-mail-remote'));
        $this->assertTrue($notice->hasAttribute('hidden'));
    }

    #[DataProvider('views')]
    public function test_the_mail_follows_a_closed_head_untouched(string $view): void
    {
        $mail = '</head><head><base target="_self" href="https://example.test/"></head><body>'
            .'<a href="javascript:alert(1)" target="_self">Café &amp; "quotes"</a>';

        $this->assertSame(self::HEAD.$mail, $this->frame($view, $mail)->getAttribute('srcdoc'));
    }

    public function test_a_mail_cannot_declare_a_shadow_root_the_page_could_not_reach(): void
    {
        $srcdoc = $this->frame('inbox.panel', '<template shadowrootmode="closed"><a href="x">x</a></template>'
            .'<template ShadowRootMode=open></template>')->getAttribute('srcdoc');

        $this->assertSame(
            self::HEAD.'<template data-shadowrootmode="closed"><a href="x">x</a></template>'
                .'<template data-shadowrootmode=open></template>',
            $srcdoc,
        );
    }

    public function test_a_newsletter_that_mentions_a_shadow_root_is_left_alone(): void
    {
        $mail = '<p>Using ShadowRoot, shadowroot and meta tags: &lt;meta&gt;</p>'
            .'<a href="https://developer.example.test/docs/ShadowRoot?topic=shadowroot">ShadowRoot</a>';

        $this->assertSame(self::HEAD.$mail, $this->frame('inbox.panel', $mail)->getAttribute('srcdoc'));
    }

    public function test_svg_metadata_is_not_taken_for_a_meta_tag(): void
    {
        $mail = '<svg><metadata>made by hand</metadata><rect width="1" height="1"/></svg>';

        $this->assertSame(self::HEAD.$mail, $this->frame('inbox.panel', $mail)->getAttribute('srcdoc'));
    }

    /** @return array<string, array{string}> */
    public static function referrerOverrides(): array
    {
        return [
            'meta' => ['<meta name="referrer" content="unsafe-url">'],
            'meta in capitals' => ['<META NAME="REFERRER" CONTENT="unsafe-url">'],
            'meta spelled with entities' => ['<meta name="refe&#114;rer" content="unsafe&#45;url">'],
            'meta with a slash for a space' => ['<meta/name="referrer"/content="unsafe-url">'],
            'meta refresh' => ['<meta http-equiv="refresh" content="0;url=https://example.test/">'],
            'attribute on an image' => ['<img referrerPolicy="unsafe-url" src="https://example.test/a.png">'],
            'attribute on a stylesheet' => ['<link rel="stylesheet" referrerpolicy=unsafe-url href="https://example.test/a.css">'],
        ];
    }

    #[DataProvider('referrerOverrides')]
    public function test_a_mail_cannot_change_what_is_sent_while_it_loads(string $mail): void
    {
        $srcdoc = (string) $this->frame('inbox.panel', $mail)->getAttribute('srcdoc');
        $document = HTMLDocument::createFromString($srcdoc, LIBXML_NOERROR, 'UTF-8');

        $this->assertStringStartsWith(self::HEAD, $srcdoc);
        // Only the two from our own head.
        $this->assertCount(2, $document->querySelectorAll('meta'));
        $this->assertCount(0, $document->querySelectorAll('[referrerpolicy]'));
    }

    /** @return array<string, array{string}> */
    public static function parserBombs(): array
    {
        return [
            'deeply nested' => [str_repeat('<div>', 200_000)],
            'many attributes on one tag' => ['<a '.implode(' ', array_map(static fn (int $i): string => "data-{$i}", range(1, 80_000))).'>x</a>'],
            'formatting tags rebuilt for every paragraph' => [
                '<p>'.implode('', array_map(static fn (int $i): string => "<b a{$i}>", range(1, 20_000))).str_repeat('<p>x', 20_000),
            ],
        ];
    }

    #[DataProvider('parserBombs')]
    public function test_a_mail_built_to_exhaust_a_parser_is_framed_quickly_in_flat_memory(string $mail): void
    {
        Blade::render('<x-mail-frame :html="$html" />', ['html' => '<p>warm up</p>']);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $start = microtime(true);

        $frame = Blade::render('<x-mail-frame :html="$html" />', ['html' => $mail]);

        $this->assertLessThan(1.0, microtime(true) - $start);
        // A few copies of the mail while it is escaped, and nothing that grows with its structure.
        $this->assertLessThan(8 * strlen($mail) + 2_000_000, memory_get_peak_usage() - $before);
        $this->assertStringContainsString(e($mail), $frame);
    }

    #[DataProvider('parserBombs')]
    public function test_triage_and_the_reading_pane_still_render_such_a_mail(string $mail): void
    {
        $user = User::factory()->create();
        $email = $this->email($user, $mail);

        foreach ([route('triage.index'), route('inbox.panel', $email)] as $url) {
            $start = microtime(true);
            $response = $this->actingAs($user)->get($url);

            $this->assertLessThan(10.0, microtime(true) - $start);
            $response->assertOk();
            $response->assertSee('data-mail-frame', false);
            $response->assertSee(e($mail), false);
        }
    }

    private function frame(string $view, string $html): Element
    {
        $user = User::factory()->create();
        $email = $this->email($user, $html);

        $response = $this->actingAs($user)->get(route($view, $view === 'triage.index' ? [] : $email));

        $response->assertOk();

        $frames = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR, 'UTF-8')->querySelectorAll('iframe');

        $this->assertCount(1, $frames);

        return $frames->item(0);
    }

    /** Read already, so that opening it queues nothing for the mail server. */
    private function email(User $user, string $html): Email
    {
        return Email::factory()->create([
            'mail_account_id' => MailAccount::factory()->create(['user_id' => $user->id])->id,
            'is_read' => true,
            'body_html' => $html,
        ]);
    }
}
