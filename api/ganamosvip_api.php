<?php
/**
 * Adaptador acotado para la Bot API de GanamosVIP.
 * Solo usa HTTPS validado y el host indicado por la pantalla de tokens.
 * No intenta sortear WAF, desafíos, autenticación ni límites de tasa.
 */
declare(strict_types=1);

const GANAMOSVIP_API_BASE = 'https://ganamosvip-api.net';

final class GanamosVipApiException extends RuntimeException {}

function ganamosvip_master_key(): string
{
    // Separa el cifrado de credenciales de cliente de las claves de sesión/JWT.
    // No usar una constante incluida en el repo ni fallar hacia un secreto débil.
    $master = cfg('CRM_SECRET_ENCRYPTION_KEY');
    if ($master === '') {
        throw new GanamosVipApiException('Falta configurar CRM_SECRET_ENCRYPTION_KEY para proteger las credenciales VIP.');
    }
    if (strlen($master) < 32) {
        throw new GanamosVipApiException('CRM_SECRET_ENCRYPTION_KEY debe tener al menos 32 caracteres aleatorios.');
    }
    return $master;
}

function ganamosvip_secret_encrypt(string $plain, int $tenantId, string $purpose): string
{
    if ($tenantId <= 0 || !preg_match('/^[a-z_]{2,32}$/', $purpose)) {
        throw new GanamosVipApiException('Contexto de secreto VIP inválido.');
    }
    $master = ganamosvip_master_key();
    $key = hash('sha256', "goldpaw:ganamosvip:v1\0" . $master, true);
    $iv = random_bytes(12);
    $tag = '';
    $aad = 'ganamosvip:v1:tenant:' . $tenantId . ':purpose:' . $purpose;
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    if (!is_string($cipher) || $cipher === '') {
        throw new GanamosVipApiException('No se pudieron proteger los secretos VIP.');
    }
    return 'v1:' . base64_encode($iv . $tag . $cipher);
}

function ganamosvip_secret_decrypt(string $stored, int $tenantId, string $purpose): string
{
    if ($tenantId <= 0 || !preg_match('/^[a-z_]{2,32}$/', $purpose)) {
        throw new GanamosVipApiException('Contexto de secreto VIP inválido.');
    }
    if (!str_starts_with($stored, 'v1:')) {
        throw new GanamosVipApiException('El secreto VIP requiere volver a guardarse.');
    }
    $master = ganamosvip_master_key();
    $raw = base64_decode(substr($stored, 3), true);
    if (!is_string($raw) || strlen($raw) < 29) {
        throw new GanamosVipApiException('El secreto VIP guardado no es válido.');
    }
    $key = hash('sha256', "goldpaw:ganamosvip:v1\0" . $master, true);
    $aad = 'ganamosvip:v1:tenant:' . $tenantId . ':purpose:' . $purpose;
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
        substr($raw, 0, 12), substr($raw, 12, 16), $aad);
    if (!is_string($plain)) {
        throw new GanamosVipApiException('No se pudieron descifrar los secretos VIP; revisar la clave maestra.');
    }
    return $plain;
}

/** Request HTTPS fijo al host emitido por el panel de tokens. */
function ganamosvip_http(string $method, string $path, ?array $payload = null,
    string $apiKey = '', string $sessionCookie = ''): array
{
    if (!preg_match('~^/api/[A-Za-z0-9_/-]+$~', $path) || strpos($path, '..') !== false) {
        throw new GanamosVipApiException('Ruta VIP inválida.');
    }
    if (!function_exists('curl_init')) {
        throw new GanamosVipApiException('El servidor PHP no tiene cURL habilitado.');
    }

    $headers = ['Accept: application/json', 'Accept-Language: es'];
    if ($payload !== null) { $headers[] = 'Content-Type: application/json'; }
    if ($apiKey !== '') { $headers[] = 'X-API-KEY: ' . $apiKey; }
    if ($sessionCookie !== '') { $headers[] = 'Cookie: session=' . $sessionCookie; }
    if ($path === '/api/user/login') { $headers[] = 'Referer: https://www.ganamos.net/home'; }

    $responseHeaders = [];
    $ch = curl_init(GANAMOSVIP_API_BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
            $n = strlen($line);
            if (stripos($line, 'Set-Cookie:') === 0) { $responseHeaders[] = trim(substr($line, 11)); }
            return $n;
        },
    ]);
    if ($payload !== null) {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) { curl_close($ch); throw new GanamosVipApiException('No se pudo preparar la solicitud VIP.'); }
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
    }
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    if (!is_string($body)) {
        throw new GanamosVipApiException($curlError !== '' ? 'No se pudo conectar con la API VIP.' : 'Respuesta VIP vacía.');
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new GanamosVipApiException('La API VIP respondió con un formato inesperado (HTTP ' . $status . ').');
    }
    if ($status < 200 || $status >= 300) {
        $code = (string)($data['error'] ?? $data['error_message'] ?? '');
        // Solo códigos previstos; no registrar ni devolver cuerpos que podrían
        // contener datos de cuenta, cookies u otros valores internos.
        $permitidos = ['invalid_credentials','agent_not_found','agent_inactive','player_not_in_agent','forbidden','username_exists'];
        throw new GanamosVipApiException('API VIP HTTP ' . $status . ($code !== '' && in_array($code, $permitidos, true) ? ' (' . $code . ')' : ''));
    }
    return ['status' => $status, 'data' => $data, 'set_cookies' => $responseHeaders];
}

