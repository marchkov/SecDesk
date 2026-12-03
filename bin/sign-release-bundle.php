<?php

declare(strict_types=1);

/**
 * Build and sign a SecDesk update bundle.
 *
 * Private key sources (never commit private keys):
 *   SECDESK_RELEASE_PRIVATE_KEY_FILE=/secure/path/ed25519.sk   (64-byte raw or base64)
 *   SECDESK_RELEASE_PRIVATE_KEY_B64=...                        (base64 secret key)
 *
 * Usage:
 *   php bin/sign-release-bundle.php [version] [channel] [output-dir]
 */

use SecDesk\Update\ReleaseBundleBuilder;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$version = $argv[1] ?? null;
if (!is_string($version) || $version === '') {
    $example = require $root . '/config/config.example.php';
    $version = is_array($example) ? (string) ($example['app']['version'] ?? '') : '';
}
$channel = $argv[2] ?? 'alpha';
$output = $argv[3] ?? ($root . '/dist');

$keyFile = getenv('SECDESK_RELEASE_PRIVATE_KEY_FILE');
$keyB64 = getenv('SECDESK_RELEASE_PRIVATE_KEY_B64');
$secret = null;
if (is_string($keyFile) && $keyFile !== '' && is_readable($keyFile)) {
    $raw = file_get_contents($keyFile);
    if (is_string($raw)) {
        $raw = trim($raw);
        $secret = strlen($raw) === \SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
            ? $raw
            : base64_decode($raw, true);
    }
} elseif (is_string($keyB64) && $keyB64 !== '') {
    $secret = base64_decode($keyB64, true);
}

if (!is_string($secret) || strlen($secret) !== \SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    fwrite(STDERR, "Provide SECDESK_RELEASE_PRIVATE_KEY_FILE or SECDESK_RELEASE_PRIVATE_KEY_B64.\n");
    exit(1);
}

try {
    $result = (new ReleaseBundleBuilder())->buildSigned($root, $version, $channel, $output, $secret);
    fwrite(STDOUT, json_encode([
        'zip' => $result['zip'],
        'sha256' => $result['sha256'],
        'manifest' => $result['manifest'],
        'signature' => $result['signature'],
        'public_key_b64' => $result['public_key_b64'],
        'note' => 'Install public_key_b64 into config/keys/secdesk-release.pub on each host. Never distribute the private key.',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
