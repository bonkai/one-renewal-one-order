<?php

declare(strict_types=1);

namespace OneRenewal;

use PDO;

final class Database
{
    public static function connect(string $dsn = 'sqlite::memory:'): PDO
    {
        $pdo = new PDO($dsn);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        self::migrate($pdo);
        return $pdo;
    }

    public static function migrate(PDO $pdo): void
    {
        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS stripe_events (
                event_id TEXT PRIMARY KEY,
                invoice_id TEXT NOT NULL,
                event_type TEXT NOT NULL,
                received_at INTEGER NOT NULL
            );

            CREATE TABLE IF NOT EXISTS paid_invoices (
                invoice_id TEXT PRIMARY KEY,
                subscription_id TEXT NOT NULL,
                customer_id TEXT NOT NULL,
                amount_cents INTEGER NOT NULL,
                paid_at INTEGER NOT NULL
            );

            CREATE TABLE IF NOT EXISTS fulfillment_orders (
                order_id INTEGER PRIMARY KEY AUTOINCREMENT,
                invoice_id TEXT NOT NULL UNIQUE,
                subscription_id TEXT NOT NULL,
                customer_id TEXT NOT NULL,
                amount_cents INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT 'queued',
                created_at INTEGER NOT NULL,
                FOREIGN KEY (invoice_id) REFERENCES paid_invoices(invoice_id)
            );

            CREATE TABLE IF NOT EXISTS shipments (
                shipment_id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_id INTEGER NOT NULL,
                tracking_number TEXT NOT NULL UNIQUE,
                carrier TEXT NOT NULL,
                shipped_at INTEGER NOT NULL,
                delivered_at INTEGER,
                FOREIGN KEY (order_id) REFERENCES fulfillment_orders(order_id)
            );
        SQL);
    }
}
