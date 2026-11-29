<?php
/**
 * Helper for tests/unit-tests.php (concurrency test). Not a test on its own.
 * Usage: php ratelimit-worker.php <storage_dir> <attempts> <ip_limit>
 * Prints the number of allowed requests. Each worker uses its own empty
 * session store (like separate cookieless visitors) and the same IP.
 */
require __DIR__ . '/../backend/lib/RateLimiter.php';

[$_, $dir, $attempts, $ip_limit] = $argv + [null, null, '5', '10'];
$limiter = new RateLimiter(
    ['chat_per_minute' => 1000, 'chat_per_minute_ip' => (int)$ip_limit],
    ['ip' => '203.0.113.7', 'storage_dir' => $dir]
);
$store = [];
$limiter->use_session_store($store);

$allowed = 0;
for ($i = 0; $i < (int)$attempts; $i++) {
    if ($limiter->check('chat_per_minute')) {
        $allowed++;
    }
}
echo $allowed;
