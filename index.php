<?php
// Safety net when the web server's root is this folder instead of /public
// (e.g. CloudPanel root directory not changed). Sends you to the app; the installer
// then explains how to point the root directory at /public, which is the secure setup.
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex');
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
header('Location: ' . $base . '/public/', true, 302);
exit;
