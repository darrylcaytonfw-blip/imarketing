<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/server/core.php';
try { db(); bootstrap_admin(); echo "Admin created securely. Remove bootstrap environment variables before starting the server.\n"; }
catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
