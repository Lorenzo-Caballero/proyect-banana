<?php
/**
 * crm_integracion.php — Las credenciales del panel de agentes de ganamos,
 *                       cargadas POR EL CLIENTE desde su propio CRM.
 *
 * POR QUE EXISTE (15/09/2026). Estas credenciales las cargaba el DUEÑO de la
 * plataforma en su panel de administración, lo que estaba mal dos veces:
 *   - de seguridad: el cliente le dictaba su usuario y contraseña del panel
 *     de ganamos a otra persona para que la tipee por él;
 *   - de flujo: si el dueño no las cargaba, el cliente quedaba con altas y
 *     cargas muertas sin saber por qué — el aviso "Integrá tu panel de
 *     ganamos" del CRM ahora se lo dice a quien puede resolverlo.
 *
 * A DONDE ESCRIBE. goldpaw_control.clientes.agente_usuario/agente_password —
 * el MISMO lugar de siempre: provisionar.php (pasada 2, corre cada minuto)
 * las lee de ahí y levanta el bot del cliente solo; si ya había un bot con
 * credenciales viejas, lo recrea con las nuevas. Acá no se toca Docker ni
 * nada: se guarda y el resto se engancha.
 *
 * La contraseña va EN CLARO en la base de control, igual que siempre: el bot
 * la necesita en claro para tipearla en el login del panel de ganamos (es un
 * login de un sitio de terceros, no un hash nuestro). Lo que SÍ: nunca se
 * devuelve por la API — solo el usuario y el booleano "cargada".
 *
 * PERMISOS PARTIDOS A PROPÓSITO (15/09/2026): el ESTADO lo lee cualquier
 * operador — es lo que alimenta el aviso «Integrá tu panel de ganamos» del
 * CRM, y con exigir_admin un agente logueado recibía 403 y el aviso
 * PRIORITARIO desaparecía en silencio (se vio en producción: solo quedaba el
 * de la cuenta de cobro, que sí es legible por operador). GUARDAR sigue
 * siendo solo admin: son las llaves de la caja del cliente.
 *
 * GET  ?accion=estado         -> { ok, usuario, cargada, usuarios }
 * POST { accion:"guardar", usuario, password }        (solo admin)
 *        password vacío con credenciales ya cargadas = "no la cambies"
 *        (mismo contrato que el resto de los secretos del CRM).
 */

declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/db.php';
require __DIR__ . '/crm_auth.php';

header('Content-Type: application/json; charset=utf-8');

$operador = exigir_operador();
$body = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    // La consulta VIP es de solo lectura y sirve al cajero; guardar secretos y
    // validar el agente continúan reservados al administrador del CRM.
    if (!in_array((string)($body['accion'] ?? ''), ['consultar_jugador_vip', 'crear_jugador_vip', 'operar_fichas_vip'], true)) {
        $operador = exigir_admin();
    }
}

