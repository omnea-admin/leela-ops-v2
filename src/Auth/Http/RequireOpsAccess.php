<?php

namespace Leela\Ops\Auth\Http;

use Closure;
use Illuminate\Http\Request;
use Leela\Ops\Auth\AuthenticationError;
use Leela\Ops\Auth\OmneaSsoClient;
use Leela\Ops\Auth\OpsAuthenticator;

/**
 * Route middleware: `ops.auth:<permission>`. Accepts a bearer token (API callers and the mobile app) or the tokens the
 * sign-in callback stored in the server session (the web console). An expired session token is refreshed once.
 * Browsers without a session go to the sign-in; everyone else gets JSON 401 or 403.
 */
final class RequireOpsAccess
{
    public const SESSION_KEY = 'leela_ops.tokens';

    public function __construct(private OpsAuthenticator $auth, private OmneaSsoClient $sso) {}

    public function handle(Request $request, Closure $next, ?string $permission = null)
    {
        try {
            $principal = $this->auth->authenticate($this->accessToken($request));
            if ($permission !== null) {
                $this->auth->authorize($principal, $permission);
            }
        } catch (AuthenticationError $error) {
            if ($error->status === 401 && ! $request->expectsJson() && $request->hasSession()) {
                $request->session()->forget(self::SESSION_KEY);

                return redirect()->guest(url('/'.trim(config('leela-ops.routes.prefix', 'ops'), '/').'/login'));
            }

            return response()->json(['message' => $error->getMessage()], $error->status);
        }
        $request->attributes->set('ops.principal', $principal);

        return $next($request);
    }

    private function accessToken(Request $request): string
    {
        if (($bearer = $request->bearerToken()) !== null && $bearer !== '') {
            return $bearer;
        }
        $tokens = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        if (! is_array($tokens) || empty($tokens['access_token'])) {
            throw new AuthenticationError('Sign in to continue.', 401);
        }
        if (($tokens['expires_at'] ?? 0) <= time() + 30) {
            if (empty($tokens['refresh_token'])) {
                throw new AuthenticationError('Your session has ended. Sign in again.', 401);
            }
            $tokens = $this->sso->refresh($tokens['refresh_token']);
            $request->session()->put(self::SESSION_KEY, $tokens);
        }

        return $tokens['access_token'];
    }
}
