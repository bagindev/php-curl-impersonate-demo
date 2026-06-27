<?php

/**
 * php-curl-impersonate-demo / scrape.php
 *
 * Demonstrates how to bypass Cloudflare WAF using curl-impersonate-chrome.
 *
 * WHY THIS WORKS
 * --------------
 * Standard PHP cURL sends a TLS ClientHello with a fingerprint that is
 * immediately identifiable as a non-browser client. Cloudflare's bot
 * detection (specifically JA3/JA3S fingerprinting) sees this signature
 * and returns HTTP 403 "Attention Required" — before the request even
 * reaches the origin server.
 *
 * curl-impersonate patches the TLS handshake (using BoringSSL + uTLS)
 * to EXACTLY replicate the TLS fingerprint of a real Chrome browser.
 * Cloudflare cannot distinguish it from a legitimate user → request passes.
 *
 * REQUIREMENTS
 * ------------
 * - curl-impersonate binary installed (see Dockerfile)
 * - Binary path: /usr/local/bin/curl_chrome116
 *
 * USAGE
 * -----
 *   php scrape.php
 *   php scrape.php --url="https://target-site.com/api/data" --format=json
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Configuration
// ---------------------------------------------------------------------------
$config = [
    // Path to the curl-impersonate binary (installed via Dockerfile)
    'binary'     => '/usr/local/bin/curl_chrome116',

    // Target URL to scrape (override via CLI argument --url=...)
    'target_url' => $_SERVER['argv'][1] ?? 'https://httpbin.org/headers',

    // Output format: 'raw' | 'json'
    'format'     => 'json',

    // Request timeout in seconds
    'timeout'    => 30,

    // Optional: Cookies file path (for authenticated sessions)
    'cookie_jar' => '/tmp/session_cookies.txt',
];

// Parse CLI arguments (e.g., --url=https://example.com --format=raw)
foreach (array_slice($_SERVER['argv'] ?? [], 1) as $arg) {
    if (preg_match('/^--(\w+)=(.+)$/', $arg, $m)) {
        $config[$m[1]] = $m[2];
    }
}

// ---------------------------------------------------------------------------
// Main Scrape Function
// ---------------------------------------------------------------------------

/**
 * Perform an HTTP GET request impersonating Chrome 116 browser TLS fingerprint.
 *
 * The key difference vs standard cURL:
 *   Standard cURL → TLS fingerprint = bot → Cloudflare blocks (HTTP 403)
 *   curl_chrome116 → TLS fingerprint = Chrome 116 → Cloudflare allows
 *
 * @param  string  $url       Target URL
 * @param  array   $config    Configuration array
 * @return array{status: int, headers: string, body: string, duration_ms: float}
 */
function scrapeWithImpersonate(string $url, array $config): array
{
    echo "[INFO] Starting request to: {$url}\n";
    echo "[INFO] Using binary: {$config['binary']}\n\n";

    // Build the curl-impersonate command.
    // We use shell_exec to invoke the binary directly.
    // The --silent flag suppresses progress output; -w captures metadata.
    $command = implode(' ', [
        escapeshellcmd($config['binary']),

        // Output body to stdout
        '--silent',

        // Include response headers in output (separated by \r\n\r\n)
        '--include',

        // Follow redirects (up to 5)
        '--location',
        '--max-redirs 5',

        // Timeout
        '--max-time ' . (int) $config['timeout'],

        // Cookie handling (for stateful sessions)
        '--cookie-jar ' . escapeshellarg($config['cookie_jar']),
        '--cookie '     . escapeshellarg($config['cookie_jar']),

        // Write HTTP status code to stderr-equivalent variable
        '--write-out "\n##STATUS:%{http_code}##DURATION:%{time_total}##"',

        // Target URL
        escapeshellarg($url),
    ]);

    $startTime = microtime(true);
    $rawOutput = shell_exec($command . ' 2>&1');
    $duration  = round((microtime(true) - $startTime) * 1000, 2);

    if ($rawOutput === null) {
        throw new \RuntimeException(
            "curl-impersonate binary not found or failed to execute.\n" .
            "Binary path: {$config['binary']}\n" .
            "Install it via the provided Dockerfile."
        );
    }

    // --- Parse metadata footer injected by --write-out ----------------------
    $httpStatus   = 0;
    $timeTotalStr = '0';

    if (preg_match('/##STATUS:(\d+)##DURATION:([\d.]+)##/', $rawOutput, $m)) {
        $httpStatus   = (int)   $m[1];
        $timeTotalStr = (float) $m[2];
        // Remove the metadata footer from raw output
        $rawOutput = trim(preg_replace('/\n##STATUS:\d+##DURATION:[\d.]+##/', '', $rawOutput));
    }

    // --- Split headers and body (separated by \r\n\r\n) ---------------------
    $parts   = explode("\r\n\r\n", $rawOutput, 2);
    $headers = $parts[0] ?? '';
    $body    = $parts[1] ?? $rawOutput;

    return [
        'status'      => $httpStatus,
        'headers'     => $headers,
        'body'        => $body,
        'duration_ms' => $duration,
    ];
}

// ---------------------------------------------------------------------------
// Execute
// ---------------------------------------------------------------------------

try {
    $result = scrapeWithImpersonate($config['target_url'], $config);

    // --- Status report -------------------------------------------------------
    $statusIcon = $result['status'] >= 200 && $result['status'] < 300 ? '✅' : '❌';
    echo "{$statusIcon} HTTP Status : {$result['status']}\n";
    echo "⏱  Duration   : {$result['duration_ms']} ms\n\n";

    // --- Output body ---------------------------------------------------------
    if ($config['format'] === 'json') {
        $decoded = json_decode($result['body'], true);
        if (json_last_error() === JSON_ERROR_NONE) {
            echo "📦 Response Body (JSON):\n";
            echo json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        } else {
            echo "📦 Response Body (raw — not valid JSON):\n";
            echo $result['body'] . "\n";
        }
    } else {
        echo "📦 Response Body:\n";
        echo $result['body'] . "\n";
    }

    // --- Headers (optional debug) --------------------------------------------
    if (getenv('DEBUG')) {
        echo "\n📋 Response Headers:\n{$result['headers']}\n";
    }

    exit($result['status'] >= 200 && $result['status'] < 300 ? 0 : 1);

} catch (\RuntimeException $e) {
    echo "❌ ERROR: {$e->getMessage()}\n";
    exit(1);
}
