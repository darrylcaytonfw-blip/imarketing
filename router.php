<?php
// Development server only. Apache uses .htaccess.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('~^/public/[a-zA-Z0-9_.-]+\.(?:js|css|svg|png|jpg|ico)$~', $path) && is_file(__DIR__ . $path)) return false;
require __DIR__ . '/index.php';
