<?php

namespace Leela\Ops\Tests\Auth;

use Leela\Ops\Auth\AuthenticationError;
use Leela\Ops\Auth\HttpTransport;
use Leela\Ops\Auth\OmneaSsoClient;
use Leela\Ops\Auth\OpsAuthenticator;
use Leela\Ops\Auth\OpsPermissions;
use PHPUnit\Framework\TestCase;

/** The Omnea sign-in client, against a fake omnea-api. No database, no network. */
final class SsoClientTest extends TestCase
{
    private function transport(array $post = [], array $get = []): object
    {
        return new class($post, $get) implements HttpTransport
        {
            public array $calls = [];

            public function __construct(private array $post, private array $get) {}

            public function postForm(string $url, array $form): array
            {
                $this->calls[] = ['post', $url, $form];

                return array_shift($this->post) ?? ['status' => 500, 'body' => []];
            }

            public function getJson(string $url, array $headers): array
            {
                $this->calls[] = ['get', $url, $headers];

                return array_shift($this->get) ?? ['status' => 500, 'body' => []];
            }
        };
    }

    private function config(array $extra = []): array
    {
        return array_merge(['issuer' => 'https://user.omnea.in/', 'client_id' => 'client-1', 'redirect_uri' => 'https://ops.leelashop.in/ops/auth/callback', 'scope' => ''], $extra);
    }

    private function user(array $permissions = [OpsPermissions::COSTS_VIEW]): array
    {
        return ['status' => 200, 'body' => ['user' => ['id' => 7, 'name' => 'Surya', 'phone' => '+91', 'email' => null], 'roles' => ['leela-ops-costing'], 'permissions' => $permissions]];
    }

    public function test_begin_builds_a_pkce_authorize_url(): void
    {
        $begin = (new OmneaSsoClient($this->config(), $this->transport()))->begin();
        $parts = parse_url($begin['url']);
        parse_str($parts['query'], $q);
        $this->assertSame('https', $parts['scheme']);
        $this->assertSame('user.omnea.in', $parts['host']);
        $this->assertSame('/oauth/authorize', $parts['path']);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('client-1', $q['client_id']);
        $this->assertSame('https://ops.leelashop.in/ops/auth/callback', $q['redirect_uri']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame($begin['state'], $q['state']);
        $expected = rtrim(strtr(base64_encode(hash('sha256', $begin['verifier'], true)), '+/', '-_'), '=');
        $this->assertSame($expected, $q['code_challenge'], 'the challenge is the S256 of the verifier');
        $this->assertGreaterThanOrEqual(43, strlen($begin['verifier']));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $begin['verifier']);
        $this->assertArrayNotHasKey('scope', $q, 'an empty scope is left out');
        $again = (new OmneaSsoClient($this->config(), $this->transport()))->begin();
        $this->assertNotSame($begin['state'], $again['state']);
        $this->assertNotSame($begin['verifier'], $again['verifier']);
    }

    public function test_complete_swaps_the_code_for_tokens(): void
    {
        $t = $this->transport([['status' => 200, 'body' => ['access_token' => 'AT', 'refresh_token' => 'RT', 'expires_in' => 900, 'token_type' => 'Bearer']]]);
        $tokens = (new OmneaSsoClient($this->config(), $t))->complete(['code' => 'abc', 'state' => 'S1'], 'S1', 'VERIFIER');
        $this->assertSame('AT', $tokens['access_token']);
        $this->assertSame('RT', $tokens['refresh_token']);
        $this->assertEqualsWithDelta(time() + 900, $tokens['expires_at'], 3);
        [$method, $url, $form] = $t->calls[0];
        $this->assertSame('post', $method);
        $this->assertSame('https://user.omnea.in/oauth/token', $url);
        $this->assertSame(['grant_type' => 'authorization_code', 'code' => 'abc', 'redirect_uri' => 'https://ops.leelashop.in/ops/auth/callback', 'code_verifier' => 'VERIFIER', 'client_id' => 'client-1'], $form);
    }

