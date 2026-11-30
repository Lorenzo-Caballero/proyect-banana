<?php
/**
 * crm_login.php — login de operador para crm.html (ver api/crm_auth.php).
 *
 * POST { accion:"login",  usuario, password }  -> { ok, csrf, operador }
 * POST { accion:"logout" }                     -> { ok:true }
 *
 * Rate limit propio (crm_login_limite), separado de crm_rate_limite() de
 * crm_lib.php: un login fallido no debe compartir cupo con "cancelar retiro"
 * ni ningún otro botón del CRM, y viceversa (ver el comentario en crm_lib.php
 * que reserva este nombre).
 */

declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/db.php';
require __DIR__ . '/crm_auth.php';

header('Content-Type: application/json; charset=utf-8');

/**
 * 50 intentos cada 15 minutos por combinación IP+usuario. Este margen evita
 * bloquear a un operador por errores normales al iniciar sesión, y conserva
 * un límite básico frente a intentos automatizados de adivinar una clave.
 */
function crm_login_limite(string $clave, int $max, int $ventanaSeg): bool
{
    $f = sys_get_temp_dir() . '/crm_login_rl_' . md5($clave);
    $ahora = time();
    $hits = [];
    if (is_file($f)) {
        foreach (explode(',', (string) @file_get_contents($f)) as $t) {
            if ($t !== '' && (int) $t > $ahora - $ventanaSeg) {
                $hits[] = (int) $t;
            }
        }
    }
    if (count($hits) >= $max) {
        return false;
    }
    $hits[] = $ahora;
    @file_put_contents($f, implode(',', $hits), LOCK_EX);
    return true;
}

$in     = json_decode(file_get_contents('php://input'), true);
$in     = is_array($in) ? $in : [];
$accion = (string) ($in['accion'] ?? '');

if ($accion === 'logout') {
    operador_logout();
    echo json_encode(['ok' => true]);
    exit;
}

if ($accion === 'login') {
    $usuario = trim((string) ($in['usuario'] ?? ''));
    /* ip_cliente(): detrás de Cloudflare REMOTE_ADDR es el edge, así que el
       registro de accesos decía que todos los operadores entran desde la misma
       IP -- y cualquier límite por IP los contaba como uno solo. */
    require_once __DIR__ . '/ip_cliente.php';
    $ip      = ip_cliente() ?: '0.0.0.0';

    if (!crm_login_limite('login_' . $ip . '_' . strtolower($usuario), 50, 900)) {
        http_response_code(429);
        echo json_encode(['ok' => false, 'error' => 'Se alcanzó el límite de intentos. Probá más tarde.']);
        exit;
    }

    if (operador_login($pdo, $usuario, (string) ($in['password'] ?? ''))) {
        // No corta el login (a diferencia de exigir_saldo_plataforma()): solo
        // informa al frontend para que muestre la pantalla de bloqueo directo,
        // sin el parpadeo de "carga el shell y al segundo se bloquea".
        $sinSaldo = false;
        try {
            $ctl = new PDO(
                'mysql:host=' . cfg('DB_HOST', 'localhost') . ';dbname=' . cfg('CONTROL_DB_NAME', 'goldpaw_control') . ';charset=utf8mb4',
                cfg('DB_USER'), cfg('DB_PASS'),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $st = $ctl->prepare("SELECT suscripcion_estado, COALESCE(suscripcion_exenta,0) AS suscripcion_exenta FROM clientes WHERE db_nombre = ? AND estado = 'activo' LIMIT 1");
            $st->execute([$GLOBALS['TENANT_DB'] ?? '']);
            $suscripcion = $st->fetch(PDO::FETCH_ASSOC);
            $sinSaldo = empty($suscripcion['suscripcion_exenta']) && ($suscripcion['suscripcion_estado'] ?? '') === 'sin_saldo';
        } catch (Throwable $e) {
            error_log('crm_login: no se pudo consultar goldpaw_control: ' . $e->getMessage());
        }

        echo json_encode(['ok' => true, 'csrf' => csrf_token(),
                          'operador' => operador_actual(), 'rol' => operador_rol(),
                          'sin_saldo' => $sinSaldo]);
        exit;
    }

    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Usuario o contraseña incorrectos']);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => 'acción desconocida']);
