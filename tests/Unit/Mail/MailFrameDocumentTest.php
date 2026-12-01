<?php

namespace Tests\Unit\Mail;

use App\Support\MailFrameDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MailFrameDocumentTest extends TestCase
{
    private const FALLBACK_HEAD = '<!DOCTYPE html><html><head>'
        .'<meta http-equiv="Content-Security-Policy" content="script-src \'none\'; frame-src \'none\'; object-src \'none\'; form-action \'none\'">'
        .'<meta name="referrer" content="no-referrer"><base target="_blank"></head><body>';

    /** @return array<string, array{string}> */
    public static function costlyMails(): array
    {
        $attributes = static fn (int $count, string $between = ' '): string => implode($between, array_map(
            static fn (int $i): string => "data-attribute-{$i}",
            range(1, $count),
        ));

        return [
            'deeply nested' => [str_repeat('<div>', 200_000)],
            'deep, then many end tags' => [str_repeat('<span>', 15_000).str_repeat('</p>', 200_000)],
            'one tag with many attributes' => ['<a '.$attributes(50_000).'>x</a>'],
            'attributes split by slashes' => ['<a/'.$attributes(50_000, '/').'>x</a>'],
            'attributes after quoted values' => ['<a '.str_repeat('x=">"', 50_000).'>x</a>'],
            'many attributes behind a quote in a comment' => ['<!--<b x="--><a '.$attributes(50_000).'>x</a><i y="">'],
            'many attributes behind a long tag name' => [str_repeat('<a', 20_000).str_repeat('x', 2_000_000).' '.$attributes(300).'>'],
            'root attributes spread over many tags' => [str_repeat('<body a b c>', 20_000)],
        ];
    }

    #[DataProvider('costlyMails')]
    public function test_a_mail_that_is_costly_to_parse_is_framed_unparsed_and_quickly(string $html): void
    {
        $start = microtime(true);
        $document = MailFrameDocument::fromHtml($html);

        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertTrue($document === self::FALLBACK_HEAD.$html, 'Expected the fixed head followed by the mail.');
    }

    public function test_nothing_in_an_unparsed_mail_comes_before_the_policy(): void
    {
        $mail = '</head><!DOCTYPE html><html><head><meta http-equiv="Content-Security-Policy" content="script-src *">'
            .'<base target="_self" href="https://example.test/"></head><body>'.str_repeat('<div>', 40_000);

        $document = MailFrameDocument::fromHtml($mail);

        $this->assertStringStartsWith(self::FALLBACK_HEAD, $document);
        $this->assertSame($mail, substr($document, strlen(self::FALLBACK_HEAD)));
    }

    /** @return array<string, array{string}> */
    public static function largeOrdinaryMails(): array
    {
        $image = '<img src="data:image/png;base64,'.str_repeat('iVBORw0KGgo+/', 400_000).'" alt="x">';

        return [
            'many flat rows' => [str_repeat('<table><tr><td style="padding: 0"><p>Hello there</p></td></tr></table>', 3_000)],
            'inline images' => [str_repeat($image, 2)],
            'long text full of spaces' => ['<p>'.str_repeat('word and 1 < 2 ', 200_000).'</p>'],
            'a tag with as many attributes as allowed' => ['<p '.implode(' ', array_map(static fn (int $i): string => "a{$i}=\"v\"", range(1, 256))).'>x</p>'],
        ];
    }

    #[DataProvider('largeOrdinaryMails')]
    public function test_a_large_ordinary_mail_is_still_rewritten(string $html): void
    {
        $document = MailFrameDocument::fromHtml($html.'<a href="https://example.test/" target="_self">x</a>');

        $this->assertStringContainsString('<a href="https://example.test/" target="_blank" rel="noopener noreferrer">x</a>', $document);
    }
}