    public function test_a_confidential_client_sends_its_secret_and_a_refresh_uses_the_refresh_grant(): void
    {
        $t = $this->transport([['status' => 200, 'body' => ['access_token' => 'AT2', 'expires_in' => 900]]]);
        $tokens = (new OmneaSsoClient($this->config(['client_secret' => 'SHH']), $t))->refresh('RT');
        $this->assertSame('AT2', $tokens['access_token']);
        $this->assertNull($tokens['refresh_token']);
        $this->assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'RT', 'client_id' => 'client-1', 'client_secret' => 'SHH'], $t->calls[0][2]);
    }

    public function test_a_wrong_state_or_a_missing_pending_sign_in_is_refused_without_calling_omnea(): void
    {
        $t = $this->transport();
        $client = new OmneaSsoClient($this->config(), $t);
        foreach ([[['code' => 'abc', 'state' => 'OTHER'], 'S1', 'V'], [['code' => 'abc', 'state' => 'S1'], null, null], [['code' => 'abc'], 'S1', 'V'], [['state' => 'S1'], 'S1', 'V']] as [$query, $state, $verifier]) {
            try {
                $client->complete($query, $state, $verifier);
                $this->fail('Expected a refusal.');
            } catch (AuthenticationError $e) {
                $this->assertSame(400, $e->status);
            }
        }
        $this->assertSame([], $t->calls);
        $this->expectException(AuthenticationError::class);
        $client->complete(['error' => 'access_denied', 'state' => 'S1'], 'S1', 'V');
    }

    public function test_a_failed_token_exchange_is_a_401(): void
    {
        $client = new OmneaSsoClient($this->config(), $this->transport([['status' => 400, 'body' => ['error' => 'invalid_grant']], ['status' => 200, 'body' => []]]));
        foreach ([1, 2] as $_) {
            try {
                $client->complete(['code' => 'x', 'state' => 'S'], 'S', 'V');
                $this->fail('Expected a refusal.');
            } catch (AuthenticationError $e) {
                $this->assertSame(401, $e->status);
                $this->assertStringNotContainsString('invalid_grant', $e->getMessage(), 'no detail from the server is passed on');
            }
        }
    }

    public function test_userinfo_gives_the_principal_and_a_bad_token_a_401(): void
    {
        $t = $this->transport([], [$this->user(), ['status' => 401, 'body' => ['message' => 'Unauthenticated.']]]);
        $client = new OmneaSsoClient($this->config(), $t);
        $p = $client->userinfo('TOKEN');
        $this->assertSame('7', $p->id);
        $this->assertSame('Surya', $p->name);
        $this->assertSame(['leela-ops-costing'], $p->roles);
        $this->assertTrue($p->can(OpsPermissions::COSTS_VIEW));
        $this->assertFalse($p->can('leela.other'));
        $this->assertSame(['get', 'https://user.omnea.in/api/auth/userinfo', ['Authorization' => 'Bearer TOKEN']], $t->calls[0]);
        $this->expectException(AuthenticationError::class);
        $client->userinfo('BAD');
    }

    public function test_authenticator_caches_a_good_answer_and_checks_the_permission(): void
    {
        $t = $this->transport([], [$this->user(), $this->user([])]);
        $store = [];
        $remember = function (string $key, int $ttl, \Closure $load) use (&$store) {
            return $store[$key] ??= $load();
        };
        $auth = new OpsAuthenticator(new OmneaSsoClient($this->config(), $t), 60, $remember);
        $first = $auth->authenticate('T1');
        $auth->authenticate('T1');
        $this->assertCount(1, $t->calls, 'the second call is served from the cache');
        $this->assertStringNotContainsString('T1', implode(',', array_keys($store)), 'the token itself is never a cache key');
        $auth->authorize($first, OpsPermissions::COSTS_VIEW);
        $none = $auth->authenticate('T2');
        try {
            $auth->authorize($none, OpsPermissions::COSTS_VIEW);
            $this->fail('Expected a refusal.');
        } catch (AuthenticationError $e) {
            $this->assertSame(403, $e->status);
        }
    }

    public function test_config_must_name_the_client(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OmneaSsoClient(['issuer' => 'https://user.omnea.in'], $this->transport());
    }
}
