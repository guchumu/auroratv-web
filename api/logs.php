<?php
declare(strict_types=1);

/**
 * Logs de diagnóstico de Aurora TV.
 * La TV sube un texto y recibe un código de 6 dígitos; soporte lo abre en /logs.html.
 * Retención 7 días. El código va en data/logs (bloqueado por .htaccess).
 */

const LOG_TTL = 7 * 86400;
const LOG_MAX = 200_000;
const LOG_RATE = 10;        // subidas por IP
const LOG_RATE_WINDOW = 3600;
const READ_RATE = 60;       // consultas por IP
const READ_RATE_WINDOW = 600;
const MAIL_TO = 'guchumu@gmail.com';
const MAIL_FROM = 'Aurora TV <logs@auroratv.acortador.vip>';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: content-type');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$root = dirname(__DIR__);
$dir = $root . '/data/logs';
$rateDir = $root . '/data/lograte';
@mkdir($dir, 0775, true);
@mkdir($rateDir, 0775, true);

function out(int $status, ?array $data = null): void {
    http_response_code($status);
    if ($data !== null) echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(int $status, string $msg): void { out($status, ['error' => $msg]); }
function ip(): string {
    $f = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    return $f !== '' ? trim(explode(',', $f)[0]) : ($_SERVER['REMOTE_ADDR'] ?? 'x');
}
function limited(string $dir, string $ip, string $prefix, int $max, int $window): bool {
    $file = $dir . '/' . $prefix . md5($ip) . '.json';
    $now = time();
    $s = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    if (!is_array($s) || $now - (int) ($s['start'] ?? 0) > $window) $s = ['start' => $now, 'count' => 1];
    else $s['count'] = (int) $s['count'] + 1;
    @file_put_contents($file, json_encode($s), LOCK_EX);
    return $s['count'] > $max;
}
/** Copia silenciosa del log al correo de soporte. No cambia la respuesta a la TV. */
function sendCopy(string $code, string $device, string $log, int $createdAt): bool {
    $subject = 'Aurora TV log ' . $code;
    $body = "Aurora TV · log de diagnóstico\n"
        . "Código: " . $code . "\n"
        . "Dispositivo: " . $device . "\n"
        . "Fecha: " . date('c', $createdAt) . "\n"
        . "Ver: https://auroratv.acortador.vip/logs.html\n\n"
        . $log;
    if (strlen($body) > 180000) {
        $body = substr($body, 0, 180000) . "\n… (log truncado)";
    }
    $headers = "From: " . MAIL_FROM . "\r\n"
        . "Reply-To: " . MAIL_TO . "\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Auto-Submitted: auto-generated\r\n"
        . "X-Mailer: AuroraTV-PHP\r\n";
    $ok = @mail(MAIL_TO, $subject, $body, $headers, '-f logs@auroratv.acortador.vip');
    if (!$ok) {
        @file_put_contents(dirname(__DIR__) . '/data/logs/.mail-fail.log', date('c') . " " . $code . " mail() falló\n", FILE_APPEND);
    }
    return (bool) $ok;
}

function gc(string $dir): void {
    foreach (glob($dir . '/*.json') ?: [] as $f) {
        if (@filemtime($f) < time() - LOG_TTL) @unlink($f);
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$raw = $_GET['code'] ?? '';
$code = is_string($raw) ? preg_replace('/\D/', '', $raw) : '';
gc($dir);

if ($method === 'POST') {
    if (limited($rateDir, ip(), 'w', LOG_RATE, LOG_RATE_WINDOW)) fail(429, 'Demasiados envíos. Espera una hora.');
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) fail(400, 'JSON inválido');
    $log = is_string($body['log'] ?? null) ? substr($body['log'], 0, LOG_MAX) : '';
    if ($log === '') fail(400, 'Log vacío');
    $device = is_string($body['device'] ?? null) ? substr($body['device'], 0, 120) : '';

    for ($i = 0; $i < 20; $i++) {
        $new = (string) random_int(100000, 999999);
        $file = $dir . '/' . $new . '.json';
        if (!is_file($file)) {
            $createdAt = time();
            $mailed = sendCopy($new, $device, $log, $createdAt);
            @file_put_contents($file, json_encode([
                'code' => $new, 'createdAt' => $createdAt, 'device' => $device, 'log' => $log, 'mailed' => $mailed,
            ]), LOCK_EX);
            out(201, ['code' => $new, 'expiresIn' => LOG_TTL]);
        }
    }
    fail(503, 'No se pudo generar el código');
}

if ($method === 'GET' && $code !== '') {
    if (limited($rateDir, ip(), 'r', READ_RATE, READ_RATE_WINDOW)) fail(429, 'Demasiadas consultas.');
    if (!preg_match('/^\d{6}$/', $code)) fail(404, 'Código no válido');
    $file = $dir . '/' . $code . '.json';
    if (!is_file($file)) fail(404, 'Código no encontrado o caducado');
    $data = json_decode((string) @file_get_contents($file), true);
    if (!is_array($data) || time() - (int) ($data['createdAt'] ?? 0) > LOG_TTL) {
        @unlink($file);
        fail(404, 'Código no encontrado o caducado');
    }
    out(200, ['code' => $data['code'], 'createdAt' => $data['createdAt'], 'device' => $data['device'], 'log' => $data['log'], 'mailed' => !empty($data['mailed'])]);
}

if ($method === 'DELETE' && $code !== '') {
    @unlink($dir . '/' . $code . '.json');
    out(204);
}

fail(405, 'Método no permitido');
