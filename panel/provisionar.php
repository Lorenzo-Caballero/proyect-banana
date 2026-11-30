<?php
/**
 * Provisionador de clientes. Lo corre ROOT (por cron), NUNCA el panel.
 *
 * Dos pasadas en cada corrida:
 *   1) Clientes nuevos (aprovisionado=0): crea su base desde la plantilla y su
 *      subdominio en Cloudflare.
 *   2) Bots: para cada cliente activo con credenciales de agente, se asegura de
 *      que su contenedor de bot esté corriendo (1 por cliente, con SUS
 *      credenciales, escribiendo en SU base vía su dominio).
 *
 * Corre como root: conecta a MySQL por socket (CREATE DATABASE/GRANT) y maneja
 * Docker. El panel (www-data) nunca tiene ese poder. Mismo patrón que el worker
 * de acciones_saldo.
 *
 * Cron:
 *   * * * * *  cd /var/www/panel && php provisionar.php >> /var/log/gp-provisionar.log 2>&1
 *
 * Requisitos en el VPS:
 *   - /root/plantilla_esquema.sql  (esquema, solo estructura; sin --databases)
 *   - imagen docker  ganamos-bot:latest  (se construye en ~/Bot-python)
 */

$cfg = require __DIR__ . '/panel_config.php';

// El cron corre cada minuto, pero aprovisionar varios clientes puede tardar
// más. Sin exclusión, dos pasadas se pisan: ambas detectan contenedores en
// transición y los recrean, incluyendo los vigilantes recién levantados.
// Solo una pasada puede tocar Docker a la vez; la siguiente vuelta del cron
// recoge el trabajo pendiente.
$lock = @fopen('/var/lock/goldpaw-provisionar.lock', 'c');
if (!$lock) {
    fwrite(STDERR, '[' . date('c') . "] no se pudo abrir el lock del provisionador\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, '[' . date('c') . "] otra pasada de provisionar.php sigue activa; esta vuelta se omite\n");
    exit(0);
}

$PLANTILLA = '/root/plantilla_esquema.sql';

// Carpeta de migraciones versionadas (api/sql/). Por defecto la que sirve la
// API en el VPS (symlink a /opt/goldpaw/api/sql). Se puede pisar en
// panel_config.php con 'SQL_DIR' si tu layout es otro.
$SQL_DIR = $cfg['SQL_DIR'] ?? '/var/www/api/sql';

if (!is_file($PLANTILLA)) {
    fwrite(STDERR, "[" . date('c') . "] falta la plantilla $PLANTILLA\n");
    exit(1);
}

