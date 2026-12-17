<?php
// A receiver for Simple WP Helpdesk webhooks. Put it next to verify.php.
//
//   SWH_WEBHOOK_SECRET=swhs_... php -S 127.0.0.1:8000 receive.php
//
// It checks the signature, drops repeated deliveries and answers quickly.
// Run it behind HTTPS. A real receiver must serve the URL you give the plugin over TLS.

require __DIR__ . '/verify.php';

const MAX_BODY_BYTES = 1048576;

function reply(int $status): void
{
    http_response_code($status);
    exit;
}

// Your own work goes here. Use $db for your own changes, so they commit with the delivery ID.
function handle_event(array $event, PDO $db): void
{
    error_log('webhook ' . $event['event']); // never log the body or the secret
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reply(405);
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_BODY_BYTES) {
    reply(413);
}

$secret = getenv('SWH_WEBHOOK_SECRET');
$body   = file_get_contents('php://input'); // the raw bytes, before any JSON decoding
if (!is_string($secret) || $secret === '' || !is_string($body) || strlen($body) > MAX_BODY_BYTES) {
    reply(400);
}

$timestamp = $_SERVER['HTTP_X_SWH_TIMESTAMP'] ?? null;
$signature = $_SERVER['HTTP_X_SWH_SIGNATURE'] ?? null;
if (!swh_verify($body, $timestamp, $signature, $secret)) {
    reply(401);
}

// Decode only after the signature is valid.
$event = json_decode($body, true);
if (!is_array($event) || !is_string($event['event'] ?? null) || !is_string($event['delivery_id'] ?? null)) {
    reply(400);
}

$db = new PDO('sqlite:' . __DIR__ . '/seen-deliveries.sqlite');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE IF NOT EXISTS seen (delivery_id TEXT PRIMARY KEY, seen_at INTEGER NOT NULL)');

$db->beginTransaction();
try {
    // The plugin delivers at least once. A repeated delivery has the same ID.
    $db->prepare('INSERT INTO seen (delivery_id, seen_at) VALUES (?, ?)')
        ->execute([$event['delivery_id'], time()]);
    handle_event($event, $db);
    $db->commit();
} catch (PDOException $e) {
    $db->rollBack();
    // 23000 is a unique-key violation: this delivery was already handled. Answer 2xx.
    reply($e->getCode() === '23000' ? 200 : 500);
} catch (Throwable $e) {
    $db->rollBack();
    reply(500); // The plugin tries again after 1 minute, then 5, 30 minutes, 2 hours and 6 hours.
}
reply(204);
