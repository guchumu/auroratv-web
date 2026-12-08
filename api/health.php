<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-store');
http_response_code(200);
echo json_encode(['ok' => true, 'service' => 'aurora-codes-php']);
