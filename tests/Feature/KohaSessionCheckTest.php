<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A MAM session ends when the Koha staff session behind it ends (plugin 1.2+
 * session check), and follows changes to the person's Koha permissions.
 */
class KohaSessionCheckTest extends TestCase
{
    use RefreshDatabase;

    private const REF = 'e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5';

    private const SESSION_URL = 'https://koha.test/api/v1/contrib/media-manager/session';

    private function signedIn(array $session = [], string $role = 'administrator'): self
    {
        return $this->actingAs(User::factory()->role($role)->create())->withSession($session + [
            'dam.authenticated_at' => now()->getTimestamp(),
            'dam.koha_capabilities' => ['media.access', 'media.upload', 'media.manage', 'media.admin'],
            'dam.koha_session_ref' => self::REF,
            // Last confirmed longer ago than the check interval.
            'dam.koha_checked_at' => now()->getTimestamp() - 120,
        ]);
    }

    private function koha(array $body, int $status = 200): void
    {
        Http::fake([self::SESSION_URL => Http::response($body, $status)]);
    }

    public function test_koha_logout_ends_the_mam_session(): void
    {
        $this->koha(['active' => false, 'reason' => 'signed_out']);

        $this->signedIn()->get('/staff/approvals')
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'signed out of Koha'));

        $this->assertGuest();
        Http::assertSent(fn (Request $r) => $r->url() === self::SESSION_URL
            && $r->data() === ['session_ref' => self::REF]
            && $r->header('X-Media-Client')[0] === config('dam.sso.client_id')
            && $r->header('X-Media-Secret')[0] === str_repeat('a', 64)
            && ! $r->hasHeader('Cookie'));
    }

    public function test_livewire_requests_get_401_after_koha_logout(): void
    {
        $this->koha(['active' => false, 'reason' => 'signed_out']);

        $this->signedIn()->get('/staff', ['X-Livewire' => 'true', 'Accept' => 'application/json'])->assertStatus(401);
        $this->assertGuest();
    }

    public function test_removed_koha_permissions_end_the_mam_session(): void
    {
        $this->koha(['active' => false, 'reason' => 'access_revoked']);

        $this->signedIn()->get('/staff')
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'permissions'));
        $this->assertGuest();
    }

    public function test_reduced_koha_permissions_cap_the_role_at_once(): void
    {
        $this->koha(['active' => true, 'capabilities' => ['media.access', 'media.upload']]);

        $this->signedIn()->get('/staff/approvals')->assertForbidden();

        $this->assertAuthenticated();
        $this->assertSame(['media.access', 'media.upload'], session('dam.koha_capabilities'));
        $this->assertGreaterThanOrEqual(now()->getTimestamp() - 5, session('dam.koha_checked_at'));
    }

    public function test_open_koha_session_keeps_the_mam_session(): void
    {
        $this->koha(['active' => true, 'capabilities' => ['media.access', 'media.upload', 'media.manage', 'media.admin']]);

        $this->signedIn()->get('/staff/approvals')->assertOk();
        $this->assertAuthenticated();
    }

    public function test_koha_is_not_asked_again_within_the_interval(): void
    {
        Http::fake();

        $this->signedIn(['dam.koha_checked_at' => now()->getTimestamp() - 5])->get('/staff')->assertOk();

        Http::assertNotSent(fn (Request $r) => $r->url() === self::SESSION_URL);
    }

    public function test_sessions_from_older_plugins_are_not_checked(): void
    {
        Http::fake();

        $this->signedIn(['dam.koha_session_ref' => null])->get('/staff')->assertOk();

        Http::assertNotSent(fn (Request $r) => $r->url() === self::SESSION_URL);
    }

    public function test_unreachable_koha_is_tolerated_for_the_grace_period(): void
    {
        $this->koha(['error' => 'temporarily_unavailable'], 503);

        $this->signedIn()->get('/staff')->assertOk();
        $this->assertAuthenticated();
        // A failed attempt is not retried on every request.
        $this->assertGreaterThanOrEqual(now()->getTimestamp() - 5, session('dam.koha_attempted_at'));
    }

    public function test_unreachable_koha_ends_the_session_after_the_grace_period(): void
    {
        $this->koha(['error' => 'temporarily_unavailable'], 503);

        $this->signedIn(['dam.koha_checked_at' => now()->getTimestamp() - config('dam.sso.koha_session_check_grace_seconds') - 1])
            ->get('/staff')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_an_invalid_answer_is_treated_as_unreachable(): void
    {
        $this->koha(['active' => true, 'capabilities' => ['media.everything']]);

        $this->signedIn(['dam.koha_checked_at' => now()->getTimestamp() - config('dam.sso.koha_session_check_grace_seconds') - 1])
            ->get('/staff')->assertRedirect(route('login'));
    }
}
