<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/RenewalProcessor.php';
require_once __DIR__ . '/../src/Reconciler.php';

use OneRenewal\Database;
use OneRenewal\Reconciler;
use OneRenewal\RenewalProcessor;

$passed = 0;

function assertSame(mixed $expected, mixed $actual, string $label): void
{
    global $passed;
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$label}\nExpected: " . var_export($expected, true) . "\nActual:   " . var_export($actual, true) . "\n");
        exit(1);
    }
    $passed++;
    echo "PASS: {$label}\n";
}

$secret = 'whsec_test_synthetic_secret';
$now = 1765980000;

$pdo = Database::connect();
$processor = new RenewalProcessor($pdo, $secret);
$reconciler = new Reconciler($pdo);

$makePayload = static fn (string $eventId, string $eventType, string $invoiceId, string $customer = 'cus_101'): string =>
    json_encode([
        'id' => $eventId,
        'type' => $eventType,
        'data' => [
            'object' => [
                'id' => $invoiceId,
                'subscription' => 'sub_500',
                'customer' => $customer,
                'amount_paid' => 7900,
            ],
        ],
    ], JSON_THROW_ON_ERROR);

// 1. Reject tampered HMAC signature.
$p1 = $makePayload('evt_001', 'invoice.paid', 'in_001');
$rejected = false;
try {
    $processor->handleWebhook($p1, 't=' . $now . ',v1=deadbeef', $now);
} catch (RuntimeException) {
    $rejected = true;
}
assertSame(true, $rejected, 'Rejects invalid webhook HMAC signature');

// 2. First valid renewal creates exactly one fulfillment order.
$sig1 = RenewalProcessor::sign($p1, $now, $secret);
$r1 = $processor->handleWebhook($p1, $sig1, $now);
assertSame('created', $r1['status'], 'Creates fulfillment order on first paid renewal');
assertSame(1, $r1['order_id'], 'Assigns order_id=1');

// 3. Exact retry of the same Stripe event_id is ignored cleanly.
$r2 = $processor->handleWebhook($p1, $sig1, $now + 10);
assertSame('ignored', $r2['status'], 'Ignores retried Stripe event_id');
assertSame('duplicate_event_id', $r2['reason'], 'Flags duplicate_event_id reason');
assertSame(1, $r2['order_id'], 'Returns original order_id on event retry');

// 4. Distinct Stripe event_id referencing the SAME invoice_id is also blocked.
$p2 = $makePayload('evt_002', 'invoice.payment_succeeded', 'in_001');
$sig2 = RenewalProcessor::sign($p2, $now + 20, $secret);
$r3 = $processor->handleWebhook($p2, $sig2, $now + 20);
assertSame('ignored', $r3['status'], 'Ignores distinct event referring to same paid invoice');
assertSame('duplicate_invoice_id', $r3['reason'], 'Flags duplicate_invoice_id reason');
assertSame(1, $r3['order_id'], 'Returns original order_id on cross-event duplicate');

$totalOrders = (int) $pdo->query('SELECT COUNT(*) FROM fulfillment_orders')->fetchColumn();
assertSame(1, $totalOrders, 'Exactly one fulfillment order exists after 3 notifications for in_001');

// 5. Reconciliation distinguishes missing orders, awaiting dispatch, delayed shipments, and delivered orders.
$p3 = $makePayload('evt_003', 'invoice.paid', 'in_002', 'cus_102');
$r4 = $processor->handleWebhook($p3, RenewalProcessor::sign($p3, $now, $secret), $now);
$p4 = $makePayload('evt_004', 'invoice.paid', 'in_003', 'cus_103');
$r5 = $processor->handleWebhook($p4, RenewalProcessor::sign($p4, $now, $secret), $now);

// Simulate a paid invoice whose downstream order creation failed earlier (missing order anomaly).
$pdo->prepare('INSERT INTO paid_invoices (invoice_id, subscription_id, customer_id, amount_cents, paid_at) VALUES (?, ?, ?, ?, ?)')
    ->execute(['in_orphan', 'sub_999', 'cus_999', 7900, $now]);

// Order 1 delivered on time; Order 2 shipped 7 days ago without delivery (delayed); Order 3 awaiting dispatch.
$reconciler->recordShipment((int) $r1['order_id'], '1Z-DELIVERED', 'UPS', $now - 4 * 86400, $now - 86400);
$reconciler->recordShipment((int) $r4['order_id'], '1Z-DELAYED', 'UPS', $now - 7 * 86400, null);

$report = $reconciler->report($now, 5 * 86400);
assertSame(['in_orphan'], $report['missing_orders'], 'Reconciler detects paid invoice missing an order');
assertSame([(int) $r5['order_id']], $report['awaiting_dispatch'], 'Reconciler detects order awaiting warehouse dispatch');
assertSame(['1Z-DELAYED'], $report['delayed_shipments'], 'Reconciler detects delayed shipment past SLA');
assertSame([(int) $r1['order_id']], $report['delivered_orders'], 'Reconciler reports delivered order cleanly');

echo "\nAll {$passed} checks passed.\n";
