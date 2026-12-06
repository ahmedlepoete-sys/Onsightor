<?php
// Collector endpoint for the browser tracker (s.js). Always answers quickly with 204.
declare(strict_types=1);
require __DIR__ . '/_boot.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Max-Age: 86400');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') { http_response_code(204); exit; }
if ($method !== 'POST') { http_response_code(405); exit; }
if (!is_installed()) { http_response_code(503); exit; }

$status = 'error';
try {
    $status = (new Collector())->handleBrowser(TrackRequest::fromGlobals());
} catch (Throwable $e) {
    app_log('collector: ' . $e->getMessage());
}
header('X-PA-Status: ' . $status);
http_response_code(204);
