<?php

namespace Tests\Feature\Inbox;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MailFrameTest extends TestCase
{
    use RefreshDatabase;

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
    public function test_the_sandbox_allows_new_tabs_and_nothing_else(string $view): void
    {
        $frame = $this->frame($view, '<p>Hi</p>');

        $this->assertSame(
            'allow-same-origin allow-popups allow-popups-to-escape-sandbox',
            $frame->getAttribute('sandbox'),
        );
        $this->assertSame('no-referrer', $frame->getAttribute('referrerpolicy'));
    }

    #[DataProvider('views')]
    public function test_links_open_outside_the_frame(string $view): void
    {
        $mail = $this->mail($view, '<a href="https://example.test/a">a</a>'
            .'<a href="https://example.test/b" target="_self" rel="opener">b</a>'
            .'<a href="https://example.test/c" target="_top">c</a>'
            .'<map name="m"><area href="https://example.test/d" target="_parent"></map>'
            .'<noscript><a href="https://example.test/e" target="_self">e</a></noscript>'
            .'<svg><a xlink:href="https://example.test/f"><text>f</text></a></svg>'
            .'<a href="mailto:someone@example.test">g</a>'
            .'<a href="tel:+31200000000">h</a>'
            .'<a href="https://example.test/i" download>i</a>');

        $links = iterator_to_array($mail->querySelectorAll('a, area'));

        $this->assertCount(9, $links);

        foreach ($links as $link) {
            $this->assertSame('_blank', $link->getAttribute('target'), $link->textContent ?? '');
            $this->assertSame('noopener noreferrer', $link->getAttribute('rel'));
            $this->assertFalse($link->hasAttribute('download'));
        }
    }

    #[DataProvider('views')]
    public function test_a_mail_with_its_own_base_keeps_the_address_but_not_the_target(string $view): void
    {
        $mail = $this->mail($view, '<html><head><base href="https://example.test/base/" target="_self"></head>'
            .'<body><a href="page">relative</a></body></html>');

        $bases = iterator_to_array($mail->querySelectorAll('base'));

        $this->assertSame('_blank', $bases[0]->getAttribute('target'));
        $this->assertFalse($bases[0]->hasAttribute('href'));
        $this->assertSame('https://example.test/base/', $bases[1]->getAttribute('href'));
        $this->assertSame('page', $this->only($mail, 'a')->getAttribute('href'));
        $this->assertSame('_blank', $this->only($mail, 'a')->getAttribute('target'));
    }

    public function test_in_mail_anchors_stay_inside_the_frame(): void
    {
        $mail = $this->mail('inbox.panel', '<base href="https://example.test/"><a href="#terms" target="_blank">terms</a>');

        $link = $this->only($mail, 'a');

        $this->assertSame('about:srcdoc#terms', $link->getAttribute('href'));
        $this->assertSame('_self', $link->getAttribute('target'));
    }

    /** @return array<string, array{string}> */
    public static function dangerousLinks(): array
    {
        return [
            'plain' => ['<a href="javascript:alert(1)">x</a>'],
            'mixed case with a tab and padding' => ['<a href="  JaVa&#9;Script:alert(1)">x</a>'],
            'leading control character' => ['<a href="&#1;javascript:alert(1)">x</a>'],
            'entity encoded' => ['<a href="&#106;avascript&colon;alert(1)">x</a>'],
            'vbscript' => ['<a href="vbscript:msgbox(1)">x</a>'],
            'data' => ['<a href="data:text/html,<script>alert(1)</script>">x</a>'],
            'svg' => ['<svg><a xlink:href="javascript:alert(1)"><text>x</text></a></svg>'],
            'svg with a harmless href beside it' => ['<svg><a href="https://example.test/" xlink:href="javascript:alert(1)"><text>x</text></a></svg>'],
            'area' => ['<map name="m"><area href="javascript:alert(1)"></map>'],
        ];
    }

