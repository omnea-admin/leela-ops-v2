<?php

namespace Leela\Ops\Tests\Blessings;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Leela\Ops\Blessings\BlessingBatchService;
use Leela\Ops\Blessings\BlessingService;
use Leela\Ops\Blessings\Http\BlessingController;
use Leela\Ops\Blessings\OmneaIdentity;
use Leela\Ops\Tests\DatabaseTestCase;

/** The controller against a real database and a faked omnea-api. */
final class BlessingEndpointsTest extends DatabaseTestCase
{
    private function controller(): BlessingController
    {
        // response()->json() needs the response factory of a host application.
        $container = \Illuminate\Container\Container::getInstance();
        $container->bind(\Illuminate\Contracts\Routing\ResponseFactory::class, fn () => new class
        {
            public function json($data, $status = 200)
            {
                return new \Illuminate\Http\JsonResponse($data, $status);
            }
        });

        return new BlessingController(new BlessingService(self::$db));
    }

    private function request(?string $token, array $body = []): Request
    {
        return Request::create('/', 'POST', $body, server: $token === null ? [] : ['HTTP_AUTHORIZATION' => "Bearer $token"]);
    }

    private function omnea(Factory $http): OmneaIdentity
    {
        return new OmneaIdentity($http, 'https://user.example.test/');
    }

    public function test_the_omnea_token_is_swapped_and_ended(): void
    {
        $http = new Factory;
        $http->fake(['*/api/auth/me' => $http->response(['user' => ['id' => 7, 'phone' => '+919876500007']]), '*/api/auth/logout' => $http->response([])]);
        $answer = $this->controller()->session($this->request('omnea-token'), $this->omnea($http));
        $body = $answer->getData(true);
        $this->assertSame([true, 0], [$body['ok'], $body['points']]);
        $this->assertNotSame('omnea-token', $body['token']);
        $http->assertSent(fn ($r) => $r->url() === 'https://user.example.test/api/auth/logout' && $r->hasHeader('Authorization', 'Bearer omnea-token'));

        $code = 'YYYYYYY9';
        $batches = new BlessingBatchService(self::$db);
        $batch = $batches->import('user-1', 'Endpoint run', [['guid' => (string) Str::uuid(), 'code' => $code, 'sheet' => 1, 'back_position' => 1]]);
        $batches->setStatus('user-1', $batch['id'], 1, 'active');
        $this->assertSame(
            ['ok' => true, 'results' => [['code' => $code, 'result' => 'added']], 'points' => 1],
            $this->controller()->claim($this->request($body['token'], ['codes' => [$code]]))->getData(true),
        );
        $this->assertSame(['ok' => true, 'points' => 1], $this->controller()->me($this->request($body['token']))->getData(true));
        $this->assertSame(422, $this->controller()->claim($this->request($body['token'], ['codes' => 'x']))->status());
    }

    public function test_a_refused_unreachable_or_phoneless_sign_in_makes_no_member(): void
    {
        $before = self::$db->table('leela_blessing_members')->count();
        foreach ([[401, ['message' => 'Unauthenticated.'], 401, 'signed_out'], [500, [], 503, 'unavailable'], [200, ['user' => ['id' => 8, 'phone' => null]], 422, 'bad_phone']] as [$status, $body, $expected, $error]) {
            $http = new Factory;
            $http->fake(['*/api/auth/me' => $http->response($body, $status), '*' => $http->response([])]);
            $answer = $this->controller()->session($this->request('t'), $this->omnea($http));
            $this->assertSame([$expected, ['ok' => false, 'error' => $error]], [$answer->status(), $answer->getData(true)]);
        }
        $this->assertSame($before, self::$db->table('leela_blessing_members')->count());
    }

    public function test_claims_and_points_need_a_blessings_session(): void
    {
        foreach ([null, 'nonsense'] as $token) {
            $this->assertSame(401, $this->controller()->claim($this->request($token, ['codes' => ['YYYYYYY9']]))->status());
            $this->assertSame(401, $this->controller()->me($this->request($token))->status());
        }
    }
}
