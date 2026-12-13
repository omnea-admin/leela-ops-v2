<?php

namespace Leela\Ops\Auth;

/**
 * Client side of the Omnea sign-in (omnea-api, docs/migrations/005-sso-passport.md): OAuth2 authorization code with
 * PKCE (S256). Tokens are short-lived (access 15 minutes, refresh 30 days). Roles come from userinfo.
 *
 * Config: issuer, client_id, client_secret (confidential clients only), redirect_uri, scope, userinfo_path.
 */
final class OmneaSsoClient
{
    public function __construct(private array $config, private HttpTransport $http)
    {
        foreach (['issuer', 'client_id', 'redirect_uri'] as $key) {
            if (empty($config[$key])) {
                throw new \InvalidArgumentException("SSO config \"$key\" is required.");
            }
        }
    }

    private function url(string $path): string
    {
        return rtrim($this->config['issuer'], '/').$path;
    }

    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** @return array{url: string, state: string, verifier: string} keep state and verifier in the server session */
    public function begin(): array
    {
        $verifier = self::b64url(random_bytes(48));
        $state = bin2hex(random_bytes(16));
        $query = http_build_query(array_filter([
            'response_type' => 'code', 'client_id' => $this->config['client_id'], 'redirect_uri' => $this->config['redirect_uri'],
            'scope' => $this->config['scope'] ?? '', 'state' => $state,
            'code_challenge' => self::b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
        ], fn ($v) => $v !== ''), '', '&', PHP_QUERY_RFC3986);

        return ['url' => $this->url('/oauth/authorize').'?'.$query, 'state' => $state, 'verifier' => $verifier];
    }

    /**
     * Finish the sign-in from the callback query. @return array{access_token: string, refresh_token: ?string, expires_at: int}
     */
    public function complete(array $query, ?string $expectedState, ?string $verifier): array
    {
        if (isset($query['error'])) {
            throw new AuthenticationError('Sign-in was not completed ('.(string) $query['error'].').', 401);
        }
        if ($expectedState === null || $verifier === null || ! isset($query['state']) || ! is_string($query['state']) || ! hash_equals($expectedState, $query['state'])) {
            throw new AuthenticationError('The sign-in request is not valid or has expired. Start again.', 400);
        }
        if (empty($query['code']) || ! is_string($query['code'])) {
            throw new AuthenticationError('The sign-in answer has no code.', 400);
        }

        return $this->token(['grant_type' => 'authorization_code', 'code' => $query['code'], 'redirect_uri' => $this->config['redirect_uri'], 'code_verifier' => $verifier]);
    }

    /** @return array{access_token: string, refresh_token: ?string, expires_at: int} */
    public function refresh(string $refreshToken): array
    {
        return $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
    }

    private function token(array $form): array
    {
        $form['client_id'] = $this->config['client_id'];
        if (! empty($this->config['client_secret'])) {
            $form['client_secret'] = $this->config['client_secret'];
        }
        $answer = $this->http->postForm($this->url('/oauth/token'), $form);
        $body = $answer['body'];
        if ($answer['status'] !== 200 || empty($body['access_token']) || ! is_string($body['access_token'])) {
            throw new AuthenticationError('Sign-in could not be completed.', 401);
        }

        return [
            'access_token' => $body['access_token'],
            'refresh_token' => isset($body['refresh_token']) && is_string($body['refresh_token']) ? $body['refresh_token'] : null,
            'expires_at' => time() + max(0, (int) ($body['expires_in'] ?? 0)),
        ];
    }

    public function userinfo(string $accessToken): OpsPrincipal
    {
        $answer = $this->http->getJson($this->url($this->config['userinfo_path'] ?? '/api/auth/userinfo'), ['Authorization' => 'Bearer '.$accessToken]);
        $body = $answer['body'];
        if ($answer['status'] !== 200 || ! isset($body['user']['id'])) {
            throw new AuthenticationError('The access token is not valid.', 401);
        }
        $strings = fn ($v) => array_values(array_filter(is_array($v) ? $v : [], 'is_string'));

        return new OpsPrincipal((string) $body['user']['id'], isset($body['user']['name']) ? (string) $body['user']['name'] : null, $strings($body['roles'] ?? []), $strings($body['permissions'] ?? []));
    }
}
