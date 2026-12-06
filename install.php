<?php
// The installer lives in /public. This redirect helps if the web root is this folder.
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex');
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
header('Location: ' . $base . '/public/install.php', true, 302);
exit;
