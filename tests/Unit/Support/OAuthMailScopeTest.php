<?php

namespace Tests\Unit\Support;

use App\Support\OAuthMailScope;
use PHPUnit\Framework\TestCase;

class OAuthMailScopeTest extends TestCase
{
    public function test_a_space_or_comma_joined_list_is_split(): void
    {
        $this->assertSame(['openid', 'email', 'https://mail.google.com/'], OAuthMailScope::granted(['openid email,https://mail.google.com/']));
    }

    public function test_an_unreported_scope_list_is_let_through(): void
    {
        $this->assertTrue(OAuthMailScope::allowsMail(null, ['https://mail.google.com/']));
        $this->assertTrue(OAuthMailScope::allowsMail([''], ['https://mail.google.com/']));
    }

    public function test_mail_access_must_be_among_the_granted_scopes(): void
    {
        $this->assertFalse(OAuthMailScope::allowsMail(['openid', 'email'], ['https://mail.google.com/']));
        $this->assertTrue(OAuthMailScope::allowsMail(['openid', 'https://mail.google.com/'], ['https://mail.google.com/']));
    }

    public function test_graph_scopes_match_bare_and_without_case(): void
    {
        $this->assertTrue(OAuthMailScope::allowsMail(['https://graph.microsoft.com/mail.readwrite'], ['Mail.ReadWrite']));
        $this->assertTrue(OAuthMailScope::allowsMail(['Mail.ReadWrite'], ['Mail.ReadWrite']));
        $this->assertFalse(OAuthMailScope::allowsMail(['https://graph.microsoft.com/Mail.Read'], ['Mail.ReadWrite']));
    }
}