    #[DataProvider('dangerousLinks')]
    public function test_script_links_lose_their_address(string $html): void
    {
        $link = $this->only($this->mail('inbox.panel', $html), 'a, area');

        foreach (['href', 'xlink:href'] as $attribute) {
            $this->assertDoesNotMatchRegularExpression('/script:|data:/i', (string) $link->getAttribute($attribute));
        }
    }

    #[DataProvider('views')]
    public function test_the_mail_cannot_refresh_run_script_or_nest_a_frame(string $view): void
    {
        $mail = $this->mail($view, '<head><meta http-equiv="Refresh" content="0;url=https://example.test/"></head>'
            .'<body><iframe srcdoc="<a href=x>x</a>"></iframe><object data="x"></object><embed src="x">'
            .'<div><template shadowrootmode="open"><a href="https://example.test/">x</a></template></div></body>');

        $policy = $this->only($mail, 'meta[http-equiv]');

        $this->assertSame('Content-Security-Policy', $policy->getAttribute('http-equiv'));
        $this->assertSame(
            "script-src 'none'; frame-src 'none'; object-src 'none'; form-action 'none'",
            $policy->getAttribute('content'),
        );
        $this->assertSame($policy, $mail->head?->firstElementChild);
        $this->assertCount(0, $mail->querySelectorAll('iframe, frame, object, embed, template'));
    }

    public function test_calendar_subscriptions_keep_their_address(): void
    {
        $link = $this->only($this->mail('inbox.panel', '<a href="webcal://example.test/team.ics">subscribe</a>'), 'a');

        $this->assertSame('webcal://example.test/team.ics', $link->getAttribute('href'));
        $this->assertSame('_blank', $link->getAttribute('target'));
    }

    public function test_math_links_are_held_to_the_same_schemes(): void
    {
        $mail = $this->mail('inbox.panel', '<math><mi href="javascript:alert(1)">a</mi>'
            .'<mrow xlink:href="data:text/html,x"><mo href="https://example.test/">b</mo></mrow></math>');

        $this->assertFalse($this->only($mail, 'mi')->hasAttribute('href'));
        $this->assertFalse($this->only($mail, 'mrow')->hasAttribute('xlink:href'));
        $this->assertSame('https://example.test/', $this->only($mail, 'mo')->getAttribute('href'));
    }

    public function test_triage_still_renders_a_pathologically_nested_mail(): void
    {
        $html = str_repeat('<div>', 200_000);
        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        Email::factory()->create(['mail_account_id' => $account->id, 'body_html' => $html]);

        $start = microtime(true);
        $response = $this->actingAs($user)->get(route('triage.index'));

        $this->assertLessThan(10.0, microtime(true) - $start);
        $response->assertOk();
        $response->assertSee('sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"', false);
        $response->assertSee('&lt;base target=&quot;_blank&quot;&gt;&lt;/head&gt;&lt;body&gt;&lt;div&gt;', false);
    }

    public function test_text_outside_ascii_survives(): void
    {
        $mail = $this->mail('inbox.panel', '<meta charset="iso-8859-1"><p>Café, 5 € “quoted”</p>');

        $this->assertSame('Café, 5 € “quoted”', $this->only($mail, 'p')->textContent);
    }

    private function only(HTMLDocument $document, string $selector): Element
    {
        $found = $document->querySelectorAll($selector);

        $this->assertCount(1, $found);

        return $found->item(0);
    }

    private function mail(string $view, string $html): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $this->frame($view, $html)->getAttribute('srcdoc'), LIBXML_NOERROR, 'UTF-8');
    }

    private function frame(string $view, string $html): Element
    {
        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        $email = Email::factory()->create([
            'mail_account_id' => $account->id,
            'is_read' => true,
            'body_html' => $html,
        ]);

        $response = $this->actingAs($user)->get(route($view, $view === 'triage.index' ? [] : $email));

        $response->assertOk();

        return $this->only(HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR, 'UTF-8'), 'iframe');
    }
}
