<?php

namespace Leela\Ops\Auth;

/**
 * Turns an access token into a principal by asking omnea-api (userinfo), so a revoked role or user stops working
 * without waiting for the token to expire. The answer may be reused for a short time through $remember
 * (key, ttl seconds, producer) => value. Failures are never cached.
 */
final class OpsAuthenticator
{
    /** @param ?\Closure(string, int, \Closure): mixed $remember */
    public function __construct(private OmneaSsoClient $client, private int $cacheSeconds = 60, private ?\Closure $remember = null) {}

    public function authenticate(string $accessToken): OpsPrincipal
    {
        $load = fn () => $this->client->userinfo($accessToken);
        if ($this->remember === null || $this->cacheSeconds <= 0) {
            return $load();
        }

        return ($this->remember)('leela-ops:userinfo:'.hash('sha256', $accessToken), $this->cacheSeconds, $load);
    }

    /** Throws a 403 AuthenticationError unless the principal holds the permission. */
    public function authorize(OpsPrincipal $principal, string $permission): void
    {
        if (! $principal->can($permission)) {
            throw new AuthenticationError('You do not have access to this.', 403);
        }
    }
}
