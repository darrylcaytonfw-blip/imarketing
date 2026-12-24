<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/server/core.php';
db(); echo "Database migrations are up to date.\n";
