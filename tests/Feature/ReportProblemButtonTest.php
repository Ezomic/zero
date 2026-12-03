<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportProblemButtonTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_topbar_offers_report_a_problem_when_snag_is_on(): void
    {
        config()->set('snag-client', [
            'enabled' => true,
            'url' => 'https://snag.example.test',
            'key' => 'zero',
            'secret' => 'secret',
            'pseudonym_salt' => 'salt',
            'ttl' => 3600,
        ]);

        $response = $this->actingAs(User::factory()->create())->get(route('accounts.index'));

        $response->assertOk();
        $response->assertSee('id="reportProblem"', false);
    }

    public function test_the_button_is_absent_when_snag_is_off(): void
    {
        config()->set('snag-client.enabled', false);

        $response = $this->actingAs(User::factory()->create())->get(route('accounts.index'));

        $response->assertOk();
        $response->assertDontSee('id="reportProblem"', false);
    }
}
