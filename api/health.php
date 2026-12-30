<?php
declare(strict_types=1);

// Liveness endpoint: confirms PHP and the web server are responding.
// Database connectivity is checked by application requests, not by Railway's liveness probe.
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
http_response_code(200);
echo 'OK';
