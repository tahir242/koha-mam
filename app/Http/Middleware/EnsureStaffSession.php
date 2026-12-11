<?php

namespace App\Http\Middleware;

use App\Auth\Sso\KohaSsoAdapter;
use App\Auth\Sso\SsoException;
use App\Enums\Capability;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces an absolute session lifetime (staff must re-enter through Koha),
 * re-checks that the identity is still active on every request, and
 * regularly asks Koha whether the staff member's Koha session is still open.
 */
class EnsureStaffSession
{
    public function __construct(private readonly KohaSsoAdapter $sso) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ($ended = $this->kohaSessionEnded($request)) !== null) {
            return $this->end($request, $request->user(), $ended);
        }

        $user = $request->user();
        $authenticatedAt = (int) $request->session()->get('dam.authenticated_at', 0);
        $lifetime = (int) config('dam.sso.absolute_lifetime_minutes') * 60;

        $expired = $authenticatedAt === 0 || (time() - $authenticatedAt) > $lifetime;

        // Apply the Koha capability ceiling stored at sign-in. A session without
        // one was not created by the Koha hand-off and is not trusted.
        $session = $request->session();
        $ceilingMissing = ! $session->has('dam.koha_capabilities');
        $user?->setKohaCapabilities($session->get('dam.koha_capabilities'));

        if (! $user || $expired || $ceilingMissing || ! $user->hasCapability(Capability::ViewDashboard)) {
            return $this->end($request, $user, $expired ? 'absolute_lifetime' : 'access_revoked');
        }

        return $next($request);
    }

    /**
     * Returns why the session must end, or null. Sessions from plugins before
     * 1.2 carry no reference and rely on the absolute lifetime alone.
     */
    private function kohaSessionEnded(Request $request): ?string
    {
        $session = $request->session();
        $reference = $session->get('dam.koha_session_ref');

        if (! is_string($reference)) {
            return null;
        }

        $now = time();
        $checkedAt = (int) $session->get('dam.koha_checked_at', 0);
        $attemptedAt = max($checkedAt, (int) $session->get('dam.koha_attempted_at', 0));

        if ($now - $attemptedAt < (int) config('dam.sso.koha_session_check_seconds')) {
            return null;
        }

        $session->put('dam.koha_attempted_at', $now);

        try {
            $status = $this->sso->sessionStatus($reference);
        } catch (SsoException) {
            // Koha unreachable: carry on for a short grace period, then fail closed.
            return $now - $checkedAt > (int) config('dam.sso.koha_session_check_grace_seconds') ? 'koha_unreachable' : null;
        }

        if (! $status->active) {
            return match ($status->reason) {
                'access_revoked' => 'koha_access_revoked',
                default => 'koha_signed_out',
            };
        }

        // Koha permissions may have changed: the new set caps the role from now on.
        $session->put('dam.koha_capabilities', $status->kohaCapabilities);
        $session->put('dam.koha_checked_at', $now);

        return null;
    }

    private function end(Request $request, $user, string $reason): Response
    {
        if ($user) {
            activity('auth')->causedBy($user)->event('session_ended')
                ->withProperties(['reason' => $reason])
                ->log('Staff session ended');
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $message = match ($reason) {
            'koha_signed_out' => 'You signed out of Koha, or your Koha session timed out, so you were signed out here too. Open the MAM again from Koha.',
            'koha_access_revoked' => 'Your Koha permissions no longer allow access to the MAM.',
            'koha_unreachable' => 'Koha could not confirm your session. Open the MAM again from Koha.',
            'absolute_lifetime' => 'Your session has ended. Please open the MAM again from Koha.',
            default => null,
        };

        if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
            abort(401, 'Your session has ended. Please sign in again from Koha.');
        }

        return redirect()->route('login')->with('status', $user ? $message : null);
    }
}
