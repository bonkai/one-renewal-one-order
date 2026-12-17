<?php

declare(strict_types=1);

namespace OneRenewal;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Enforces the "one paid renewal = one fulfillment order" invariant.
 *
 * Uses a dual database-backed guard inside a single transaction:
 * 1. stripe_events(event_id PRIMARY KEY) catches direct webhook retries.
 * 2. fulfillment_orders(invoice_id UNIQUE) catches distinct Stripe events
 *    referring to the exact same paid renewal invoice.
 */
final class RenewalProcessor
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $webhookSecret
    ) {
    }

    public static function sign(string $payload, int $timestamp, string $secret): string
    {
        $sig = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        return "t={$timestamp},v1={$sig}";
    }

    public function verifySignature(string $payload, string $sigHeader, int $now, int $toleranceSeconds = 300): bool
    {
        $parts = [];
        foreach (explode(',', $sigHeader) as $chunk) {
            $kv = explode('=', trim($chunk), 2);
            if (count($kv) === 2) {
                $parts[$kv[0]] = $kv[1];
            }
        }
        if (!isset($parts['t'], $parts['v1']) || !ctype_digit($parts['t'])) {
            return false;
        }
        $ts = (int) $parts['t'];
        if (abs($now - $ts) > $toleranceSeconds) {
            return false;
        }
        $expected = hash_hmac('sha256', $ts . '.' . $payload, $this->webhookSecret);
        return hash_equals($expected, $parts['v1']);
    }

    /**
     * @return array{status:string, order_id:?int, reason:string}
     */
    public function handleWebhook(string $rawPayload, string $sigHeader, int $now): array
    {
        if (!$this->verifySignature($rawPayload, $sigHeader, $now)) {
            throw new RuntimeException('Invalid Stripe webhook signature');
        }

        /** @var array<string,mixed> $event */
        $event = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
        $eventId = (string) ($event['id'] ?? '');
        $eventType = (string) ($event['type'] ?? '');
        $invoice = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
        $invoiceId = (string) ($invoice['id'] ?? '');

        if ($eventId === '' || $invoiceId === '') {
            throw new RuntimeException('Missing event_id or invoice_id');
        }

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            // Guard 1: exact Stripe event retry check.
            $evtStmt = $this->pdo->prepare(
                'INSERT OR IGNORE INTO stripe_events (event_id, invoice_id, event_type, received_at) VALUES (?, ?, ?, ?)'
            );
            $evtStmt->execute([$eventId, $invoiceId, $eventType, $now]);
            if ($evtStmt->rowCount() === 0) {
                $existingId = $this->findOrderId($invoiceId);
                $this->pdo->exec('COMMIT');
                return ['status' => 'ignored', 'order_id' => $existingId, 'reason' => 'duplicate_event_id'];
            }

            // Record paid invoice cleanly regardless of notification path.
            $invStmt = $this->pdo->prepare(
                'INSERT OR IGNORE INTO paid_invoices (invoice_id, subscription_id, customer_id, amount_cents, paid_at) VALUES (?, ?, ?, ?, ?)'
            );
            $invStmt->execute([
                $invoiceId,
                (string) ($invoice['subscription'] ?? ''),
                (string) ($invoice['customer'] ?? ''),
                (int) ($invoice['amount_paid'] ?? 0),
                $now,
            ]);

            // Guard 2: distinct notification referencing an already-ordered invoice.
            $ordStmt = $this->pdo->prepare(
                'INSERT OR IGNORE INTO fulfillment_orders (invoice_id, subscription_id, customer_id, amount_cents, status, created_at) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $ordStmt->execute([
                $invoiceId,
                (string) ($invoice['subscription'] ?? ''),
                (string) ($invoice['customer'] ?? ''),
                (int) ($invoice['amount_paid'] ?? 0),
                'queued',
                $now,
            ]);

            if ($ordStmt->rowCount() === 0) {
                $existingId = $this->findOrderId($invoiceId);
                $this->pdo->exec('COMMIT');
                return ['status' => 'ignored', 'order_id' => $existingId, 'reason' => 'duplicate_invoice_id'];
            }

            $orderId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec('COMMIT');
            return ['status' => 'created', 'order_id' => $orderId, 'reason' => 'new_renewal_order'];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }
            throw $e;
        }
    }

    private function findOrderId(string $invoiceId): ?int
    {
        $stmt = $this->pdo->prepare('SELECT order_id FROM fulfillment_orders WHERE invoice_id = ?');
        $stmt->execute([$invoiceId]);
        $val = $stmt->fetchColumn();
        return $val === false ? null : (int) $val;
    }
}
