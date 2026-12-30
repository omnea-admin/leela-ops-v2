# Blessing strips and points

Every agarbatti pouch holds a paper blessing strip with a QR code on its back: `https://leelashop.in/bless#CODE`.
A strip is worth one point. Levels: Spark 10, Glow 25, Flame 50, Radiance 100 (`Levels`).

## Rules
| Rule | How it is enforced |
|---|---|
| The mobile number is verified by OTP before anything counts | claims need a blessings session; a session is only given for an omnea-api sign-in |
| A strip counts once, for the first member who claims it, for good | locked read in code order, plus the trigger `leela_blessing_strips_guard` |
| Codes work only while their print run is active | batch status, checked at the claim; an inactive code is answered as `unknown` |
| A gift is earned once per level and member | unique key on `leela_blessing_gifts` |
| Guessing is stopped | 20 unknown codes a day per member (India date), plus route throttling |

The GUID (`leela_blessing_strips.id`) is never printed. Points are not stored: they are the count of a member's strips.

## Sign-in
1. The page calls omnea-api `POST /api/auth/send` and `/verify` itself, so its OTP limits see the visitor's own address.
2. It sends the login token once to `POST /api/blessings/session`. Leela asks `/api/auth/me` who it is, ends that token, and answers with a token that opens only the blessings endpoints (stored hashed, 180 days).

Chairman and CEO accounts need omnea-api's second factor, so they cannot join from this page.

## Endpoints (prefix `api/blessings`, JSON, bearer token)
| Route | Body | Answer |
|---|---|---|
| `POST session` | none (bearer = omnea-api login token) | `{ok, token, points}` |
| `POST claim` | `{codes: [up to 100]}` | `{ok, results: [{code, result}], points}`, result = `added`, `yours`, `used` or `unknown` |
| `POST me` | none | `{ok, points}` |

Refusals are `{ok: false, error}`: `signed_out` (401), `bad_phone` / `too_many_codes` / `invalid_codes` (422), `too_many` (429), `unavailable` (503).

## Staff commands
```bash
php artisan leela:blessings import "January run" codes.csv   # guid, code, sheet, back_position; starts as a draft
php artisan leela:blessings status "January run" active      # when the strips are packed; retired switches it off
php artisan leela:blessings member +919876543210             # points and gifts, when someone writes on WhatsApp
php artisan leela:blessings gift +919876543210 spark         # record that the gift was given
```

## To switch on (staging first)
1. A Laravel 11 host application with this package, on the address the page calls (`api.leelashop.in`). There is none yet: the code behind the present `api.leelashop.in` was not found in the repositories searched on 2026-12-30.
2. `omnea/leela-modules` with the `classmap` entry for `src/Support/Errors.php`; without it every refusal is a 500 in a real application.
3. Host `.env`: `LEELA_BLESSINGS=true`, `OPS_SSO_ISSUER` (default `https://user.omnea.in`), a shared cache store for throttling. CORS must allow `https://leelashop.in` with the `Authorization` header on both hosts (Laravel's default does).
4. omnea-api live with `INTERAKT_API_KEY` and an approved WhatsApp OTP template.
5. Behind a proxy or load balancer, set trusted proxies on both hosts, or every visitor shares one rate limit.
