<?php
declare(strict_types=1);

/**
 * Servicio de códigos de Aurora TV en PHP (hosting Apache/Plesk sin Node).
 * Mismas rutas que espera la app: /api/session y /api/session/{code}.
 * Las sesiones viven en data/codes, fuera del alcance web por .htaccess.
 */

const TTL = 900;                 // 15 minutos
const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const RATE_LIMIT = 30;           // códigos por IP
const RATE_WINDOW = 600;         // cada 10 minutos

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: content-type');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$root = dirname(__DIR__);
$dataDir = $root . '/data/codes';
$rateDir = $root . '/data/rate';
if (!is_dir($dataDir) && !@mkdir($dataDir, 0775, true) && !is_dir($dataDir)) {
    errorOut(500, 'No se pudo preparar el almacén de códigos.');
}
if (!is_dir($rateDir) && !@mkdir($rateDir, 0775, true) && !is_dir($rateDir)) {
    errorOut(500, 'No se pudo preparar el almacén de códigos.');
}

function respond(int $status, ?array $data = null): void {
    http_response_code($status);
    if ($data !== null) {
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

function errorOut(int $status, string $message): void {
    respond($status, ['error' => $message]);
}

function cleanString($value, int $max): string {
    return is_string($value) ? substr(trim($value), 0, $max) : '';
}

function readJsonBody(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw !== false ? $raw : '{}', true);
    return is_array($data) ? $data : [];
}

function gc(string $dir): void {
    foreach (glob($dir . '/*.json') ?: [] as $file) {
        if (@filemtime($file) < time() - TTL) {
            @unlink($file);
        }
    }
}

function clientIp(): string {
    $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    if ($forwarded !== '') {
        return trim(explode(',', $forwarded)[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function rateLimited(string $dir, string $ip): bool {
    $file = $dir . '/' . md5($ip) . '.json';
    $now = time();
    $state = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    if (!is_array($state) || $now - (int) ($state['start'] ?? 0) > RATE_WINDOW) {
        $state = ['start' => $now, 'count' => 1];
    } else {
        $state['count'] = (int) $state['count'] + 1;
    }
    @file_put_contents($file, json_encode($state), LOCK_EX);
    return $state['count'] > RATE_LIMIT;
}

function newCode(string $dir): string {
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= ALPHABET[random_int(0, strlen(ALPHABET) - 1)];
        }
        if (!is_file($dir . '/' . $code . '.json')) {
            return $code;
        }
    }
    errorOut(503, 'No se pudo generar un código.');
}

function baseUrl(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return ($https ? 'https' : 'http') . '://' . $host;
}

function validPlaylist(array $payload): ?array {
    $type = strtolower(cleanString($payload['type'] ?? '', 10));
    if ($type === 'm3u' || $type === 'url') {
        $url = cleanString($payload['url'] ?? '', 2000);
        if (!preg_match('#^https?://#i', $url)) {
            return null;
        }
        return ['type' => 'm3u', 'url' => $url, 'name' => cleanString($payload['name'] ?? '', 80)];
    }
    if ($type === 'xtream') {
        $host = cleanString($payload['host'] ?? '', 300);
        $username = cleanString($payload['username'] ?? '', 120);
        if ($host === '' || $username === '') {
            return null;
        }
        return [
            'type' => 'xtream',
            'host' => $host,
            'username' => $username,
            'password' => cleanString($payload['password'] ?? '', 120),
        ];
    }
    return null;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$rawCode = $_GET['code'] ?? '';
$code = is_string($rawCode) ? strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $rawCode)) : '';
gc($dataDir);

if ($method === 'POST' && $code === '') {
    $ip = clientIp();
    if (rateLimited($rateDir, $ip)) {
        errorOut(429, 'Demasiados códigos. Espera unos minutos.');
    }
    $new = newCode($dataDir);
    $session = [
        'code' => $new,
        'createdAt' => time(),
        'playlist' => null,
        'claimedAt' => null,
        'ip' => $ip,
    ];
    @file_put_contents($dataDir . '/' . $new . '.json', json_encode($session), LOCK_EX);
    respond(201, [
        'code' => $new,
        'expiresIn' => TTL,
        'uploadUrl' => baseUrl() . '/?code=' . $new,
    ]);
}

if ($code === '' || !preg_match('/^[A-Z0-9]{4,12}$/', $code)) {
    errorOut(404, 'Código caducado o inexistente');
}

$file = $dataDir . '/' . $code . '.json';
if (!is_file($file)) {
    errorOut(404, 'Código caducado o inexistente');
}
$session = json_decode((string) @file_get_contents($file), true);
if (!is_array($session) || time() - (int) ($session['createdAt'] ?? 0) > TTL) {
    @unlink($file);
    errorOut(404, 'Código caducado o inexistente');
}

if ($method === 'GET') {
    if (!empty($session['playlist'])) {
        if (empty($session['claimedAt'])) {
            $session['claimedAt'] = time();
            @file_put_contents($file, json_encode($session), LOCK_EX);
        }
        respond(200, ['status' => 'ready', 'playlist' => $session['playlist']]);
    }
    respond(200, [
        'status' => 'waiting',
        'expiresIn' => max(0, TTL - (time() - (int) $session['createdAt'])),
    ]);
}

if ($method === 'PUT') {
    if (!empty($session['playlist'])) {
        errorOut(409, 'Este código ya tiene una lista asignada.');
    }
    $playlist = validPlaylist(readJsonBody());
    if ($playlist === null) {
        errorOut(400, 'Datos de lista inválidos.');
    }
    $session['playlist'] = $playlist;
    $session['claimedAt'] = null;
    @file_put_contents($file, json_encode($session), LOCK_EX);
    respond(200, ['ok' => true, 'code' => $code]);
}

if ($method === 'DELETE') {
    @unlink($file);
    respond(204);
}

errorOut(405, 'Método no permitido');