/** Verifica la cuenta agente y abre una sesión API estándar; no crea jugadores. */
function ganamosvip_verificar_agente(string $usuario, string $password): array
{
    $v = ganamosvip_http('POST', '/api/agent/verify-credentials', [
        'casino_id' => 'ganamos', 'login' => $usuario, 'password' => $password,
    ]);
    $agentId = (int)($v['data']['agent_id'] ?? $v['data']['agente_id'] ?? 0);
    $verified = !empty($v['data']['verified']) || !empty($v['data']['verificado']);
    if (!$verified || $agentId <= 0) {
        throw new GanamosVipApiException('GanamosVIP no confirmó la cuenta agente.');
    }

    $login = ganamosvip_http('POST', '/api/user/login', [
        'agent_id' => $agentId, 'username' => $usuario, 'password' => $password,
    ]);
    if ((int)($login['data']['status'] ?? -1) !== 0) {
        throw new GanamosVipApiException('La cuenta se verificó, pero la API no abrió una sesión de agente.');
    }
    $cookie = '';
    foreach ($login['set_cookies'] as $setCookie) {
        if (preg_match('/(?:^|;\s*)session=([^;\s]+)/i', $setCookie, $m)) { $cookie = $m[1]; break; }
    }
    if ($cookie === '') {
        throw new GanamosVipApiException('La API confirmó el login pero no entregó la cookie de sesión documentada.');
    }
    return ['agent_id' => $agentId, 'session' => $cookie];
}

/** Primera acción protegida de solo lectura: consulta el saldo de un ID conocido. */
function ganamosvip_saldo(int $playerId, string $apiKey, string $sessionCookie): array
{
    if ($playerId <= 0) { throw new GanamosVipApiException('ID de jugador inválido.'); }
    return ganamosvip_http('GET', '/api/fichas/saldo/' . $playerId, null, $apiKey, $sessionCookie)['data'];
}

function ganamosvip_historial(int $playerId, string $apiKey, string $sessionCookie): array
{
    if ($playerId <= 0) { throw new GanamosVipApiException('ID de jugador inválido.'); }
    return ganamosvip_http('GET', '/api/fichas/historial/' . $playerId, null, $apiKey, $sessionCookie)['data'];
}

/** Operación financiera documentada; exige referencia/motivo único del CRM. */
function ganamosvip_operar_fichas(string $tipo, int $playerId, float $amount, string $reference,
    string $apiKey, string $sessionCookie): array
{
    if ($playerId <= 0 || !in_array($tipo, ['deposito', 'retiro'], true) || !is_finite($amount) || $amount <= 0) {
        throw new GanamosVipApiException('Datos inválidos para la operación VIP.');
    }
    if (!preg_match('/^[A-Za-z0-9._:-]{12,100}$/', $reference)) {
        throw new GanamosVipApiException('La referencia de operación no es válida.');
    }
    if ($tipo === 'deposito') {
        $path = '/api/fichas/cargar';
        $payload = ['usuario_id' => (string)$playerId, 'monto' => $amount,
            'referencia' => $reference, 'origen' => 'crm'];
    } else {
        $path = '/api/fichas/retirar';
        $payload = ['usuario_id' => (string)$playerId, 'monto' => $amount,
            'motivo' => $reference];
    }
    $data = ganamosvip_http('POST', $path, $payload, $apiKey, $sessionCookie)['data'];
    if (strtolower((string)($data['status'] ?? '')) !== 'success') {
        throw new GanamosVipApiException('GanamosVIP no confirmó el resultado. Revisá el historial antes de reintentar.');
    }
    return $data;
}

/** Registro oficial: inserta un único jugador y requiere sesión agente + API key. */
function ganamosvip_registrar_jugador(int $agentId, string $username, string $password,
    string $apiKey, string $sessionCookie): array
{
    if ($agentId <= 0 || $username === '' || $password === '') {
        throw new GanamosVipApiException('Faltan datos para registrar el jugador VIP.');
    }
    return ganamosvip_http('POST', '/api/player/register', [
        'agent_id' => $agentId, 'player_username' => $username, 'password' => $password,
    ], $apiKey, $sessionCookie)['data'];
}
