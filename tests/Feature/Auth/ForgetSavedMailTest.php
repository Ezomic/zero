<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ForgetSavedMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_signing_out_clears_the_browsers_own_copies(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('logout'))
            ->assertRedirect('/')
            ->assertHeader('Clear-Site-Data', '"cache"');

        $this->assertGuest();
    }

    public function test_signed_out_pages_clear_the_saved_pages_and_the_inbox_does_not(): void
    {
        foreach (['/', route('login')] as $url) {
            $this->get($url)->assertOk()->assertSee('caches.delete', false);
        }

        $this->actingAs(User::factory()->create())->get('/')->assertOk()->assertDontSee('caches.delete', false);
    }

    /** The page keeps one store by name, so the two files have to agree. */
    public function test_the_kept_store_is_the_one_the_service_worker_keeps_the_app_in(): void
    {
        $worker = (string) file_get_contents(public_path('sw.js'));
        $page = (string) file_get_contents(resource_path('views/partials/forget-saved-mail.blade.php'));

        $this->assertSame(1, preg_match("/const STATIC = '([^']+)'/", $worker, $kept));
        $this->assertSame(1, preg_match("/const PAGES = '([^']+)'/", $worker, $pages));
        $this->assertStringContainsString("'{$kept[1]}'", $page);
        $this->assertStringNotContainsString("'{$pages[1]}'", $page);
    }
}
