# Signing in to Leela Ops with Omnea tokens

Leela Ops has no login of its own. People sign in on `user.omnea.in` (phone or email OTP, plus the email second factor for chairman and CEO) and Ops receives a short-lived token. See omnea-api `docs/migrations/005-sso-passport.md`.

## Flow (browser console)
1. `GET /ops/login` redirects to `user.omnea.in/oauth/authorize` with a PKCE challenge and a random state. State and verifier stay in the server session.
2. After OTP, Omnea redirects to `GET /ops/auth/callback?code=...&state=...`.
3. Ops checks the state, swaps the code at `/oauth/token`, stores the tokens in the **server session only**, and redirects to the landing path (`/costs`).
4. Every protected route runs `ops.auth[:permission]`. It asks `GET /api/auth/userinfo` for the person's roles and permissions (cached 60 seconds), refreshes an expired access token once, and answers 401 (sign in) or 403 (no permission).
API callers and the mobile app can send `Authorization: Bearer <access token>` instead of a session.

## Routes (prefix `ops`, from `routes/ops.php`)
| Route | Needs |
|---|---|
| `GET login`, `GET auth/callback`, `POST logout` | nothing |
| `GET api/me` | any signed-in person |
| `GET api/cost-sheet?as_of=YYYY-MM-DD` | permission `leela.costs.view` |

## What you apply on the servers (nothing here changes a server)
Do each on **staging first**, never production.
1. omnea-api: `php artisan vendor:publish --tag=passport-migrations`, commit, `php artisan migrate`; generate the Passport keys, put them in the environment (never in git); `SSO_ENABLED=true`, `SESSION_DRIVER`, `SESSION_SECURE_COOKIE=true`, `APP_URL=https://user.omnea.in`.
2. Register Ops as a client:
   `php artisan omnea:sso:client "Leela Ops console" --redirect="https://ops.leelashop.in/ops/auth/callback"`
   It prints the client id and, for this confidential client, a secret shown once.
3. Ops host `.env`: `OPS_SSO_CLIENT_ID`, `OPS_SSO_CLIENT_SECRET`, optionally `OPS_SSO_ISSUER`, `OPS_SSO_REDIRECT_URI`, `OPS_LANDING`.
4. Register the permission in omnea-api (add-only): `app(RoleCatalog::class)->register(OpsPermissions::PERMISSIONS, OpsPermissions::ROLES)` from the Ops provider, then `sync()`. This creates the role `leela-ops-costing`.
5. Give people the role in omnea-api (chairman and CEO too: they do not get it automatically).

## Security notes
- Tokens are never logged, never in a URL, never in the browser's storage. The userinfo cache key is a hash of the token.
- State is compared in constant time; a missing or wrong state is refused before any call to Omnea.
- Roles come from userinfo, not from the token, so removing a role works within a minute.
- The Omnea sign-in is separate: `POST /ops/logout` ends only the Ops session.

## Not done / not verified
- Not run on a Laravel app: the middleware, controller and routes have not been exercised. The client, PKCE and permission logic are tested without a database or network (`tests/Auth`).
- There is no host application for `ops.leelashop.in` yet, and the costs page itself (the screen in the design) is not built: `/costs` is only the landing path. `GET api/cost-sheet` is what it will read.
- This package requires Laravel 11; omnea-api is moving to Laravel 12 (its migration 006). Check the host's version before choosing the host app.
- Run `composer update` (new requirements: illuminate/http, routing, cache).
