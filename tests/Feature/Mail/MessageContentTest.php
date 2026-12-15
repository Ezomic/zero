<?php

namespace Tests\Feature\Mail;

use App\Support\MessageContent;
use Tests\TestCase;
use Webklex\PHPIMAP\Message;

/**
 * webklex leaves a nested multipart with a single child unparsed and files it
 * as an attachment, which hid a Belastingdienst confirmation code behind a
 * disclaimer.
 */
class MessageContentTest extends TestCase
{
    public function test_it_reads_the_body_inside_a_single_child_multipart(): void
    {
        $content = MessageContent::of(Message::fromString($this->gatewayMail()));

        $this->assertStringContainsString('Uw bevestigingscode is: <b>552538</b>.', (string) $content->html);
        $this->assertStringContainsString('stelt e-mail niet open', (string) $content->html);
        $this->assertStringContainsString('stelt e-mail niet open', (string) $content->text);
        $this->assertSame([], $content->attachments);
    }

    public function test_the_unwrapped_body_keeps_its_place_before_the_disclaimer(): void
    {
        $html = (string) MessageContent::of(Message::fromString($this->gatewayMail()))->html;

        $this->assertLessThan(strpos($html, 'stelt e-mail niet open'), strpos($html, '552538'));
    }

    public function test_real_attachments_survive_next_to_an_unwrapped_body(): void
    {
        $content = MessageContent::of(Message::fromString($this->gatewayMail(withPdf: true)));

        $this->assertStringContainsString('552538', (string) $content->html);
        $this->assertCount(1, $content->attachments);
        $this->assertSame('factuur.pdf', $content->attachments[0]->getName());
        $this->assertSame('%PDF-1.4 test', $content->attachments[0]->getContent());
    }

    public function test_an_ordinary_message_reads_as_webklex_reads_it(): void
    {
        $raw = implode("\r\n", [
            'From: someone@example.com',
            'To: me@example.com',
            'Subject: Hello',
            'Date: Sun, 13 Dec 2026 11:04:43 +0100',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="alt"',
            '',
            '--alt',
            'Content-Type: text/plain; charset="utf-8"',
            '',
            'Plain hello',
            '--alt',
            'Content-Type: text/html; charset="utf-8"',
            '',
            '<p>Html hello</p>',
            '--alt--',
            '',
        ]);

        $message = Message::fromString($raw);
        $content = MessageContent::of($message);

        $this->assertSame($message->getHTMLBody(), $content->html);
        $this->assertSame($message->getTextBody(), $content->text);
        $this->assertSame([], $content->attachments);
    }

    /**
     * The shape the Belastingdienst mail had: the message in a
     * multipart/related with one quoted-printable child (and a boundary with a
     * space in it), then the gateway's disclaimer as a multipart/alternative.
     */
    private function gatewayMail(bool $withPdf = false): string
    {
        $lines = [
            'From: noreply@example.nl',
            'To: info@example.com',
            'Subject: Bevestig uw e-mailadres',
            'Date: Sun, 13 Dec 2026 11:04:43 +0100',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="===============111=="',
            '',
            '',
            '--===============111==',
            'Content-Type: multipart/related; boundary="=_related q9gxpd9yora_="',
            '',
            '',
            '--=_related q9gxpd9yora_=',
            'Content-Type: text/html; charset="utf-8"',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            '<html><body><div style=3D"font-family:Arial">Uw bevestigingscode is: <b>5525=',
            '38</b>.</div></body></html>',
            '',
            '--=_related q9gxpd9yora_=--',
            '',
            '--===============111==',
            'Content-Type: multipart/alternative; boundary="===============222=="',
            'Content-Disposition: inline',
            '',
            '--===============222==',
            'Content-Type: text/plain; charset="utf-8"',
            '',
            'De afzender stelt e-mail niet open voor formele berichten.',
            '--===============222==',
            'Content-Type: text/html; charset="utf-8"',
            '',
            '<p>De afzender stelt e-mail niet open voor formele berichten.</p>',
            '--===============222==--',
        ];

        if ($withPdf) {
            array_push(
                $lines,
                '--===============111==',
                'Content-Type: application/pdf; name="factuur.pdf"',
                'Content-Disposition: attachment; filename="factuur.pdf"',
                'Content-Transfer-Encoding: base64',
                '',
                base64_encode('%PDF-1.4 test'),
            );
        }

        $lines[] = '--===============111==--';
        $lines[] = '';

        return implode("\r\n", $lines);
    }
}
