# Finance: receivables, inward payments and GST periods

Port of the Node `receivables.server.js` (Step 6) and `gst/compute.js`, `gst/business-period.js`, `gst/periods.server.js`
(Step 9). Migrations `2026_12_18_000010` (receivables) and `2026_12_18_000020` (GST periods).

## Tables
- `leela_order_receivables`: one per order (`order_id` = `leela_orders.id`, `order_name` kept as a snapshot). `order_total` is
  a snapshot of the order total, refreshed as an audited event. `amount_received` and `last_payment_at` are kept by the
  payments triggers and refused from anyone else; `due_amount` and `payment_status` are generated columns.
- `leela_inward_payments`: append-only ledger. Never deleted; amount, mode, receivable, order and number never change; a
  voided row is frozen. Correcting amount or mode = void + repost (`reverses_payment_id`). `payment_number` is unique per
  receivable, `client_request_id` per ledger, and a live UPI / bank transfer / cheque reference per mode.
- `leela_customer_receivable_summary` (view): total due, last payment and open orders per customer.
- `leela_gst_periods`, `leela_gst_invoice_lines`: the lock and its frozen lines (see below).

## Code
- `Receivables\ReceivableService`: `open`, `postPayment`, `voidPayment`, `correctPayment`, `setOverride`,
  `refreshOrderTotal`; reads `receivable`, `forOrders`, `payments`, `listPayments` (keyset pages), `customerSummaries`.
- `Gst\GstCalculator`: the GSTR-1 computation, pure. Same numbers as the Node version (rounding copies JavaScript's
  `Math.round`); checked against `compute.js` on 300 random orders (740 lines, 0 differences).
- `Gst\GstOrderSource`: the one method the GST report needs from the orders module (Phase 4 implements it).
- `Gst\GstPeriodService`: `report` (live or snapshot), `screenState`, `lock`, `unlock`, `archivedSnapshots`,
  `compareLiveWithSnapshot`, `verifySnapshot`.

## How the orders module (Phase 4) plugs in
- Receivables: call `open()` or `refreshOrderTotal()` with an order snapshot
  `{order_id, order_name, customer_id, currency, total, total_source, created_at}` whenever an order's current total
  changes, and pass it as `order` to `postPayment()` / `setOverride()` from the order screen.
- GST: implement `GstOrderSource::ordersCreatedBetween($start, $end)` returning the order shape documented at the top of
  `GstCalculator`. GST periods are Asia/Kolkata calendar months.
- The foreign keys from `order_id` / `line_id` to `leela_orders` / `leela_order_lines` are added by whichever of this
  change and Phase 4a merges second.

## Differences from the Node version
- Orders are named by Leela ids, not Shopify GIDs; there is no `shop` column (one registration).
- `collected_by` and every `*_by` column hold the omnea-api user id (no staff table).
- Whether a user may unlock a GST period is decided by the `$isGstAdmin` callback the host app passes to
  `GstPeriodService` (omnea-api roles). Without one, nobody can unlock.
- Times without a zone (form input such as `2026-12-05 11:30`) are Asia/Kolkata wall-clock time, stored in UTC.
- PostgreSQL checked a locked period's lines against its totals in a deferred constraint trigger at COMMIT. MySQL has no
  deferred triggers, so the check runs in the BEFORE UPDATE trigger of the open -> locked change, and the service writes
  the lines first. The tie of a lock / unlock to its audit row is done by the service (same transaction), not the database.
- The totals guard uses a session flag (`@leela_receivable_totals`) that the payments triggers set for exactly one row
  update. A connection that sets it by hand can bypass the guard; the service never does.
- The GST lock rollout flag (`gst.period_lock_enabled`) is gone.
- Not ported: Shopify persistence flags and cutover, metafield projection, shadow run, legacy backfill and reconciliation
  (Phase 5 import uses `legacy_ref`, `legacy_snapshot`, `legacy_customer_name`, `legacy_phone`), filed / amended flows.

## Not in this change
- Donations: there is nothing to port; the Node app has no donations table or code.

Tests: `tests/Receivables`, `tests/Gst`. Passed on MySQL 8.0.46 (119 tests in the whole suite, after merging the Omnea SSO work).
