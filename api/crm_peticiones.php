<?php
/**
 * crm_peticiones.php — Backend de la vista "Cargas del panel".
 *
 * Peticiones del panel sincronizadas por colector/aprobar_cargas.py. Las
 * aprobaciones y rechazos se encolan aquí y los ejecuta el worker con la sesión
 * autorizada del panel. El CRM nunca llama directamente a Ganamos.
 *
 * GET ?accion=badge   -> { ok, cantidad }   las que necesitan a alguien
 * GET ?accion=listar  -> { ok, items:[...] }
 *
 * El resultado solo se informa después de que el worker confirma la respuesta
 * del panel. Si la conexión falla o queda ambigua, la operación pasa a revisión.
 */

declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/db.php';
require __DIR__ . '/crm_auth.php';
/* La deteccion de duplicados vive aca: la comparte con el worker, que es quien
   las rechaza sola. Una sola definicion para el aviso y para la accion. */
require_once __DIR__ . '/peticiones_lib.php';

header('Content-Type: application/json; charset=utf-8');
/* Se guarda quien es: hasta ahora este archivo era de SOLO LECTURA y el
   operador no hacia falta para nada mas que el permiso. Desde que se puede
   cerrar una solicitud a mano, si hace falta: queda en el motivo y en la
   bitacora. */
$operador = exigir_operador();
/* crm_lib trae crm_bitacora(). Opcional -- si falta, cerrar una solicitud sigue
   funcionando y solo se pierde el registro de quien la cerro. */
if (is_file(__DIR__ . '/crm_lib.php')) { require_once __DIR__ . '/crm_lib.php'; }

