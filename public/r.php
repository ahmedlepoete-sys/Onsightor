<?php
// Session recordings are part of Onsightor Premium. The tracker asks this address whether to
// record; the free edition always answers "no", so nothing is recorded or stored.
header('Access-Control-Allow-Origin: *');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { http_response_code(204); exit; }
header('Content-Type: application/json');
header('Cache-Control: public, max-age=86400');
echo '{"on":0}';
