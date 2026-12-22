<?php

namespace Tests\Feature\Auth;

use App\Mail\LoginCodeMail;
use App\Models\User;
use App\Support\BriefSignIn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class KeepSignedInTest extends TestCase
{
    use RefreshDatabase;

    private function cookieName(): string
    {
        return Auth::guard('web')->getRecallerName();
    }

    private function signInThroughId(string $query = ''): TestResponse
    {
        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('redirect')->andReturn(redirect('https://id.test/oauth/authorize'));
        $provider->shouldReceive('user')->andReturn((new SocialiteUser)->map([
            'id' => '42', 'name' => 'Robbin Thijssen', 'email' => 'robbin@example.com',
        ]));
        Socialite::shouldReceive('driver')->with('thijssensoftware')->andReturn($provider);

        $this->get(route('sso.redirect').$query)->assertRedirect('https://id.test/oauth/authorize');

        return $this->get(route('sso.callback'))->assertRedirect('/');
    }

    /**
     * @param  array<string, string>  $choice
     */
    private function signInWithCode(User $user, array $choice = []): TestResponse
    {
        Mail::fake();
        $this->post(route('login.code.send'), ['email' => $user->email, ...$choice]);

        $code = '';
        Mail::assertSent(LoginCodeMail::class, function (LoginCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        return $this->post(route('login.code.verify'), ['email' => $user->email, 'code' => $code])
            ->assertRedirect(route('inbox.index'));
    }

    public function test_id_sign_in_is_kept_only_when_asked(): void
    {
        $this->signInThroughId('?keep=1')->assertCookieNotExpired($this->cookieName());
        $this->assertFalse(BriefSignIn::isActive(session()->driver()));
    }

    public function test_id_sign_in_is_brief_by_default(): void
    {
        $this->signInThroughId()->assertCookieExpired($this->cookieName());
        $this->assertTrue(BriefSignIn::isActive(session()->driver()));
        $this->assertAuthenticated();
    }

    public function test_code_sign_in_is_kept_only_when_asked(): void
    {
        $user = User::factory()->create();

        $this->signInWithCode($user, ['keep' => '1'])->assertCookieNotExpired($this->cookieName());
        $this->assertFalse(BriefSignIn::isActive(session()->driver()));
    }

    public function test_code_sign_in_is_brief_by_default(): void
    {
        $this->signInWithCode(User::factory()->create(), ['keep' => '0'])->assertCookieExpired($this->cookieName());
        $this->assertTrue(BriefSignIn::isActive(session()->driver()));
    }

    public function test_a_tab_checking_for_mail_does_not_keep_a_brief_sign_in_going(): void
    {
        $user = User::factory()->create();
        $this->signInWithCode($user);
        $token = $user->fresh()?->getRememberToken();

        foreach (range(1, 3) as $ignored) {
            $this->travel(35)->minutes();
            $this->getJson(route('inbox.unreadCount'))->assertOk();
        }

        $this->travel(20)->minutes();
        $this->getJson(route('inbox.unreadCount'))->assertUnauthorized();
        $this->assertGuest();
        $this->get(route('login'))->assertSee('You were signed out after 2 hours without activity.');

        // Browsers that are being kept signed in stay that way.
        $this->assertSame($token, $user->fresh()?->getRememberToken());
    }

    public function test_using_zero_keeps_a_brief_sign_in_going(): void
    {
        $this->signInWithCode(User::factory()->create());

        foreach (range(1, 3) as $ignored) {
            $this->travel(100)->minutes();
            $this->get(route('accounts.index'))->assertOk();
        }

        $this->travel(121)->minutes();
        $this->get(route('accounts.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_kept_sign_in_has_no_activity_limit(): void
    {
        $this->signInWithCode(User::factory()->create(), ['keep' => '1']);

        $this->travel(119)->minutes();
        $this->getJson(route('inbox.unreadCount'))->assertOk();
        $this->travel(119)->minutes();
        $this->get(route('accounts.index'))->assertOk();
    }

    public function test_only_a_kept_sign_in_lets_pages_be_saved(): void
    {
        $user = User::factory()->create();

        $kept = $this->actingAs($user)->get('/')->assertOk();
        $this->assertStringNotContainsString('no-store', (string) $kept->headers->get('Cache-Control'));

        BriefSignIn::start(session()->driver());
        $brief = $this->get('/')->assertOk();
        $this->assertStringContainsString('no-store', (string) $brief->headers->get('Cache-Control'));

        $this->assertStringContainsString("includes('no-store')", (string) file_get_contents(public_path('sw.js')));
    }
}