try {
    $pdo = new PDO(
        "mysql:host={$cfg['DB_HOST']};dbname={$cfg['DB_NAME']};charset=utf8mb4",
        $cfg['DB_USER'], $cfg['DB_PASS'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (PDOException $e) {
    fwrite(STDERR, "[" . date('c') . "] no pude conectar a la maestra\n");
    exit(1);
}

function marcar($pdo, $id, $ok, $detalle) {
    $st = $pdo->prepare('UPDATE clientes SET aprovisionado = ?, aprov_detalle = ? WHERE id = ?');
    $st->execute([$ok ? 1 : 0, substr($detalle, 0, 255), $id]);
}

/** Una instalación antigua se interpreta como Ganamos Online hasta aplicar
 * la migración 18. Nunca se infiere VIP a partir del dominio o del nombre. */
function tiene_columna_plataforma_juego(PDO $pdo): bool {
    try { $pdo->query('SELECT plataforma_juego FROM clientes LIMIT 0'); return true; }
    catch (Throwable $e) { return false; }
}

/** Bloquea las sesiones y workers de Ganamos Online si un tenant está marcado
 * como VIP. Los nombres se construyen exclusivamente desde el slug validado. */
function detener_workers_ganamos_online(string $slug): void {
    $slug = preg_replace('/[^a-z0-9_-]/i', '', $slug);
    if ($slug === '') { return; }
    // Este helper solo retira `bot-<slug>` si Docker confirma que corre
    // sync_usuarios.py; no toca un contenedor de propósito desconocido.
    asegurar_bot(['slug' => $slug], []);
    foreach (['peticiones-', 'recaudador-', 'altas-', 'altas-waf-'] as $prefijo) {
        $nombre = $prefijo . $slug;
        shell_exec('docker rm -f ' . escapeshellarg($nombre) . ' 2>/dev/null');
    }
}

// Migraciones LEGACY que NO hay que correr: la 01 y la 02 crean la tabla
// `jugadores`, que la migración 07 borró y unificó en `usuarios` (ver
// CLAUDE.md). Correrlas recrearía esquema muerto. La plantilla base ya trae
// el esquema actual completo; estas quedan solo por historia en el repo.
const MIGRACIONES_LEGACY = ['01_migracion.sql', '02_recargas.sql'];

/**
 * Crea (o resetea) el operador ADMIN del CRM del cliente, con el usuario y el
 * HASH que el panel guardó en el alta (migración 08 del control:
 * clientes.crm_usuario / crm_password_hash — la clave en claro no existe en
 * ningún lado, el panel la hasheó antes de guardar).
 *
 * Best-effort de punta a punta y SIEMPRE con mensaje: sin la migración 08, o
 * sin credenciales cargadas, no hace nada y devuelve ''. Si falla, devuelve
 * el motivo — el cliente queda aprovisionado igual y el acceso se puede crear
 * después desde el botón "Operadores" del panel (misma tabla, mismo upsert).
 *
 * La tabla `operadores` es la MISMA que crea panel.php::operadores_asegurar_tabla
 * y que lee crm_login.php. Idempotente: si el usuario ya existe, solo se le
 * resetea la clave al hash guardado.
 */
function crm_operador_crear(PDO $control, array $cfg, int $clienteId, string $db): string {
    try {
        $st = $control->prepare('SELECT crm_usuario, crm_password_hash FROM clientes WHERE id = ?');
        $st->execute([$clienteId]);
        $c = $st->fetch();
    } catch (Throwable $e) {
        return '';   // migración 08 sin correr: no hay nada cargado que crear
    }
    $usr  = trim((string) ($c['crm_usuario'] ?? ''));
    $hash = (string) ($c['crm_password_hash'] ?? '');
    if ($usr === '' || $hash === '') { return ''; }
    if (!preg_match('/^[a-zA-Z0-9_.\-]{3,60}$/', $usr)) {
        return "usuario invalido ('$usr'), no se crea";
    }
    try {
        $q = new PDO("mysql:host={$cfg['DB_HOST']};dbname=$db;charset=utf8mb4",
                     $cfg['DB_USER'], $cfg['DB_PASS'],
                     [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $q->exec(
            "CREATE TABLE IF NOT EXISTS operadores (
               id INT AUTO_INCREMENT PRIMARY KEY,
               username VARCHAR(120) NOT NULL UNIQUE,
               password_hash VARCHAR(255) NOT NULL,
               rol ENUM('admin','agente') NOT NULL DEFAULT 'admin',
               activo TINYINT(1) NOT NULL DEFAULT 1,
               ultimo_login DATETIME DEFAULT NULL,
               creado TIMESTAMP DEFAULT CURRENT_TIMESTAMP
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $ex = $q->prepare('SELECT id FROM operadores WHERE username = ? LIMIT 1');
        $ex->execute([$usr]);
        if ($ex->fetchColumn()) {
            $q->prepare('UPDATE operadores SET password_hash = ?, activo = 1 WHERE username = ?')
              ->execute([$hash, $usr]);
            return "'$usr' ya existia: clave reseteada a la del alta";
        }
        $q->prepare("INSERT INTO operadores (username,password_hash,rol,activo) VALUES (?,?,'admin',1)")
          ->execute([$usr, $hash]);
        return "admin '$usr' creado";
    } catch (Throwable $e) {
        return 'FALLO (' . $e->getMessage() . ') — crearlo a mano con el boton Operadores';
    }
}

/**
 * Corre las migraciones de $SQL_DIR (api/sql/*.sql) contra una base, en orden
 * numérico, salteando las legacy. Son idempotentes (CREATE TABLE IF NOT
 * EXISTS / ADD COLUMN IF NOT EXISTS): sobre una base que ya salió de la
 * plantilla al día no hacen nada; sobre una vieja, la ponen al día. Red de
 * seguridad — la fuente principal del esquema es la plantilla. Best-effort:
 * si una falla no corta el resto, solo lo reporta. '' si no había nada.
 */
function aplicar_migraciones($db) {
    global $SQL_DIR;
    if (!is_dir($SQL_DIR)) { return 'sin carpeta ' . $SQL_DIR; }

    $files = glob(rtrim($SQL_DIR, '/') . '/*.sql');
    if (!$files) { return ''; }
    // Orden por el prefijo numérico (01_, 02_, ... 26_), no alfabético crudo.
    natsort($files);

    $okN = 0; $fail = [];
    foreach ($files as $f) {
        if (in_array(basename($f), MIGRACIONES_LEGACY, true)) { continue; }
        exec('mariadb ' . escapeshellarg($db) . ' < ' . escapeshellarg($f) . ' 2>&1', $out, $rc);
        if ($rc === 0) { $okN++; }
        else { $fail[] = basename($f) . ': ' . implode(' ', array_slice($out, 0, 2)); }
        $out = [];
    }
    if ($fail) { return $okN . ' ok, ' . count($fail) . ' con error -> ' . implode(' | ', $fail); }
    return $okN . ' aplicadas ok';
}

/**
 * Huella del CONTENIDO de api/sql/. Cambia solo cuando se agrega o edita una
 * migracion -- no con cada deploy (por eso el hash del contenido y no el
 * mtime, que el rsync pisa siempre).
 */
function migraciones_huella() {
    global $SQL_DIR;
    if (!is_dir($SQL_DIR)) { return ''; }
    $files = glob(rtrim($SQL_DIR, '/') . '/*.sql');
    if (!$files) { return ''; }
    natsort($files);
    $partes = [];
    foreach ($files as $f) {
        if (in_array(basename($f), MIGRACIONES_LEGACY, true)) { continue; }
        $partes[] = basename($f) . ':' . md5_file($f);
    }
    return md5(implode('|', $partes));
}

/**
 * Que huella de migraciones tiene aplicada esta base. En un archivo y no en
 * una columna a proposito: agregar una columna a `clientes` necesitaria una
 * migracion a mano en goldpaw_control, y esto tiene que funcionar SIN que
 * nadie corra nada -- es justamente el problema que viene a resolver.
 */
/* 0755 y no 0700: acá adentro se deja `salud.json`, que lo LEE panel.php --
   otro proceso y otro usuario. provisionar.php corre como root por cron, asi
   que con 0700 el directorio quedaba drwx------ root:root y www-data no podia
   ni entrar. El archivo en si es 0644, pero eso no alcanza: sin permiso de
   traverse en el directorio, is_file() da false.

   El sintoma era el peor posible para un panel de salud: mostraba "Todavia no
   corrio el chequeo. Revisa que el cron de provisionar.php este activo" con el
   cron corriendo cada minuto y el archivo escrito hacia 40 segundos. O sea que
   justo cuando algo andaba mal, mandaba a revisar el lugar equivocado.

   Acá no hay secretos -- hashes de migraciones y una lista de problemas por
   slug -- asi que 0755 no expone nada que el archivo 0644 no expusiera ya. */
function huella_dir() {
    $d = '/var/lib/goldpaw';
    if (!is_dir($d)) { @mkdir($d, 0755, true); }
    // Repara el permiso de las instalaciones que ya lo crearon con 0700.
    // Barato e idempotente: si ya esta bien, chmod no hace nada.
    if (is_dir($d) && (fileperms($d) & 0077) === 0) { @chmod($d, 0755); }
    return is_dir($d) ? $d : sys_get_temp_dir();
}
function huella_leer($db)      { $f = huella_dir() . '/mig-' . $db . '.hash';
                                 return is_file($f) ? trim((string) @file_get_contents($f)) : ''; }
function huella_guardar($db, $h) { @file_put_contents(huella_dir() . '/mig-' . $db . '.hash', $h); }

/**
 * Crea (o confirma) el A record del dominio en Cloudflare, proxied. Best-effort.
 * No aplica a clientes por-path (path_tenant=1): comparten el dominio del
 * operador, que ya tiene su propio A record. Ver asegurar_bot() y la pasada 1.
 */
function cf_dns_upsert($dominio, $cfg) {
    $token = $cfg['CF_API_TOKEN'] ?? '';
    $zone  = $cfg['CF_ZONE_ID'] ?? '';
    $ip    = $cfg['VPS_IP'] ?? '';
    $zname = $cfg['CF_ZONE_NAME'] ?? '';

    if ($token === '' || $zone === '' || $ip === '') {
        return [true, 'DNS sin configurar (skip)'];
    }
    if ($zname !== '' && $dominio !== $zname && substr($dominio, -strlen('.' . $zname)) !== '.' . $zname) {
        return [true, 'dominio propio del cliente (DNS lo pone él)'];
    }

    $payload = json_encode(['type' => 'A', 'name' => $dominio, 'content' => $ip, 'proxied' => true, 'ttl' => 1]);
    $ch = curl_init("https://api.cloudflare.com/client/v4/zones/$zone/dns_records");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . trim($token), 'Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 30,
    ]);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $j = json_decode((string) $resp, true);
    if ($code === 200 && !empty($j['success'])) {
        return [true, 'subdominio creado en Cloudflare'];
    }
    foreach (($j['errors'] ?? []) as $e) {
        if (in_array((int) ($e['code'] ?? 0), [81057, 81058], true)) {
            return [true, 'el subdominio ya existía en Cloudflare'];
        }
    }
    $msg = $j['errors'][0]['message'] ?? ('http ' . $code);
    return [false, 'Cloudflare falló: ' . $msg];
}

/* El panel de agentes al que le pegan TODOS los bots de clientes.
 *
 * FAILOVER POR CERT (25/10/2026). En vez de un dominio fijo, hay una LISTA en
 * orden de preferencia y se elige el primero con cert TLS vigente -- la misma
 * logica que scripts/arreglar-bot-altas.sh para nuestro bot. Nacio de que a
 * agents.ganamos7.com se le vencio el cert el 22/10 y tumbo las altas; con
 * esto, el dia que a uno se le venza, el provisionador salta solo al
 * siguiente.
 *
 * Orden: primero los que MENOS molesta el WAF (sin Bot Fight Mode) y con cert
 * mas largo; ganamosonline ultimo (tiene Bot Fight Mode, pero despejar_waf lo
 * maneja). SOLO dominios con ESCRITURA CONFIRMADA (login + alta real, probado
 * el 25/10): no se mete uno sin probar, porque failover a un dominio que no
 * escribe seria cambiar un cert vencido por un Unauthorized silencioso.
 *
 * Se mantienen los NOMBRES PANEL_LOGIN_URL / PANEL_CREATE_URL (los usan 13
 * lugares) pero ahora salen de define() con el dominio elegido, no de const.
 */
// ORDEN CORREGIDO (25/10/2026, con logs de produccion): ganamosonline PRIMERO.
// Se habia puesto ganamos.io de primero por "curl 200 / sin Bot Fight Mode",
// pero bajo la rafaga del bot real (crea de a 3 en paralelo) ganamos.io tira
// el challenge de ServicePipe en CADA POST y traba las altas. ganamosonline es
// el unico probado funcionando bajo carga; los otros, solo failover de cert.
// Ver scripts/arreglar-bot-altas.sh para el detalle.
// LOS 7 (26/10/2026): misma cuenta, todos crean (probar_alta.py). El bot crea
// en cualquiera por la plantilla SUPERSET (role:0 + ambos nombres de campo).
// Orden del mas probado al menos; los build-nuevo (role) van ultimos y el
// vigilante en caliente rota si alguno no drena. Ver arreglar-bot-altas.sh.
const PANEL_DOMINIOS_PRIORIDAD = [
    'agents.ganamosonline.com',  // build viejo, PROBADO bajo carga
    'agents.ganamosbet.net',     // build viejo, alta probada
    'agents.ganamos.io',         // build viejo (bajo rafaga tira challenges, 25/10)
    'agents.ganamos.co',         // build nuevo (role:0)
    'agents.ganamos1.com',       // build nuevo (role:0)
    'agents.ganamos.net',        // build nuevo (role:0)
    'agents.ganamos.bet',        // build nuevo (role:0)
];

/**
 * Estado del cert TLS de un host. Devuelve:
 *   'gts'   vigente Y emisor Google Trust Services (Cloudflare, SE RENUEVA SOLO)
 *   'otro'  vigente pero de otro emisor (p.ej. Let's Encrypt de un solo dominio,
 *           a mano -- el tipo que se le vencio a ganamos7)
 *   'no'    vencido o inalcanzable
 * El emisor importa tanto como la fecha: uno auto-renovado nunca es la falla;
 * uno a mano puede lapsar aunque hoy figure vigente. Sin exec: socket SSL.
 */
function cert_estado(string $host): string {
    if (isset($GLOBALS['GP_CERT_CHECK']) && is_callable($GLOBALS['GP_CERT_CHECK'])) {
        return (string) $GLOBALS['GP_CERT_CHECK']($host);   // hook de test
    }
    $ctx = stream_context_create(['ssl' => [
        'capture_peer_cert' => true, 'verify_peer' => false,
        'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host,
    ]]);
    $cli = @stream_socket_client("ssl://{$host}:443", $errno, $err, 8,
                                 STREAM_CLIENT_CONNECT, $ctx);
    if (!$cli) { return 'no'; }
    $p = stream_context_get_params($cli);
    fclose($cli);
    $cert = $p['options']['ssl']['peer_certificate'] ?? null;
    if (!$cert) { return 'no'; }
    $info = openssl_x509_parse($cert);
    if (!is_array($info) || empty($info['validTo_time_t']) || $info['validTo_time_t'] <= time()) {
        return 'no';
    }
    $emisor = (string) ($info['issuer']['O'] ?? '');
    return strpos($emisor, 'Google Trust Services') !== false ? 'gts' : 'otro';
}

/**
 * Elige dominio en DOS pasadas, respetando el orden de la lista dentro de cada
 * una: 1) el primero con cert auto-renovable (gts); 2) si ninguno, el primero
 * con cert vigente de cualquier emisor. Un auto-renovable le gana a uno a-mano
 * aunque este mas abajo. Si nada valida, cae al preferido.
 */
function panel_dominio_elegido(): string {
    static $host = null;
    if ($host !== null) { return $host; }
    $est = [];
    foreach (PANEL_DOMINIOS_PRIORIDAD as $h) { $est[$h] = cert_estado($h); }
    foreach (PANEL_DOMINIOS_PRIORIDAD as $h) {
        if ($est[$h] === 'gts') { return $host = $h; }
    }
    foreach (PANEL_DOMINIOS_PRIORIDAD as $h) {
        if ($est[$h] !== 'no') {
            echo date('c') . " dominio panel: ninguno auto-renovable, uso $h (vigente, otro emisor)\n";
            return $host = $h;
        }
    }
    return $host = PANEL_DOMINIOS_PRIORIDAD[0];
}

define('PANEL_HOST_ELEGIDO', panel_dominio_elegido());
define('PANEL_LOGIN_URL',  'https://' . PANEL_HOST_ELEGIDO . '/');
define('PANEL_CREATE_URL', 'https://' . PANEL_HOST_ELEGIDO . '/user/create-player');
/* La lista completa del failover, para que el bot del cliente pueda ROTAR de
   dominio en caliente cuando el WAF lo tapa (rotar_dominio_en_proceso). Mismo
   orden de prioridad; sin esto el bot se queda en el dominio elegido. */
define('PANEL_DOMINIOS_CSV', implode(',', PANEL_DOMINIOS_PRIORIDAD));

/* Tenant raíz excluido de bots multicliente.
   Desde 03/11/2026 `ganamoscrm` es solo el plano raíz: no guarda credenciales
   de Ganamos y apunta a una base vacía `gp_admin`. El dueño opera su CRM como
   tenant normal `nahuel` en `/nahuel`, con credenciales, base y workers propios.
   La exclusión es una defensa adicional: si alguien vuelve a cargar credenciales
   por error en la raíz, no se crearán workers que trabajen fuera de un tenant.
   Los clientes normales se aprovisionan con sus propios workers y bases. */
const SLUGS_CON_BOT_PROPIO = ['ganamoscrm'];

function tiene_bot_propio($slug) {
    return in_array((string) $slug, SLUGS_CON_BOT_PROPIO, true);
}

/**
 * ¿El contenedor $name corre con OTRO env que el que lanzaríamos hoy?
 *
 * Existe porque las credenciales ahora las carga EL CLIENTE desde su CRM
 * (crm_integracion.php, 15/09/2026) y las puede CORREGIR: sin este chequeo,
 * el contenedor viejo seguía para siempre con las credenciales equivocadas
 * -- el cliente arreglaba la clave en su CRM y nada cambiaba, sin un solo
 * error a la vista. Compara el env real del contenedor (docker inspect)
 * contra la fila; ante cualquier duda devuelve false (no recrear de más).
 *
 * DESDE EL 16/09/2026 COMPARA TAMBIÉN LAS URLs DEL PANEL, por el mismo bug
 * con otra ropa: se cambió el dominio del panel en este archivo (Cloudflare
 * afuera) y los contenedores existentes se quedaban con el viejo PARA
 * SIEMPRE -- el cambio solo aplicaba a clientes nuevos. Comparando contra
 * las constantes, la próxima pasada del cron los recrea sola.
 */
/* ===========================================================================
 * ¿A QUÉ COLA VA A COMER EL BOT DE ESTE CLIENTE?
 *
 * PASÓ DE VERDAD (29/09/2026). Nahuel: *"la landing creó usuarios que cuando
 * los busqué en ganamos no aparecían"* -- holabeto299 y
 * holacarmendaianasoledadgomez491 -- *"apareció luego de enlazar a Leandro"*.
 *
 * Los jugadores SÍ se habían creado. Bajo OTRO agente. El panel lo venía
 * diciendo en el error del depósito, con el id de nuestro agente adentro:
 *
 *     "User ID 20284777 is not in user ID 39252159 structure"
 *
 * LA CADENA. El bot de altas de un cliente sale apuntado a
 * `https://<dominio><+/slug> /gp-api/altas_cola.php` (abajo), y el tenant --o
 * sea DE QUÉ COLA saca trabajo-- lo decide esa URL. Sus credenciales de agente,
 * en cambio, son las del cliente. Si la URL resuelve a NUESTRO tenant, el bot
 * saca altas de NUESTRA cola y las crea EN LA CUENTA DE ÉL:
 *
 *   - el jugador existe en ganamos, colgando del agente del cliente;
 *   - el alta se confirma en nuestra base, con ese id_ganamos;
 *   - en nuestro panel NO aparece, porque no es nuestro;
 *   - y cualquier depósito muere con el error de arriba.
 *
 * Se llega ahí por dos caminos, y los dos son un dato mal cargado, no un bug:
 * `path_tenant = 0` con nuestro dominio (la URL queda en la raíz, que es
 * nuestra), o `db_nombre` compartido (el slug es suyo pero la base es la
 * nuestra, que es el caso del 24/09 con el cliente `ganamos`).
 *
 * POR QUÉ NO ALCANZABA CON AVISAR. Desde el 24/09 esto ya avisaba por Telegram,
 * y aún así pasó: el aviso llega, el bot arranca igual y sigue creando
 * jugadores en la cuenta de otro mientras nadie lee el aviso. Un bot que NO
 * arranca traba la cola y se ve en el acto; uno mal apuntado no se ve nunca.
 * Por eso acá se BLOQUEA, y si el contenedor ya existe se lo baja.
 *
 * Devuelve '' si el destino es seguro, o el motivo si no.
 * =========================================================================== */
function bases_compartidas() {
    static $set = null;
    if ($set !== null) { return $set; }
    $set = [];
    $pdo = $GLOBALS['pdo'] ?? null;
    if (!($pdo instanceof PDO)) { return $set; }
    try {
        $f = $pdo->query(
            "SELECT db_nombre FROM clientes
              WHERE db_nombre IS NOT NULL AND db_nombre <> '' AND estado = 'activo'
              GROUP BY db_nombre HAVING COUNT(*) > 1"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($f as $d) { $set[strtolower(trim((string) $d))] = true; }
    } catch (Throwable $e) { /* sin control: no se bloquea por esto */ }
    return $set;
}

/**
 * ¿Otro cliente activo reclama el MISMO punto de entrada que este?
 *
 * SE PREGUNTA A LA BASE Y NO POR HTTP, y la primera versión de esto lo hacía al
 * revés -- le pedía el slug a tenant_info.php y lo comparaba contra el del
 * cliente. Tenía un falso positivo que habría hecho mucho daño: db.php deja
 * `TENANT_SLUG` VACÍO para los clientes de dominio propio (que es el caso
 * normal, no el raro), así que la comparación daba distinto siempre y les
 * habría bajado el bot a todos ellos.
 *
 * Esta versión reproduce la pregunta que de verdad importa: con esta
 * combinación de dominio + path_tenant + slug, ¿a qué cliente le llegan las
 * requests? Es la misma resolución que hace db.php. Si la contesta más de uno,
 * o la contesta otro, el bot estaría comiendo de una cola ajena.
 *
 * Es local, determinista y no depende de que haya red -- que además era la
 * otra debilidad de preguntar por HTTP: un timeout no prueba nada, pero sí
 * costaba una llamada por cliente en cada pasada del cron.
 */
function duenos_del_destino($c) {
    $pdo = $GLOBALS['pdo'] ?? null;
    if (!($pdo instanceof PDO)) { return null; }
    $dom  = trim((string) ($c['dominio'] ?? ''));
    $slug = strtolower(preg_replace('/[^a-z0-9_-]/i', '', (string) $c['slug']));
    $ruta = strtolower(preg_replace('/[^a-z0-9-]/i', '', (string)($c['ruta_slug'] ?? $slug)));
    $path = !empty($c['path_tenant']) ? 1 : 0;
    if ($dom === '') { return null; }

    try {
        if ($path === 1) {
            // Entra por /<slug>/: lo identifica el par dominio + slug.
            $q = $pdo->prepare(
                "SELECT slug FROM clientes
                  WHERE estado = 'activo' AND dominio = ? AND COALESCE(path_tenant,0) = 1
                    AND LOWER(COALESCE(ruta_slug,slug)) = ?"
            );
            $q->execute([$dom, $ruta]);
        } else {
            /* Entra por la RAÍZ del dominio. Acá está el caso que nos costó
               caro: un cliente cargado con NUESTRO dominio y sin path_tenant
               reclama la misma puerta que nosotros, y su bot termina sacando
               altas de nuestra cola para crearlas en su cuenta de agente. */
            $q = $pdo->prepare(
                "SELECT slug FROM clientes
                  WHERE estado = 'activo' AND dominio = ? AND COALESCE(path_tenant,0) = 0"
            );
            $q->execute([$dom]);
        }
        return array_map('strtolower', $q->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        error_log('duenos_del_destino: ' . $e->getMessage());
        return null;   // no poder preguntar no frena a nadie
    }
}

function destino_inseguro($c, $base) {
    $slug = strtolower(preg_replace('/[^a-z0-9_-]/i', '', (string) $c['slug']));
    $db   = strtolower(trim((string) ($c['db_nombre'] ?? '')));

    if ($db !== '' && isset(bases_compartidas()[$db])) {
        return 'su base (' . $db . ') la comparte con otro cliente activo';
    }

    /* NO SE FRENA POR NO PODER PREGUNTAR: null es "no sé", y dejar sin bot a
       todos los clientes porque falló una consulta sería peor que el problema
       que esto evita. */
    $duenos = duenos_del_destino($c);
    if (is_array($duenos) && $duenos) {
        $otros = array_values(array_diff($duenos, [$slug]));
        if ($otros) {
            return 'su punto de entrada (' . $base . ') lo comparte con '
                 . implode(', ', $otros) . ': su bot sacaría el trabajo de esa cola y '
                 . 'crearía los jugadores en la cuenta de agente de ' . $slug;
        }
    }
    return '';
}

/**
 * Aviso de PLATAFORMA por Telegram, con dedupe propio.
 *
 * tg_evento() sabe no repetirse, pero ese dedupe vive en la tabla `tg_avisos`
 * de un TENANT y acá no hay ninguno: estos avisos son nuestros, no de un
 * cliente. Sin dedupe, provisionar.php corre cada minuto y mandaria el mismo
 * aviso 1.440 veces por dia -- y un canal que repite se deja de mirar, que es
 * exactamente lo que estos avisos vienen a evitar.
 *
 * Se deduplica por ARCHIVO: la clave arma el nombre y, mientras el contenido
 * no cambie, no se reenvia hasta que pasen las horas del tope. Si el contenido
 * cambia (mas altas esperando, otro motivo), vuelve a sonar: eso es una
 * novedad, no una repeticion.
 */
function avisar_plataforma($tipo, $titulo, $lineas, $clave, $horas = 6) {
    $firma = sha1($clave . '|' . json_encode($lineas, JSON_UNESCAPED_UNICODE));
    $marca = sys_get_temp_dir() . '/gp_aviso_' . preg_replace('/[^a-z0-9]+/i', '_', $clave) . '.txt';

    if (is_file($marca)) {
        $previo = trim((string) @file_get_contents($marca));
        $edad   = time() - (int) @filemtime($marca);
        if ($previo === $firma && $edad < $horas * 3600) { return; }
    }
    @file_put_contents($marca, $firma);

    if (!is_file(__DIR__ . '/../api/telegram_lib.php')) { return; }
    require_once __DIR__ . '/../api/telegram_lib.php';
    if (!function_exists('tg_evento')) { return; }
    tg_evento(null, $tipo, $titulo, $lineas, $clave);
}

/**
 * Borra el endpoint de alta horneado si quedó apuntando a otro dominio.
 *
 * El fast-path aprende el endpoint UNA vez y lo guarda con la URL absoluta en
 * <dir>/alta_endpoint.json; después lo usa tal cual. Como ese archivo vive en
 * el volumen del cliente, recrear el contenedor con otro PANEL_URL no lo
 * mueve: las altas siguen yendo al dominio viejo, sin un solo error. Borrarlo
 * obliga al bot a re-aprenderlo contra $panelUrl en el primer alta. Se respalda
 * por las dudas. La sesión horneada (estado_sesion*) también es del dominio
 * viejo: se descarta para que re-loguee limpio.
 */
function resetear_endpoint_horneado($dir, $panelUrl, $slug) {
    $file = $dir . '/alta_endpoint.json';
    if (!is_file($file)) { return; }
    $hostNuevo = parse_url($panelUrl, PHP_URL_HOST) ?: '';
    $hostViejo = '';
    $j = json_decode((string) @file_get_contents($file), true);
    if (is_array($j) && !empty($j['url'])) {
        $hostViejo = parse_url((string) $j['url'], PHP_URL_HOST) ?: '';
    }
    if ($hostNuevo === '' || $hostViejo === '' || $hostViejo === $hostNuevo) { return; }
    @rename($file, $file . '.bak.' . date('YmdHis'));
    foreach (['estado_sesion.json', 'estado_session_storage.json'] as $s) {
        if (is_file($dir . '/' . $s)) { @rename($dir . '/' . $s, $dir . '/' . $s . '.bak.' . date('YmdHis')); }
    }
    echo date('c') . " bot-altas $slug: endpoint horneado apuntaba a $hostViejo"
       . " -> reseteado para re-aprender contra $hostNuevo\n";
}

/** Baja el contenedor que quedó apuntando a la cola de otro, y avisa. */
function frenar_bot_mal_apuntado($name, $slug, $motivo) {
    $existe = trim((string) shell_exec(
        'docker ps -aq --filter ' . escapeshellarg('name=^' . $name . '$') . ' 2>/dev/null'
    ));
    if ($existe !== '') {
        shell_exec('docker rm -f ' . escapeshellarg($name) . ' 2>/dev/null');
    }
    echo date('c') . " BOT FRENADO $name: $motivo\n";
    avisar_plataforma('bot_mal_apuntado', '🚨 Bot de un cliente apuntado a la cola de otro', [
                'Cliente'  => $slug,
                'Qué pasa' => $motivo,
                'Hecho'    => ($existe !== '' ? 'Se BAJÓ el contenedor ' . $name . '.' : 'No se levantó.')
                            . ' Mientras esté así, sus altas no salen -- y es a propósito:'
                            . ' andando crearía los jugadores en la cuenta de agente equivocada,'
                            . ' donde no los ve nadie.',
                'Arreglo'  => 'En goldpaw_control.clientes, revisá `db_nombre` (tiene que ser'
                            . ' gp_' . $slug . ') y `dominio`/`path_tenant` de ese cliente.'
                            . ' La próxima pasada del cron lo levanta solo.',
    ], 'bot_mal_apuntado:' . $slug);
}

function bot_creds_cambiaron($name, $user, $pass) {
    $env = (string) shell_exec(
        'docker inspect --format ' . escapeshellarg('{{range .Config.Env}}{{println .}}{{end}}')
        . ' ' . escapeshellarg($name) . ' 2>/dev/null'
    );
    if (trim($env) === '') { return false; }   // no se pudo mirar: no tocar
    $actualU = $actualP = $actualL = $actualC = null;
    foreach (explode("\n", $env) as $l) {
        if (strpos($l, 'PANEL_USER=') === 0) { $actualU = substr($l, 11); }
        if (strpos($l, 'PANEL_PASS=') === 0) { $actualP = substr($l, 11); }
        if (strpos($l, 'LOGIN_URL=')  === 0) { $actualL = substr($l, 10); }
        if (strpos($l, 'PANEL_URL=')  === 0) { $actualC = substr($l, 10); }
    }
    if ($actualU === null || $actualP === null) { return false; }
    if ($actualU !== $user || $actualP !== $pass) { return true; }
    // URLs: solo si el contenedor las TIENE (uno muy viejo sin esas vars no
    // se recrea por esto -- ante la duda, no tocar).
    if ($actualL !== null && $actualL !== PANEL_LOGIN_URL)  { return true; }
    if ($actualC !== null && $actualC !== PANEL_CREATE_URL) { return true; }
    return false;
}

/**
 * Retira el sincronizador antiguo de saldos del tenant.
 *
 * El sondeador peticiones-<slug> ya espeja usuarios desde la sesión que usa
 * para leer el panel, y el colector optimizado evita releer cuentas sin
 * actividad. Mantener además bot-<slug> (sync_usuarios.py) abría otra sesión
 * con las mismas credenciales y repetía el listado completo cada cinco
 * minutos; con clones como ganamos/leandro, eso duplicaba aún más las lecturas
 * y hacía que las sesiones se invalidaran entre sí.
 *
 * Solo elimina el contenedor si Docker confirma que ejecuta sync_usuarios.py.
 * El volumen /opt/bots/<slug> queda intacto.
 */
function asegurar_bot($c, $cfg) {
    $slug = preg_replace('/[^a-z0-9_-]/i', '', (string)($c['slug'] ?? ''));
    if ($slug === '') { return 'sin sincronizador: slug inválido'; }
    $name = 'bot-' . $slug;
    $id = trim((string)shell_exec(
        'docker ps -aq --filter ' . escapeshellarg('name=^' . $name . '$') . ' 2>/dev/null'
    ));
    if ($id === '') { return 'espejo integrado en el sondeador de peticiones'; }

    $cmd = trim((string)shell_exec(
        'docker inspect --format ' . escapeshellarg('{{.Path}} {{range .Args}}{{.}} {{end}}')
        . ' ' . escapeshellarg($name) . ' 2>/dev/null'
    ));
    if (strpos($cmd, 'sync_usuarios.py') === false) {
        return 'contenedor bot existente no es sync_usuarios.py; requiere revisión';
    }

    shell_exec('docker update --restart=no ' . escapeshellarg($name) . ' 2>/dev/null');
    shell_exec('docker rm -f ' . escapeshellarg($name) . ' 2>/dev/null');
    return 'sincronizador redundante retirado; los saldos los espeja peticiones';
}

/** Detecta una imagen nueva sin quitar workers cuando Docker no logra inspeccionarlos. */
function bot_imagen_actualizada($name) {
    $contenedor = trim((string)shell_exec(
        'docker inspect --format ' . escapeshellarg('{{.Image}}') . ' '
        . escapeshellarg($name) . ' 2>/dev/null'
    ));
    $actual = trim((string)shell_exec(
        'docker image inspect --format ' . escapeshellarg('{{.Id}}')
        . ' ganamos-bot:latest 2>/dev/null'
    ));
    return $contenedor !== '' && $actual !== '' && $contenedor !== $actual;
}

/**
 * Un sondeador de solicitudes del panel por cliente.
 *
 * La API del bot queda bajo el dominio/ruta del tenant y el proceso conserva
 * su propia sesión de Playwright. MODE=LIVE solo ejecuta depósitos cuando el
 * matcher tiene una transferencia bancaria comprobada; sin IMAP las peticiones
 * quedan visibles para resolución manual. No aprueba retiros.
 */
function asegurar_bot_peticiones($c, $cfg) {
    $slug = preg_replace('/[^a-z0-9_-]/i', '', (string)($c['slug'] ?? ''));
    if ($slug === '') { return 'sin sondeador: slug inválido'; }
    $name = 'peticiones-' . $slug;
    if (tiene_bot_propio($slug)) {
        shell_exec('docker rm -f ' . escapeshellarg($name) . ' 2>/dev/null');
        return 'lo atiende el colector principal';
    }
    $user = trim((string)($c['agente_usuario'] ?? ''));
    $pass = (string)($c['agente_password'] ?? '');
    if ($user === '' || $pass === '') {
        // Si el cliente vació/cambió sus credenciales, no dejar un worker viejo
        // autenticado con la contraseña anterior.
        shell_exec('docker rm -f ' . escapeshellarg($name) . ' 2>/dev/null');
        return 'sin sondeador: faltan credenciales de agente';
    }

    $ruta = preg_replace('/[^a-z0-9-]/i', '', (string)($c['ruta_slug'] ?? $slug));
    $dominio = strtolower(trim((string)($c['dominio'] ?? '')));
    if ($dominio === '' || preg_match('/[^a-z0-9.-]/', $dominio)) {
        shell_exec('docker rm -f ' . escapeshellarg($name) . ' 2>/dev/null');
        return 'sondeador FRENADO: dominio inválido';
    }
    $base = 'https://' . $dominio . (!empty($c['path_tenant']) ? '/' . $ruta : '');
    $apiUrl = $base . '/gp-api/altas_cola.php';
    $mal = destino_inseguro($c, $base);
    if ($mal !== '') {
        frenar_bot_mal_apuntado($name, $slug, $mal);
        return 'sondeador FRENADO: ' . $mal;
    }

    $env = (string)shell_exec(
        'docker inspect --format ' . escapeshellarg('{{range .Config.Env}}{{println .}}{{end}}')
        . ' ' . escapeshellarg($name) . ' 2>/dev/null'
    );
    $actual = [];
    foreach (explode("\n", $env) as $line) {
        $p = strpos($line, '=');
        if ($p !== false) { $actual[substr($line, 0, $p)] = substr($line, $p + 1); }
    }
    $esperadas = ['PANEL_USER'=>$user, 'PANEL_PASS'=>$pass, 'API_URL'=>$apiUrl,
                  'LOGIN_URL'=>PANEL_LOGIN_URL, 'PANEL_URL'=>PANEL_CREATE_URL, 'MODE'=>'LIVE'];
    $existe = trim((string)shell_exec(
        'docker ps -aq --filter ' . escapeshellarg('name=^' . $name . '$') . ' 2>/dev/null'
    ));
    if ($existe !== '') {
        $cambio = false;
        foreach ($esperadas as $k=>$v) {
            if (!array_key_exists($k, $actual) || $actual[$k] !== $v) { $cambio = true; break; }
        }
        if (!$cambio && !bot_imagen_actualizada($name)) {
            $estado = trim((string)shell_exec(
                'docker inspect --format ' . escapeshellarg('{{.State.Running}}') . ' '
                . escapeshellarg($name) . ' 2>/dev/null'
            ));
            if ($estado === 'true') { return 'sondeador ya activo'; }
        }
        shell_exec('docker rm -f ' . escapeshellarg($name) . ' 2>/dev/null');
    }

    $apiKey = '';
    if (is_file('/var/www/api/config.local.php')) {
        $a = require '/var/www/api/config.local.php';
        $apiKey = is_array($a) ? (string)($a['BOT_API_KEY'] ?? '') : '';
    }
    if (strlen($apiKey) < 16) { return 'sondeador NO levantado: falta BOT_API_KEY'; }
    @mkdir('/opt/bots-peticiones/' . $slug, 0750, true);
    $cmd = 'docker run -d --name ' . escapeshellarg($name)
         . ' --restart unless-stopped --shm-size 1g --init -w /datos'
         . ' -e ' . escapeshellarg('PANEL_USER=' . $user)
         . ' -e ' . escapeshellarg('PANEL_PASS=' . $pass)
         . ' -e ' . escapeshellarg('LOGIN_URL=' . PANEL_LOGIN_URL)
         . ' -e ' . escapeshellarg('PANEL_URL=' . PANEL_CREATE_URL)
         . ' -e ' . escapeshellarg('PANEL_DOMINIOS=' . PANEL_DOMINIOS_CSV)
         . ' -e ' . escapeshellarg('API_URL=' . $apiUrl)
         . ' -e ' . escapeshellarg('API_KEY=' . $apiKey)
         . ' -e MODE=LIVE -e PYTHONUNBUFFERED=1'
         . ' -v ' . escapeshellarg('/opt/bots-peticiones/' . $slug . ':/datos')
         . ' -v /opt/goldpaw/colector:/colector:ro'
         . ' ganamos-bot:latest python /colector/aprobar_cargas.py --loop 60 2>&1';
    $out = trim((string)shell_exec($cmd));
    return preg_match('/^[0-9a-f]{12,}$/i', $out)
        ? 'sondeador levantado'
        : 'sondeador NO arrancó: ' . substr($out, 0, 140);
}

/**
 * Un recaudador por cliente. La cola `recaudar_cola.php` pertenece a la base
 * del tenant, así que el daemon también debe usar sus credenciales de agente
 * y su URL. Solo retira cuando el operador confirma una corrida real en el CRM;
 * una cola vacía o una prueba no mueve saldo.
 */
function asegurar_bot_recaudador($c, $cfg) {
    $slug = preg_replace('/[^a-z0-9_-]/i', '', (string)($c['slug'] ?? ''));
    if ($slug === '') { return 'sin recaudador: slug inválido'; }
    $name = 'recaudador-' . $slug;
    if (tiene_bot_propio($slug)) {
        shell_exec('docker rm -f ' . escapeshellarg($name) . ' 2>/dev/null');
        return 'lo atiende el recaudador principal';
    }

    $user = trim((string)($c['agente_usuario'] ?? ''));
    $pass = (string)($c['agente_password'] ?? '');
    if ($user === '' || $pass === '') {
        shell_exec('docker rm -f ' . escapeshellarg($name) . ' 2>/dev/null');
        return 'sin recaudador: faltan credenciales de agente';
    }

    $ruta = preg_replace('/[^a-z0-9-]/i', '', (string)($c['ruta_slug'] ?? $slug));
    $dominio = strtolower(trim((string)($c['dominio'] ?? '')));
    if ($dominio === '' || preg_match('/[^a-z0-9.-]/', $dominio)) {
        shell_exec('docker rm -f ' . escapeshellarg($name) . ' 2>/dev/null');
        return 'recaudador FRENADO: dominio inválido';
    }
    $base = 'https://' . $dominio . (!empty($c['path_tenant']) ? '/' . $ruta : '');
    $apiUrl = $base . '/gp-api/altas_cola.php';
    $mal = destino_inseguro($c, $base);
    if ($mal !== '') {
        frenar_bot_mal_apuntado($name, $slug, $mal);
        return 'recaudador FRENADO: ' . $mal;
    }

    $env = (string)shell_exec(
        'docker inspect --format ' . escapeshellarg('{{range .Config.Env}}{{println .}}{{end}}')
        . ' ' . escapeshellarg($name) . ' 2>/dev/null'
    );
    $actual = [];
    foreach (explode("\n", $env) as $line) {
        $p = strpos($line, '=');
        if ($p !== false) { $actual[substr($line, 0, $p)] = substr($line, $p + 1); }
    }
    $esperadas = ['PANEL_USER'=>$user, 'PANEL_PASS'=>$pass, 'API_URL'=>$apiUrl,
                  'LOGIN_URL'=>PANEL_LOGIN_URL, 'PANEL_URL'=>PANEL_CREATE_URL];
    $existe = trim((string)shell_exec(
        'docker ps -aq --filter ' . escapeshellarg('name=^' . $name . '$') . ' 2>/dev/null'
    ));
    if ($existe !== '') {
        $cambio = false;
        foreach ($esperadas as $k=>$v) {
            if (!array_key_exists($k, $actual) || $actual[$k] !== $v) { $cambio = true; break; }
        }
        if (!$cambio && !bot_imagen_actualizada($name)) {
            $estado = trim((string)shell_exec(
                'docker inspect --format ' . escapeshellarg('{{.State.Running}}') . ' '
                . escapeshellarg($name) . ' 2>/dev/null'
            ));
            if ($estado === 'true') { return 'recaudador ya activo'; }
        }
        shell_exec('docker rm -f ' . escapeshellarg($name) . ' 2>/dev/null');
    }

    $apiKey = '';
    if (is_file('/var/www/api/config.local.php')) {
        $a = require '/var/www/api/config.local.php';
        $apiKey = is_array($a) ? (string)($a['BOT_API_KEY'] ?? '') : '';
    }
    if (strlen($apiKey) < 16) { return 'recaudador NO levantado: falta BOT_API_KEY'; }
    @mkdir('/opt/bots-recaudador/' . $slug, 0750, true);
    $cmd = 'docker run -d --name ' . escapeshellarg($name)
         . ' --restart unless-stopped --shm-size 1g --init -w /datos'
         . ' -e ' . escapeshellarg('PANEL_USER=' . $user)
         . ' -e ' . escapeshellarg('PANEL_PASS=' . $pass)
         . ' -e ' . escapeshellarg('LOGIN_URL=' . PANEL_LOGIN_URL)
         . ' -e ' . escapeshellarg('PANEL_URL=' . PANEL_CREATE_URL)
         . ' -e ' . escapeshellarg('PANEL_DOMINIOS=' . PANEL_DOMINIOS_CSV)
         . ' -e ' . escapeshellarg('API_URL=' . $apiUrl)
         . ' -e ' . escapeshellarg('API_KEY=' . $apiKey)
         . ' -e PYTHONUNBUFFERED=1'
         . ' -v ' . escapeshellarg('/opt/bots-recaudador/' . $slug . ':/datos')
         . ' ganamos-bot:latest python /app/bot_recaudar.py --demonio --headless 2>&1';
    $out = trim((string)shell_exec($cmd));
    return preg_match('/^[0-9a-f]{12,}$/i', $out)
        ? 'recaudador levantado'
        : 'recaudador NO arrancó: ' . substr($out, 0, 140);
}

/**
 * Asegura el contenedor de ALTAS de un cliente (bot_crear_jugador.py). Es un
 * worker independiente del espejo de saldos integrado al sondeador de
 * peticiones: sondea `altas_cola.php`
 * (tabla `altas`, la cola que llena registro.html/crear_cuenta.php) y da de
 * alta jugadores nuevos en el panel de agentes de ESE cliente, en vez de solo
 * espejar los que ya existen.
 *
 * Usa la imagen ganamos-bot:latest, que incluye
 * bot_crear_jugador.py, bot_cargar_fichas.py y sync_usuarios.py copiados,
 * ver bot/Dockerfile) -- de hecho el CMD default de la imagen YA es
 * bot_crear_jugador.py --headless; acá se lo pasa explícito igual, por
 * claridad y para no depender de que el default de la imagen no cambie.
 *
 * Contenedor separado del sondeador de peticiones (nombre `altas-<slug>`):
 * un fallo en uno no tira abajo al otro. El sync legacy ya no se provisiona.
 */
function asegurar_bot_altas($c, $cfg) {
    $slug = preg_replace('/[^a-z0-9_-]/i', '', (string) $c['slug']);
    if (tiene_bot_propio($slug)) { return 'sin bot de altas (lo atiende su contenedor propio)'; }
    $user = (string) ($c['agente_usuario'] ?? '');
    $pass = (string) ($c['agente_password'] ?? '');
    $altasPropias = !empty($c['altas_propias']);

    /* ===================================================================
     * COMPATIBILIDAD CON TENANTS LEGACY. Las filas antiguas con
     * altas_propias=0 siguen usando la cuenta global si está configurada.
     * Todo cliente nuevo nace con altas_propias=1 y usa exclusivamente sus
     * credenciales, para que jugadores y operaciones queden bajo su agente.
     *
     * SOLO EL BOT DE ALTAS. El de sync sigue con las credenciales del
     * cliente: espeja SUS jugadores contra SU base, y mezclarlo le volcaría
     * nuestro padrón adentro.
     *
     * LO QUE HAY QUE SABER ANTES DE PRENDERLO, porque no es gratis. El
     * nombre de usuario es único en toda la plataforma, pero la PERTENENCIA
     * es por agente: el jugador queda colgando de la cuenta que lo creó. Con
     * esto activo, los jugadores de un cliente quedan en NUESTRA estructura,
     * y entonces:
     *
     *   - no aparecen en el panel de ese cliente;
     *   - él no les puede cargar fichas -- el panel contesta
     *     "User ID <nuestro> is not in user ID <jugador> structure", que es
     *     exactamente el incidente del 29/09/2026 (holabeto299 y
     *     holacarmendaianasoledadgomez491);
     *   - las fichas que se les carguen salen de NUESTRO saldo de agente.
     *
     * O sea que resuelve el alta y mueve el problema al depósito. Se conserva
     * solo para filas legacy que ya eligieron el circuito global; el alta de
     * clientes nuevos no puede entrar en ese modo por defecto.
     * =================================================================== */
    $userGlobal = trim((string) ($cfg['ALTAS_PANEL_USER'] ?? ''));
    $passGlobal = trim((string) ($cfg['ALTAS_PANEL_PASS'] ?? ''));
    if (!$altasPropias && $userGlobal !== '' && $passGlobal !== '') {
        $user = $userGlobal;
        $pass = $passGlobal;
    }

    if ($slug === '' || $user === '' || $pass === '') {
        return 'sin bot de altas (faltan credenciales de agente)';
    }

    $ruta = preg_replace('/[^a-z0-9-]/i', '', (string)($c['ruta_slug'] ?? $slug));
    $base = 'https://' . $c['dominio'] . (!empty($c['path_tenant']) ? '/' . $ruta : '');

    $name = 'altas-' . $slug;
    /* ANTES DE NADA: ¿esa URL es la suya? Ver destino_inseguro(). */
    $mal = destino_inseguro($c, $base);
    if ($mal !== '') {
        frenar_bot_mal_apuntado($name, $slug, $mal);
        return 'bot de altas FRENADO: ' . $mal;
    }

    $existe = trim((string) shell_exec('docker ps -aq --filter ' . escapeshellarg('name=^' . $name . '$') . ' 2>/dev/null'));
    if ($existe !== '') {
        // Un contenedor parado también aparece en `docker ps -aq`. Antes se
        // devolvía "ya existía" sin comprobar si seguía ejecutándose, y el
        // portal podía declarar lista una conexión que nunca procesaría altas.
        $corriendo = trim((string) shell_exec('docker ps -q --filter ' . escapeshellarg('name=^' . $name . '$') . ' 2>/dev/null'));
        if ($corriendo !== '' && !bot_creds_cambiaron($name, $user, $pass) && !bot_imagen_actualizada($name)) {
            return 'bot de altas ya existía';
        }
        shell_exec('docker rm -f ' . escapeshellarg($name) . ' 2>/dev/null');
        echo date('c') . " bot-altas $slug: credenciales nuevas -> recreando el contenedor\n";
    }

    $img = trim((string) shell_exec("docker images -q ganamos-bot:latest 2>/dev/null"));
    if ($img === '') {
        return 'bot de altas NO: falta la imagen ganamos-bot:latest (construíla en ~/Bot-python)';
    }

    $apiKey = '';
    if (is_file('/var/www/api/config.local.php')) {
        $a = require '/var/www/api/config.local.php';
        $apiKey = is_array($a) ? ($a['BOT_API_KEY'] ?? '') : '';
    }

    // Volumen propio: cada proceso guarda su
    // propia sesión de Playwright (estado_sesion.json) en su carpeta, no se
    // pisan entre sí aunque compartan las mismas credenciales de agente.
    @mkdir('/opt/bots-altas/' . $slug, 0750, true);

    /* RESETEAR EL ENDPOINT HORNEADO SI APUNTA A OTRO DOMINIO. Mismo motivo que
       en scripts/arreglar-bot-altas.sh (bloque 2.b): el fast-path guarda la
       URL ABSOLUTA del alta en alta_endpoint.json y la usa tal cual. Recrear
       el contenedor con PANEL_URL nuevo NO lo mueve -- el archivo vive en el
       volumen /opt/bots-altas/<slug> y sobrevive. Sin esto, mover el dominio
       deja las altas del cliente yendo al viejo, en silencio. */
    resetear_endpoint_horneado('/opt/bots-altas/' . $slug, PANEL_CREATE_URL, $slug);

    $cmd = 'docker run -d '
         . '--name ' . escapeshellarg($name) . ' '
         . '--restart unless-stopped --shm-size 1g --init '
         . '-e ' . escapeshellarg('PANEL_USER=' . $user) . ' '
         . '-e ' . escapeshellarg('PANEL_PASS=' . $pass) . ' '
         . '-e ' . escapeshellarg('LOGIN_URL=' . PANEL_LOGIN_URL) . ' '
         . '-e ' . escapeshellarg('PANEL_URL=' . PANEL_CREATE_URL) . ' '
         . '-e ' . escapeshellarg('PANEL_DOMINIOS=' . PANEL_DOMINIOS_CSV) . ' '
         . '-e ' . escapeshellarg('API_URL=' . $base . '/gp-api/altas_cola.php') . ' '
         . '-e ' . escapeshellarg('API_KEY=' . $apiKey) . ' '
         . '-v ' . escapeshellarg('/opt/bots-altas/' . $slug . ':/datos') . ' '
         . 'ganamos-bot:latest python /app/bot_crear_jugador.py --headless 2>&1';

    $out = trim((string) shell_exec($cmd));
    if (preg_match('/^[0-9a-f]{12,}$/i', $out)) {
        return 'bot de altas levantado';
    }
    return 'bot de altas NO arrancó: ' . substr($out, 0, 120);
}

/**
 * Asegura un vigilante WAF por cliente. Solo recibe la URL y clave de SU API:
 * no tiene credenciales de Ganamos, datos de jugadores ni acceso al socket
 * Docker. La recuperación propiamente dicha es una operación privada y
 * acotada de altas_cola.php.
 */
function asegurar_bot_watchdog_altas($c, $estadoAltas = '') {
    static $imagenWatchdogOk = null;
    $slug = preg_replace('/[^a-z0-9_-]/i', '', (string)($c['slug'] ?? ''));
    if ($slug === '' || tiene_bot_propio($slug)) {
        return 'watchdog omitido (este tenant usa el creador principal)';
    }
    if (strpos((string)$estadoAltas, 'sin bot de altas') !== false
        || strpos((string)$estadoAltas, 'FRENADO') !== false) {
        return 'watchdog omitido (no hay bot de altas habilitado para este tenant)';
    }
    $apiKey = '';
    if (is_file('/var/www/api/config.local.php')) {
        $a = require '/var/www/api/config.local.php';
        $apiKey = is_array($a) ? (string)($a['BOT_API_KEY'] ?? '') : '';
    }
    if (strlen($apiKey) < 16) {
        return 'watchdog NO levantado: falta BOT_API_KEY';
    }

    $ruta = preg_replace('/[^a-z0-9-]/i', '', (string)($c['ruta_slug'] ?? $slug));
    $base = 'https://' . $c['dominio'] . (!empty($c['path_tenant']) ? '/' . $ruta : '');
    $mal = destino_inseguro($c, $base);
    if ($mal !== '') {
        return 'watchdog FRENADO: ' . $mal;
    }
    $apiUrl = $base . '/gp-api/altas_cola.php';
    $name = 'altas-waf-' . $slug;
    $filtro = 'name=^' . $name . '$';
    $id = trim((string)shell_exec('docker ps -aq --filter ' . escapeshellarg($filtro) . ' 2>/dev/null'));
    // Comparar el identificador completo con el mismo formato que devuelve
    // `docker inspect .Image` (sha256:...). `docker images -q` omite ese
    // prefijo, por lo que una comparación directa recrearía el watchdog en
    // cada pasada del cron aunque siguiera usando la imagen correcta.
    $imagen = trim((string)shell_exec('docker image inspect --format '
        . escapeshellarg('{{.Id}}') . ' ganamos-bot:latest 2>/dev/null'));
    if ($imagen === '') {
        return 'watchdog NO levantado: falta la imagen ganamos-bot:latest';
    }
    if ($imagenWatchdogOk === null) {
        $check = 'docker run --rm --entrypoint python ganamos-bot:latest -c '
            . escapeshellarg('import os,sys; sys.exit(0 if os.path.isfile("/app/bot.py") else 1)')
            . ' >/dev/null 2>&1 && echo ok || echo no';
        $imagenWatchdogOk = trim((string)shell_exec($check)) === 'ok';
    }
    if (!$imagenWatchdogOk) {
        return 'watchdog pendiente: la imagen todavía no contiene bot.py';
    }

    if ($id !== '') {
        $corriendo = trim((string)shell_exec('docker ps -q --filter ' . escapeshellarg($filtro) . ' 2>/dev/null'));
        $env = (string)shell_exec('docker inspect --format '
            . escapeshellarg('{{range .Config.Env}}{{println .}}{{end}}')
            . ' ' . escapeshellarg($name) . ' 2>/dev/null');
        $imagenActual = trim((string)shell_exec('docker inspect --format '
            . escapeshellarg('{{.Image}}') . ' ' . escapeshellarg($name) . ' 2>/dev/null'));
        $configOk = strpos($env, 'API_URL=' . $apiUrl . "\n") !== false
            && strpos($env, 'API_KEY=' . $apiKey . "\n") !== false;
        if ($corriendo !== '' && $configOk && $imagenActual === $imagen) {
            return 'watchdog ya existía';
        }
        shell_exec('docker rm -f ' . escapeshellarg($name) . ' 2>/dev/null');
    }

    $cmd = 'docker run -d --name ' . escapeshellarg($name)
         . ' --restart unless-stopped --init'
         . ' -e ' . escapeshellarg('API_URL=' . $apiUrl)
         . ' -e ' . escapeshellarg('API_KEY=' . $apiKey)
         . ' -e WATCHDOG_SEGUNDOS=60'
         . ' ganamos-bot:latest python /app/bot.py 2>&1';
    $out = trim((string)shell_exec($cmd));
    return preg_match('/^[0-9a-f]{12,}$/i', $out)
        ? 'watchdog levantado'
        : 'watchdog NO arrancó: ' . substr($out, 0, 120);
}

// ---------------------------------------------------------------------------
// Pasada 1: provisionar clientes nuevos (base + DNS)
// ---------------------------------------------------------------------------
$pend = $pdo->query(
    "SELECT id, slug, dominio, db_nombre, path_tenant FROM clientes
     WHERE aprovisionado = 0 AND estado = 'activo' AND db_nombre IS NOT NULL"
)->fetchAll();

foreach ($pend as $c) {
    $db = $c['db_nombre'];

    if (!preg_match('/^[a-z0-9_]+$/i', $db)) {
        marcar($pdo, $c['id'], false, 'nombre de base inválido: ' . $db);
        echo date('c') . " ERROR {$c['slug']}: nombre inválido\n";
        continue;
    }

    /* La base se nombra a partir del slug, pero puede haber quedado una base
       huérfana de una prueba anterior con ese mismo nombre. `CREATE DATABASE
       IF NOT EXISTS` + saltar la plantilla cuando existe `usuarios` la
       adoptaría silenciosamente y mezclaría jugadores. Cada base nueva recibe
       una identidad inmutable; solo se reusa si coincide con el id y slug que
       la reclaman en el plano de control. */
    try {
        $qExisteDb = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?'
        );
        $qExisteDb->execute([$db]);
        $dbYaExiste = (int)$qExisteDb->fetchColumn() > 0;
    } catch (Throwable $e) {
        marcar($pdo, $c['id'], false, 'no pude verificar si la base ya existía: ' . $e->getMessage());
        echo date('c') . " ERROR {$c['slug']}: no se pudo verificar la base\n";
        continue;
    }

    if ($dbYaExiste) {
        $marcaExiste = trim((string)shell_exec(
            'mariadb ' . escapeshellarg($db)
            . " -N -e \"SHOW TABLES LIKE 'gp_tenant_identity'\" 2>/dev/null"
        ));
        if ($marcaExiste !== '') {
            $identidad = trim((string)shell_exec(
                'mariadb ' . escapeshellarg($db)
                . ' -N -e ' . escapeshellarg('SELECT CONCAT(tenant_id, "|", tenant_slug) FROM gp_tenant_identity LIMIT 1')
                . ' 2>/dev/null'
            ));
            $esperada = (int)$c['id'] . '|' . (string)$c['slug'];
            if ($identidad !== $esperada) {
                marcar($pdo, $c['id'], false, 'base ocupada por otra identidad (se esperaba ' . $esperada . ')');
                echo date('c') . " ERROR {$c['slug']}: base ocupada por otra identidad; aprovisionamiento frenado\n";
                continue;
            }
        } else {
            $tablasPrevias = trim((string)shell_exec(
                'mariadb ' . escapeshellarg($db) . ' -N -e "SHOW TABLES" 2>/dev/null'
            ));
            if ($tablasPrevias !== '') {
                marcar($pdo, $c['id'], false, 'base preexistente con tablas pero sin identidad; requiere revisión manual');
                echo date('c') . " ERROR {$c['slug']}: base preexistente sin identidad; aprovisionamiento frenado para proteger datos\n";
                continue;
            }
        }
    }

    // crear base + grant (root por socket)
    $o1 = [];
    $sql = "CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; "
         . "GRANT ALL PRIVILEGES ON `$db`.* TO '{$cfg['DB_USER']}'@'localhost'; FLUSH PRIVILEGES;";
    exec('mariadb -e ' . escapeshellarg($sql) . ' 2>&1', $o1, $r1);
    if ($r1 !== 0) {
        marcar($pdo, $c['id'], false, 'crear/grant: ' . implode(' ', $o1));
        echo date('c') . " ERROR {$c['slug']}: " . implode(' ', $o1) . "\n";
        continue;
    }

    // La marca queda desde antes de cargar el esquema: si el cron se corta a
    // mitad, la próxima pasada puede retomar solo ESTA base y no adoptar otra.
    $tenantId = (int)$c['id'];
    $tenantSlug = (string)$c['slug']; // slug ya validado al crear el cliente
    $marcaSql = "CREATE TABLE IF NOT EXISTS gp_tenant_identity ("
              . "tenant_id INT NOT NULL PRIMARY KEY, tenant_slug VARCHAR(60) NOT NULL UNIQUE, "
              . "created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB; "
              . "INSERT IGNORE INTO gp_tenant_identity (tenant_id,tenant_slug) VALUES ("
              . $tenantId . "," . escapeshellarg($tenantSlug) . ");";
    exec('mariadb ' . escapeshellarg($db) . ' -e ' . escapeshellarg($marcaSql) . ' 2>&1', $oMarca, $rMarca);
    if ($rMarca !== 0) {
        marcar($pdo, $c['id'], false, 'no pude fijar identidad de base: ' . implode(' ', $oMarca));
        echo date('c') . " ERROR {$c['slug']}: no se pudo fijar identidad de base\n";
        continue;
    }
    $identidad = trim((string)shell_exec(
        'mariadb ' . escapeshellarg($db)
        . ' -N -e ' . escapeshellarg('SELECT CONCAT(tenant_id, "|", tenant_slug) FROM gp_tenant_identity LIMIT 1')
        . ' 2>/dev/null'
    ));
    if ($identidad !== $tenantId . '|' . $tenantSlug) {
        marcar($pdo, $c['id'], false, 'la identidad de base no coincide; aprovisionamiento frenado');
        echo date('c') . " ERROR {$c['slug']}: identidad de base no coincide\n";
        continue;
    }

    // esquema solo si la base está vacía (idempotente)
    $yaTiene = trim((string) shell_exec(
        'mariadb ' . escapeshellarg($db) . " -N -e \"SHOW TABLES LIKE 'usuarios'\" 2>/dev/null"
    ));
    if ($yaTiene === '') {
        exec('mariadb ' . escapeshellarg($db) . ' < ' . escapeshellarg($PLANTILLA) . ' 2>&1', $o2, $r2);
        if ($r2 !== 0) {
            marcar($pdo, $c['id'], false, 'cargar esquema: ' . implode(' ', $o2));
            echo date('c') . " ERROR {$c['slug']}: esquema " . implode(' ', $o2) . "\n";
            continue;
        }
    }

    // Migraciones versionadas (api/sql/*.sql): la plantilla es el esquema
    // base, pero las tablas/columnas que se fueron agregando después viven en
    // git como migraciones. Se corren SIEMPRE (son idempotentes:
    // CREATE TABLE IF NOT EXISTS / ADD COLUMN IF NOT EXISTS), así un cliente
    // nuevo queda al día sin mantener la plantilla a mano. git es la fuente
    // de verdad.
    //
    // A los clientes YA aprovisionados los actualiza la pasada 1.5, no esta
    // linea: aca adentro solo entran los que tienen aprovisionado = 0.
    $migMsg = aplicar_migraciones($db);
    if ($migMsg !== '') { echo date('c') . " {$c['slug']} migraciones: $migMsg\n"; }
    if (strpos($migMsg, 'con error') !== false || strpos($migMsg, 'sin carpeta') === 0) {
        marcar($pdo, $c['id'], false, 'migraciones incompletas: ' . $migMsg);
        echo date('c') . " ERROR {$c['slug']}: migraciones incompletas; workers no se habilitan\n";
        continue;
    }

    /* El acceso al CRM que se cargo en el alta (migracion 08 del control):
       crear el operador ADMIN en la base recien nacida, en esta misma pasada.
       Sin esto el cliente tenia un CRM al que no podia entrar hasta que
       alguien volviera al boton "Operadores". Best-effort con aviso: si
       falla, el cliente queda aprovisionado igual (el boton Operadores sigue
       siendo el plan B) pero el log lo dice. Idempotente: el hash vive en el
       control y el upsert da lo mismo corrido dos veces. */
    $opMsg = crm_operador_crear($pdo, $cfg, (int) $c['id'], $db);
    if ($opMsg !== '') { echo date('c') . " {$c['slug']} operador CRM: $opMsg\n"; }

    // Por-path: comparte el dominio del operador, que ya tiene DNS. No hay
    // subdominio propio que crear.
    if (!empty($c['path_tenant'])) {
        list($dnsOk, $dnsMsg) = array(true, 'cliente por-path, sin DNS propio');
    } else {
        list($dnsOk, $dnsMsg) = cf_dns_upsert($c['dominio'], $cfg);
    }
    marcar($pdo, $c['id'], true, 'base ok; ' . $dnsMsg);
    echo date('c') . " OK {$c['slug']} -> base $db; $dnsMsg\n";
}

// ---------------------------------------------------------------------------
// Pasada 1.5: mantener AL DIA las migraciones de los clientes que YA estan
// aprovisionados.
//
// POR QUE EXISTE ESTA PASADA (el bug que arregla)
//
// aplicar_migraciones() se llamaba UNICAMENTE dentro de la pasada 1, que
// selecciona `WHERE aprovisionado = 0`. Un cliente ya aprovisionado no vuelve
// a entrar ahi NUNCA, asi que las migraciones nuevas llegaban solo a los
// clientes NUEVOS. El comentario de la pasada 1 decia lo contrario ("uno viejo
// se actualiza solo en la proxima corrida") y DEPLOY.md lo repetia, asi que
// todos dabamos por hecho que se aplicaban solas.
//
// El resultado se pagaba siempre igual: se desplegaba codigo que usaba una
// columna nueva, la columna no existia en la base del cliente, y el endpoint
// tiraba 500 o la vista quedaba vacia -- sin que nada dijera por que. Paso con
// las migraciones 35, 36, 37 y 40.
//
// Las migraciones son idempotentes (CREATE TABLE IF NOT EXISTS / ADD COLUMN IF
// NOT EXISTS), asi que correrlas de mas no cuesta nada; igual solo se corren
// cuando la HUELLA del contenido de api/sql/ cambio respecto de lo ya aplicado
// en esa base, para no gastar 45 statements por cliente por minuto.
// ---------------------------------------------------------------------------
$huellaHoy = migraciones_huella();
if ($huellaHoy !== '') {
    $puestos = $pdo->query(
        "SELECT slug, db_nombre FROM clientes
          WHERE aprovisionado = 1 AND estado = 'activo' AND db_nombre IS NOT NULL"
    )->fetchAll();

    foreach ($puestos as $c) {
        $db = (string) $c['db_nombre'];
        if (!preg_match('/^[a-z0-9_]+$/i', $db)) { continue; }
        if (huella_leer($db) === $huellaHoy) { continue; }   // ya esta al dia

        $msg = aplicar_migraciones($db);
        echo date('c') . " migraciones {$c['slug']}: $msg\n";
        // La huella se guarda SOLO si no hubo errores: si una migracion fallo,
        // la proxima corrida tiene que volver a intentarlo en vez de dar por
        // hecho que quedo al dia.
        if (strpos($msg, 'error') === false) {
            huella_guardar($db, $huellaHoy);
        }
    }
}

// Clientes "solo bandeja": dejar el chat apagado en su base (2da capa; el
// candado real lo aplica el chatbot leyendo el control). Best-effort.
sincronizar_modo_ia($pdo, $cfg);
sincronizar_modo_recargas($pdo, $cfg);

// ---------------------------------------------------------------------------
// ALTAS COLGADAS EN LA COLA DE UN CLIENTE.
//
// PASO DE VERDAD (01/10/2026). Nahuel: *"sigue tardando el alta de usuario,
// por ejemplo desde mi cliente ganamoscrm.online/leandro/registro.html"*. No
// tardaba: no salia nunca. Su cola tenia 2 altas, la mas vieja de 42 minutos,
// con `intentos: 0` y sin un solo mensaje -- o sea que NADIE las habia tocado.
// El bot de ese cliente no existia.
//
// EL AVISO YA EXISTIA Y NO ALCANZABA, que es lo que hace que esto valga la
// pena. `alta_avisar_trabadas()` (api/altas_lib.php, del 04/09/2026) detecta
// exactamente este caso y lo dice bien -- "pendientes que nadie tomo: el bot no
// esta sondeando". Pero avisa por el Telegram DEL TENANT donde corre, y un
// cliente recien dado de alta no tiene Telegram configurado. El aviso se
// generaba y no lo recibia nadie.
//
// Y ADEMAS ES NUESTRO PROBLEMA, NO SUYO: el bot de un cliente lo levanta este
// archivo. El unico que puede arreglarlo somos nosotros, asi que el aviso tiene
// que llegar a nuestro lado. Por eso vive aca y no alla.
//
// Se mira la cola de CADA cliente y, si hay algo esperando, si existe el
// contenedor que deberia atenderla. Las dos respuestas juntas distinguen los
// dos problemas, que se arreglan en lugares distintos:
//   sin contenedor  -> falta levantarlo (casi siempre: el cliente no cargo sus
//                      credenciales de agente, y sin ellas no hay bot)
//   con contenedor  -> el bot vive pero no saca trabajo (sesion, API key, WAF)
// ---------------------------------------------------------------------------
const ALTAS_COLGADAS_MIN = 15;   // debajo de esto es el backoff normal

try {
    $conCola = $pdo->query(
        "SELECT id, slug, nombre, db_nombre, agente_usuario
           FROM clientes
          WHERE estado = 'activo' AND db_nombre IS NOT NULL AND db_nombre <> ''
          ORDER BY slug"
    )->fetchAll();
} catch (Throwable $e) {
    $conCola = [];
    echo date('c') . " no pude listar clientes para revisar sus colas: " . $e->getMessage() . "\n";
}

foreach ($conCola as $c) {
    $slug = preg_replace('/[^a-z0-9_-]/i', '', (string) $c['slug']);
    if ($slug === '' || tiene_bot_propio($slug)) { continue; }   // el nuestro ya se vigila aparte

    try {
        $pc = new PDO(
            'mysql:host=' . $cfg['DB_HOST'] . ';dbname=' . $c['db_nombre'] . ';charset=utf8mb4',
            $cfg['DB_USER'], $cfg['DB_PASS'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        /* Solo las que el bot PUEDE crear: sin password no hay nada que
           tipear, y esa fila no sale igual (mismo criterio que
           alta_avisar_trabadas). `intentos` separa "nadie la toco" de "se
           intento y fallo". */
        $q = $pc->prepare(
            "SELECT COUNT(*) AS n,
                    MAX(TIMESTAMPDIFF(MINUTE, pedido_en, NOW())) AS espera,
                    SUM(intentos = 0) AS sin_tocar
               FROM altas
              WHERE estado IN ('pendiente', 'procesando')
                AND password IS NOT NULL
                AND pedido_en <= NOW() - INTERVAL ? MINUTE"
        );
        $q->execute([ALTAS_COLGADAS_MIN]);
        $r = $q->fetch();
    } catch (Throwable $e) {
        // Una base caida o sin la tabla no es un cliente con la cola trabada.
        continue;
    }

    $n = (int) ($r['n'] ?? 0);
    if ($n < 1) { continue; }

    $name   = 'altas-' . $slug;
    $existe = trim((string) shell_exec(
        'docker ps -q --filter ' . escapeshellarg('name=^' . $name . '$') . ' 2>/dev/null'
    )) !== '';

    /* "EXISTE" NO ES "FUNCIONA", y confundirlos manda a buscar al lugar
       equivocado. Un contenedor con `--restart unless-stopped` que arranca,
       se muere y Docker relanza aparece en `docker ps` como si estuviera
       sano -- `Up 19 seconds` sobre un `Created 2 days ago`.
       Paso el 03/10/2026: el bot de un cliente llevaba dos dias asi y este
       mismo aviso decia "bot: existe", que es exactamente lo contrario de lo
       que habia que mirar.
       RestartCount lo dice sin ambiguedad: un bot sano no se reinicia. */
    $reinicios = 0;
    if ($existe) {
        $rc = trim((string) shell_exec(
            'docker inspect --format ' . escapeshellarg('{{.RestartCount}}')
            . ' ' . escapeshellarg($name) . ' 2>/dev/null'
        ));
        if ($rc !== '' && ctype_digit($rc)) { $reinicios = (int) $rc; }
    }
    $enBucle = $existe && $reinicios >= 3;

    $sinCreds = trim((string) ($c['agente_usuario'] ?? '')) === '';
    $arreglo  = $enBucle
        ? "El contenedor $name SE ESTA REINICIANDO SOLO ($reinicios veces): arranca, se muere y "
          . "Docker lo relanza. La causa tipica es que el panel le rechaza el login -- las "
          . "credenciales estan cargadas pero no entran (un typo, o se cambio la clave). "
          . "Confirmalo con `docker logs --tail 40 $name` y corregilas en el CRM del cliente."
        : ($existe
            ? "El contenedor $name EXISTE y no se reinicia, pero no saca trabajo. Mira "
              . "`docker logs --tail 50 $name`: sesion vencida, API key, o el panel rechazandolo."
            : ($sinCreds
                ? "No hay contenedor $name porque el cliente todavia no cargo sus credenciales "
                  . "de agente. Las carga EL en su CRM: Configuracion -> Integracion con ganamos. "
                  . "Sin eso no se le puede levantar el bot y sus altas no van a salir nunca."
                : "No hay contenedor $name y las credenciales ESTAN cargadas: la proxima pasada "
                  . "deberia levantarlo. Si no lo hace, mira la salida de este mismo script."));

    $comoEsta = !$existe ? 'NO existe'
              : ($enBucle ? "reiniciandose ($reinicios veces)" : 'existe');

    echo date('c') . " ALTAS COLGADAS $slug: $n esperando, la mas vieja hace "
       . (int) ($r['espera'] ?? 0) . " min (bot: $comoEsta)\n";

    /* La clave lleva el slug y el estado del bot, no la cantidad: si llevara el
       numero, cada alta nueva seria un aviso. Asi es uno por cliente y por
       problema, y vuelve a sonar si el problema cambia. */
    avisar_plataforma('altas_colgadas',
        '🔴 Un cliente tiene altas que no salen', [
                'Cliente'  => (string) ($c['nombre'] ?? $slug) . " ($slug)",
                'Esperando' => $n . ' alta(s), la mas vieja hace ' . (int) ($r['espera'] ?? 0) . ' min'
                             . ((int) ($r['sin_tocar'] ?? 0) === $n
                                ? ' — NINGUNA fue intentada: no hay quien las tome.'
                                : ''),
                'Que hacer' => $arreglo,
                'Ojo'       => 'El jugador ya se registro y esta esperando su cuenta. '
                             . 'Su CRM no avisa de esto si el cliente no configuro Telegram.',
    ], 'altas_colgadas:' . $slug . ':' . $comoEsta);
}

// ---------------------------------------------------------------------------
// DOS CLIENTES CON LA MISMA BASE. Lo peor que puede pasarle a un multi-cliente.
//
// PASO DE VERDAD (24/09/2026): el cliente `ganamos` tenia db_nombre =
// u722310012_fauno888, que es la base de `ganamoscrm` -- la nuestra. Su CRM
// resolvia a NUESTROS datos: nuestros jugadores, nuestra plata, nuestras
// conversaciones.
//
// Lo unico que lo estaba conteniendo era un accidente: su operador `alejandro`
// nunca se creo en esa base, asi que no podia entrar. El sintoma con el que
// llego el reporte --"un agente no puede ingresar con su usuario"-- era el
// bug que impedia una fuga de datos.
//
// NO PUDO SALIR DEL CODIGO. panel.php calcula db_nombre = 'gp_' . slug al dar
// de alta (para `ganamos` da `gp_ganamos`, que existe y tiene sus datos), y el
// editar excluye ese campo a proposito. Se cambio a mano en la base. Y
// justamente por eso hace falta el chequeo: contra un UPDATE a mano no protege
// ninguna validacion de formulario.
// ---------------------------------------------------------------------------
try {
    $dup = $pdo->query(
        "SELECT db_nombre, COUNT(*) AS n, GROUP_CONCAT(slug ORDER BY slug) AS slugs
           FROM clientes
          WHERE db_nombre IS NOT NULL AND db_nombre <> '' AND estado = 'activo'
          GROUP BY db_nombre HAVING n > 1"
    )->fetchAll();
    if ($dup) {
        $lineas = [];
        foreach ($dup as $d) {
            $lineas[] = $d['slugs'] . ' comparten la base ' . $d['db_nombre'];
        }
        $txt = "DOS CLIENTES ACTIVOS APUNTAN A LA MISMA BASE:
· "
             . implode("
· ", $lineas)
             . "

Cada uno ve los jugadores, la plata y los chats del otro. "
             . "El db_nombre correcto de un cliente es 'gp_' + su slug; revisalo "
             . "en goldpaw_control.clientes ANTES de que alguno pueda entrar.";
        echo date('c') . " CLIENTES COMPARTIENDO BASE: " . implode(' | ', $lineas) . "
";
        avisar_plataforma('bases_compartidas', '🚨 Dos clientes comparten base',
                          ['Detalle' => "
" . $txt], 'bases_compartidas');
    }
} catch (Throwable $e) {
    echo date('c') . " no pude revisar bases compartidas: " . $e->getMessage() . "
";
}

// ---------------------------------------------------------------------------
// BASES HUERFANAS: existen, pero el sistema de migraciones no las ve.
//
// EL PROBLEMA, MEDIDO EL 24/09/2026. La pasada de arriba recorre `clientes`
// WHERE aprovisionado = 1 AND estado = 'activo'. Una base que no figure ahi
// --porque se creo a mano, porque le dieron de baja el registro, porque el
// slug se escribio mal-- no recibe NINGUNA migracion, y nada lo dice.
//
// Se veia asi cuando se busco a proposito:
//
//     u722310012_fauno888   46 tablas   escrita hoy      <- viva
//     gp_ganamos            46 tablas   escrita ayer     <- viva
//     gp_online             44 tablas   15/09            <- huerfana
//     gp_casinotest         44 tablas   15/09            <- huerfana
//
// DOS TABLAS DE DIFERENCIA. Ese es el atraso acumulado, y es exactamente el
// modo de fallar que mas cuesta en este proyecto: no se rompe nada visible, el
// CRM abre, el chat contesta, y el dia que algo consulte una columna que no
// existe el error no se va a parecer en nada a la causa.
//
// Hoy no habia ninguna huerfana EN USO, y por eso conviene el aviso ahora: el
// dia que la haya, va a ser un cliente que paga. Y ya hay evidencia de que la
// tabla `clientes` se escribe a mano y con erratas -- ahi figura un slug que
// dice `cleinte3`.
//
// NO SE MIGRAN SOLAS A PROPOSITO. Una base que nadie declaro puede ser una
// copia de seguridad, un experimento, o la mitad de una mudanza. Correrle
// migraciones encima es tomar una decision sobre datos de alguien sin que nadie
// la haya pedido. Se avisa, y decide una persona.
// ---------------------------------------------------------------------------
try {
    $declaradas = [];
    foreach ($pdo->query("SELECT db_nombre FROM clientes WHERE db_nombre IS NOT NULL")
                 ->fetchAll(PDO::FETCH_COLUMN) as $d) {
        $declaradas[strtolower((string) $d)] = true;
    }
    // Las de sistema y el propio plano de control no son de nadie.
    $propias = ['information_schema' => 1, 'performance_schema' => 1,
                'mysql' => 1, 'sys' => 1, 'goldpaw_control' => 1];

    /* QUE ES "UNA BASE NUESTRA". No el nombre: la FORMA.
       El primer intento filtraba por prefijo (gp_, goldpaw_) y dejaba un
       agujero grande -- nuestra propia base de produccion se llama
       `u722310012_fauno888`, de la epoca de Hostinger, asi que una huerfana
       con ese estilo de nombre se escapaba justo.
       Tener a la vez `usuarios` y `conversaciones` es una firma inconfundible
       de nuestro esquema, y no la cumple ninguna base ajena que viva en el
       mismo MySQL (wordpress usa wp_users; n8n y chatwoot ni siquiera estan
       en MySQL). Asi el aviso no nombra cosas que no son nuestras, que es lo
       que hace que un canal se deje de mirar. */
    $nuestras = [];
    $st = $pdo->query(
        "SELECT table_schema, COUNT(*) AS n
           FROM information_schema.tables
          WHERE table_name IN ('usuarios','conversaciones')
          GROUP BY table_schema HAVING n = 2"
    );
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $s) { $nuestras[] = (string) $s; }

    $huerfanas = [];
    foreach ($nuestras as $base) {
        $b = strtolower($base);
        if (isset($propias[$b]) || isset($declaradas[$b])) { continue; }

        $cuando = '?';
        $tablas = '?';
        try {
            $q2 = $pdo->prepare(
                "SELECT COUNT(*) AS tablas, MAX(update_time) AS cuando
                   FROM information_schema.tables WHERE table_schema = ?"
            );
            $q2->execute([$base]);
            $r2 = $q2->fetch(PDO::FETCH_ASSOC) ?: [];
            $tablas = (string) ($r2['tablas'] ?? '?');
            $cuando = (string) ($r2['cuando'] ?: 'nunca');
        } catch (Throwable $e) { /* sin permiso: se informa igual */ }
        /* Se informa la CANTIDAD DE TABLAS porque es la que hace visible el
           atraso: el 24/09/2026 las vivas tenian 46 y las huerfanas 44. */
        $huerfanas[] = "$base ($tablas tablas, ultima escritura: $cuando)";
    }

    if ($huerfanas) {
        $texto = "Existen pero NO figuran en `clientes`, asi que no reciben "
               . "migraciones y nadie las mantiene:
· " . implode("
· ", $huerfanas)
               . "

Si alguna esta EN USO hay que darla de alta; si son restos, "
               . "conviene respaldarlas y borrarlas. Mientras esten asi, se van "
               . "quedando atras del esquema en silencio.";
        echo date('c') . " bases huerfanas: " . implode(', ', $huerfanas) . "
";
        if (is_file(__DIR__ . '/../api/telegram_lib.php')) {
            require_once __DIR__ . '/../api/telegram_lib.php';
            if (function_exists('tg_evento')) {
                /* Clave propia y no 'salud': este no es un problema de un
                   cliente puntual sino del plano de control, y mezclarlo con
                   los otros haria que el dedupe de uno tape al otro.

                   PDO en null A PROPOSITO: esto no es de ningun cliente, es
                   nuestro, asi que va al Telegram del SERVER
                   (TELEGRAM_BOT_TOKEN de config.local.php) y no al de un
                   casino ajeno, que no tiene nada que hacer con nuestras
                   bases. */
                $salio = tg_evento(null, 'bases_huerfanas', '🗃️ Bases sin dueño',
                                   ['Detalle' => "
" . $texto], 'bases_huerfanas');
                /* SI EL AVISO NO SALE, QUE SE SEPA. Un aviso sobre cosas que
                   fallan en silencio, fallando en silencio, seria el colmo:
                   quedaria la sensacion de que esto esta vigilado cuando no lo
                   esta. Pasa con TELEGRAM_BOT_TOKEN sin configurar. */
                if (!$salio) {
                    echo date('c') . " OJO: no se pudo avisar por Telegram "
                       . "(revisa TELEGRAM_BOT_TOKEN/TELEGRAM_CHAT_ID en config.local.php)
";
                }
            }
        }
    }
} catch (Throwable $e) {
    // Sin permiso para SHOW DATABASES: se sigue. Es un chequeo, no una tarea.
    echo date('c') . " no pude revisar bases huerfanas: " . $e->getMessage() . "
";
}

// ---------------------------------------------------------------------------
// Pasada 2: retirar sincronizadores redundantes y asegurar los workers de cada
// CRM. Los validadores manejan credenciales faltantes y bajan cualquier
// contenedor viejo autenticado con una contraseña que el cliente quitó.
// ---------------------------------------------------------------------------
/* Se recorren todos los clientes activos, incluso sin credenciales. Así los
   helpers pueden retirar workers antiguos que conservarían una clave obsoleta;
   los que sí necesitan iniciar sesión validan sus credenciales por separado. */

$colPlataforma = tiene_columna_plataforma_juego($pdo)
    ? 'plataforma_juego'
    : "'ganamos_online' AS plataforma_juego";
$activos = $pdo->query(
    "SELECT slug, ruta_slug, dominio, path_tenant, db_nombre, agente_usuario, agente_password, altas_propias,
            COALESCE(producto,'crm') AS producto, $colPlataforma
       FROM clientes
      WHERE estado = 'activo'"
)->fetchAll();

/* EL RESULTADO DE LEVANTAR EL BOT, DONDE SE PUEDA CONSULTAR.
 *
 * PASO EL 01/10/2026: un cliente con las credenciales CARGADAS tenia 5 altas
 * en cola, 56 minutos, y ningun bot. provisionar.php ya sabia por que --lo
 * devuelve asegurar_bot_altas(): "falta la imagen", "no arranco: <error de
 * docker>", "FRENADO: ..."-- pero ese texto solo se imprimia en el log del
 * cron, que nadie abre hasta que alguien reclama.
 *
 * Tres dias seguidos el mismo patron: el dato existia y moria en un log. Se
 * guarda en la base del PROPIO cliente para que salud_bot.php lo devuelva, que
 * es donde ya se mira todo lo demas.
 *
 * Best-effort de punta a punta: si esto falla, el bot igual se levanto o no se
 * levanto -- guardar el motivo no puede ser lo que rompa el aprovisionamiento.
 */
/**
 * Deja apagado el chatbot en la base de los clientes "solo bandeja".
 *
 * El candado real es rl_crm_con_ia() en el chatbot (lee el control y no
 * responde aunque el switch local esté prendido). Esto es la segunda capa:
 * deja config_crm.chat_activo=0 en la base del PROPIO cliente, por dos motivos
 * concretos --el CRM del cliente muestra el chat apagado (consistente con lo
 * que compró), y si el control se cae el chatbot sigue apagado por el switch
 * local en vez de encenderse por el default-allow de rl_crm_con_ia().
 *
 * SOLO toca los crm_con_ia=0, y SOLO lo pone en 0: nunca prende el chat de
 * nadie. Así no pelea con un cliente con IA que apaga su chat un rato. Es
 * idempotente y barato (son pocos, y es un UPDATE de una fila).
 */
function sincronizar_modo_ia($pdo, $cfg) {
    // Si el control no tiene la columna (migración 16 sin correr), no hay modo
    // que sincronizar: se sale sin tocar nada.
    try { $pdo->query('SELECT crm_con_ia FROM clientes LIMIT 0'); }
    catch (Throwable $e) { return; }

    $sinIa = $pdo->query(
        "SELECT slug, db_nombre FROM clientes
          WHERE crm_con_ia = 0 AND aprovisionado = 1 AND estado = 'activo'
            AND db_nombre IS NOT NULL"
    )->fetchAll();

    foreach ($sinIa as $c) {
        $db = (string) $c['db_nombre'];
        if (!preg_match('/^[a-z0-9_]+$/i', $db)) { continue; }
        try {
            $pc = new PDO(
                'mysql:host=' . $cfg['DB_HOST'] . ';dbname=' . $db . ';charset=utf8mb4',
                $cfg['DB_USER'], $cfg['DB_PASS'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            // Los dos switches del cliente: Configuración del CRM (chat_activo)
            // y el editor del chatbot (config_chatbot.activo). Se apagan los
            // dos para que ninguna de las dos pantallas muestre el chat vivo.
            $pc->prepare(
                "INSERT INTO config_crm (clave, valor) VALUES ('chat_activo','0')
                 ON DUPLICATE KEY UPDATE valor = '0'"
            )->execute();
            try { $pc->exec("UPDATE config_chatbot SET activo = 0 WHERE activo <> 0"); }
            catch (Throwable $e) { /* sin esa tabla: alcanza con chat_activo */ }
        } catch (Throwable $e) {
            // Base caída o sin config_crm: lo reintenta la próxima pasada. El
            // candado del chatbot ya lo mantiene apagado mientras tanto.
        }
    }
}

/**
 * Copia el modo de acreditación del control a la base física de cada tenant.
 * El webhook del colector y HG Cash consultan primero el control y usan esta
 * fila como respaldo si el control no responde. Se sincronizan ambos valores
 * (0 y 1), para que cambiar un cliente de asistido a completo también quite
 * una copia local vieja. Best-effort: la próxima pasada lo reintenta.
 */
function sincronizar_modo_recargas($pdo, $cfg) {
    try { $pdo->query('SELECT recarga_auto FROM clientes LIMIT 0'); }
    catch (Throwable $e) { return; } // migración 17 aún no aplicada

    try {
        $clientes = $pdo->query(
            "SELECT db_nombre,recarga_auto FROM clientes
              WHERE aprovisionado=1 AND estado='activo' AND db_nombre IS NOT NULL"
        )->fetchAll();
    } catch (Throwable $e) { return; }

    foreach ($clientes as $c) {
        $db = (string)($c['db_nombre'] ?? '');
        if (!preg_match('/^[a-z0-9_]+$/i', $db)) { continue; }
        try {
            $pc = new PDO(
                'mysql:host=' . $cfg['DB_HOST'] . ';dbname=' . $db . ';charset=utf8mb4',
                $cfg['DB_USER'], $cfg['DB_PASS'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $pc->prepare(
                "INSERT INTO config_crm (clave,valor) VALUES ('recarga_auto',?)
                 ON DUPLICATE KEY UPDATE valor=VALUES(valor)"
            )->execute([(string)((int)$c['recarga_auto'] === 0 ? 0 : 1)]);
        } catch (Throwable $e) {
            error_log('sincronizar_modo_recargas ' . $db . ': ' . $e->getMessage());
        }
    }
}

function guardar_estado_bot($cfg, $c, $msg) {
    $db = trim((string) ($c['db_nombre'] ?? ''));
    if ($db === '') { return; }
    try {
        $pc = new PDO(
            'mysql:host=' . $cfg['DB_HOST'] . ';dbname=' . $db . ';charset=utf8mb4',
            $cfg['DB_USER'], $cfg['DB_PASS'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $st = $pc->prepare(
            "INSERT INTO config_crm (clave, valor) VALUES (?,?), (?,?)
             ON DUPLICATE KEY UPDATE valor = VALUES(valor)"
        );
        $st->execute(['bot_altas_prov', mb_substr((string) $msg, 0, 300),
                      'bot_altas_prov_en', date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {
        // Sin config_crm, o la base caida: no pasa nada, es un extra.
    }
}

foreach ($activos as $c) {
    $plataforma = (string)($c['plataforma_juego'] ?? 'ganamos_online');
    if ($plataforma === 'ganamos_vip') {
        detener_workers_ganamos_online((string)$c['slug']);
        $msgVip = 'GanamosVIP: workers pausados hasta habilitar y validar su adaptador';
        guardar_estado_bot($cfg, $c, $msgVip);
        echo date('c') . " tenant {$c['slug']}: $msgVip\n";
        continue;
    }
    if ($plataforma !== 'ganamos_online') {
        detener_workers_ganamos_online((string)$c['slug']);
        $msgDesconocida = 'plataforma desconocida: workers pausados por seguridad';
        guardar_estado_bot($cfg, $c, $msgDesconocida);
        echo date('c') . " tenant {$c['slug']}: $msgDesconocida\n";
        continue;
    }
    $msg = asegurar_bot($c, $cfg);
    if (strpos($msg, 'retirado') !== false || strpos($msg, 'requiere revisión') !== false) {
        echo date('c') . " sync redundante {$c['slug']}: $msg\n";
    }
    // El producto Landing es deliberadamente sin CRM: no sincroniza jugadores,
    // no sondea peticiones ni ejecuta recaudación. Solo necesita el bot de altas
    // que crea usuarios en el agente Ganamos del comprador.
    if (($c['producto'] ?? 'crm') !== 'landing') {
        $msgPeticiones = asegurar_bot_peticiones($c, $cfg);
        if (strpos($msgPeticiones, 'levantado') !== false || strpos($msgPeticiones, 'NO') !== false
            || strpos($msgPeticiones, 'FRENADO') !== false) {
            echo date('c') . " sondeador peticiones {$c['slug']}: $msgPeticiones\n";
        }
        $msgRecaudador = asegurar_bot_recaudador($c, $cfg);
        if (strpos($msgRecaudador, 'levantado') !== false || strpos($msgRecaudador, 'NO') !== false
            || strpos($msgRecaudador, 'FRENADO') !== false) {
            echo date('c') . " recaudador {$c['slug']}: $msgRecaudador\n";
        }
    }

    // Bot de altas (registro.html / crear_cuenta.php): mismo criterio, mismas
    // credenciales de agente, contenedor y trabajo distintos -- ver
    // asegurar_bot_altas().
    $msgAltas = asegurar_bot_altas($c, $cfg);
    if (strpos($msgAltas, 'levantado') !== false || strpos($msgAltas, 'NO') !== false) {
        echo date('c') . " bot-altas {$c['slug']}: $msgAltas\n";
    }
    $msgWatchdog = asegurar_bot_watchdog_altas($c, $msgAltas);
    if (strpos($msgWatchdog, 'levantado') !== false || strpos($msgWatchdog, 'NO') !== false
        || strpos($msgWatchdog, 'FRENADO') !== false) {
        echo date('c') . " watchdog-altas {$c['slug']}: $msgWatchdog\n";
    }
    /* Se guarda SIEMPRE, no solo cuando hay novedad: "ya existía" es
       exactamente la respuesta que hace falta cuando uno se pregunta por qué
       las altas no salen -- dice que el contenedor está y que el problema es
       otro. */
    guardar_estado_bot($cfg, $c, $msgAltas);
}

// ---------------------------------------------------------------------------
// Pasada 3: gritar cuando algo se rompio en silencio.
//
// El patron que mas caro salio en este proyecto no es que algo falle: es que
// falle SIN QUE NADIE SE ENTERE. Un cliente sin bot encola altas que nadie
// atiende y el jugador ve "creando tu cuenta..." para siempre; nos enteramos
// cuando alguien se queja, no cuando pasa.
//
// Esta pasada no arregla nada -- avisa. Corre cada minuto junto con el resto y
// escribe en el mismo log; `panel.php?accion=salud` lee lo que deja aca para
// mostrarlo en el panel del dueño sin tener que entrar por SSH.
// ---------------------------------------------------------------------------
$ALTA_ATASCADA_MIN = 15;   // una alta sana se resuelve en ~2 min
$ESPEJO_ATRASADO_MIN = 30; // el sync espeja usuarios cada pocos minutos
$problemas = [];

$todos = $pdo->query(
    "SELECT slug, db_nombre, agente_usuario, COALESCE(producto,'crm') AS producto, $colPlataforma FROM clientes
      WHERE estado = 'activo' AND db_nombre IS NOT NULL"
)->fetchAll();

foreach ($todos as $c) {
    $db   = (string) $c['db_nombre'];
    $slug = (string) $c['slug'];
    if (!preg_match('/^[a-z0-9_]+$/i', $db)) { continue; }
    if (($c['plataforma_juego'] ?? 'ganamos_online') === 'ganamos_vip') {
        $problemas[] = "$slug: GanamosVIP en validación; workers de Ganamos Online detenidos";
        continue;
    }

    // 1. Cliente activo sin credenciales de agente: no puede tener bot, asi
    //    que sus altas se acumulan sin que nadie las toque.
    if (trim((string) ($c['agente_usuario'] ?? '')) === '') {
        $problemas[] = "$slug: sin credenciales de agente (no hay bot de altas)";
    }

    // 2. Altas encoladas hace rato. Es la señal mas directa de "el bot de ese
    //    cliente no esta corriendo o esta trabado".
    //
    // Los problemas se juntan TAMBIEN por cliente ($suyos) y no solo en la
    // lista global: el Telegram se manda con las credenciales de cada agencia,
    // asi que a cada una hay que contarle lo suyo y nada mas.
    $suyos = [];
    if (trim((string) ($c['agente_usuario'] ?? '')) === '') {
        $suyos[] = 'No hay credenciales de agente cargadas, asi que las altas de '
                 . 'jugadores nuevos no se procesan.';
    }
    try {
        $q = new PDO("mysql:host={$cfg['DB_HOST']};dbname=$db;charset=utf8mb4",
                     $cfg['DB_USER'], $cfg['DB_PASS'],
                     [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 4]);
        $st = $q->prepare(
            "SELECT COUNT(*) FROM altas
              WHERE estado = 'pendiente'
                AND pedido_en < DATE_SUB(NOW(), INTERVAL ? MINUTE)"
        );
        $st->execute([$ALTA_ATASCADA_MIN]);
        $atascadas = (int) $st->fetchColumn();
        if ($atascadas > 0) {
            $problemas[] = "$slug: $atascadas alta(s) sin atender hace mas de {$ALTA_ATASCADA_MIN} min";
            $suyos[] = "$atascadas alta(s) de jugadores sin resolver hace mas de "
                     . "{$ALTA_ATASCADA_MIN} minutos.";
        }

        // Un cliente de solo Landing no tiene pagos, mensajes, espejo ni avisos
        // del CRM. Sus únicas señales relevantes son credenciales y altas en cola.
        if (($c['producto'] ?? 'crm') === 'landing') {
            continue;
        }

        // 3. Comprobantes que entraron y nadie resolvio.
        try {
            $rev = (int) $q->query("SELECT COUNT(*) FROM pagos WHERE estado='revision'")->fetchColumn();
            if ($rev > 0) {
                $suyos[] = "$rev transferencia(s) sin asignar en Comprobantes.";
            }
        } catch (Throwable $e) { /* sin tabla pagos: nada que mirar */ }

        // 4. NADIE dio señales de vida hace rato. Es la unica alarma que
        //    detecta "se cayo todo": si el sitio no responde o el chat esta
        //    roto, no hay mensajes NI recargas, y ningun otro chequeo lo ve.
        //    El umbral es generoso a proposito -- de madrugada no hay nadie
        //    jugando y eso es normal, no una falla.
        try {
            $hs = (int) ($q->query(
                "SELECT valor FROM config_crm WHERE clave='tg_sin_actividad_hs'"
            )->fetchColumn() ?: 6);
            if ($hs > 0) {
                $ult = $q->query(
                    "SELECT MAX(ultima_actividad) FROM (
                        SELECT MAX(creado_en) AS ultima_actividad FROM mensajes
                        UNION ALL
                        SELECT MAX(creada_en) AS ultima_actividad FROM recargas
                    ) AS actividad_reciente"
                )->fetchColumn();
                // Sin actividad registrada no inventar una fecha de 2000:
                // ese centinela convertía un historial vacío en 235.000 horas.
                $horas = $ult ? (time() - strtotime((string) $ult)) / 3600 : null;
                if ($ult && $horas !== null && $horas >= $hs) {
                    $suyos[] = sprintf('Hace %d horas que no hay NINGUNA actividad '
                        . '(ni mensajes ni recargas). Puede que el sitio o el chat esten caidos.',
                        (int) $horas);
                }
            }
        } catch (Throwable $e) { /* tablas distintas: se saltea */ }

        // 5. EL LOGIN DEL PANEL FALLA (credenciales mal / sesion caida sin
        //    recuperar). Sintoma: hay jugadores CREADOS en el panel
        //    (altas.estado='ok') que hace rato no aparecen en el espejo
        //    `usuarios`. Si el colector del tenant no puede loguearse, deja de
        //    traer gente y en el CRM esos jugadores no tienen saldo, fichas ni nada
        //    -- que fue justo lo que paso (11/9) con la password del panel mal.
        //    Solo se miran altas RECIENTES (< 1 dia): un desfase historico no
        //    es la falla de ahora. usuarios y altas comparten collation (ver
        //    migracion 13), asi que la comparacion no necesita COLLATE.
        try {
            $st = $q->prepare(
                "SELECT COUNT(*) FROM altas a
                  WHERE a.estado = 'ok' AND a.creado_en_panel = 1
                    AND a.hecho_en < DATE_SUB(NOW(), INTERVAL ? MINUTE)
                    AND a.hecho_en > DATE_SUB(NOW(), INTERVAL 1 DAY)
                    AND NOT EXISTS (SELECT 1 FROM usuarios u WHERE u.username = a.usuario)"
            );
            $st->execute([$ESPEJO_ATRASADO_MIN]);
            $sinEspejo = (int) $st->fetchColumn();
            if ($sinEspejo > 0) {
                $problemas[] = "$slug: $sinEspejo jugador(es) creados no llegaron al espejo (login del panel?)";
                $suyos[] = "$sinEspejo jugador(es) creados hace mas de {$ESPEJO_ATRASADO_MIN} min "
                         . "NO figuran en el CRM. Casi seguro el login del panel de agentes esta "
                         . "fallando (revisa PANEL_USER/PANEL_PASS): el sync no puede traer a nadie, "
                         . "y en el chat esos jugadores salen como \"no encontrado\".";
            }
        } catch (Throwable $e) { /* falta una columna/tabla: se saltea */ }

        // El aviso va con la clave 'salud': si el problema sigue igual, no se
        // repite hasta que pase el tiempo configurado. Sin eso serian 1.440
        // mensajes por dia y el agente terminaria silenciando el bot.
        if ($suyos && is_file(__DIR__ . '/../api/telegram_lib.php')) {
            require_once __DIR__ . '/../api/telegram_lib.php';
            if (function_exists('tg_evento')) {
                tg_evento($q, 'salud', '🔧 Hay algo para revisar',
                          ['Problemas' => "\n· " . implode("\n· ", $suyos)], 'salud');
            }
        }
    } catch (Throwable $e) {
        // Una base que no abre es en si misma un problema que hay que ver.
        $problemas[] = "$slug: no pude consultar la base ($db)";
    }
}

// El estado se deja SIEMPRE, haya o no problemas: un archivo viejo significa
// que el cron dejo de correr, y eso tambien hay que poder verlo.
@file_put_contents(huella_dir() . '/salud.json', json_encode([
    'revisado_en' => date('c'),
    'problemas'   => $problemas,
], JSON_UNESCAPED_UNICODE));

foreach ($problemas as $p) {
    echo date('c') . " !! SALUD: $p\n";
}
