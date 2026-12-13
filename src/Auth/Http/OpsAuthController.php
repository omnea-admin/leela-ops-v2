<?php

namespace Leela\Ops\Auth\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Leela\Ops\Auth\AuthenticationError;
use Leela\Ops\Auth\OmneaSsoClient;
use Leela\Ops\Auth\OpsPermissions;
use Leela\Ops\Costing\CostSheetService;

/** Sign-in endpoints of the Ops console and the first protected endpoints. Tokens stay in the server session. */
final class OpsAuthController
{
    private const PENDING = 'leela_ops.pending';

    public function __construct(private OmneaSsoClient $sso) {}

    /** Send the browser to user.omnea.in. */
    public function login(Request $request): RedirectResponse
    {
        $begin = $this->sso->begin();
        $request->session()->put(self::PENDING, ['state' => $begin['state'], 'verifier' => $begin['verifier']]);

        return redirect()->away($begin['url']);
    }

    /** The redirect URI registered for this app: swap the code for tokens and land on the costs page. */
    public function callback(Request $request): RedirectResponse|JsonResponse
    {
        $pending = $request->session()->pull(self::PENDING, []);
        try {
            $tokens = $this->sso->complete($request->query(), $pending['state'] ?? null, $pending['verifier'] ?? null);
        } catch (AuthenticationError $error) {
            return response()->json(['message' => $error->getMessage()], $error->status);
        }
        $request->session()->regenerate();
        $request->session()->put(RequireOpsAccess::SESSION_KEY, $tokens);

        return redirect()->intended(config('leela-ops.routes.landing', '/costs'));
    }

    /** Ends the Ops session. The Omnea sign-in on user.omnea.in is separate and is signed out there. */
    public function logout(Request $request): JsonResponse
    {
        $request->session()->forget(RequireOpsAccess::SESSION_KEY);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Signed out of Leela Ops.']);
    }

    public function me(Request $request): JsonResponse
    {
        $p = $request->attributes->get('ops.principal');

        return response()->json(['id' => $p->id, 'name' => $p->name, 'roles' => $p->roles, 'permissions' => $p->permissions]);
    }

    /** The cost sheet (see docs/phase-3b-costing-engine.md). Query: as_of=YYYY-MM-DD. */
    public function costSheet(Request $request, CostSheetService $sheet): JsonResponse
    {
        $asOf = $request->query('as_of');
        if ($asOf !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $asOf)) {
            return response()->json(['message' => 'as_of must be a date (YYYY-MM-DD).'], 422);
        }

        return response()->json($sheet->costSheet($asOf));
    }

    public static function permission(): string
    {
        return OpsPermissions::COSTS_VIEW;
    }
}
