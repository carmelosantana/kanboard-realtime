<?php

namespace Kanboard\Plugin\Realtime\Schema;

use PDO;

const VERSION = 2;

/** Failed ticket-token attempts per IP and per IP+username (hashed bucket keys), for the pre-auth throttle. */
function version_1(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS realtime_auth_failures (
        bucket CHAR(64) PRIMARY KEY,
        expires_at BIGINT NOT NULL,
        hits BIGINT NOT NULL
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS realtime_auth_failures_expires_idx ON realtime_auth_failures (expires_at)');
}

/** In-flight ticket-token attempts: one row per reservation, so a crashed request's slot expires on its own. */
function version_2(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS realtime_auth_reservations (
        id CHAR(32) PRIMARY KEY,
        bucket CHAR(64) NOT NULL,
        expires_at BIGINT NOT NULL
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS realtime_auth_reservations_bucket_idx ON realtime_auth_reservations (bucket, expires_at)');
}
