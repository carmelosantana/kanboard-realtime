<?php

namespace Kanboard\Plugin\Realtime\Schema;

use PDO;

const VERSION = 1;

/** Failed ticket-token attempts per IP and per IP+username (hashed bucket keys), for the pre-auth throttle. */
function version_1(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE realtime_auth_failures (
        bucket CHAR(64) PRIMARY KEY,
        expires_at BIGINT NOT NULL,
        hits BIGINT NOT NULL
    )");
    $pdo->exec('CREATE INDEX realtime_auth_failures_expires_idx ON realtime_auth_failures (expires_at)');
}
