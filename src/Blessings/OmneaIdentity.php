<?php

namespace Leela\Ops\Blessings;

use Illuminate\Http\Client\Factory;
use Leela\Ops\Auth\AuthenticationError;

/**
 * Asks omnea-api who a freshly verified login token belongs to, then ends that token.
 *
 * The blessings page signs people in with omnea-api's own OTP endpoints (POST /api/auth/send and /verify), so OTP
 * limits see the visitor's own address. The login token it gets would open the whole Omnea account, so it is swapped
 * here for a blessings-only token at once and never kept in the shop's page.
 */
final class OmneaIdentity
{
    public function __construct(private Factory $http, private string $baseUrl) {}

    /** @return array{user_id: string, phone: string} */
    public function redeem(string $token): array
    {
        $client = fn () => $this->http->baseUrl(rtrim($this->baseUrl, '/'))->withToken($token)->acceptJson()->timeout(10);
        try {
            $answer = $client()->get('/api/auth/me');
        } catch (\Throwable $error) {
            throw new AuthenticationError('Sign-in is not available right now.', 503, $error);
        }
        if ($answer->serverError()) {
            throw new AuthenticationError('Sign-in is not available right now.', 503);
        }
        $id = $answer->json('user.id');
        if (! $answer->successful() || ! is_scalar($id)) {
            throw new AuthenticationError('The sign-in is not valid.', 401);
        }
        try {
            $client()->post('/api/auth/logout');
        } catch (\Throwable) {
            // The person is verified either way; the page drops the token too.
        }
        $phone = $answer->json('user.phone');
        if (! is_string($phone) || $phone === '') {
            throw new AuthenticationError('Sign in with a mobile number.', 422);
        }

        return ['user_id' => (string) $id, 'phone' => $phone];
    }
}