function salir($data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Cuanto puede esperar una solicitud antes de que valga la pena mirarla. Es el
// mismo numero que usaba el conciliador viejo (ESPERA_TRANSFER_MIN): pasado
// eso, o el jugador no transfirio o algo no esta casando.
const CRMP_ESPERA_MIN = 15;

try {
    /* La accion viaja por la query en los GET y por el cuerpo en los POST:
       'cerrar' es lo unico que escribe, y mandarlo por GET lo haria disparable
       desde un link. */
    $cuerpo = $_SERVER['REQUEST_METHOD'] === 'POST'
        ? (json_decode(file_get_contents('php://input'), true) ?: [])
        : [];
    $accion = (string)($cuerpo['accion'] ?? $_GET['accion'] ?? 'listar');
    $workerVisto = null;
    try {
        $workerVisto = $pdo->query(
            "SELECT valor FROM config_crm WHERE clave='peticiones_worker_visto' LIMIT 1"
        )->fetchColumn() ?: null;
    } catch (Throwable $e) { /* despliegue anterior: se muestra como sin latido */ }
    $workerActivo = false;
    if ($workerVisto !== null) {
        $ts = strtotime((string)$workerVisto);
        $workerActivo = $ts !== false && $ts >= time() - 180;
    }

    /* El badge cuenta lo que necesita a una persona: lo ambiguo ('revision'),
       lo que el panel rechazo ('error') y lo que hace rato que espera. Las que
       recien entraron NO cuentan: el jugador todavia esta transfiriendo y un
       badge que titila cada vez que alguien pide una carga se vuelve ruido. */
    $sqlPendientes =
        "FROM peticiones_carga
          WHERE estado IN ('revision','error')
             OR (estado = 'esperando'
                 AND primera_vez < DATE_SUB(NOW(), INTERVAL " . CRMP_ESPERA_MIN . " MINUTE))";

    if ($accion === 'badge') {
        try {
            $n = (int)$pdo->query("SELECT COUNT(*) $sqlPendientes")->fetchColumn();
        } catch (PDOException $e) {
            // La migracion 48 todavia no corrio: el CRM no tiene por que
            // romperse por un modulo que aun no existe.
            salir(['ok' => true, 'cantidad' => 0]);
        }
        salir(['ok' => true, 'cantidad' => $n]);
    }

    if ($accion === 'historial') {
        /* Historial resuelto, separado de la bandeja operativa. Se pagina para
           no traer años de movimientos en cada refresco, pero el operador puede
           recorrerlo completo con "Cargar más". */
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 100)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $q = trim((string)($_GET['q'] ?? ''));
        $where = "estado IN ('aprobada','cerrada')";
        $params = [];
        if ($q !== '') {
            $where .= ' AND (username LIKE ? OR CAST(request_id AS CHAR) = ?)';
            $params[] = '%' . $q . '%';
            $params[] = $q;
        }
        $count = $pdo->prepare("SELECT COUNT(*) FROM peticiones_carga WHERE $where");
        $count->execute($params);
        $total = (int)$count->fetchColumn();
        $st = $pdo->prepare(
            "SELECT request_id, username, monto, estado, motivo, creada_api,
                    primera_vez, actualizada_en, titular
               FROM peticiones_carga WHERE $where
              ORDER BY actualizada_en DESC, request_id DESC
              LIMIT $limit OFFSET $offset"
        );
        $st->execute($params);
        $items = array_map(static function ($r) {
            $r['request_id'] = (int)$r['request_id'];
            $r['monto'] = (float)$r['monto'];
            return $r;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
        salir(['ok' => true, 'items' => $items, 'total' => $total,
               'has_more' => ($offset + count($items)) < $total]);
    }

    if ($accion === 'listar') {
        /* Dos intentos, y la diferencia importa: `rechazo_pedido_en` es de la
           migracion 63 y solo sirve para mostrar "rechazo en camino". Si falta,
           NO se puede declarar `sin_migracion` -- eso vacia la pantalla entera y
           le dice al operador que falta la 48, que es otra cosa. Se sirve la
           lista sin ese dato, que es lo que importa. Sin la 48 si no hay tabla,
           y ahi si corresponde. */
        $cols = "request_id, username, titular, monto, alias_destino, creada_api,
                 primera_vez, estado, confianza, motivo, pago_id_unico, actualizada_en,
                 aprobar_pedido_en, bono_manual_pct,
                 TIMESTAMPDIFF(MINUTE, primera_vez, NOW()) AS minutos";
        /* Esta vista es una bandeja operativa, no un historial. Primero trae
           TODAS las solicitudes que siguen abiertas en Ganamos ('esperando'),
           sin que casos viejos para revisión puedan taparlas. Las solicitudes
           que aún requieren conciliación también se muestran hasta resolverlas.
           Aprobadas y cerradas van al historial, no a esta bandeja. */
        $sqlEsperando = "WHERE estado = 'esperando' ORDER BY primera_vez ASC";
        $sqlRevision  = "WHERE estado IN ('revision','error')
                        ORDER BY primera_vez ASC";
        /* ¿YA FIGURA HECHA EN EL PANEL? Se agrega como `hecho_en_panel` a
           cada solicitud que todavia esta abierta.

           ES EL MISMO CONTROL QUE YA TENIAN LOS RETIROS, y faltaba de este
           lado. Nuestras tablas dicen lo que quisimos hacer; el libro
           (`operaciones_panel`, migracion 67) dice lo que PASO -- "estar en el
           libro es la prueba de que la operacion se ejecuto, y no estar es la
           prueba de que no".

           El riesgo es simetrico al de los retiros y cuesta igual: si la carga
           ya se ejecuto en el panel y aca sigue abierta, rechazarla cancela algo
           que el jugador ya cobro, y aprobarla se la paga dos veces.

           ACA EL CRUCE ES EXACTO, POR ID, no como el de retiros. Un retiro del
           chat no tiene id en el panel y hay que buscarlo por usuario + monto +
           una ventana de dos horas; una solicitud de carga ES del panel, asi que
           su `request_id` y el `payment_id` del libro son el mismo numero.
           Verificado el 19/09/2026 contra produccion: las 5 solicitudes
           aprobadas matchean por id y con el mismo monto.

           Si el libro no esta (migracion 67 sin correr) la lista sale igual, sin
           el aviso: es informacion de mas, no un requisito. */
        $enElLibro = function (array $items) use ($pdo): array {
            $abiertas = [];
            foreach ($items as $it) {
                if (in_array((string)($it['estado'] ?? ''), ['esperando','revision','error'], true)) {
                    $abiertas[] = (int)$it['request_id'];
                }
            }
            if (!$abiertas) { return $items; }
            try {
                $marcas = implode(',', array_fill(0, count($abiertas), '?'));
                $st = $pdo->prepare(
                    "SELECT payment_id, monto, cuando FROM operaciones_panel
                      WHERE tipo = 0 AND payment_id IN ($marcas)"
                );
                $st->execute($abiertas);
                $porId = [];
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
                    $porId[(int)$o['payment_id']] = [
                        'cuando'     => (string)$o['cuando'],
                        'payment_id' => (int)$o['payment_id'],
                        'monto'      => (float)$o['monto'],
                    ];
                }
                foreach ($items as $k => $it) {
                    $rid = (int)($it['request_id'] ?? 0);
                    if (isset($porId[$rid])) { $items[$k]['hecho_en_panel'] = $porId[$rid]; }
                }
            } catch (Throwable $e) {
                error_log('crm_peticiones: sin libro para cruzar: ' . $e->getMessage());
            }
            return $items;
        };

        /* ¿ESTA SOLICITUD YA SE LE ACREDITO POR EL CHAT?
           EL REPORTE (Nahuel, 20/09/2026): *"me estan empezando a acumular
           solicitudes de depositos y tengo que ir revisando una por una si el
           bot ya le cargo o no"*.

           MEDIDO SOBRE LAS 24 QUE HUBO, y el resultado cambio el diagnostico:
           de las 13 que tenian un pago del mismo monto con el titular
           coincidiendo, NUEVE eran duplicados -- el jugador pidio la carga por
           el chat, se le acredito ahi, y ADEMAS apreto el boton de Depositos
           adentro del juego. La solicitud del juego se queda esperando para
           siempre porque no hay ninguna transferencia sin usar que la respalde:
           esa plata ya se la dimos.

           POR QUE EL CRUCE ES POR JUGADOR Y NO POR NOMBRE. Probar por nombre
           del remitente daba CUATRO falsos positivos de 13: apellidos comunes
           (tres "Fernández" distintos) donde la plata era de OTRO jugador.
           Cruzar por `recargas.usuario` no tiene ese problema -- es la misma
           persona o no lo es.

           NO SE CIERRA SOLA, Y NO ES UNA CERTEZA. Rechazar es una decision
           humana y asi esta documentado. Ademas el cruce PUEDE equivocarse, y
           se comprobo: holajorge443 cargo 2.000 DOS VECES el mismo dia, con dos
           transferencias distintas, y la segunda solicitud quedaba marcada como
           duplicada de la primera recarga. Un jugador tiene todo el derecho de
           cargar el mismo monto dos veces.

           Por eso se hacen dos cosas: cada recarga explica COMO MUCHO UNA
           solicitud (sin esto, dos pedidos de holagustavo861 por 3.000 apuntaban
           los dos a la misma recarga), y el texto de la pantalla muestra la
           evidencia en vez de dictar el veredicto. */
        $yaAcreditada = function (array $items) use ($pdo): array {
            $abiertas = [];
            foreach ($items as $k => $it) {
                if (in_array((string)($it['estado'] ?? ''), ['esperando','revision','error'], true)) {
                    $abiertas[$k] = $it;
                }
            }
            if (!$abiertas) { return $items; }
            /* LA MISMA FUNCION QUE USA EL WORKER PARA RECHAZARLAS
               (pc_ya_acreditada, en peticiones_lib). Que la pantalla avise por
               un criterio y el rechazo automatico corra por otro es como se
               separan dos verdades sobre la misma solicitud. */
            $usadas = [];
            foreach ($abiertas as $k => $it) {
                if (trim((string)($it['pago_id_unico'] ?? '')) !== '') { continue; }
                $r = pc_ya_acreditada($pdo, (string)$it['username'],
                                      (float)$it['monto'], (string)$it['primera_vez'], $usadas);
                if ($r !== null) { $items[$k]['ya_acreditada'] = $r; }
            }
            return $items;
        };

        /* ¿ESTA SOLICITUD YA SE LE ACREDITO POR EL CHAT?
           EL REPORTE (Nahuel, 20/09/2026): *"me estan empezando a acumular
           solicitudes de depositos y tengo que ir revisando una por una si el
           bot ya le cargo o no"*.

           MEDIDO SOBRE LAS 24 QUE HUBO, y el resultado cambio el diagnostico:
           de las 13 que tenian un pago del mismo monto con el titular
           coincidiendo, NUEVE eran duplicados -- el jugador pidio la carga por
           el chat, se le acredito ahi, y ADEMAS apreto el boton de Depositos
           adentro del juego. La solicitud del juego se queda esperando para
           siempre porque no hay ninguna transferencia sin usar que la respalde:
           esa plata ya se la dimos.

           POR QUE EL CRUCE ES POR JUGADOR Y NO POR NOMBRE. Probar por nombre
           del remitente daba CUATRO falsos positivos de 13: apellidos comunes
           (tres "Fernández" distintos) donde la plata era de OTRO jugador.
           Cruzar por `recargas.usuario` no tiene ese problema -- es la misma
           persona o no lo es.

           NO SE CIERRA SOLA, Y NO ES UNA CERTEZA. Rechazar es una decision
           humana y asi esta documentado. Ademas el cruce PUEDE equivocarse, y
           se comprobo: holajorge443 cargo 2.000 DOS VECES el mismo dia, con dos
           transferencias distintas, y la segunda solicitud quedaba marcada como
           duplicada de la primera recarga. Un jugador tiene todo el derecho de
           cargar el mismo monto dos veces.

           Por eso se hacen dos cosas: cada recarga explica COMO MUCHO UNA
           solicitud (sin esto, dos pedidos de holagustavo861 por 3.000 apuntaban
           los dos a la misma recarga), y el texto de la pantalla muestra la
           evidencia en vez de dictar el veredicto. */
        $yaAcreditada = function (array $items) use ($pdo): array {
            $abiertas = [];
            foreach ($items as $k => $it) {
                if (in_array((string)($it['estado'] ?? ''), ['esperando','revision','error'], true)) {
                    $abiertas[$k] = $it;
                }
            }
            if (!$abiertas) { return $items; }
            /* Se traen VARIAS y se elige en PHP, para poder descartar las que
               ya explicaron otra solicitud. Con LIMIT 1 en SQL no habria forma:
               la misma recarga volveria una y otra vez. */
            $st = $pdo->prepare(
                "SELECT id, referencia, monto_pedido, acreditada_en,
                        ABS(TIMESTAMPDIFF(MINUTE, acreditada_en, ?)) AS cerca
                   FROM recargas
                  WHERE usuario = ? COLLATE utf8mb4_unicode_ci
                    AND estado = 'acreditada'
                    AND ROUND(monto_pedido * 100) = ?
                    AND acreditada_en BETWEEN ? - INTERVAL 24 HOUR AND ? + INTERVAL 6 HOUR
                  ORDER BY cerca LIMIT 5"
            );
            /* Una solicitud tambien puede estar respaldada por su propia
               transferencia (`pago_id_unico`): esa NO es un duplicado, es una
               que ya tiene con que pagarse. */
            $usadas = [];
            foreach ($abiertas as $k => $it) {
                try {
                    if (trim((string)($it['pago_id_unico'] ?? '')) !== '') { continue; }
                    $cuando = (string)$it['primera_vez'];
                    $st->execute([$cuando, (string)$it['username'],
                                  (int)round(((float)$it['monto']) * 100),
                                  $cuando, $cuando]);
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $id = (int)$r['id'];
                        if (isset($usadas[$id])) { continue; }   // ya explico otra
                        $usadas[$id] = true;
                        $items[$k]['ya_acreditada'] = [
                            'recarga_id' => $id,
                            'referencia' => (string)$r['referencia'],
                            'cuando'     => (string)$r['acreditada_en'],
                        ];
                        break;
                    }
                } catch (Throwable $e) {
                    error_log('crm_peticiones/ya_acreditada: ' . $e->getMessage());
                }
            }
            return $items;
        };

        $st = null;
        try {
            $abiertas = $pdo->query("SELECT $cols, rechazo_pedido_en FROM peticiones_carga $sqlEsperando")
                            ->fetchAll(PDO::FETCH_ASSOC);
            $revision = $pdo->query("SELECT $cols, rechazo_pedido_en FROM peticiones_carga $sqlRevision")
                            ->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            try {
                $abiertas = $pdo->query("SELECT $cols, NULL AS rechazo_pedido_en FROM peticiones_carga $sqlEsperando")
                                ->fetchAll(PDO::FETCH_ASSOC);
                $revision = $pdo->query("SELECT $cols, NULL AS rechazo_pedido_en FROM peticiones_carga $sqlRevision")
                                ->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $e2) {
                salir(['ok' => true, 'items' => [], 'sin_migracion' => true]);
            }
        }
        $filas = array_merge($abiertas, $revision);
        $items = array_map(static function ($r) {
            $r['request_id'] = (int)$r['request_id'];
            $r['monto']      = (float)$r['monto'];
            $r['minutos']    = (int)$r['minutos'];
            // Que la solicitud lleve mucho esperando es informacion del
            // operador, no un estado distinto: sigue siendo 'esperando' y el
            // worker la sigue intentando.
            $r['demorada']   = ($r['estado'] === 'esperando' && $r['minutos'] >= CRMP_ESPERA_MIN);
            $r['aprobacion_en_camino'] = !empty($r['aprobar_pedido_en']);
            $r['bono_manual_pct'] = $r['bono_manual_pct'] === null ? null : (float)$r['bono_manual_pct'];
            return $r;
        }, $filas);
        $items = $enElLibro($items);
        $items = $yaAcreditada($items);
        salir(['ok' => true, 'items' => $items, 'espera_min' => CRMP_ESPERA_MIN,
               'sondeador_activo' => $workerActivo, 'sondeador_visto' => $workerVisto]);
    }

    /* ---- cerrar: esta resuelta, pero fuera del CRM ----
       EL BUG QUE ARREGLA: el jugador pide la carga desde el juego, el operador
       la aprueba A MANO en el panel de ganamos porque el matcher no pudo
       probar cual transferencia era, y el CRM se queda mostrandola como
       "Esperando la transferencia" PARA SIEMPRE. No habia forma de cerrarla:
       este archivo era de solo lectura -- badge y listar, nada mas.
       El estado 'cerrada' ya existia en el ENUM y en las etiquetas del front
       ("Resuelta fuera del CRM"): estaba previsto y nunca se implemento quien
       lo pone.

       NO TOCA PLATA, y por eso es seguro: la carga la hizo el operador en el
       panel, aca solo se deja de preguntar por ella. El worker tampoco la va a
       tomar de nuevo, porque solo mira las 'esperando'.

       La nota es obligatoria: es la unica constancia de por que se cerro sin
       que el sistema pudiera probar el pago. */
    if ($accion === 'cerrar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $rid  = (int)($cuerpo['request_id'] ?? 0);
        $nota = trim((string)($cuerpo['nota'] ?? ''));

        if (!$rid) { salir(['ok' => false, 'error' => 'Falta request_id'], 400); }
        if (mb_strlen($nota) < 8) {
            salir(['ok' => false, 'error' =>
                'Contá por qué la cerrás (mínimo 8 caracteres). Es la única constancia.'], 400);
        }
        if (mb_strlen($nota) > 200) {
            salir(['ok' => false, 'error' => 'La nota es muy larga (máximo 200 caracteres)'], 400);
        }

        /* Solo desde los estados que ESPERAN algo. Desde 'aprobada' no tiene
           sentido (ya se resolvio sola) y desde 'cerrada' tampoco. */
        $upd = $pdo->prepare(
            "UPDATE peticiones_carga
                SET estado = 'cerrada',
                    motivo = ?,
                    actualizada_en = NOW()
              WHERE request_id = ?
                AND estado IN ('esperando','revision','error')
                AND aprobar_pedido_en IS NULL
                AND rechazo_pedido_en IS NULL"
        );
        $msg = mb_substr("cerrada a mano por $operador: $nota", 0, 255);
        $upd->execute([$msg, $rid]);
        if ($upd->rowCount() === 0) {
            salir(['ok' => false, 'error' =>
                'No se pudo cerrar: puede que ya esté aprobada o que otro operador la haya tocado.'], 409);
        }

        if (function_exists('crm_bitacora')) {
            crm_bitacora($pdo, $operador, 'peticion_cerrada_a_mano', json_encode([
                'request_id' => $rid, 'nota' => $nota,
            ], JSON_UNESCAPED_UNICODE));
        }
        salir(['ok' => true, 'mensaje' => 'Solicitud cerrada']);
    }

    /* ---- aprobar manualmente, desde la cola autenticada del worker ---- */
    if ($accion === 'aprobar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $rid = (int)($cuerpo['request_id'] ?? 0);
        $bono = filter_var($cuerpo['bono_pct'] ?? null, FILTER_VALIDATE_FLOAT);
        if (!$rid) { salir(['ok' => false, 'error' => 'Falta request_id'], 400); }
        if ($bono === false || $bono < 0 || $bono > 100) {
            salir(['ok' => false, 'error' => 'El bono debe ser un porcentaje entre 0 y 100'], 400);
        }
        try {
            $upd = $pdo->prepare(
                "UPDATE peticiones_carga
                    SET aprobar_pedido_en=NOW(), aprobar_por=?, bono_manual_pct=?,
                        rechazo_pedido_en=NULL,
                        motivo=?
                  WHERE request_id=? AND estado IN ('esperando','revision','error')
                    AND aprobar_pedido_en IS NULL
                    AND rechazo_pedido_en IS NULL
                    AND pago_id_unico IS NULL"
            );
            $upd->execute([
                mb_substr($operador, 0, 60), $bono,
                mb_substr("Aprobación manual solicitada por $operador; verificar que el dinero ingresó.", 0, 255),
                $rid,
            ]);
        } catch (Throwable $e) {
            salir(['ok' => false, 'error' => 'Falta aplicar la migración 82. Actualizá el sistema y volvé a intentar.'], 500);
        }
        if ($upd->rowCount() === 0) {
            salir(['ok' => false, 'error' => 'La solicitud ya cambió de estado o tiene otra acción pendiente.'], 409);
        }
        if (function_exists('crm_bitacora')) {
            crm_bitacora($pdo, $operador, 'peticion_aprobacion_manual_pedida', json_encode([
                'request_id' => $rid, 'bono_pct' => $bono,
            ], JSON_UNESCAPED_UNICODE));
        }
        salir(['ok' => true, 'mensaje' => 'Aprobación enviada al panel; se actualizará al confirmar Ganamos.']);
    }

    /* ---- rechazar DE VERDAD, tambien en ganamos ----
       La diferencia con 'cerrar': aquello solo sacaba la fila de ESTA lista y
       la solicitud seguia abierta del otro lado. Esto la cancela en la
       plataforma.

       El CRM no puede hacerlo solo: ese endpoint necesita la sesion del panel,
       que la tiene el worker. Asi que aca solo se PIDE, y lo ejecuta
       colector/aprobar_cargas.py en su proxima pasada (PATCH
       /api/payment/deposit/{id} con {"status":0} -- capturado del panel el
       13/9/2026, no adivinado: el mismo endpoint que aprueba con status 1).

       LA GUARDA QUE IMPORTA: no se rechaza una solicitud que YA tiene un pago
       reclamado. Si el matcher encontro la transferencia, el jugador pago y lo
       que corresponde es aprobarla, no cancelarla -- rechazarla ahi seria
       quedarse con la plata. */
    if ($accion === 'rechazar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $rid  = (int)($cuerpo['request_id'] ?? 0);
        $nota = trim((string)($cuerpo['nota'] ?? ''));

        if (!$rid) { salir(['ok' => false, 'error' => 'Falta request_id'], 400); }
        if (mb_strlen($nota) < 8) {
            salir(['ok' => false, 'error' =>
                'Contá por qué la rechazás (mínimo 8 caracteres). Es la única constancia.'], 400);
        }
        if (mb_strlen($nota) > 200) {
            salir(['ok' => false, 'error' => 'La nota es muy larga (máximo 200 caracteres)'], 400);
        }

        $st = $pdo->prepare(
            "SELECT request_id, username, monto, estado, pago_id_unico
               FROM peticiones_carga WHERE request_id = ? LIMIT 1"
        );
        $st->execute([$rid]);
        $fila = $st->fetch(PDO::FETCH_ASSOC);
        if (!$fila) { salir(['ok' => false, 'error' => 'Esa solicitud no existe'], 404); }
        if ($fila['estado'] !== 'esperando' && $fila['estado'] !== 'revision') {
            salir(['ok' => false, 'error' =>
                'Solo se rechaza una solicitud que sigue abierta. Esta está: ' . $fila['estado']], 409);
        }
        if (!empty($fila['pago_id_unico'])) {
            salir(['ok' => false, 'error' =>
                'Esta solicitud ya tiene una transferencia asociada: el jugador pagó. '
                . 'Lo que corresponde es aprobarla, no rechazarla.'], 409);
        }

        try {
            $pendienteAprobacion = $pdo->prepare(
                "SELECT aprobar_pedido_en FROM peticiones_carga WHERE request_id=?"
            );
            $pendienteAprobacion->execute([$rid]);
            if ($pendienteAprobacion->fetchColumn()) {
                salir(['ok' => false, 'error' => 'Ya hay una aprobación pendiente; esperá a que el panel la procese.'], 409);
            }
        } catch (Throwable $e) { /* la migración 82 se informa al pedir aprobar */ }

        try {
            $upd = $pdo->prepare(
                "UPDATE peticiones_carga
                    SET rechazo_pedido_en = NOW(), rechazo_por = ?,
                        motivo = ?, actualizada_en = NOW()
                  WHERE request_id = ? AND estado IN ('esperando','revision')
                    AND rechazo_pedido_en IS NULL
                    AND aprobar_pedido_en IS NULL"
            );
            $upd->execute([mb_substr($operador, 0, 60),
                           mb_substr("rechazo pedido por $operador: $nota", 0, 255), $rid]);
        } catch (Throwable $e) {
            salir(['ok' => false, 'error' =>
                'Falta aplicar la migración 63. Avisale a soporte.'], 500);
        }
        if ($upd->rowCount() === 0) {
            salir(['ok' => false, 'error' =>
                'Ya había un rechazo pedido, o la solicitud cambió de estado.'], 409);
        }

        if (function_exists('crm_bitacora')) {
            crm_bitacora($pdo, $operador, 'peticion_rechazo_pedido', json_encode([
                'request_id' => $rid, 'usuario' => $fila['username'],
                'monto' => (float)$fila['monto'], 'nota' => $nota,
            ], JSON_UNESCAPED_UNICODE));
        }
        salir(['ok' => true,
               'mensaje' => 'Pedido de rechazo anotado. Se cancela en ganamos en menos de un minuto.']);
    }

    salir(['ok' => false, 'error' => 'Acción desconocida'], 400);

} catch (Throwable $e) {
    error_log('crm_peticiones: ' . $e->getMessage());
    salir(['ok' => false, 'error' => 'Error'], 500);
}
