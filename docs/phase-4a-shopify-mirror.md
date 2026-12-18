# Phase 4a: Shopify mirror

Port of the order and draft-order parts of leela-ops `app/services/shopify/` (mirror, webhooks, outbox) to
`Leela\Ops\Shopify`, on MySQL. Migration: `database/migrations/2026_12_18_000010_create_shopify_mirror_tables.php`.

## Tables

| Table | Replaces | Notes |
|---|---|---|
| `leela_orders` | `shopify_orders` | UUID key, `shopify_gid` and `name` unique. `customer_id` links to `leela_customers` when the customer's Shopify id is known. Adds subtotal, discounts, shipping, cancel reason, sales channel (`source_name`) and addresses. |
| `leela_order_lines` | (new; the Node app kept lines only in `raw`) | One row per Shopify line item, replaced on every newer fetch. `variant_id` links to `leela_product_variants`; `tax_lines` = `[{title, rate, amount}]`. Needed by invoices, GST and stock. |
| `leela_draft_orders` | `shopify_draft_orders` | `order_id` is filled when the draft's order is mirrored, whichever arrives first. |
| `leela_shopify_webhook_events` | `shopify_webhook_events` | The inbox: one row per `X-Shopify-Webhook-Id`. |
| `leela_shopify_outbox` | `shopify_outbox` | Every write to Shopify. One unresolved row per (kind, target) through the virtual `active_key`. Trigger: version must rise by exactly 1, finished rows are frozen, the operation cannot change, rows are never deleted. |

The `shop` column is dropped everywhere (one store). The `sync_runs` and bulk-operation reconcile tables are not ported yet.

## Rules kept from the Node version

- A mirror row is written only from an object fetched from the Admin API, never from a webhook payload.
- A fetched object is applied only if it is at least as new as the stored row (`shopify_updated_at`). A tombstoned
  row comes back only on a strictly newer fetch; tombstoning raises `shopify_updated_at` to the time it was seen.
- A webhook whose `updated_at` is older than the mirror is ignored without calling Shopify.
- Compliance webhooks (`customers/redact`, `customers/data_request`, `shop/redact`) are stored for a person to
  follow up. Leela business data is never deleted automatically.
- Outbox: claim with a lease, commit `remote_sent_at` before the call, compare-and-set on `version` for every
  transition, backoff 30 s doubling to 1 hour, at most 8 attempts. A write that may have reached Shopify is never
  retried blindly unless the caller says it is idempotent: it goes to `needs_review` for a person.

## Differences

- Customer and product webhooks are stored and ignored. `leela_customers` and `leela_products` are Leela's own
  records, not mirrors, so syncing them from Shopify is an import decision for Phase 5.
- Expired leases with `remote_sent_at` set go straight to `needs_review`. The Node version first read Shopify back
  per kind; that comes with the first outbox kinds in 4c.
- `ShopifyMirror::relink()` fills customer and variant links that were unknown when an order was mirrored.

## Not built yet

- The HTTP route (verify HMAC, `record()`, answer 200) and the queue worker belong to the ops.leelashop.in host app.
  `AdminApiClient` and `AdminApiFetcher` have never called Shopify; they need `SHOPIFY_SHOP_DOMAIN`,
  `SHOPIFY_ADMIN_TOKEN` and optionally `SHOPIFY_API_VERSION` in the host's environment, plus `SHOPIFY_WEBHOOK_SECRET`
  for the HMAC check.
- Nightly reconcile (re-fetch recently updated orders) and the one-time import of historical orders.
