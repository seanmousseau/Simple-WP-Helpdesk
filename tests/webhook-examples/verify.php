<?php
// Verify a Simple WP Helpdesk webhook. Standard library only. PHP 8.0 or later.
//
//   SWH_WEBHOOK_SECRET=swhs_... php verify.php BODY_FILE TIMESTAMP SIGNATURE
//
// BODY_FILE holds the raw request body, byte for byte.
// TIMESTAMP is the X-SWH-Timestamp header. SIGNATURE is the X-SWH-Signature header.
// Exit code: 0 valid, 1 not valid, 2 bad usage.
// SWH_NOW (Unix seconds) replaces the clock; use it in tests only.

const TOLERANCE_SECONDS = 300;

function swh_verify(string $body, ?string $timestamp, ?string $signature, string $secret, ?int $now = null): bool
{
    if ($secret === '' || $timestamp === null || $signature === null) {
        return false;
    }
    // Check the shape first. Header values come from the network.
    if (!preg_match('/\A[0-9]{1,12}\z/', $timestamp)) {
        return false;
    }
    if (!preg_match('/\Asha256=[0-9a-f]{64}\z/', $signature)) {
        return false;
    }
    // Reject old and future timestamps, so a captured request cannot be replayed later.
    if (abs(($now ?? time()) - (int) $timestamp) > TOLERANCE_SECONDS) {
        return false;
    }
    // Sign the exact bytes you received: the timestamp, a dot, then the raw body.
    $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    return hash_equals($expected, $signature); // constant-time compare
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $secret = getenv('SWH_WEBHOOK_SECRET');
    $file   = $argv[1] ?? '';
    $body   = $file !== '' && is_file($file) ? file_get_contents($file) : false;
    if (!is_string($secret) || $secret === '' || !is_string($body)) {
        fwrite(STDERR, "usage: SWH_WEBHOOK_SECRET=... php verify.php BODY_FILE TIMESTAMP SIGNATURE\n");
        exit(2);
    }
    $now = getenv('SWH_NOW');
    if ($now !== false && !preg_match('/\A[0-9]{1,12}\z/', $now)) {
        fwrite(STDERR, "usage: SWH_NOW must be Unix seconds\n");
        exit(2);
    }
    $valid = swh_verify($body, $argv[2] ?? null, $argv[3] ?? null, $secret, $now === false ? null : (int) $now);
    fwrite(STDERR, $valid ? "valid\n" : "invalid\n");
    exit($valid ? 0 : 1);
}
