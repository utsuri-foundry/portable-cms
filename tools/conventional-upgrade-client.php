<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\HostIo;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/engine/src/cms/conventional/host-io.php';
$options = getopt('', ['endpoint:', 'token-file:', 'help']);
if (isset($options['help'])) {
    fwrite(STDOUT, "Usage: php tools/conventional-upgrade-client.php --endpoint=https://cms.example.test/upgrade.php --token-file=/private/upgrade-token\n");
    exit(0);
}
try {
    $endpoint = is_string($options['endpoint'] ?? null) ? $options['endpoint'] : '';
    $parts = parse_url($endpoint);
    if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
        throw new RuntimeException('Upgrade endpoint must use HTTPS without credentials');
    }
    $path = is_string($options['token-file'] ?? null) ? realpath($options['token-file']) : false;
    $permissions = $path !== false ? HostIo::attempt(fn() => fileperms($path))->value : false;
    if ($path === false || !is_file($path) || !is_int($permissions) || ($permissions & 0o077) !== 0) {
        throw new RuntimeException('An owner-only token file is required');
    }
    $token = trim((string) HostIo::attempt(fn() => file_get_contents($path, false, null, 0, 67))->value);
    if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
        throw new RuntimeException('Upgrade token is invalid');
    }
    $context = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\nX-CMS-Upgrade-Token: " . $token, 'content' => '', 'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 300], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $headers = [];
    $body = HostIo::attempt(static function () use ($endpoint, $context, &$headers) {
        $http_response_header = [];
        $body = file_get_contents($endpoint, false, $context, 0, 4_194_305);
        $headers = $http_response_header;
        return $body;
    })->value;
    $status = isset($headers[0]) && preg_match('/\s(\d{3})\s/', $headers[0], $matches) === 1 ? (int) $matches[1] : 0;
    if ($status === 500 && is_string($body) && strlen($body) <= 4_194_304) {
        // The endpoint's refusal: its code, the step and cause of a refused apply, and the reference it logged.
        $refusal = json_decode($body, true, 64);
        if (is_array($refusal) && is_string($refusal['error'] ?? null)) {
            $failure = is_array($refusal['failure'] ?? null) ? $refusal['failure'] : [];
            fwrite(STDERR, sprintf("Upgrade refused: %s%s (reference %s)\n", $refusal['error'], is_string($failure['step'] ?? null) ? ' at step ' . $failure['step'] : '', is_string($refusal['reference'] ?? null) ? $refusal['reference'] : 'none'));
            if (is_string($refusal['next'] ?? null)) {
                fwrite(STDERR, sprintf("The CMS stays closed: open a gate for %s and repeat it until it completes\n", $refusal['next']));
            }
            if ($failure !== []) {
                fwrite(STDERR, json_encode($failure, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            }
        }
    }
    if (!is_string($body) || strlen($body) > 4_194_304 || !in_array($status, [200, 202, 422], true)) {
        throw new RuntimeException('Upgrade endpoint failed; inspect the private journal and recover before retrying');
    }
    $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($decoded) || isset($decoded['error'])) {
        throw new RuntimeException('Upgrade response is invalid');
    }
    fwrite(STDOUT, json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    if ($status === 202) {
        fwrite(STDERR, "Not finished yet: repeat the same request; the gate stays open until the operation completes\n");
    }
    exit($status === 422 || $status === 202 ? 2 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
} finally {
    $token = '';
}
