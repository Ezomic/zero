<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LegalPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_privacy_policy_is_public_and_states_googles_limited_use(): void
    {
        $this->get('/privacy')
            ->assertOk()
            ->assertSee('Privacy policy')
            ->assertSee('will adhere to the', false)
            ->assertSee('including the Limited Use requirements.')
            ->assertSee('https://developers.google.com/terms/api-services-user-data-policy', false);
    }

    public function test_the_terms_are_public(): void
    {
        $this->get('/terms')->assertOk()->assertSee('Terms of service');
    }

    public function test_the_home_page_links_to_both(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('href="'.route('privacy').'"', false)
            ->assertSee('href="'.route('terms').'"', false);
    }
}
