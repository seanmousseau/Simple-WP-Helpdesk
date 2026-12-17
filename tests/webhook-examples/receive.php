<?php
// A receiver for Simple WP Helpdesk webhooks. Put it next to verify.php.
//
//   SWH_WEBHOOK_SECRET=swhs_... SWH_DEDUP_DB=/var/lib/swh/seen.sqlite php -S 127.0.0.1:8000 receive.php
//
// It checks the signature, drops repeated deliveries and answers quickly.
// Run it behind HTTPS. A real receiver must serve the URL you give the plugin over TLS.
//
// SWH_DEDUP_DB is the path of the database of seen delivery IDs. Keep it outside the
// folder that your web server serves: a file inside it could be downloaded.

require __DIR__ . '/verify.php';

const MAX_BODY_BYTES = 1048576;
// Forget a delivery ID after 7 days. The plugin sends the same ID again for at most
// about 8.6 hours of retries plus 3 days for a delivery that was interrupted, so 7 days is safe.
const SEEN_KEEP_SECONDS = 7 * 86400;

function reply(int $status): void
{
    http_response_code($status);
    exit;
}

// Your own work goes here. Use $db for your own changes, so they commit with the delivery ID.
// Throw to answer 500, so that the plugin tries again.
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
$dbPath = getenv('SWH_DEDUP_DB');
if (!is_string($secret) || $secret === '' || !is_string($dbPath) || $dbPath === '') {
    error_log('Set SWH_WEBHOOK_SECRET and SWH_DEDUP_DB.');
    reply(500);
}
// Read at most one byte more than the limit: a chunked body has no Content-Length.
$body = file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1); // the raw bytes, before any JSON decoding
if (!is_string($body)) {
    reply(400);
}
if (strlen($body) > MAX_BODY_BYTES) {
    reply(413);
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

try {
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE IF NOT EXISTS seen (delivery_id TEXT PRIMARY KEY, seen_at INTEGER NOT NULL)');

    $db->beginTransaction();
    $db->prepare('DELETE FROM seen WHERE seen_at < ?')->execute([time() - SEEN_KEEP_SECONDS]);
    // The plugin delivers at least once. A repeated delivery has the same ID.
    // Only this insert decides whether it is a repeat: no row inserted means seen before.
    $insert = $db->prepare('INSERT OR IGNORE INTO seen (delivery_id, seen_at) VALUES (?, ?)');
    $insert->execute([$event['delivery_id'], time()]);
    if ($insert->rowCount() === 0) {
        $db->commit();
        reply(200); // already handled
    }
    handle_event($event, $db); // any error here, including one of your own, rolls everything back
    $db->commit();
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack(); // the ID is not recorded, so the retry is handled
    }
    reply(500); // The plugin tries again after 1 minute, then 5, 30 minutes, 2 hours and 6 hours.
}
reply(204);
