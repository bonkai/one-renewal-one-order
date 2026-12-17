<?php

declare(strict_types=1);

namespace OneRenewal;

use PDO;

/**
 * Compares paid invoices, fulfillment orders, and warehouse shipments so operators
 * can distinguish a missing order from an unshipped order or a delayed delivery.
 */
final class Reconciler
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function recordShipment(int $orderId, string $trackingNumber, string $carrier, int $shippedAt, ?int $deliveredAt = null): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT OR IGNORE INTO shipments (order_id, tracking_number, carrier, shipped_at, delivered_at) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$orderId, $trackingNumber, $carrier, $shippedAt, $deliveredAt]);

        $nextStatus = $deliveredAt !== null ? 'delivered' : 'shipped';
        $upd = $this->pdo->prepare('UPDATE fulfillment_orders SET status = ? WHERE order_id = ?');
        $upd->execute([$nextStatus, $orderId]);
    }

    /**
     * @return array{
     *   missing_orders: list<string>,
     *   awaiting_dispatch: list<int>,
     *   delayed_shipments: list<string>,
     *   delivered_orders: list<int>
     * }
     */
    public function report(int $now, int $deliverySlaSeconds = 5 * 86400): array
    {
        $missing = $this->pdo->query(<<<'SQL'
            SELECT p.invoice_id
            FROM paid_invoices p
            LEFT JOIN fulfillment_orders o ON o.invoice_id = p.invoice_id
            WHERE o.order_id IS NULL
            ORDER BY p.invoice_id
        SQL)->fetchAll(PDO::FETCH_COLUMN);

        $awaiting = array_map('intval', $this->pdo->query(<<<'SQL'
            SELECT o.order_id
            FROM fulfillment_orders o
            LEFT JOIN shipments s ON s.order_id = o.order_id
            WHERE s.shipment_id IS NULL
            ORDER BY o.order_id
        SQL)->fetchAll(PDO::FETCH_COLUMN));

        $delayedStmt = $this->pdo->prepare(<<<'SQL'
            SELECT s.tracking_number
            FROM shipments s
            WHERE s.delivered_at IS NULL AND (? - s.shipped_at) > ?
            ORDER BY s.tracking_number
        SQL);
        $delayedStmt->bindValue(1, $now, PDO::PARAM_INT);
        $delayedStmt->bindValue(2, $deliverySlaSeconds, PDO::PARAM_INT);
        $delayedStmt->execute();
        $delayed = $delayedStmt->fetchAll(PDO::FETCH_COLUMN);

        $delivered = array_map('intval', $this->pdo->query(<<<'SQL'
            SELECT DISTINCT order_id
            FROM shipments
            WHERE delivered_at IS NOT NULL
            ORDER BY order_id
        SQL)->fetchAll(PDO::FETCH_COLUMN));

        return [
            'missing_orders' => $missing,
            'awaiting_dispatch' => $awaiting,
            'delayed_shipments' => $delayed,
            'delivered_orders' => $delivered,
        ];
    }
}