function salir($data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Mismo camino al control que crm_cobro.php: la fila del cliente se resuelve
// por TENANT_DB (que ya decidió db.php por dominio+slug), NUNCA por un
// parámetro del request.
try {
    $ctl = new PDO(
        'mysql:host=' . cfg('DB_HOST', 'localhost') . ';dbname=' . cfg('CONTROL_DB_NAME', 'goldpaw_control') . ';charset=utf8mb4',
        cfg('DB_USER'), cfg('DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $e) {
    error_log('crm_integracion: sin control: ' . $e->getMessage());
    salir(['ok' => false, 'error' => 'No se pudo conectar a la base de control'], 500);
}

$tienePlataforma = true;
try { $ctl->query('SELECT plataforma_juego FROM clientes LIMIT 0'); }
catch (Throwable $e) { $tienePlataforma = false; }
$selectPlataforma = $tienePlataforma ? 'plataforma_juego' : "'ganamos_online' AS plataforma_juego";
$tieneVipCols = true;
try { $ctl->query('SELECT agente_api_key_enc, agente_api_password_enc, agente_api_session_enc, agente_api_agent_id, agente_api_verificado_en FROM clientes LIMIT 0'); }
catch (Throwable $e) { $tieneVipCols = false; }
$selectVip = $tieneVipCols
    ? ',agente_api_key_enc,agente_api_password_enc,agente_api_session_enc,agente_api_agent_id,agente_api_verificado_en'
    : ',NULL AS agente_api_key_enc,NULL AS agente_api_password_enc,NULL AS agente_api_session_enc,NULL AS agente_api_agent_id,NULL AS agente_api_verificado_en';
$st = $ctl->prepare("SELECT id, agente_usuario, agente_password, $selectPlataforma $selectVip
                       FROM clientes WHERE db_nombre = ? AND estado = 'activo' LIMIT 1");
$st->execute([(string)($GLOBALS['TENANT_DB'] ?? '')]);
$cliente = $st->fetch();
if (!$cliente) { salir(['ok' => false, 'error' => 'cliente no resuelto'], 500); }
$plataforma = (string)($cliente['plataforma_juego'] ?? 'ganamos_online');
$vipSecretStoreReady = strlen(cfg('CRM_SECRET_ENCRYPTION_KEY')) >= 32;

$cargada = trim((string)($cliente['agente_usuario'] ?? '')) !== ''
        && ($plataforma === 'ganamos_vip'
            ? trim((string)($cliente['agente_api_password_enc'] ?? '')) !== ''
            : trim((string)($cliente['agente_password'] ?? '')) !== '');
$vipKeyCargada = trim((string)($cliente['agente_api_key_enc'] ?? '')) !== '';
$vipVerificado = (int)($cliente['agente_api_agent_id'] ?? 0) > 0
              && trim((string)($cliente['agente_api_session_enc'] ?? '')) !== '';
$cuentaCompartida = false;
if (trim((string)($cliente['agente_usuario'] ?? '')) !== '') {
    try {
        $dupActual = $ctl->prepare(
            "SELECT 1 FROM clientes
              WHERE estado='activo' AND id<>?
                AND LOWER(TRIM(COALESCE(agente_usuario,'')))=LOWER(TRIM(?))
                " . ($tienePlataforma ? 'AND plataforma_juego=?' : '') . "
              LIMIT 1"
        );
        $paramsDup = [(int)$cliente['id'], (string)$cliente['agente_usuario']];
        if ($tienePlataforma) { $paramsDup[] = $plataforma; }
        $dupActual->execute($paramsDup);
        $cuentaCompartida = $dupActual->fetchColumn() !== false;
    } catch (Throwable $e) {
        error_log('crm_integracion: no pude comprobar credenciales compartidas: ' . $e->getMessage());
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['accion'] ?? '') === 'estado') {
    /* Cuántos jugadores ya espejó el sync en la base de ESTE cliente ($pdo,
       la tenant que resolvió db.php). Es lo que le permite al CRM distinguir
       "recién integrado, el bot todavía está trayendo los datos" (cargada +
       0 usuarios -> cartel con spinner) de "andando" — la primera pasada del
       espejo tarda unos minutos y sin esto parecía que no había funcionado. */
    $usuarios = 0;
    try {
        $usuarios = (int)$GLOBALS['pdo']->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
    } catch (Throwable $e) { /* tabla aún sin crear: 0, que es la verdad */ }
    salir([
        'ok'       => true,
        'usuario'  => (string)($cliente['agente_usuario'] ?? ''),
        'plataforma_juego' => $plataforma,
        'integracion_disponible' => $plataforma === 'ganamos_online',
        'host_api' => $plataforma === 'ganamos_vip' ? 'ganamosvip-api.net' : null,
        'vip_key_cargada' => $plataforma === 'ganamos_vip' && $vipKeyCargada,
        'vip_secret_store_ready' => $plataforma === 'ganamos_vip' && $vipSecretStoreReady,
        'vip_verificado' => $plataforma === 'ganamos_vip' && $vipVerificado,
        'vip_verificado_en' => $plataforma === 'ganamos_vip' ? ($cliente['agente_api_verificado_en'] ?? null) : null,
        'cargada'  => $cargada,
        'cuenta_compartida' => $cuentaCompartida,
        'usuarios' => $usuarios,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = (string)($body['accion'] ?? '');

    if ($accion === 'guardar_vip') {
        if ($plataforma !== 'ganamos_vip') {
            salir(['ok' => false, 'error' => 'Este guardado es solo para un tenant GanamosVIP.'], 409);
        }
        if (!$tieneVipCols) {
            salir(['ok' => false, 'error' => 'Falta aplicar la migración VIP; no se guardó ningún secreto.'], 409);
        }
        if (!$vipSecretStoreReady) {
            salir(['ok' => false, 'error' => 'El servidor aún no está preparado para guardar secretos. Falta configurar CRM_SECRET_ENCRYPTION_KEY; no se guardó nada.'], 503);
        }
        $usr = trim((string)($body['usuario'] ?? ''));
        $pass = (string)($body['password'] ?? '');
        $apiKey = trim((string)($body['api_key'] ?? ''));
        if ($usr === '' || $pass === '' || ($apiKey === '' && !$vipKeyCargada)) {
            salir(['ok' => false, 'error' => 'Completá usuario y contraseña; el token API VIP es obligatorio la primera vez.'], 422);
        }
        if (mb_strlen($usr) > 120 || mb_strlen($pass) > 190 || ($apiKey !== '' && (strlen($apiKey) < 16 || strlen($apiKey) > 4096))) {
            salir(['ok' => false, 'error' => 'Alguno de los datos excede el formato admitido.'], 422);
        }
        try {
            $dup = $ctl->prepare(
                "SELECT id FROM clientes WHERE estado='activo' AND id<>?
                   AND LOWER(TRIM(COALESCE(agente_usuario,'')))=LOWER(TRIM(?))
                   AND plataforma_juego='ganamos_vip' LIMIT 1"
            );
            $dup->execute([(int)$cliente['id'], $usr]);
            if ($dup->fetchColumn() !== false) {
                salir(['ok' => false, 'error' => 'Esta cuenta de agente VIP ya está conectada a otro cliente. Para mantener los datos separados, cada tenant requiere su propia cuenta agente.'], 409);
            }
            require_once __DIR__ . '/ganamosvip_api.php';
            $passEnc = ganamosvip_secret_encrypt($pass, (int)$cliente['id'], 'agent_password');
            $params = [$usr, $passEnc];
            $setKey = '';
            if ($apiKey !== '') {
                $setKey = ',agente_api_key_enc=?';
                $params[] = ganamosvip_secret_encrypt($apiKey, (int)$cliente['id'], 'api_key');
            }
            $params[] = (int)$cliente['id'];
            $ctl->prepare(
                'UPDATE clientes SET agente_usuario=?,agente_password=NULL,agente_api_password_enc=?' . $setKey . ',
                    agente_api_session_enc=NULL,agente_api_agent_id=NULL,agente_api_verificado_en=NULL WHERE id=?'
            )->execute($params);
        } catch (GanamosVipApiException $e) {
            salir(['ok' => false, 'error' => $e->getMessage()], 500);
        } catch (Throwable $e) {
            error_log('crm_integracion guardar_vip: ' . $e->getMessage());
            salir(['ok' => false, 'error' => 'No se pudieron guardar las credenciales VIP.'], 500);
        }
        salir(['ok' => true, 'aviso' => 'Datos VIP guardados cifrados. Falta validar la sesión del agente.']);
    }

    if ($accion === 'probar_vip') {
        if ($plataforma !== 'ganamos_vip') {
            salir(['ok' => false, 'error' => 'Este chequeo es solo para un tenant GanamosVIP.'], 409);
        }
        if (!$tieneVipCols || !$cargada || !$vipKeyCargada) {
            salir(['ok' => false, 'error' => 'Primero guardá las credenciales y el token API VIP.'], 409);
        }
        if (!$vipSecretStoreReady) {
            salir(['ok' => false, 'error' => 'El servidor aún no está preparado para leer secretos VIP.'], 503);
        }
        try {
            require_once __DIR__ . '/ganamosvip_api.php';
            $passwordVip = ganamosvip_secret_decrypt((string)$cliente['agente_api_password_enc'], (int)$cliente['id'], 'agent_password');
            $sesion = ganamosvip_verificar_agente((string)$cliente['agente_usuario'], $passwordVip);
            $ctl->prepare(
                'UPDATE clientes SET agente_api_session_enc=?,agente_api_agent_id=?,agente_api_verificado_en=NOW() WHERE id=?'
            )->execute([ganamosvip_secret_encrypt($sesion['session'], (int)$cliente['id'], 'agent_session'), (int)$sesion['agent_id'], (int)$cliente['id']]);
        } catch (GanamosVipApiException $e) {
            salir(['ok' => false, 'error' => $e->getMessage()], 502);
        } catch (Throwable $e) {
            error_log('crm_integracion probar_vip: ' . $e->getMessage());
            salir(['ok' => false, 'error' => 'No se pudo validar el agente con la API VIP.'], 500);
        }
        salir(['ok' => true, 'agent_id' => (int)$sesion['agent_id'],
            'aviso' => 'Agente verificado y sesión API guardada cifrada. El token se validará con la primera consulta protegida.']);
    }

    // Consulta puntual de solo lectura. La API documentada no tiene búsqueda
    // por nombre ni padrón: solo acepta el ID del jugador para saldo/historial.
    // La búsqueda por username que se ve en el backoffice no se reutiliza aquí
    // porque su autenticación no está documentada para integraciones externas.
    if ($accion === 'consultar_jugador_vip') {
        if ($plataforma !== 'ganamos_vip') {
            salir(['ok' => false, 'error' => 'Esta consulta es exclusiva de GanamosVIP.'], 409);
        }
        if (!$tieneVipCols || !$vipSecretStoreReady || !$vipKeyCargada || !$vipVerificado) {
            salir(['ok' => false, 'error' => 'Primero guardá el token VIP y validá la sesión del agente.'], 409);
        }
        $playerId = filter_var($body['player_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($playerId === false) {
            salir(['ok' => false, 'error' => 'Ingresá un ID numérico de jugador válido.'], 422);
        }
        try {
            require_once __DIR__ . '/ganamosvip_api.php';
            $apiKey = ganamosvip_secret_decrypt((string)$cliente['agente_api_key_enc'], (int)$cliente['id'], 'api_key');
            $sesionVip = ganamosvip_secret_decrypt((string)$cliente['agente_api_session_enc'], (int)$cliente['id'], 'agent_session');
            $saldoResp = ganamosvip_saldo((int)$playerId, $apiKey, $sesionVip);
            $histResp = ganamosvip_historial((int)$playerId, $apiKey, $sesionVip);

            $histItems = $histResp['result'] ?? $histResp['resultado'] ?? [];
            if (!is_array($histItems)) { $histItems = []; }
            $histItems = array_slice($histItems, 0, 30);
            $historial = [];
            foreach ($histItems as $mov) {
                if (!is_array($mov)) { continue; }
                $historial[] = [
                    'id' => mb_substr((string)($mov['id'] ?? ''), 0, 80),
                    'referencia' => mb_substr((string)($mov['transfer_id'] ?? $mov['id_transferencia'] ?? ''), 0, 160),
                    'monto' => $mov['amount'] ?? $mov['monto'] ?? null,
                    'tipo' => mb_substr((string)($mov['type'] ?? $mov['tipo'] ?? ''), 0, 100),
                    'fecha' => mb_substr((string)($mov['created_at'] ?? $mov['fecha'] ?? ''), 0, 80),
                ];
            }
            salir([
                'ok' => true,
                'player_id' => (int)$playerId,
                'saldo' => $saldoResp['balance'] ?? $saldoResp['saldo'] ?? null,
                'historial' => $historial,
                'historial_limitado' => count($histItems) === 30,
            ]);
        } catch (GanamosVipApiException $e) {
            salir(['ok' => false, 'error' => $e->getMessage()], 502);
        } catch (Throwable $e) {
            error_log('crm_integracion consultar_jugador_vip: ' . $e->getMessage());
            salir(['ok' => false, 'error' => 'No se pudo consultar ese jugador en GanamosVIP.'], 502);
        }
    }

    // El endpoint oficial permite altas vinculadas al agente autenticado. El
    // ID queda a cargo del operador para sus consultas posteriores; no se
    // inventa un padrón local incompleto ni se reutiliza la tabla Online.
    if ($accion === 'crear_jugador_vip') {
        if ($plataforma !== 'ganamos_vip') {
            salir(['ok' => false, 'error' => 'Esta alta es exclusiva de GanamosVIP.'], 409);
        }
        if (!$tieneVipCols || !$vipSecretStoreReady || !$vipKeyCargada || !$vipVerificado) {
            salir(['ok' => false, 'error' => 'Primero guardá el token VIP y validá la sesión del agente.'], 409);
        }
        $username = trim((string)($body['username'] ?? ''));
        $password = (string)($body['password'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
            salir(['ok' => false, 'error' => 'El usuario debe tener entre 3 y 50 caracteres: letras, números, punto, guion o guion bajo.'], 422);
        }
        if (strlen($password) < 8 || strlen($password) > 190) {
            salir(['ok' => false, 'error' => 'La contraseña debe tener entre 8 y 190 caracteres.'], 422);
        }
        try {
            require_once __DIR__ . '/ganamosvip_api.php';
            $apiKey = ganamosvip_secret_decrypt((string)$cliente['agente_api_key_enc'], (int)$cliente['id'], 'api_key');
            $sesionVip = ganamosvip_secret_decrypt((string)$cliente['agente_api_session_enc'], (int)$cliente['id'], 'agent_session');
            $respuesta = ganamosvip_registrar_jugador(
                (int)$cliente['agente_api_agent_id'], $username, $password, $apiKey, $sesionVip
            );
            $playerId = (int)($respuesta['player_id'] ?? $respuesta['jugador_id'] ?? 0);
            if ($playerId <= 0) {
                // No reintentar una alta si el proveedor respondió sin un ID:
                // pudo haberla creado y el resultado quedó ambiguo.
                salir(['ok' => false, 'resultado_ambiguo' => true,
                    'error' => 'La API respondió sin confirmar el ID. Verificá el panel antes de volver a intentar.'], 502);
            }
            salir(['ok' => true, 'player_id' => $playerId, 'username' => $username,
                'aviso' => 'Usuario creado y vinculado al agente de este CRM. Guardá el ID para consultarlo luego.']);
        } catch (GanamosVipApiException $e) {
            salir(['ok' => false, 'error' => $e->getMessage()], 502);
        } catch (Throwable $e) {
            error_log('crm_integracion crear_jugador_vip: ' . $e->getMessage());
            salir(['ok' => false, 'error' => 'No se pudo confirmar la creación en GanamosVIP. Revisá el panel antes de reintentar.'], 502);
        }
    }

    if ($accion === 'operar_fichas_vip') {
        if ($plataforma !== 'ganamos_vip') {
            salir(['ok' => false, 'error' => 'Esta operación es exclusiva de GanamosVIP.'], 409);
        }
        if (!$tieneVipCols || !$vipSecretStoreReady || !$vipKeyCargada || !$vipVerificado) {
            salir(['ok' => false, 'error' => 'Primero guardá el token VIP y validá la sesión del agente.'], 409);
        }
        $playerId = filter_var($body['player_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $tipo = (string)($body['tipo'] ?? '');
        $rawAmount = trim((string)($body['monto'] ?? ''));
        $reference = trim((string)($body['referencia'] ?? ''));
        if ($playerId === false || !in_array($tipo, ['deposito', 'retiro'], true)) {
            salir(['ok' => false, 'error' => 'Elegí un jugador válido y una operación válida.'], 422);
        }
        if (!preg_match('/^(?:0|[1-9][0-9]{0,11})(?:\\.[0-9]{1,2})?$/', $rawAmount) || (float)$rawAmount <= 0) {
            salir(['ok' => false, 'error' => 'Ingresá un monto positivo con hasta dos decimales.'], 422);
        }
        if (!preg_match('/^[A-Za-z0-9._:-]{12,100}$/', $reference)) {
            salir(['ok' => false, 'error' => 'Falta una referencia única válida.'], 422);
        }
        try {
            require_once __DIR__ . '/ganamosvip_api.php';
            $apiKey = ganamosvip_secret_decrypt((string)$cliente['agente_api_key_enc'], (int)$cliente['id'], 'api_key');
            $sesionVip = ganamosvip_secret_decrypt((string)$cliente['agente_api_session_enc'], (int)$cliente['id'], 'agent_session');
            $respuesta = ganamosvip_operar_fichas($tipo, (int)$playerId, (float)$rawAmount, $reference, $apiKey, $sesionVip);
            salir(['ok' => true, 'player_id' => (int)$playerId, 'tipo' => $tipo,
                'monto' => $rawAmount, 'referencia' => $reference,
                'nuevo_saldo' => $respuesta['nuevo_saldo'] ?? $respuesta['new_balance'] ?? null]);
        } catch (GanamosVipApiException $e) {
            salir(['ok' => false, 'resultado_ambiguo' => true,
                'error' => $e->getMessage() . ' Referencia: ' . $reference], 502);
        } catch (Throwable $e) {
            error_log('crm_integracion operar_fichas_vip: ' . $e->getMessage());
            salir(['ok' => false, 'resultado_ambiguo' => true,
                'error' => 'No se pudo confirmar el resultado. Revisá el historial en GanamosVIP antes de reintentar. Referencia: ' . $reference], 502);
        }
    }

    if ($accion === 'guardar') {
        if ($plataforma !== 'ganamos_online') {
            salir(['ok' => false, 'error' => 'La integración GanamosVIP todavía no está habilitada en este tenant. No guardé ni envié las credenciales.'], 409);
        }
        $usr  = trim((string)($body['usuario'] ?? ''));
        $pass = (string)($body['password'] ?? '');
        if ($usr === '') {
            salir(['ok' => false, 'error' => 'Falta el usuario del panel de ganamos'], 422);
        }
        if (mb_strlen($usr) > 120 || mb_strlen($pass) > 190) {
            salir(['ok' => false, 'error' => 'Usuario o contraseña demasiado largos'], 422);
        }
        if ($pass === '' && !$cargada) {
            salir(['ok' => false, 'error' => 'Falta la contraseña del panel de ganamos'], 422);
        }
        try {
            // Una cuenta de agente no puede alimentar dos bases de clientes:
            // Ganamos entrega el padrón de esa cuenta/estructura y duplicarlo
            // hace que ambos CRM vean los mismos jugadores. La cuenta madre no
            // vive en esta tabla; esta guarda cubre todas las fichas de cliente.
            $dup = $ctl->prepare(
                "SELECT id FROM clientes
                  WHERE estado='activo' AND id<>?
                    AND LOWER(TRIM(COALESCE(agente_usuario,'')))=LOWER(TRIM(?))
                    " . ($tienePlataforma ? 'AND plataforma_juego=?' : '') . "
                  LIMIT 1"
            );
            $paramsDup = [(int)$cliente['id'], $usr];
            if ($tienePlataforma) { $paramsDup[] = $plataforma; }
            $dup->execute($paramsDup);
            if ($dup->fetchColumn() !== false) {
                salir(['ok' => false, 'error' => 'Esta cuenta de agente ya está conectada a otro cliente. Cada CRM necesita sus propias credenciales de Ganamos para mantener separados los jugadores.'], 409);
            }
            if ($pass !== '') {
                $ctl->prepare('UPDATE clientes SET agente_usuario = ?, agente_password = ? WHERE id = ?')
                    ->execute([$usr, $pass, (int)$cliente['id']]);
            } else {
                // Vacía con credenciales ya cargadas: solo el usuario.
                $ctl->prepare('UPDATE clientes SET agente_usuario = ? WHERE id = ?')
                    ->execute([$usr, (int)$cliente['id']]);
            }
        } catch (Throwable $e) {
            error_log('crm_integracion guardar: ' . $e->getMessage());
            salir(['ok' => false, 'error' => 'No se pudo guardar'], 500);
        }
        salir(['ok' => true, 'usuario' => $usr,
               'aviso' => 'Listo. El bot se conecta solo en 1-2 minutos; no hay que hacer nada más.']);
    }

    salir(['ok' => false, 'error' => 'acción desconocida'], 400);
}

salir(['ok' => false, 'error' => 'método no soportado'], 405);
