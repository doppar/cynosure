<?php

$file = getenv('CYNOSURE_WEBHOOK_LOG');
file_put_contents($file, file_get_contents('php://input'));
http_response_code($_SERVER['REQUEST_URI'] === '/ok' ? 204 : 500);
