# One Renewal, One Order

Minimal PHP 8 + SQLite/PDO reference implementation demonstrating how to guarantee **exactly one fulfillment order per paid subscription renewal**, even when payment webhooks are retried or delivered under different event IDs, plus a fulfillment reconciliation report separating missing orders from delayed shipments.

## The Failure Mode

Checking only `stripe_event_id` is not enough in subscription commerce: Stripe can emit two distinct events (for example `invoice.paid` and `invoice.payment_succeeded`) referencing the same `invoice_id`. Without a second database-level constraint on `invoice_id`, a customer gets billed once and shipped two boxes.

## Dual Idempotency Guard

```
Stripe Webhook (HMAC-SHA256 verified)
        |
        v
BEGIN IMMEDIATE
  1. INSERT OR IGNORE stripe_events(event_id PK)        -> catches identical webhook retries
  2. INSERT OR IGNORE paid_invoices(invoice_id PK)      -> records payment ledger cleanly
  3. INSERT OR IGNORE fulfillment_orders(invoice_id UQ) -> blocks cross-event duplicate orders
COMMIT
```

Separating `paid_invoices`, `fulfillment_orders`, and `shipments` lets `Reconciler::report()` distinguish:
- **Missing orders:** Paid invoice with no corresponding fulfillment order.
- **Awaiting dispatch:** Order queued at 3PL/warehouse with no tracking number yet.
- **Delayed shipments:** Dispatched past delivery SLA with no delivery timestamp.
- **Delivered orders:** Completed end-to-end fulfillment.

## Quick Start & Tests

Requires PHP 8.1+ with PDO SQLite (no external packages needed):

```bash
php tests/run.php
```

All test data uses synthetic IDs (`evt_001`, `in_001`, `cus_101`).

## License

MIT
