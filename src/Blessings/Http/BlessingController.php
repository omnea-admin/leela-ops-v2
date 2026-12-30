<?php

namespace Leela\Ops\Blessings\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Leela\Ops\Auth\AuthenticationError;
use Leela\Ops\Blessings\BlessingService;
use Leela\Ops\Blessings\OmneaIdentity;
use Leela\Support\ConflictError;
use Leela\Support\ValidationError;

/** The public endpoints behind leelashop.in/bless. Answers are {ok: true, ...} or {ok: false, error}. */
final class BlessingController
{
    public function __construct(private BlessingService $blessings) {}

    /** Swap the omnea-api login token (sent as the bearer) for a blessings token. */
    public function session(Request $request, OmneaIdentity $omnea): JsonResponse
    {
        try {
            $person = $omnea->redeem((string) $request->bearerToken());
        } catch (AuthenticationError $error) {
            $reason = [401 => 'signed_out', 422 => 'bad_phone'][$error->status] ?? 'unavailable';

            return $this->refuse($reason, $error->status);
        }

        return response()->json(['ok' => true] + $this->blessings->signIn($person['user_id'], $person['phone']));
    }

    public function me(Request $request): JsonResponse
    {
        $member = $this->blessings->memberOf($request->bearerToken());

        return $member === null ? $this->refuse('signed_out', 401) : response()->json(['ok' => true, 'points' => $this->blessings->points($member)]);
    }

    public function claim(Request $request): JsonResponse
    {
        $member = $this->blessings->memberOf($request->bearerToken());
        if ($member === null) {
            return $this->refuse('signed_out', 401);
        }
        $codes = $request->input('codes');
        try {
            return response()->json(['ok' => true] + $this->blessings->claim($member, is_array($codes) ? array_values($codes) : []));
        } catch (ValidationError $error) {
            return $this->refuse($error->reason ?? 'invalid_codes', 422);
        } catch (ConflictError $error) {
            return $this->refuse($error->reason ?? 'conflict', 429);
        }
    }

    private function refuse(string $error, int $status): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => $error], $status);
    }
}
