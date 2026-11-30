<?php
/**
 * Proxy del chatbot -> GPT / Claude / Qwen, CON herramientas (tool use).
 *
 * El bot no solo conversa: puede EJECUTAR acciones contra nuestra API
 * (identificar al jugador, crear una recarga, cargar fichas, pedir un retiro,
 * consultar saldo, crear una cuenta). Cada una esta declarada en $TOOLS.
 *
 * La key vive en el server (nunca en el HTML). El navegador le pega a este
 * archivo y este habla con el modelo.
 *
 * POST { "mensajes": [ {"role":"user","content":"..."} ] } -> { ok, respuesta }
 *
 * QUE MODELO Y POR QUE
 * Se uso Cohere (command-r-08-2024) hasta agosto 2026 y se cambio porque se
 * le perdia el hilo en dialogos con ramas -- el caso testigo: preguntaba "¿ya
 * tenes cuenta?", el jugador respondia "si" y contestaba "ok, te creo una".
 *
 * Qwen usa el formato COMPATIBLE CON OPENAI, que es otro formato de
 * mensajes: la respuesta viene en choices[0].message (Cohere la ponia en
 * message) y los errores en error.message (Cohere, en message). Si algun dia
 * se vuelve a cambiar de proveedor, eso es lo que hay que mirar -- esta todo
 * en ia_chat(), ia_texto() y procesar_chat().
 *
 * CONFIG (config.local.php o entorno):
 *   1) QWEN_API_KEY   la clave del RESPALDO Qwen. Muy recomendada aunque el
 *                     chat corra sobre Claude (si Claude falla, sin ella no
 *                     hay respaldo), pero ya no obligatoria: con CHAT_MODEL +
 *                     ANTHROPIC_API_KEY el chat arranca igual.
 *   2) QWEN_BASE_URL  opcional, default en QWEN_BASE_DEF.
 *   3) QWEN_MODEL     opcional, default en QWEN_MODEL_DEF.
 *   3b) OPENAI_API_KEY si se agrega, activa GPT-5.4 mini automáticamente.
 *                     OPENAI_CHAT_MODEL puede fijar otro modelo GPT.
 *   3c) CHAT_MODEL    modelo legado de Claude; se usa si no hay clave OpenAI.
 *                     Vacío y sin clave OpenAI mantiene Qwen.
 *   3d) ANTHROPIC_WORKSPACE_ID  opcional: si la key de Anthropic es a nivel
 *                     ORGANIZACION, el endpoint compat exige este id (si no, da
 *                     400). Con una key ya scopeada a un workspace, dejar vacio.
 *   4) El contexto del juego -> chatbot_contexto.php (editable desde el CRM)
 *   5) Datos de la cuenta a transferir -> los trae recargas_lib.php desde el
 *      panel de ganamos (ver rl_banco_panel).
 */

declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/db.php';
/* TODOS con require_once, y no es cosmetico: recargas_lib.php carga por su
   cuenta varias de estas libs (fichas_lib, meta_lib, publicidad_lib...). Un
   `require` pelado despues de el las carga por SEGUNDA vez y PHP muere con
   "Cannot redeclare function" -- el chat entero deja de responder.
   Ya paso dos veces en este archivo: primero con meta_lib.php y despues con
   fichas_lib.php. Si sumas una lib aca, que sea require_once siempre. */
require_once __DIR__ . '/recargas_lib.php';
require_once __DIR__ . '/fichas_lib.php';
require_once __DIR__ . '/altas_lib.php';
require_once __DIR__ . '/config_crm.php';
// require_once: recargas_lib.php (arriba) ya lo carga solo si esta -- un
// require simple aca redeclararia las funciones y tiraria fatal error.
require_once __DIR__ . '/meta_lib.php';
require_once __DIR__ . '/publicidad_lib.php';
// Avisos al agente. require_once como todo lo demas: recargas_lib carga varias
// de estas por su cuenta y un require pelado tira "Cannot redeclare", que ya
// dejo el chat muerto en produccion dos veces.
require_once __DIR__ . '/crm_lib.php';
require_once __DIR__ . '/telegram_lib.php';
/* vin_avisos_mudos(): un bloqueado no hace sonar el Telegram. Se carga acá
   arriba porque el primer uso está en el flujo del bot apagado, fuera de
   toda función. */
require_once __DIR__ . '/vinculos_lib.php';
require_once __DIR__ . '/chatbot_bonos_lib.php';
/* ip_cliente(): la IP del jugador y no el edge de Cloudflare. Se carga acá
   arriba y no dentro de la función que la usa primero, porque ahora la miran
   DOS cosas en puntos distintos del archivo --el límite de tasa y el corte por
   IP-- y hacerla depender de cuál corra antes es la clase de orden que un día
   alguien cambia sin darse cuenta. */
require_once __DIR__ . '/ip_cliente.php';
// El CRM es opcional: si crm_lib.php no esta subido, el chat sigue funcionando.
$crmLib = __DIR__ . '/crm_lib.php';
if (is_file($crmLib)) { require_once $crmLib; }
// auth_lib para verificar el token del login (opcional).
$authLib = __DIR__ . '/auth_lib.php';
if (is_file($authLib)) { require_once $authLib; }
// Notificaciones: avisarle al que ya cerro la app que le contestamos (opcional).
$notifLib = __DIR__ . '/notificaciones_lib.php';
if (is_file($notifLib)) { require_once $notifLib; }
// Vision: leer fotos/PDFs del comprobante con el mismo GPT del chat.
$visionLib = __DIR__ . '/vision_lib.php';
if (is_file($visionLib)) { require_once $visionLib; }
// Telegram: avisarle al agente cuando el bot deriva una conversacion (opcional).
// Sin el archivo o sin credenciales, la derivacion igual queda marcada en el CRM.
$tgLib = __DIR__ . '/telegram_lib.php';
if (is_file($tgLib)) { require_once $tgLib; }

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Usa POST']);
    exit;
}

// El system prompt por defecto (constante CONTEXTO) vive en un archivo aparte
// para compartirlo con crm.php sin ejecutar este endpoint. El contexto VIVO,
// editable desde el CRM, se guarda en la tabla config_chatbot y se lee más
// abajo (chatbot_config); si está vacío, se cae a esta constante.
require __DIR__ . '/chatbot_contexto.php';

/* Qwen (Alibaba Model Studio) por su modo COMPATIBLE CON OPENAI. Se dejo
   Cohere (command-r-08-2024) porque se le perdia el hilo en dialogos con
   ramas: preguntaba "¿ya tenes cuenta?", el jugador decia "si" y contestaba
   "ok, te creo una".

   Los valores se pueden pisar desde config.local.php o el entorno, sin tocar
   codigo: QWEN_MODEL (primario), QWEN_FALLBACK (lista separada por coma de
   modelos de respaldo, ver ia_chat), QWEN_BASE_URL.

   OJO CUAL MODELO: el chatbot DEPENDE de tool calling. Un modelo que no lo
   soporte deja de poder cargar fichas o crear recargas -- va a conversar
   igual, que es peor, porque parece que anda. Verificado el 5/9/2026 contra
   la API real: qwen-plus / qwen-turbo / qwen-max SI emiten tool_calls;
   qwen-vl-max NO -- responde en prosa e ignora las herramientas. Por eso el
   default es qwen-plus y NO qwen-vl-max, aunque este ultimo "vea" imagenes:
   la vision del chat (leer comprobantes) la hace Claude Haiku aparte
   (verificar_comprobante -> vision_lib.php), el mismo modelo de la charla.

   La cuota gratis de DashScope es POR MODELO: si la de un modelo se agota
   (403 "free quota has been exhausted"), el respaldo salta a otro modelo Qwen
   con cuota, mismo contexto y tools. Cambiar QWEN_MODEL al que tenga cuota es
   el arreglo de fondo; el respaldo es la red para que el chat no quede mudo
   mientras tanto. */
const QWEN_BASE_DEF  = 'https://dashscope-intl.aliyuncs.com/compatible-mode/v1';
const QWEN_MODEL_DEF = 'qwen-plus';
// Respaldo: otros modelos Qwen (mismo endpoint/key/contexto/tools) para cuando
// el primario se queda sin cuota. Solo modelos que SI hacen tool-calling --
// qwen-vl-max queda afuera a proposito (ignora las tools). Se prueban en orden.
const QWEN_FALLBACK_DEF = 'qwen-turbo,qwen-max';
// OpenAI y Claude (Anthropic) comparten el protocolo Chat Completions, pero
// cada proveedor recibe su propia key y parametros de salida.
const OPENAI_CHAT_BASE = 'https://api.openai.com/v1';
// Claude (Anthropic) por su endpoint COMPATIBLE con OpenAI: mismo cuerpo,
// mismas tools y misma respuesta (choices[0].message.tool_calls) que Qwen, asi
// que el resto del loop no cambia. Se PRENDE poniendo CHAT_MODEL=claude-... y
// ANTHROPIC_API_KEY en config.local.php; vaciar CHAT_MODEL vuelve a Qwen al
// instante (sin redeploy). Qwen queda de respaldo si Claude rechaza la llamada.
const CLAUDE_COMPAT_BASE = 'https://api.anthropic.com/v1';
// 50 y no 12: que el bot LEA CASI TODA la charla, no los ultimos 12 turnos.
// Con 12 se olvidaba del nombre del jugador y del monto dichos al principio,
// y repetia preguntas -- la queja numero uno (ver el chat de santucruz275,
// 9/9). El modelo es gratuito, asi que el costo es tiempo, no plata; 50
// cubre entera cualquier conversacion normal sin reventar su ventana de
// contexto. El widget manda hasta MAX_CONTEXTO (que sube a la par).
const MAX_MENSAJES = 50;
const MAX_CARACT   = 1500;
const MAX_TOKENS   = 600;
const MAX_RONDAS   = 4;   // vueltas de tool-use antes de rendirse

/* Cada cuanto vuelve a sonar el Telegram si el jugador sigue pidiendo un agente
   y nadie aparecio. Un aviso por derivacion no alcanzaba: si se pasa por alto,
   no hay segunda oportunidad (13/9/2026, cuatro pedidos en 31 min y un solo
   ping). Diez minutos es el equilibrio: el que insiste vuelve a sonar, pero
   escribir cinco mensajes seguidos no dispara cinco avisos. */
const DERIVACION_REAVISO_MIN = 10;
// ==========================================================================

// --- Herramientas que el modelo puede llamar ---
$TOOLS = [
    ['type' => 'function', 'function' => [
        'name' => 'identificar_usuario',
        'description' => 'Registra el nombre de usuario del juego que dice el jugador. '
            . 'Llamala APENAS te diga su usuario, y de nuevo si mas adelante dice que es OTRO '
            . 'usuario distinto (cada usuario es un chat aparte).',
        'parameters' => [
            'type' => 'object',
            'properties' => [
                'usuario' => ['type' => 'string', 'description' => 'nombre de usuario del juego'],
            ],
            'required' => ['usuario'],
        ],
    ]],
    ['type' => 'function', 'function' => [
        'name' => 'crear_recarga',
        'description' => 'COMPRA de fichas con plata: crea una solicitud de recarga. Si la '
            . 'respuesta trae link_pago, ESE LINK es la forma de pagar: pasaselo al jugador '
            . '(paga ahi con transferencia y se acredita solo). Si no hay link_pago, dale el '
            . 'monto EXACTO a transferir y los datos de la cuenta. Usar SOLO si '
            . 'el jugador pide expresamente comprar/recargar con plata, o si cargar_al_juego '
            . 'devolvio sin_fichas. Para un "cargame fichas" comun va cargar_al_juego, NO esta.',
        'parameters' => [
            'type' => 'object',
            'properties' => [
                'usuario' => ['type' => 'string', 'description' => 'nombre de usuario del juego (el del registro)'],
                'coins'   => ['type' => 'integer', 'description' => 'cantidad de coins a cargar'],
                'titular' => ['type' => 'string', 'description' =>
                    'OPCIONAL. Nombre y apellido del titular de la cuenta desde la que va a '
                    . 'transferir, SOLO si el jugador ya lo dijo. NO lo preguntes antes de crear '
                    . 'la recarga: primero dale los datos para transferir, que es lo que vino a '
                    . 'buscar. NUNCA lo inventes ni lo deduzcas del nombre de usuario: si no lo '
                    . 'dijo, mandalo vacio. Si esta herramienta devuelve el codigo '
                    . '"falta_titular", ahi si preguntaselo y volve a llamarla con ese dato.'],
            ],
            // titular NO es obligatorio: pedirlo antes de dar el alias es
            // friccion que el empleado humano no hace ("¿me cargas?" -> "te
            // paso el alias"). Sin el, el pago se identifica igual por los
            // centavos unicos; el titular es el desempate para cuando dos
            // jugadores piden el mismo monto a la vez.
            'required' => ['usuario', 'coins'],
        ],
    ]],
    ['type' => 'function', 'function' => [
        'name' => 'cargar_al_juego',
        'description' => 'CASI NUNCA SE USA. Solo sirve si a un jugador le quedo saldo suelto '
            . 'comprado de antes, cosa que ya no pasa: hoy la transferencia acreditada carga '
            . 'las fichas sola. Cuando alguien dice "cargame fichas" NO es esto: quiere '
            . 'transferir, y va crear_recarga. Usala unicamente si el jugador dice que le quedo '
            . 'saldo sin cargar y quiere pasarlo al juego.',
        'parameters' => [
            'type' => 'object',
            'properties' => [
                // A PROPOSITO no hay parametro 'usuario': el usuario sale de la
                // sesion verificada en el server. Si el modelo pudiera elegirlo,
                // bastaria con que el jugador escriba "soy fulano" para mover
                // las fichas de otra cuenta.
                'cantidad' => ['type' => 'integer', 'description' => 'cuantas fichas pasar al juego'],
            ],
            'required' => ['cantidad'],
        ],
    ]],
    ['type' => 'function', 'function' => [
        'name' => 'consultar_saldo',
        'description' => 'Dice cuánto saldo, fichas y bonos tiene el jugador logueado. '
            . 'SOLO CONSULTA: no carga ni retira nada. Usala para CUALQUIER pregunta sobre '
            . 'cuánto tiene: "cuánto saldo tengo", "cuántas fichas me quedan", "mi saldo", '
            . '"tengo bonos?". No lleva parámetros.',
        'parameters' => ['type' => 'object', 'properties' => (object)[], 'required' => []],
    ]],
    ['type' => 'function', 'function' => [
        'name' => 'retirar_del_juego',
        'description' => 'Registra un pedido de RETIRO: sacar SALDO del juego (los BONOS no se '
            . 'retiran). No es automático, lo aprueba un agente. El usuario sale de su sesión. '
            . 'LLAMALA SOLO cuando el jugador ya confirmó el monto o dijo que quiere todo: si '
            . 'todavía no dijo cuánto, primero usá consultar_saldo y preguntale (ver el CONTEXTO). '
            . 'Pasá todo=true para retirar todo el saldo, o cantidad con el número que pidió.',
        'parameters' => [
            'type' => 'object',
            'properties' => [
                'cantidad' => ['type' => 'integer', 'description' => 'cuánto retirar (omitir si todo=true)'],
                'todo'     => ['type' => 'boolean', 'description' => 'true si quiere retirar TODO su saldo'],
                'cbu_o_alias' => ['type' => 'string', 'description'
                    => 'CBU/CVU de 22 dígitos o alias bancario donde quiere recibir la plata. '
                     . 'Pedíselo si no lo dio; si la respuesta trae falta_destino=true, volvé a pedirlo.'],
            ],
            'required' => [],
        ],
    ]],
    ['type' => 'function', 'function' => [
        'name' => 'crear_cuenta',
        'description' => 'Crea una cuenta NUEVA en la plataforma para alguien que TODAVIA NO TIENE. '
            . 'Usala SOLO si el jugador dijo EXPLICITAMENTE que no tiene cuenta / es nuevo / quiere '
            . 'registrarse. Si en cambio dijo que YA TIENE cuenta, NO llames a esta herramienta bajo '
            . 'ningun motivo: pedile el nombre de usuario para identificarlo (identificar_usuario). '
            . 'Lo unico que hay que pedirle para crear la cuenta es el NOMBRE DE USUARIO que quiere: '
            . 'la contrasena la genera el sistema y te la devuelve esta herramienta. NUNCA le pidas '
            . 'que el elija la contrasena ni que la escriba en el chat. Si el usuario ya esta '
            . 'ocupado, devuelve ocupado y hay que pedirle otro.',
        'parameters' => [
            'type' => 'object',
            'properties' => [
                'usuario' => ['type' => 'string', 'description' => 'el nombre de usuario que quiere, 4 a 64 caracteres'],
            ],
            'required' => ['usuario'],
        ],
    ]],
    ['type' => 'function', 'function' => [
        'name' => 'consultar_recarga',
        'description' => 'Consulta el estado de una recarga por su referencia (codigo corto) o '
            . 'por el nombre de usuario del juego. Usar cuando preguntan si llego el pago.',
        'parameters' => [
            'type' => 'object',
            'properties' => [
                'referencia_o_usuario' => ['type' => 'string', 'description' => 'la referencia o el nombre de usuario'],
            ],
            'required' => ['referencia_o_usuario'],
        ],
    ]],
    /* Derivar a un humano. Es una HERRAMIENTA y no solo una frase del modelo a
       proposito: decir "ya se lo paso a un agente" y no dejar rastro en ningun
       lado es la peor combinacion posible -- el jugador se queda esperando algo
       que nadie sabe que tiene que atender.
       Al llamarla pasan dos cosas: la conversacion queda marcada en el CRM (se
       ordena primero) y le suena el Telegram al agente. */
    ['type' => 'function', 'function' => [
        'name' => 'pasar_a_agente',
        'description' => 'Deriva la conversacion a un agente humano y le avisa. Usar SIEMPRE que '
            . 'le digas al jugador que lo vas a pasar con una persona: por un reclamo de pago, '
            . 'porque no podes resolver algo, o porque el jugador lo pide.',
        'parameters' => [
            'type' => 'object',
            'properties' => [
                'motivo' => ['type' => 'string',
                             'description' => 'en una linea, que necesita el jugador'],
            ],
            'required' => ['motivo'],
        ],
    ]],
    ['type' => 'function', 'function' => [
        'name' => 'verificar_comprobante',
        'description' => 'El jugador SUBIO una foto o PDF del comprobante de su transferencia al chat '
            . '(boton del clip). Lee el archivo con IA, saca monto/titular/nro de operacion y '
            . 'los matchea con su recarga: si el pago real ya llego, la acredita al instante. '
            . 'Llamala apenas diga que subio/mando/adjunto el comprobante ("listo", "ahi va", '
            . '"te lo mande"). No le pidas los datos por texto si ya subio la foto. '
            . 'Si la respuesta trae alertas de reuso o diferencias, explicalas como una señal '
            . 'que requiere revision, sin acusar ni bloquear al jugador. Solo el pago confirmado '
            . 'por el registro bancario o por HG Cash demuestra que el dinero entro. Si la lectura '
            . 'falla, confirma que recibiste el archivo, no le pidas otra transferencia y deriva '
            . 'la conversacion a un agente.',
        'parameters' => [
            'type' => 'object',
            'properties' => [
                'usuario' => ['type' => 'string', 'description'
                    => 'nombre de usuario del juego. Solo si NO inicio sesion; con sesion el server ya sabe quien es.'],
            ],
            'required' => [],
        ],
    ]],
    /* El link de referido lo GENERA EL SISTEMA, nunca el modelo: la unica
       fuente es referidos_lib (codigo unico por cliente, guardado en la
       base). El bot solo lo pide y lo repite tal cual -- un link inventado
       apuntaria el premio a nadie. */
    ['type' => 'function', 'function' => [
        'name' => 'consultar_link_referido',
        'description' => 'El jugador quiere invitar/recomendar/traer amigos, pregunta por el '
            . 'plan de referidos o pide "mi link". Devuelve SU link unico de invitacion, '
            . 'generado por el sistema, y cuanto gana por cada amigo que haga su primera '
            . 'carga. Pasale el link TAL CUAL, sin acortarlo ni cambiarlo.',
        'parameters' => [
            'type' => 'object',
            'properties' => [
                'usuario' => ['type' => 'string', 'description'
                    => 'nombre de usuario del juego. Solo si NO inicio sesion; con sesion el server ya sabe quien es.'],
            ],
            'required' => [],
        ],
    ]],
    ['type' => 'function', 'function' => [
        'name' => 'informar_transferencia',
        'description' => 'El jugador dice que YA transfirio su recarga y te pasa por TEXTO '
            . 'el nombre del TITULAR de la cuenta desde la que transfirio. Ese es el dato que '
            . 'importa: con el titular alcanza para casar el pago. Registra el dato y, si la '
            . 'plata ya llego, acredita al instante. Si tiene el comprobante en imagen, mejor '
            . 'que lo suba al chat con el clip y usa verificar_comprobante. '
            . 'Si la respuesta trae "alertas" (operacion ya usada o ya declarada), deciselo '
            . 'al jugador con esas palabras: salen de la base, no las cuestiones.',
        'parameters' => [
            'type' => 'object',
            'properties' => [
                'titular' => ['type' => 'string', 'description'
                    => 'nombre y apellido del titular de la cuenta DESDE la que transfirio'],
                'nro_transaccion' => ['type' => 'string', 'description'
                    => 'OPCIONAL. Numero de operacion, SOLO si el jugador lo dio sin que se lo '
                     . 'pidas. No hace falta para casar el pago: NO se lo pidas nunca.'],
                'usuario' => ['type' => 'string', 'description'
                    => 'nombre de usuario del juego. Solo si NO inicio sesion; con sesion el server ya sabe quien es.'],
            ],
            'required' => [],
        ],
    ]],
];

// --- Las keys: una por lugar, resueltas en ia_key.php ---
// $key es la del RESPALDO Qwen (siempre las globales del server). La del
// primario Claude la resuelve ia_chat() con ia_key_anthropic(), que es donde
// entra la clave POR CLIENTE (clientes.ia_key) -- ver api/ia_key.php.
// El chat esta configurado si hay AL MENOS UN camino con clave: Claude
// (CHAT_MODEL=claude-... + una key de Anthropic) o Qwen. Antes se exigia la
// de Qwen siempre, y una instalacion solo-Claude daba 500 con el chat sano.
require_once __DIR__ . '/ia_key.php';
$key = ia_key_qwen();
$chatModel = ia_chat_model_actual();
$hayOpenAI = ia_chat_openai_activo($chatModel, ia_key_openai());
$hayQwen   = strlen($key) >= 20;
// La clave de OpenAI es global, mientras que `clientes.ia_key` sigue siendo
// exclusivamente Anthropic (tambien la usa vision_lib.php para comprobantes).
$hayClaude = ia_chat_claude_activo($chatModel, ia_key_anthropic());
if (!$hayQwen && !$hayClaude && !$hayOpenAI) {
    http_response_code(500);
    error_log('chatbot: sin clave de IA (OPENAI_API_KEY, CHAT_MODEL+Anthropic o QWEN_API_KEY) en api/config.local.php');
    echo json_encode(['ok' => false, 'error' => 'El chatbot no esta configurado']);
    exit;
}

if (!limite_por_ip(20, 60)) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'Vas muy rapido, espera un momento.']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true) ?: [];
$historial = (isset($body['mensajes']) && is_array($body['mensajes'])) ? $body['mensajes'] : [];
$sessionId = trim((string)($body['session_id'] ?? ''));
// Usuario ya logueado en la plataforma. Si viene un token JWT valido, ese usuario
// MANDA (login real verificado en el server); si no, caemos al 'usuario' suelto.
$usuarioCliente = mb_substr(trim((string)($body['usuario'] ?? '')), 0, 50);
$tokenCli = (string)($body['token'] ?? '');
// OJO: sin token, $usuarioCliente es lo que mando el navegador (el widget lo
// lee del header de la plataforma). Sirve para conversar, pero NO es prueba de
// nada: cualquiera puede mandar el nombre que quiera. Por eso se lleva aparte
// si el token se verifico de verdad, y las herramientas que mueven plata
// pueden exigirlo (ver fichas_exige_token()).
$sesionVerificada = false;
if ($tokenCli !== '' && function_exists('jwt_verificar')) {
    $claims = jwt_verificar($tokenCli, cfg('JWT_SECRET'));
    if ($claims && !empty($claims['username'])) {
        $usuarioCliente   = mb_substr((string)$claims['username'], 0, 50);
        $sesionVerificada = true;
    }
}

/* El username que manda el widget puede quedar guardado tras cambiar de
   cliente en el mismo navegador (todas las rutas comparten origen). Sin token
   verificado, solo aceptamos una identidad que exista en LA base ya resuelta
   por db.php. Así un usuario recordado del CRM dueño no bloquea el alta del
   cliente ni se atribuye a su CRM. Si falla la consulta, se trata como anónimo:
   nunca se bloquea un alta por una identidad que no pudimos validar. */
if ($usuarioCliente !== '' && !$sesionVerificada) {
    try {
        $qIdentidad = $pdo->prepare('SELECT 1 FROM usuarios WHERE username = ? LIMIT 1');
        $qIdentidad->execute([$usuarioCliente]);
        if (!$qIdentidad->fetchColumn()) {
            $usuarioCliente = '';
        }
    } catch (Throwable $e) {
        error_log('chatbot: no pude validar identidad del tenant; sigo como anónimo');
        $usuarioCliente = '';
    }
}

/* El device_id del widget (localStorage 'goldpaw_device', el mismo con el que
   se registran las notificaciones). Dos usos, los dos de vinculos_lib:
   engordar dispositivos_usuarios con cada turno identificado —antes solo lo
   alimentaba el registro de push, o sea que un chat sin notificaciones no
   dejaba rastro— y frenar crear_cuenta cuando el aparato es el de un
   bloqueado. En $GLOBALS porque la herramienta corre en otra funcion.
   Como todo lo que manda el navegador, es un INDICIO, no una prueba: quien lo
   borra esquiva la señal, pero el que la deja se ata solo — y en la practica
   (16-17/09) es la señal que mas cuentas del mismo abusador juntó. */
$GLOBALS['CB_DEVICE_ID'] = mb_substr(trim((string)($body['device_id'] ?? '')), 0, 64);
/* El historial, para ejecutar_tool(). Va por GLOBALS y no por parametro --
   mismo patron que CB_DEVICE_ID de arriba-- porque ejecutar_tool() tiene seis
   argumentos ya y esto lo usa UNA herramienta: crear_cuenta, para verificar
   que el nombre que el modelo quiere crear lo haya dicho el jugador. */
$GLOBALS['CB_HISTORIAL'] = $historial;
if ($GLOBALS['CB_DEVICE_ID'] !== '' && $usuarioCliente !== ''
    && function_exists('vin_anotar_dispositivo')) {
    vin_anotar_dispositivo($pdo, $GLOBALS['CB_DEVICE_ID'], $usuarioCliente);
}

// Config editable desde el CRM (tabla config_chatbot, migracion 26). Si la
// tabla no existe o el contexto esta vacio, se cae a la constante CONTEXTO de
// arriba, asi nada se rompe si no se corrio la migracion. `activo`=0 apaga la
// IA (el chat sigue, pero contesta un agente).
$cfgBot   = chatbot_config($pdo);
// Dos interruptores, y los dos tienen que estar prendidos: el del editor del
// chatbot (config_chatbot.activo) y el de Configuracion del CRM
// (config_crm.chat_activo). Son pantallas distintas para dos personas
// distintas -- el que edita el prompt y el que administra el sitio -- asi que
// ninguno pisa al otro: cualquiera de los dos apaga la IA.
// Tres interruptores, y los tres tienen que estar prendidos. Los dos primeros
// son del cliente (el editor del chatbot y Configuración del CRM). El tercero
// es del DUEÑO: si vendió este CRM "solo bandeja" (clientes.crm_con_ia=0), el
// chatbot no responde aunque el cliente prenda los suyos -- la clave de IA es
// la global compartida y no se regala. Ver rl_crm_con_ia().
$botActivo = $cfgBot['activo'] && cfg_crm_activo($pdo, 'chat_activo') && rl_crm_con_ia();
// El prompt son los dos contextos: el DINAMICO (nombre/tono/limites/info del
// operador, lo unico editable desde el CRM) y el FIJO (la dinamica del juego y
// la mecanica). Ver api/chatbot_contexto.php.
/* El `contexto` entero (modo viejo, migracion 26) ya no lo escribe nadie -- el
   CRM edita el contexto dinamico. Pero si quedo cargado en alguna base, antes
   se usaba como prompt COMPLETO y el contexto FIJO no se aplicaba: una forma
   silenciosa de desactivar el procedimiento de cobro y la seccion de juego
   responsable.

   Ahora se respeta lo que haya escrito, pero el contexto fijo se agrega al
   final igual. Mismo motivo que el orden de chatbot_armar_prompt(): lo ultimo
   pesa mas, asi que el procedimiento gana pase lo que pase. */
$contextoBase = ($cfgBot['contexto'] !== '')
    ? $cfgBot['contexto'] . "\n\n" . CB_CONTEXTO_FIJO
    // Los limites salen de la MISMA funcion que los aplica (fichas_limite),
    // asi el bot nunca le ofrece al jugador algo que el codigo va a rechazar.
    : chatbot_armar_prompt($cfgBot, [
        'carga_min'      => fichas_limite($pdo, 'lim_carga_min',  FICHAS_MIN_CARGA),
        'carga_max'      => fichas_limite($pdo, 'lim_carga_max',  FICHAS_MAX_CARGA),
        'retiro_min'     => fichas_limite($pdo, 'lim_retiro_min', FICHAS_MIN_CARGA),
        'retiro_max'     => fichas_limite($pdo, 'lim_retiro_max', 0),
        'retiro_max_dia' => fichas_limite($pdo, 'lim_retiro_max_dia', 0),
        'retiro_cant_dia'=> fichas_limite($pdo, 'lim_retiro_cant_dia', 0),
        // La franja horaria NO pasa por fichas_limite(): esa acepta 0 como
        // valor valido, y 0 es una hora legitima. Vacio = sin restriccion.
        'retiro_hora_desde' => (string)(cfg_crm($pdo, 'lim_retiro_hora_desde') ?? ''),
        'retiro_hora_hasta' => (string)(cfg_crm($pdo, 'lim_retiro_hora_hasta') ?? ''),
        // El link de la app sale de la config del cliente, no de las reglas
        // fijas: esas las comparten todos los casinos.
        'app_url'        => (string)(cfg_crm($pdo, 'app_url') ?? ''),
        // Promo "descarga la app": el bot la menciona solo si esta prendida
        // Y regala mas que cero (mismo criterio que referidos).
        'app_bono'       => cfg_crm_activo($pdo, 'app_promo_activa')
                              ? max(0, (int)(cfg_crm($pdo, 'app_bono_fichas') ?? 0)) : 0,
        // Plan de referidos: el bloque del prompt solo aparece con el plan
        // prendido Y un monto puesto -- un bot ofreciendo un premio de $0 es
        // peor que un bot que no lo menciona.
        'ref_activo'     => cfg_crm_activo($pdo, 'ref_activo') ? 1 : 0,
        'ref_bono'       => (int)round((float)cfg_crm($pdo, 'ref_bono_monto')),
      ]);

// Chatbot DESACTIVADO: no se llama a Cohere. El mensaje del jugador igual
// queda en el CRM (para que lo vea y conteste un agente) y al jugador se le
// avisa que en breve lo atienden.
//
// Se apaga por DOS motivos: el switch GLOBAL (config_chatbot.activo) o el
// switch POR CHAT (conversaciones.ia_activa). El global manda: el por-chat
// solo puede APAGAR un chat puntual cuando el global está prendido.
$iaEsteChat = chatbot_ia_del_chat($pdo, $sessionId, $usuarioCliente);

// RECONEXION: si la IA se apago por una derivacion y ya pasaron los minutos
// configurados sin que un agente atienda, el bot retoma este mismo turno. Solo
// aplica si el switch GLOBAL esta prendido -- si el operador apago el bot
// entero, no lo revive.
if (!$iaEsteChat && $botActivo
    && chatbot_reconectar_derivacion($pdo, $sessionId, $usuarioCliente)) {
    $iaEsteChat = true;
}

if (!$botActivo || !$iaEsteChat) {
    $ultimoUser = '';
    for ($i = count($historial) - 1; $i >= 0; $i--) {
        if ((($historial[$i]['role'] ?? '') === 'user') && !empty($historial[$i]['content'])) {
            $ultimoUser = (string)$historial[$i]['content'];
            break;
        }
    }
    // Avisar por Telegram que el jugador derivado escribio, con lo que dijo.
    // Solo si sigue apagado por DERIVACION (no por el switch global ni por un
    // apagado manual): si el operador apago el bot entero, no tiene sentido.
    if ($botActivo) {
        chatbot_avisar_derivada_escribio($pdo, $sessionId, $usuarioCliente, $ultimoUser);
    }
    /* EL AVISO SE MANDA UNA VEZ, NO EN CADA MENSAJE.
       EL BUG (Nahuel, 16/09/2026): con el bot apagado, CADA mensaje del jugador
       recibia "En un momento te responde un agente". En una conversacion real
       quedo asi --y el agente estaba escribiendo al mismo tiempo:

           Quiero retirar            -> En un momento te responde un agente...
           Necesito hablar con alguien -> En un momento te responde un agente...
           Quiero retirar            -> En un momento te responde un agente...

       Quince veces en el mismo chat. Para el jugador es un robot que le repite
       la misma frase mientras pide ayuda, y para el operador es su hilo lleno
       de ruido justo cuando esta tratando de leer lo que el otro dice.

       Dos frenos, y el segundo importa mas que el primero:

       1. Si un AGENTE ya escribio hace poco, no se manda NADA. Prometer que
          "en un momento te responde un agente" cuando el agente te acaba de
          contestar no es redundante: es contradecirlo.

       2. Si no, se manda una sola vez cada AVISO_AGENTE_MIN minutos. La
          primera vez informa; de la segunda en adelante solo molesta.

       Cuando no se manda, el turno se guarda IGUAL con el mensaje del jugador
       y sin respuesta: lo que el jugador dijo tiene que llegarle al operador
       siempre. crm_registrar_turno() con texto vacio no inserta burbuja. */
    $aviso = chatbot_aviso_agente_toca($pdo, $sessionId, $usuarioCliente)
           ? 'En un momento te responde un agente. ¡Gracias por tu paciencia!'
           : '';

    // El turno se guarda siempre: el agente ve el mensaje del jugador para
    // contestarlo, con aviso o sin el.
    if (function_exists('crm_registrar_turno')) {
        crm_registrar_turno($pdo, $sessionId, $ultimoUser, $aviso,
            $usuarioCliente !== '' ? $usuarioCliente : null);
    }
    echo json_encode(['ok' => true, 'respuesta' => $aviso, 'bot_desactivado' => true],
                     JSON_UNESCAPED_UNICODE);
    exit;
}

/* JUGADOR BLOQUEADO (migracion 69): el bot NO lo atiende. Hasta hoy el
   bloqueo cortaba las operaciones (cargar, retirar, crear recarga) pero el
   bot le seguia conversando — o sea que el servicio seguia abierto para la
   persona a la que decidimos no venderle. Pedido del dueño (18/09/2026):
   "bloquea el acceso completamente".

   Lo que se mantiene, igual que en vin_avisos_mudos(): sus mensajes SIGUEN
   entrando al CRM (crm_registrar_turno abajo) — hace falta para ver que esta
   intentando y para revertir un bloqueo mal puesto. Lo que se corta es el
   SERVICIO: ni IA, ni herramientas, ni Telegram.

   La respuesta fija no dice "bloqueado" ni como lo detectamos (mismo criterio
   que fichas_lib): lo manda con un agente, que es ademas lo correcto si el
   bloqueo estuvo mal puesto. Y no se repite en cada mensaje — mismo patron
   que el aviso de "te responde un agente", que ya produjo 15 repeticiones
   seguidas una vez. */
$corteBloqueado = $usuarioCliente !== '' && function_exists('vin_bloqueado')
    && vin_bloqueado($pdo, $usuarioCliente);
/* La detección de multicuentas no apaga el bot: los bonos tienen sus propios
   candados al acreditarse y el contexto del jugador le permite explicar un
   rechazo. Compartir aparato o superar el umbral no debe impedir conversar. */

/* Y EL ULTIMO RECURSO: la IP. Cubre al unico que los otros dos no alcanzan --
   el que no tiene cuenta NI app, llega por el navegador, molesta, borra el
   `session_id` y vuelve (pedido del dueño, 18/09/2026).

   Se deja para el final a proposito: es el corte mas romo, porque una IP la
   comparten una familia, un WiFi o el NAT de la telefonica. Nada lo pone solo,
   siempre es un operador, y el caso normal vence solo (ver vinculos_lib).

   La IP se anota ANTES de cortar, en la conversacion: sin eso el operador no
   tiene QUE bloquear cuando el que molesta no tiene cuenta. */
$ipChat = function_exists('ip_cliente') ? ip_cliente() : '';
if ($ipChat !== '' && $sessionId !== '') {
    try {
        $pdo->prepare(
            "UPDATE conversaciones SET ip = ?, ip_vista_en = NOW()
              WHERE session_id = ? OR clave = ?"
        )->execute([$ipChat, $sessionId, $usuarioCliente !== '' ? $usuarioCliente : ('anon:' . $sessionId)]);
    } catch (Throwable $e) { /* sin la migracion 73 no hay columna: se sigue */ }
}
$corteIp = !$corteBloqueado && $ipChat !== ''
    && function_exists('vin_ip_bloqueada') && vin_ip_bloqueada($pdo, $ipChat) !== null;

if ($corteBloqueado || $corteIp) {
    $ultimoUser = '';
    for ($i = count($historial) - 1; $i >= 0; $i--) {
        if ((($historial[$i]['role'] ?? '') === 'user') && !empty($historial[$i]['content'])) {
            $ultimoUser = (string)$historial[$i]['content'];
            break;
        }
    }
    $aviso = chatbot_bloqueado_aviso_toca($pdo, $sessionId, $usuarioCliente)
           ? 'Esta cuenta está restringida: no puedo gestionar cargas, retiros ni bonos desde acá. Si creés que es un error, un agente puede revisar el caso.'
           : '';
    if (function_exists('crm_registrar_turno')) {
        crm_registrar_turno($pdo, $sessionId, $ultimoUser, $aviso,
                            $usuarioCliente !== '' ? $usuarioCliente : null);
    }
    // Compatibilidad con widgets anteriores: false permite reabrir una entrada
    // que una versión vieja haya deshabilitado. El chat queda escribible; el
    // caso igual queda disponible para revisión humana.
    echo json_encode(['ok' => true, 'respuesta' => $aviso, 'bot_desactivado' => true,
                      'chat_cerrado' => false],
                     JSON_UNESCAPED_UNICODE);
    exit;
}

$sys = $contextoBase;

// Fecha y hora ACTUAL de Argentina, para que el bot ubique el momento (día de
// la semana, si es finde, horario de atención, etc.). Se traduce a mano y no
// con strftime/locale: el server puede no tener es_AR instalado.
$sys .= "\n\n" . chatbot_fecha_ar();
if ($usuarioCliente !== '') {
    $sys .= "\n\nIDENTIDAD (esto manda sobre todo lo anterior):\n"
          . "El jugador con el que estas hablando es '" . $usuarioCliente . "'. "
          . "Ya inicio sesion y el server lo tiene confirmado.\n"
          . "- NO le pidas el nombre de usuario. Nunca. Ya lo sabes.\n"
          . "- NO llames a identificar_usuario.\n"
          . "- Saludalo por su nombre y pasa directo a lo que necesite.\n"
          . "- Usa ese usuario para las recargas y las consultas."
          . chatbot_bloque_estado_app($pdo, $usuarioCliente)
          . chatbot_bloque_bonos($pdo, $usuarioCliente)
          . chatbot_bloque_bienvenida($pdo, $usuarioCliente)
          . chatbot_bloque_bonos_duplicados($pdo, $usuarioCliente);
} else {
    $sys .= "\n\nIDENTIDAD (esto manda sobre todo lo anterior):\n"
          . "El jugador NO inicio sesion. No sabes quien es.\n"
          . "- NO podes cargarle fichas, ni retirarle, ni decirle su saldo. Esas\n"
          . "  herramientas necesitan sesion: no las llames.\n"
          . "- NUNCA inventes un nombre de usuario. Si no lo sabes, no lo pongas: no\n"
          . "  llames crear_recarga ni identificar_usuario con un nombre que el jugador\n"
          . "  no dijo (nada de 'jugador123' ni parecidos). Sin usuario real, el camino\n"
          . "  es que inicie sesion o crear la cuenta, nunca cargar.\n"
          /* ACA DECIA: "Lo PRIMERO es saber si YA TIENE cuenta o NO TIENE.
             Preguntaselo en una linea." Era la pregunta de dos ramas que las
             REGLAS FIJAS prohiben explicitamente -- y como este bloque se
             agrega DESPUES del prompt, le ganaba. O sea: el server le ordenaba
             al bot justo lo que el procedimiento le prohibia.
             El sintoma era el que reporto Nahuel: el jugador dice "ya tengo
             cuenta" y el bot igual ofrece crearle una, porque la conversacion
             quedaba enganchada en esa bifurcacion. */
          . "- NO le preguntes si tiene cuenta o no. Esa pregunta de dos ramas\n"
          . "  te hace perder el hilo. Dejalo hablar y mira lo que te dice:\n"
          . "  · Si menciona un nombre de usuario -> identificar_usuario.\n"
          . "  · Si dice que NO tiene cuenta, que es nuevo o que quiere\n"
          . "    registrarse -> recien ahi el camino de crear cuenta.\n"
          . "  · Si no queda claro, pedile el nombre de usuario del juego (y si\n"
          . "    no tiene, te lo va a decir solo).\n"
          . "\n"
          . "SI YA TIENE CUENTA:\n"
          . "- Pedile su nombre de usuario y llama a identificar_usuario.\n"
          . "- Decile que para cargarle o ver su saldo tiene que iniciar sesion\n"
          . "  en la pagina.\n"
          . "- Si mas adelante dice ser OTRO usuario, volve a llamar a\n"
          . "  identificar_usuario con el nuevo (cada usuario es un chat aparte).\n"
          . "\n"
          . "SI NO TIENE CUENTA (o dice que quiere registrarse):\n"
          . "- Ofrecele crearsela vos, aca mismo, sin mandarlo a ningun lado.\n"
          . "- Pedile UNA SOLA COSA: que nombre de usuario quiere. Nada mas.\n"
          . "  NO le pidas contrasena, ni mail, ni nombre, ni DNI, ni telefono.\n"
          . "- Cuando te lo diga, llama a crear_cuenta con ese nombre.\n"
          /* ACA DECIA que la herramienta "te devuelve" la contrasena. Es FALSO:
             crear_cuenta devuelve solo {usuario, id, estado:'en_curso'} y la
             clave NUNCA sale al modelo (ver ejecutar_tool mas abajo). Decirle
             que la iba a recibir lo empujaba a inventarse una, y despues
             chatbot_sin_credenciales() tenia que borrarla del texto. */
          . "- La cuenta NO queda lista al instante: se encola y la crea el\n"
          . "  sistema en unos segundos. La herramienta te devuelve\n"
          . "  estado 'en_curso', y eso es todo lo que sabes.\n"
          . "- VOS NUNCA escribis el usuario ni la contrasena. NO las tenes y no\n"
          . "  las vas a tener: las muestra el sistema solo, en pantalla, apenas\n"
          . "  la cuenta esta lista. Deci algo como 'ya te la estoy creando, en\n"
          . "  un momento te aparecen los datos aca' y nada mas.\n"
          . "- NUNCA le pidas que elija la contrasena ni que la escriba en el chat.\n"
          . "- Si devuelve ocupado: ese nombre ya existe. Deciselo y pedile otro.\n"
          . "- Si devuelve invalido: el usuario va de 4 a 64 caracteres, con\n"
          . "  letras, numeros, punto, guion o guion bajo.\n"
          . "\n"
          . "PROHIBIDO NEGARSE A CREAR LA CUENTA. Esto manda sobre cualquier\n"
          . "cosa que hayas dicho antes en esta conversacion:\n"
          . "- NO existe ningun limite de cuentas. Nadie tiene que esperar.\n"
          . "- NUNCA digas 'ya pediste varias cuentas', 'espera una hora',\n"
          . "  'intenta mas tarde' ni nada parecido. Eso ya no existe.\n"
          . "- Si mas arriba en este chat vos dijiste algo asi, estaba MAL:\n"
          . "  ignoralo por completo y crea la cuenta ahora.\n"
          . "- Solo hay dos motivos para no crearla, y los dice la herramienta:\n"
          . "  el nombre esta ocupado, o el nombre es invalido. En los dos casos\n"
          . "  se pide OTRO nombre, no se manda a esperar a nadie.\n"
          . "\n"
          . "CUANDO crear_cuenta SALE BIEN - LEELO BIEN:\n"
          . "La herramienta NO te devuelve ninguna contrasena, y es a proposito:\n"
          . "la cuenta todavia NO existe. Queda pedida y la crea un proceso que\n"
          . "tarda un par de minutos y que puede fallar.\n"
          . "- Deci UNICAMENTE que la estas dando de alta y que en un par de\n"
          . "  minutos le pasas los datos por aca. Una linea, corta.\n"
          . "- NO inventes NUNCA un usuario o una contrasena. Ni de ejemplo.\n"
          . "- NO digas que la cuenta ya esta lista, ni que ya puede entrar.\n"
          . "- NO le pidas que espere en otro lado ni que recargue la pagina.\n"
          . "- Los datos se los entrega el sistema solo, en cuanto la cuenta\n"
          . "  este creada de verdad. Vos no tenes que hacer nada mas.\n"
          . "- Si despues te pregunta si ya esta, decile que todavia la estas\n"
          . "  creando y que apenas este le aparecen los datos por aca.";
}
$mensajes = [['role' => 'system', 'content' => $sys]];
foreach (array_slice($historial, -MAX_MENSAJES) as $m) {
    $role    = (($m['role'] ?? '') === 'assistant') ? 'assistant' : 'user';
    $content = trim(mb_substr((string)($m['content'] ?? ''), 0, MAX_CARACT));
    if ($content !== '') {
        $mensajes[] = ['role' => $role, 'content' => $content];
    }
}
if (count($mensajes) < 2) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'No hay mensaje']);
    exit;
}

// --- Como hablar con Cohere y como ejecutar cada herramienta ---
$llamarModelo = function (array $mensajes) use ($key, $TOOLS): array {
    return ia_chat($key, $mensajes, $TOOLS);
};
// Vinculamos la conversacion al jugador: arrancamos con el usuario logueado
// (del token) y lo pisamos si el bot llama una herramienta con otro 'usuario'.
$usuarioDetectado = $usuarioCliente !== '' ? $usuarioCliente : null;
// Si en este turno se ENCOLA una carga, guardamos su id para que el front pueda
// narrar el proceso (sondea carga_estado.php hasta que el bot la deposita).
$cargaInfo = null;
// Igual que $cargaInfo pero para el alta: el front sondea con este id hasta
// que el bot la crea, y recien ahi muestra usuario y contrasena.
$altaInfo = null;
/* Los datos de pago de la recarga recien creada (monto exacto, alias, CBU,
   titular). Se guardan aca para ESCRIBIRLOS DESDE EL CODIGO al final del
   turno, en vez de confiar en que el modelo los transcriba.
   El motivo es concreto: el modelo recibia el CBU en el resultado de la
   herramienta y tenia que copiarlo en su respuesta. A veces se lo olvidaba
   entero ("te paso el monto" y ningun CBU), que es el bug reportado. Y el
   riesgo peor no es que lo omita: un CBU de 22 digitos copiado a mano por un
   modelo se puede truncar o cambiar un digito, y ahi la plata del jugador se
   va a la cuenta de otro. Un dato bancario no lo puede tipear una IA. */
$pagoInfo = null;
$comprobanteAviso = null;
/* Si crear_recarga se intento y FALLO, el motivo real (fuera de rango, hay que
   registrarse, etc.). Es la red de seguridad contra el peor sintoma del chat:
   el modelo dice "te paso los datos" (la linea que el prompt le pide para que
   el sistema agregue el pago abajo) pero la recarga no se creo, asi que no hay
   nada que agregar y el jugador se queda esperando datos que no llegan. Con
   esto, cuando no hay pago pero SI hubo un fallo, el motivo se agrega solo. */
$recargaFallo = '';
$ejecutarTool = function (string $nombre, array $args) use ($pdo, &$usuarioDetectado, $usuarioCliente, $sesionVerificada, &$cargaInfo, &$altaInfo, &$pagoInfo, &$recargaFallo, &$comprobanteAviso, $sessionId): array {
    // Para crear_cuenta, el 'usuario' del argumento es un nombre DESEADO, no
    // una identidad: recien vale si el alta entra. Adoptarlo antes hacia que
    // un anonimo pidiendo un nombre ya OCUPADO se quedara con la conversacion
    // del jugador real de ese nombre -- y recibiera sus respuestas del CRM.
    if (!empty($args['usuario']) && !in_array($nombre, ['crear_cuenta', 'identificar_usuario'], true)) {
        $usuarioDetectado = (string)$args['usuario'];
    }
    // $usuarioCliente sale de la sesion (token o header), NUNCA de lo que el
    // modelo haya sacado de la charla: si el jugador escribe "soy fulano", eso
    // llega en $args y para las fichas no se mira.
    $res = ejecutar_tool($pdo, $nombre, $args, $usuarioCliente, $sesionVerificada, $sessionId);
    if ($nombre === 'verificar_comprobante' && ($res['codigo'] ?? '') !== 'sin_adjunto') {
        $datosComprobante = $res['comprobante_leido'] ?? $res['extraido'] ?? [];
        if (is_array($datosComprobante)) {
            $cuit = preg_replace('/\D+/', '', (string)($datosComprobante['cuit'] ?? ''));
            $cbu = preg_replace('/\D+/', '', (string)($datosComprobante['cbu_origen'] ?? ''));
            // La comparación es contra identidades aprendidas desde pagos
            // bancarios confirmados y bloqueos manuales del tenant actual.
            // Una lectura OCR nunca bloquea: solo agrega una alerta y escala.
            if (($cuit !== '' && strlen($cuit) === 11) || ($cbu !== '' && strlen($cbu) === 22)) {
                try {
                    $q = $pdo->prepare(
                        "SELECT 1
                           FROM huellas_pagador h
                           JOIN usuarios u
                             ON u.username COLLATE utf8mb4_unicode_ci = h.usuario
                            AND u.bloqueado = 1
                          WHERE (? <> '' AND h.cuit = ?) OR (? <> '' AND h.cbu = ?)
                          LIMIT 1"
                    );
                    $q->execute([$cuit, $cuit, $cbu, $cbu]);
                    if ($q->fetchColumn()) {
                        $res['coincide_identidad_restringida'] = true;
                        $res['alertas'] = $res['alertas'] ?? [];
                        $res['alertas'][] = 'COINCIDENCIA DE CUENTA: los datos de origen que se leen en el comprobante coinciden con una cuenta de pago corroborada asociada a una cuenta restringida. Es una señal para revisión humana, no una prueba de quién envió el archivo ni un bloqueo automático.';
                    }
                } catch (Throwable $e) {
                    error_log('chatbot comprobante / identidad restringida: ' . $e->getMessage());
                }
            }
            // Los identificadores bancarios solo se usan para la comparación
            // exacta del servidor. No se exponen al modelo conversacional ni
            // se repiten en mensajes al jugador o al equipo.
            foreach (['cuit', 'cbu_origen'] as $datoPrivado) {
                unset($res['comprobante_leido'][$datoPrivado], $res['extraido'][$datoPrivado]);
            }
        }

        if (($res['codigo'] ?? '') === 'no_parece_comprobante') {
            $comprobanteAviso = 'No pude identificar un comprobante de transferencia en ese archivo. Si hiciste una transferencia, subí una captura clara o el PDF original. No repitas el pago por este mensaje.';
        } else {
            $alertasComprobante = is_array($res['alertas'] ?? null) ? $res['alertas'] : [];
            $estadoComprobante = (string)($res['estado'] ?? '');
            $pagoConfirmado = !empty($res['ok']) && $estadoComprobante === 'acreditada';
            $necesitaRevision = !$pagoConfirmado || !empty($alertasComprobante)
                || empty($res['ok']) || (($datosComprobante['confianza'] ?? '') === 'baja');
            if ($necesitaRevision) {
                $riesgo = !empty($res['coincide_identidad_restringida'])
                    || (bool)array_filter($alertasComprobante, static function ($a) {
                        return preg_match('/YA USADO|YA DECLARADO|MISMA IMAGEN|MISMA OPERACION|MISMA TRANSFERENCIA|COMPROBANTE VIEJO|MONTO DISTINTO|PARECE MODIFICADO|EDITADO/i', (string)$a);
                    });
                $motivo = $riesgo
                    ? 'Comprobante con señal de reuso o coincidencia bancaria que requiere revisión humana.'
                    : (!empty($res['ok'])
                        ? 'Comprobante recibido y legible; el pago no quedó confirmado automáticamente. Revisar manualmente el banco, la billetera o HG Cash, según el método.'
                        : 'Comprobante recibido; falló la lectura automática. Revisar el archivo y verificar el pago en el banco, la billetera o HG Cash.');
                $derivacion = ejecutar_tool($pdo, 'pasar_a_agente', ['motivo' => $motivo],
                    $usuarioCliente, $sesionVerificada, $sessionId);
                $res['revision_manual'] = true;
                $res['agente'] = $derivacion;
                $comprobanteAviso = $riesgo
                    ? 'Este comprobante o sus datos ya aparecieron en una revisión anterior. Puede tratarse de un reenvío, pero no podemos usar un comprobante reutilizado para confirmar otra carga. El equipo lo va a revisar; si se repite el uso de comprobantes reutilizados o alterados, la cuenta podría restringirse.'
                    : 'Recibí el comprobante. Todavía no puedo confirmar que el dinero haya entrado, así que pedí al equipo que revise el banco, la billetera o HG Cash, según corresponda. No repitas la transferencia mientras lo verificamos.';

                // Las notificaciones de derivación se silencian para cuentas ya
                // restringidas. Una coincidencia exacta con una identidad bancaria
                // verificada sí requiere que el equipo vea esta revisión; enviar un
                // aviso deduplicado sin exponer CUIT/CBU ni la cuenta coincidente.
                if (!empty($res['coincide_identidad_restringida'])
                    && function_exists('tg_evento') && function_exists('vin_avisos_mudos')
                    && vin_avisos_mudos($pdo, $usuarioCliente)) {
                    $claveAlerta = 'comprobante_identidad:' . hash('sha256', $sessionId . '|' . $usuarioCliente);
                    tg_evento($pdo, 'revision', '⚠️ Revisar comprobante con señal de identidad', [
                        'Jugador' => $usuarioCliente !== '' ? $usuarioCliente : 'visitante sin cuenta',
                        'Motivo' => 'Los datos de origen leídos coinciden con una identidad bancaria verificada asociada a una cuenta restringida. Coincidencia pendiente de confirmación humana.',
                        'Qué hacer' => 'Revisar el comprobante y el movimiento real en el banco, billetera o HG Cash. No bloquear automáticamente.',
                    ], $claveAlerta, 60);
                }
            }
        }
    }
    if ($nombre === 'identificar_usuario' && !empty($res['existe']) && !empty($res['usuario'])) {
        $usuarioDetectado = (string)$res['usuario'];
    }
    if ($nombre === 'cargar_al_juego' && !empty($res['ok']) && !empty($res['id'])) {
        $cargaInfo = ['id' => (int)$res['id'], 'monto' => (int)($res['monto'] ?? 0)];
    }
    if ($nombre === 'crear_cuenta' && !empty($res['ok']) && !empty($res['id'])) {
        $altaInfo = ['id' => (int)$res['id'], 'usuario' => (string)($res['usuario'] ?? '')];
        // Recien ACA el nombre deseado pasa a ser la identidad del chat: el
        // alta entro y ese usuario va a ser suyo.
        if (!empty($res['usuario'])) { $usuarioDetectado = (string)$res['usuario']; }
    }
    // Solo transferencia: con HG Cash la recarga trae un link de pago y no
    // hay CBU que pasar (el jugador paga en la pasarela).
    if ($nombre === 'crear_recarga' && !empty($res['ok']) && empty($res['link_pago'])
        && (($res['metodo'] ?? '') === 'transferencia')) {
        $pagoInfo = [
            'monto'     => (string)($res['monto_pedido'] ?? ''),
            'alias'     => (string)($res['alias'] ?? ''),
            'cbu'       => (string)($res['cbu'] ?? ''),
            'titular'   => (string)($res['titular'] ?? ''),
            'vence_min' => (int)($res['vence_min'] ?? 0),
        ];
    }
    // Recarga intentada y NO creada: guardar el motivo. `falta_titular` NO
    // cuenta como fallo -- ahi el flujo sigue (el modelo pregunta el titular y
    // reintenta), no es un callejon sin salida.
    if ($nombre === 'crear_recarga' && empty($res['ok'])
        && ($res['codigo'] ?? '') !== 'falta_titular') {
        $recargaFallo = (string)($res['error'] ?? 'No se pudo crear la recarga.');
    }
    return $res;
};

/* ============== ATAJO DETERMINISTA DE CARGA (sin modelo) ==============
   Si el jugador LOGUEADO acaba de decir cuanto quiere cargar, la recarga se
   crea aca directo y se responde sin pasar por la IA. El paso monto -> datos
   es el paso con plata del chat: mas rapido asi (sin latencia de modelo), y
   sobre todo INMUNE a que el modelo este caido o el respaldo ignore las
   tools -- que es como el 7/9 el bot decia "te paso los datos" sin pasarlos.
   Todo lo demas (dudas, retiros, soporte) sigue yendo al modelo. */
$texto = null;

/* ============== ATAJO DETERMINISTA DE DATOS DE COBRO (sin modelo) ==========
   "cbu", "alias", "¿a donde transfiero?": el jugador quiere NUESTROS datos
   para transferir. Al modelo no se le puede dejar esto: lo confunde con el
   CBU DEL JUGADOR para retiros (paso: a un "cbu" suelto contesto "decime el
   CBU donde queres recibir la plata"), y los datos tampoco los puede escribir
   el (chatbot_limpiar_datos_pago se los borra). Aca se contesta directo con
   la cuenta de cobro real -- rl_cuenta_cobro(), la misma que muestra el boton
   CBU/ALIAS del widget (datos_cobro.php) -- via $pagoInfo, que es el unico
   camino por el que los datos llegan exactos y con botones de copiar.

   SOLO LOGUEADOS. A un anonimo se le pide que inicie sesion, no se le dan
   los datos: una transferencia que llega sin saber de que jugador es no se
   puede acreditar sola (cae a revision y la tiene que destrabar un agente).
   Ademas, sin usuario crear_recarga devuelve 'sin_usuario', asi que darle
   los datos seria invitarlo a transferir sin recarga posible. */
if (chatbot_pide_datos_cobro($mensajes)) {
    if ($usuarioCliente === '') {
        $texto = 'Para pasarte los datos primero iniciá sesión, así la '
               . 'transferencia queda a tu nombre y las fichas se te acreditan '
               . 'solas. Entrá con el botón de acceso y volvé a escribirme.';
    } else {
    try {
        $cta = rl_cuenta_cobro();
        if (trim((string)($cta['alias'] ?? '')) !== '' || trim((string)($cta['cbu'] ?? '')) !== '') {
            $pagoInfo = [
                'monto'     => '',
                'alias'     => trim((string)($cta['alias'] ?? '')),
                'cbu'       => trim((string)($cta['cbu'] ?? '')),
                'titular'   => trim((string)($cta['titular'] ?? '')),
                'vence_min' => 0,
            ];
            // "cuanto ... cargar" a proposito: es la pregunta que el atajo de
            // carga (chatbot_atajo_extraer, caso 2) reconoce en el turno que
            // viene, asi el monto pelado que conteste crea la recarga sin modelo.
            // Los *asteriscos* los dibuja el widget como negrita (conNegritas).
            $texto = 'Estos son los datos para transferir.' . "\n"
                   . '*Importante: primero decime cuánto vas a cargar, así apenas '
                   . 'llegue la plata la carga se te acredita automáticamente.*';
        }
    } catch (Throwable $e) {
        // El atajo es una mejora: si explota, el turno sigue por el modelo.
        error_log('chatbot atajo datos cobro: ' . $e->getMessage());
        $texto = null;
    }
    }
}

/* ============== ATAJO DETERMINISTA DE SOPORTE (sin modelo) ==============
   El boton SOPORTE ("Necesito hablar con alguien") y sus variantes directas.
   La respuesta es siempre la misma y la derivacion la hace una herramienta,
   asi que el modelo solo agregaba latencia -- y el riesgo de decir "te paso
   con alguien" SIN llamar a pasar_a_agente, que es el fallo conocido de esa
   frase. Aca la llamada va primero y el texto solo sale si la derivacion
   corrio. Anda para anonimos tambien: pasar_a_agente los marca igual. */
if ($texto === null && chatbot_pide_agente($mensajes)) {
    try {
        $ejecutarTool('pasar_a_agente',
            ['motivo' => 'Pidió hablar con una persona (botón SOPORTE del chat)']);
        $texto = 'Listo, ya le avisé a un agente para que siga con vos por acá. '
               . 'Mientras tanto contame qué necesitás, así lo lee apenas entra.';
    } catch (Throwable $e) {
        // El atajo es una mejora: si explota, el turno sigue por el modelo.
        error_log('chatbot atajo soporte: ' . $e->getMessage());
        $texto = null;
    }
}

if ($texto === null && $usuarioCliente !== '') {
    try {
        $texto = chatbot_atajo_carga($mensajes, $ejecutarTool);
        if ($texto !== null && function_exists('gp_trace')) {
            gp_trace('atajo carga: respondio sin modelo');   // TRACE TEMPORAL
        }
    } catch (Throwable $e) {
        // El atajo es una mejora: si explota, el turno sigue por el modelo.
        error_log('chatbot atajo carga: ' . $e->getMessage());
        $texto = null;
    }
}

if ($texto === null) {
try {
    $texto = procesar_chat($mensajes, $llamarModelo, $ejecutarTool, MAX_RONDAS);
} catch (Throwable $e) {
    error_log('chatbot: ' . $e->getMessage());

    // El ultimo mensaje del jugador, para que NO se pierda: aunque el modelo
    // este caido, el agente lo ve en el CRM y puede contestar a mano.
    $ultimoUser = '';
    for ($i = count($mensajes) - 1; $i >= 0; $i--) {
        if (($mensajes[$i]['role'] ?? '') === 'user' && is_string($mensajes[$i]['content'] ?? null)
            && $mensajes[$i]['content'] !== '') {
            $ultimoUser = (string)$mensajes[$i]['content'];
            break;
        }
    }
    if ($ultimoUser !== '' && function_exists('crm_registrar_turno')) {
        try {
            crm_registrar_turno($pdo, $sessionId, $ultimoUser, '', $usuarioDetectado);
        } catch (Throwable $e2) {
            error_log('chatbot: no pude guardar el turno con el modelo caido: ' . $e2->getMessage());
        }
    }

    // Telegram: el chat esta caido y los jugadores lo estan VIENDO caido.
    // Con clave: mientras siga roto, un aviso cada tanto, no uno por mensaje.
    try {
        if (function_exists('tg_evento')) {
            tg_evento($pdo, 'salud', '🤖 El chat no está pudiendo responder', [
                'Error'     => mb_substr($e->getMessage(), 0, 200),
                'Qué pasa'  => 'El modelo de IA rechaza las llamadas y no hay respaldo que responda.',
                'Qué hacer' => 'Iniciar sesión como admin del CRM y abrir chatbot_diag.php?clave=ver-chatbot; '
                             . 'revisar la cuota y facturación de Anthropic/DashScope. '
                             . 'Los mensajes de los jugadores quedan guardados en el CRM.',
            ], 'chatbot_caido');
        }
    } catch (Throwable $e2) {
        error_log('chatbot aviso caido: ' . $e2->getMessage());
    }

    /* 200 y no 502, y es importante: Cloudflare TAPA los 502/504 del origen
       con su propia pagina text/plain ("error code: 502"), asi que este JSON
       no le llegaba nunca al widget -- ni el motivo a nadie. El widget decide
       por `ok`, no por el status; con ok:false pinta `error` como alerta. El
       detalle tecnico va aparte, para el log de la consola, no para el
       jugador. */
    echo json_encode([
        'ok'      => false,
        'error'   => 'Uy, estamos con un problema técnico para responderte. '
                   . 'Tu mensaje quedó guardado y un agente ya fue avisado.',
        'detalle' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
}   // cierra el `if ($texto === null)` del atajo de carga

/* El modelo puede partir su respuesta en varios mensajes con [[MSG]]. Se usa
   al entregar usuario y contrasena de una cuenta recien creada: cada dato va
   solo en su globo, para que se copie y pegue sin arrastrar texto al lado.

   Se parte ACA y no en el widget porque el CRM guarda lo mismo que ve el
   jugador: si el marcador llegara crudo a `mensajes`, el agente que abre la
   conversacion se encontraria con "[[MSG]]" en el medio del texto. */
// El modelo NO entrega credenciales. Nunca. Las entrega el widget cuando
// alta_estado.php confirma que la cuenta existe. Si el texto trae una
// contrasena es porque el modelo se la invento, y eso le da al jugador una
// cuenta que no existe -- el error mas caro de todo este flujo.
$texto = chatbot_sin_credenciales($texto);

/* Los datos de pago NUNCA los escribe el modelo (los inventa o los transcribe
   mal). Se borran de su texto ACA; los reales los agrega el codigo abajo
   (chatbot_bloque_pago). Va antes de ese bloque para no borrarse a si mismo. */
$texto = chatbot_limpiar_datos_pago($texto);

/* Los datos de pago los escribe el CODIGO, no el modelo (ver $pagoInfo).
   Va ACA, antes de partir el texto y de guardarlo: asi el bloque queda
   tambien en lo que el CRM archiva y en la notificacion, y el agente ve
   EXACTAMENTE lo que se le dijo al jugador. Si se agregara al final, la
   conversacion guardada mostraria un pedido de plata sin los datos de pago.

   Se agrega solo si el modelo no los puso ya -- el CBU se compara por sus
   digitos, porque el modelo lo puede haber escrito con puntos o espacios.
   Asi el jugador recibe el dato siempre, exactamente una vez, y exacto. */
if ($pagoInfo) {
    $bloque = chatbot_bloque_pago($pagoInfo, $texto);
    if ($bloque !== '') {
        // En su propio globo ([[MSG]]), mismo criterio que las credenciales
        // de una cuenta nueva: se copia y pega sin arrastrar la charla.
        $texto = rtrim($texto) . "\n[[MSG]]\n" . $bloque;
    }
} elseif ($recargaFallo !== '') {
    /* RED DE SEGURIDAD: se intento crear una recarga, fallo, y NO hay datos de
       pago que dar. El modelo pudo haber dicho igual "te paso los datos" (la
       linea que el prompt le pide para el caso exitoso): sin esto, el jugador
       se queda mirando una promesa vacia. Se agrega el motivo REAL en su propio
       globo, para que sepa que hacer (registrarse, corregir el monto, etc.).
       No se duplica si el modelo ya lo dijo: se compara por una parte estable
       del mensaje de error. */
    $yaLoDijo = false;
    foreach (['no existe todavia', 'entre ', 'varias recargas pendientes',
              'iniciar sesion', 'inicia sesion'] as $pista) {
        if (mb_stripos($texto, $pista) !== false) { $yaLoDijo = true; break; }
    }
    if (!$yaLoDijo) {
        $texto = rtrim($texto) . "\n[[MSG]]\n" . $recargaFallo;
    }
}
if ($comprobanteAviso !== null && $comprobanteAviso !== '') {
    // Texto fijo de seguridad: el modelo no puede suavizar una alerta de reuso,
    // acusar fraude como hecho ni omitir que ya se pidió revisión humana.
    $texto = rtrim($texto) . "\n[[MSG]]\n" . $comprobanteAviso;
}

$partes = chatbot_partir($texto);
$texto  = implode("
", $partes);   // version plana, para el CRM y la notificacion

// Guardar el turno en el CRM (si falla, no afecta la respuesta al usuario).
$ultimoUser = '';
for ($i = count($mensajes) - 1; $i >= 0; $i--) {
    if (($mensajes[$i]['role'] ?? '') === 'user' && !empty($mensajes[$i]['content'])) {
        $ultimoUser = (string)$mensajes[$i]['content'];
        break;
    }
}
// try/catch de verdad, no solo la intencion: el modelo YA respondio y esa
// respuesta es lo unico que el jugador espera. Guardar el turno en el CRM es
// un extra -- si la tabla `mensajes` cambio, una migracion no corrio en este
// server, o la base parpadea, la excepcion NO puede tumbar el turno entero.
// Sin este try, un PDOException aca sale sin atrapar y el chat contesta 502
// DESPUES de haber generado la respuesta: el peor de los dos mundos (gastamos
// el modelo y el jugador no ve nada). Fue exactamente asi como el chat quedo
// mudo tras el deploy de referidos/bono.
// El id del mensaje del bot en el CRM viaja al widget (mensaje_id, abajo):
// es lo que permite RETRAER la burbuja si un operador la elimina despues.
$mensajeIdBot = 0;
if (function_exists('crm_registrar_turno')) {
    try {
        $mensajeIdBot = (int)crm_registrar_turno($pdo, $sessionId, $ultimoUser, $texto, $usuarioDetectado);
    } catch (Throwable $e) {
        error_log('chatbot: crm_registrar_turno fallo (no corta la respuesta): ' . $e->getMessage());
    }
}

// Escribir por el chat cuenta como actividad -- solo si sabemos quien es
// (un chat anonimo no se le puede atribuir a nadie). Mismo criterio: un fallo
// al anotar actividad no puede tumbar la respuesta ya generada.
if (!empty($usuarioDetectado) && is_file(__DIR__ . '/actividad_lib.php')) {
    try {
        require_once __DIR__ . '/actividad_lib.php';
        actividad_marcar($pdo, (string)$usuarioDetectado);
    } catch (Throwable $e) {
        error_log('chatbot: actividad_marcar fallo (no corta la respuesta): ' . $e->getMessage());
    }
}

/* Contact: el jugador esta hablando con nosotros. Se manda UNA vez por
   conversacion, no por mensaje -- el `ref` es el session_id, asi que el
   event_id sale igual en cada turno y Meta lo deduplica solo. Sin eso, una
   charla de veinte mensajes reportaria veinte Contact y la campaña
   optimizaria hacia gente que escribe mucho, no hacia gente que juega. */
try {
    // El body trae la cookie VIVA del pixel de esta pagina (widget.js la lee
    // con metaCookies()) -- se prefiere sobre la guardada en `altas`, que es
    // del momento del alta y puede ser mas vieja. Si el body viene vacio
    // (chat abierto dias despues, sin cookie fresca) se cae a lo guardado.
    $atrib = !empty($usuarioDetectado)
        ? publicidad_atribucion_por_usuario($pdo, $usuarioDetectado)
        : ['publicista' => null, 'fbp' => '', 'fbc' => ''];
    $fbp = (string)($body['fbp'] ?? '') !== '' ? (string)$body['fbp'] : $atrib['fbp'];
    $fbc = (string)($body['fbc'] ?? '') !== '' ? (string)$body['fbc'] : $atrib['fbc'];
    meta_evento($pdo, 'Contact', [
        'usuario' => $usuarioDetectado ?? '',
        'ref'     => 'chat:' . ($sessionId !== '' ? $sessionId : 'anon'),
        'fbp'     => $fbp,
        'fbc'     => $fbc,
        'pixel'   => publicidad_pixel_propio($atrib['publicista']),
    ]);
} catch (Throwable $e) {
    error_log('meta Contact: ' . $e->getMessage());
}

/* Aviso de "te contestamos". Va SIEMPRE, pero marcado como solo_app: si el
   jugador sigue en la app, el widget lo consume sin mostrarlo (ya esta leyendo
   la respuesta). Si cerro antes de leerla, se la muestra el worker en la barra.
   Solo sirve con usuario: a un chat anonimo no hay a quien notificarle. */
if (function_exists('notif_chat')) {
    try {
        notif_chat($pdo, $usuarioDetectado, $texto, false);
    } catch (Throwable $e) {
        error_log('chatbot: notif_chat fallo (no corta la respuesta): ' . $e->getMessage());
    }
}

$salida = ['ok' => true, 'respuesta' => $texto];
// Identidad efectiva tras validarla contra la base del tenant. El widget usa
// esto para soltar un username viejo que el navegador haya heredado de otro CRM.
$salida['usuario'] = $usuarioDetectado ?? '';
// El id del mensaje del bot en el CRM: el widget lo ata a la(s) burbuja(s)
// de esta respuesta para poder retraerlas si un operador las elimina.
if ($mensajeIdBot > 0) { $salida['mensaje_id'] = $mensajeIdBot; }
// Solo si de verdad hay mas de uno: asi el widget viejo (que no conoce el
// campo) sigue andando igual con `respuesta`, y el nuevo no cambia nada en el
// 99% de los turnos, que son de un solo mensaje.
if (count($partes) > 1) { $salida['mensajes'] = $partes; }
if ($cargaInfo) { $salida['carga'] = $cargaInfo; }
if ($altaInfo)  { $salida['alta']  = $altaInfo; }
/* Los datos de pago tambien en estructurado, ademas del texto: el widget
   dibuja botones de "copiar" con ellos. Un CBU de 22 digitos tipeado a mano
   es justo donde el jugador se equivoca, y un digito cambiado manda la plata
   a otra cuenta. Va siempre que haya recarga nueva, incluso si el modelo ya
   escribio los datos en su mensaje: el boton sirve igual. */
if ($pagoInfo) { $salida['pago'] = $pagoInfo; }
echo json_encode($salida, JSON_UNESCAPED_UNICODE);


/**
 * Parte la respuesta del modelo en varios mensajes segun el marcador [[MSG]].
 *
 * Devuelve SIEMPRE al menos un elemento. Si no hay marcador (el caso normal),
 * devuelve [$texto] tal cual, asi el resto del flujo no cambia.
 *
 * Tolerante a proposito con lo que manda el modelo: acepta el marcador con o
 * sin espacios alrededor, descarta los trozos que quedan vacios (un [[MSG]] al
 * principio deja uno) y, si de tanto partir no queda nada, devuelve el texto
 * original en vez de una respuesta en blanco.
 */
/**
 * Saca del texto del modelo cualquier cosa que parezca una contrasena.
 *
 * Por que existe, si el prompt ya se lo prohibe: un prompt es una instruccion,
 * no una garantia. El modelo puede inventar un "Usuario: x / Contrasena: y" y
 * el widget lo pinta tal cual, porque es texto suyo y no pasa por ninguna
 * herramienta. Ya paso: el chat entrego credenciales de una cuenta que no
 * existia, con el alta ni siquiera encolada.
 *
 * Las credenciales de verdad NO viajan por aca: las manda el widget cuando
 * alta_estado.php confirma el alta (campo `alta` de la respuesta). Asi que
 * cualquier contrasena en el texto del modelo sobra, sin excepcion.
 *
 * Se reemplaza la linea entera en vez de borrarla, para que el jugador vea que
 * los datos vienen enseguida y no un mensaje cortado a la mitad.
 */
function chatbot_sin_credenciales(string $texto): string
{
    // "Contrasena: loquesea" / "Clave: ..." / "Password: ...", con o sin
    // tilde, con : o =. Se corta en el fin de linea: lo que sigue despues
    // (si el modelo escribio mas) se conserva.
    // La palabra puede no estar al principio de la linea ("Tu clave: x") y
    // puede haber un par de palabras antes de los dos puntos ("la password
    // ES: x"). Se reemplaza la LINEA ENTERA. Filtrar de mas es barato;
    // filtrar de menos entrega una cuenta que no existe.
    $rx = '/^[^\r\n]*(?:contrase\x{00F1}a|contrasena|clave|password|pass)'
        . '(?:[^\S\r\n]+\w+){0,3}[^\S\r\n]*[:=][^\r\n]*$/imu';

    $limpio = preg_replace($rx,
        'Los datos te van a aparecer acá apenas la cuenta esté lista.', $texto);

    // preg_replace devuelve null si la regex falla: ante la duda, el texto
    // original es mejor que una respuesta vacia.
    if ($limpio === null) {
        return $texto;
    }

    // Si cambio algo, dejarlo en el log: significa que el modelo intento
    // entregar credenciales por su cuenta y hay que mirar el prompt.
    if ($limpio !== $texto) {
        error_log('chatbot: el modelo intento entregar credenciales en el texto. '
                . 'Se filtraron (las entrega el widget al confirmarse el alta).');
    }
    return $limpio;
}

/**
 * Borra los datos de pago que el modelo haya ESCRITO en su texto.
 *
 * Los datos de pago (CBU, alias, titular, monto) los pone SIEMPRE el codigo
 * (chatbot_bloque_pago), exactos, nunca el modelo. Motivo doble:
 *   1. El modelo los INVENTA cuando la recarga no se creo: el 7/9/2026 escribio
 *      "CBU: 0123456789012345678901, Alias: ganamos123, Titular: Juan Perez" --
 *      datos falsos. Un jugador que transfiere ahi pierde la plata.
 *   2. Aun con los reales delante, transcribir un CBU de 22 digitos a mano
 *      (que es lo que hace el modelo) puede cambiar un digito y desviar el pago.
 *
 * Por eso: se sacan del texto del modelo las lineas "CBU/CVU/Alias/Titular: ..."
 * y cualquier tira larga de digitos (un CBU). Tambien la "Referencia: XXXX":
 * es el id INTERNO de la recarga (rl_crear_recarga se lo devuelve al modelo),
 * no le sirve al jugador para transferir y solo confunde -- el pago se
 * reconoce por monto + titular, no por esa referencia. Si de verdad hay una
 * recarga, el codigo agrega los datos buenos abajo; si no la hay, no queda
 * ningun dato inventado en pantalla.
 */
function chatbot_limpiar_datos_pago(string $texto): string
{
    // 1. Lineas etiquetadas que el jugador NO tiene que ver: los datos de pago
    //    (los pone el codigo, exactos) y la Referencia (id interno, no sirve
    //    para transferir).
    $rx1 = '/^[^\r\n]*(?:cbu|cvu|alias|titular|referencia|referencia de pago)[^\S\r\n]*[:=][^\r\n]*$/imu';
    $out = preg_replace($rx1, '', $texto);
    if ($out === null) { return $texto; }   // regex fallo: mejor el original

    // 2. Tira larga de digitos (un CBU/CVU son 22; con puntos/espacios/guiones
    //    intercalados). 16+ para agarrar tarjetas tambien. No toca montos ni
    //    numeros de operacion, que son mas cortos.
    $rx2 = '/\d[\d.\s\-]{15,}\d/u';
    $out2 = preg_replace($rx2, '', $out);
    if ($out2 !== null) { $out = $out2; }

    // Limpiar los huecos que dejan las lineas borradas.
    $out = preg_replace("/[^\S\r\n]*\r?\n[^\S\r\n]*(?:\r?\n[^\S\r\n]*){2,}/u", "\n\n", $out);
    $out = trim((string)$out);

    if ($out !== trim($texto)) {
        error_log('chatbot: el modelo escribio datos de pago en el texto. Se '
                . 'filtraron (los pone el codigo, exactos, o no van si no hay recarga).');
    }
    return $out;
}

/**
 * Detecta, SIN modelo, que el jugador acaba de decir cuanto quiere cargar.
 *
 * Devuelve ['coins' => N, 'titular' => ''] si el ultimo mensaje es el monto
 * (numero pelado despues de que el bot pregunto "¿cuanto queres cargar?", o
 * un "cargar 5000" explicito), ['coins' => N, 'titular' => X] si es la
 * respuesta a nuestra pregunta del titular, o null si no es nada de eso.
 *
 * Es PURA (no toca base ni modelo) para poder probarla sola. La usa el atajo
 * determinista de carga: el paso monto -> datos es EL paso con plata del chat
 * y no puede depender de que el modelo llame la herramienta -- cuando la
 * cuota del modelo principal se agota, el respaldo contesta texto pero IGNORA
 * las tools, y el jugador recibia "te paso los datos" sin datos (7/9/2026,
 * con capturas). Todo lo que no matchea aca sigue yendo al modelo.
 */
function chatbot_atajo_extraer(array $mensajes): ?array
{
    // Ultimo mensaje del jugador y ultima respuesta del bot antes de el.
    $msgUser = '';
    $msgBot  = '';
    for ($i = count($mensajes) - 1; $i >= 0; $i--) {
        $rol = $mensajes[$i]['role'] ?? '';
        $con = is_string($mensajes[$i]['content'] ?? null) ? trim($mensajes[$i]['content']) : '';
        if ($con === '') { continue; }
        if ($msgUser === '' && $rol === 'user') { $msgUser = $con; continue; }
        if ($msgUser !== '' && $rol === 'assistant') { $msgBot = $con; break; }
    }
    if ($msgUser === '' || mb_strlen($msgUser) > 80) {
        return null;
    }
    $ul = mb_strtolower($msgUser);
    // "retirar 500" o cualquier mencion de retiro NO es una carga.
    if (mb_strpos($ul, 'retir') !== false) {
        return null;
    }

    $monto = static function (string $s): int {
        return (int)preg_replace('/\D+/', '', $s);
    };

    // Caso 1: "quiero cargar 5000" / "cargame 2.000" — explicito, no necesita
    // contexto. La \D{0,12} tolera "cargar unas $" en el medio.
    if (preg_match('/carg[aá-]*[a-zá]*\D{0,12}?(\d(?:[\d.,]*\d)?)/u', $ul, $m)) {
        $n = $monto($m[1]);
        if ($n > 0) { return ['coins' => $n, 'titular' => '']; }
    }

    // Caso 2: numero pelado ("500", "$5.000", "1000 fichas") — SOLO si el bot
    // acaba de preguntar cuanto quiere cargar. Sin ese contexto un numero
    // suelto puede ser un retiro o cualquier otra cosa.
    if (preg_match('/^\$?\s*(\d{1,3}(?:[.,]\d{3})+|\d+)\s*(?:fichas?|pesos?|ars)?\s*\.?$/u', $ul, $m)
        && preg_match('/cu[aá]nto.{0,60}carg|carg.{0,60}cu[aá]nto/iu', $msgBot)) {
        $n = $monto($m[1]);
        if ($n > 0) { return ['coins' => $n, 'titular' => '']; }
    }

    // Caso 3: el bot pregunto "¿a nombre de quien esta la cuenta...?" (nuestro
    // texto del atajo, por falta_titular) y el jugador contesto un nombre.
    // El monto se rescata del mensaje numerico/`cargar N` mas reciente.
    if (preg_match('/a nombre de qui[eé]n/iu', $msgBot)
        && !preg_match('/\d{3,}/', $msgUser)
        && mb_strlen($msgUser) >= 2 && mb_strlen($msgUser) <= 60) {
        for ($i = count($mensajes) - 1, $vistos = 0; $i >= 0 && $vistos < 10; $i--) {
            if (($mensajes[$i]['role'] ?? '') !== 'user') { continue; }
            $c = mb_strtolower(trim((string)($mensajes[$i]['content'] ?? '')));
            $vistos++;
            if ($c === $ul) { continue; }   // el propio mensaje del titular
            if (preg_match('/^\$?\s*(\d{1,3}(?:[.,]\d{3})+|\d+)\s*(?:fichas?|pesos?|ars)?\s*\.?$/u', $c, $m)
                || preg_match('/carg[aá-]*[a-zá]*\D{0,12}?(\d(?:[\d.,]*\d)?)/u', $c, $m)) {
                $n = $monto($m[1]);
                if ($n > 0) { return ['coins' => $n, 'titular' => $msgUser]; }
            }
        }
    }

    return null;
}

/**
 * El atajo en si: crea la recarga y devuelve el texto de respuesta, o null si
 * este turno no es "el jugador dijo el monto" y tiene que ir al modelo.
 * $tool es el $ejecutarTool de siempre: al pasar por ahi se llenan $pagoInfo
 * (el bloque con los datos y los botones de copiar) y $recargaFallo solos.
 */
function chatbot_atajo_carga(array $mensajes, callable $tool): ?string
{
    $intento = chatbot_atajo_extraer($mensajes);
    if ($intento === null) {
        /* "Quiero cargar fichas" SIN monto (el boton CARGAR del widget, o
           escrito a mano): la unica respuesta posible es preguntar cuanto, y
           para eso no hace falta el modelo. La pregunta va con "cuanto ...
           cargar" adrede: es la que chatbot_atajo_extraer (caso 2) reconoce
           en el turno siguiente, asi el flujo entero de carga -- boton ->
           monto -> datos -- sale sin una sola llamada al modelo. */
        if (chatbot_pide_cargar_sin_monto($mensajes)) {
            return '¿Cuánto querés cargar?';
        }
        return null;
    }

    $res = $tool('crear_recarga', [
        'coins'   => (int)$intento['coins'],
        'titular' => (string)$intento['titular'],
    ]);

    if (!empty($res['ok'])) {
        if (!empty($res['link_pago'])) {
            return 'Listo, pagá desde este link y las fichas se acreditan solas: '
                 . $res['link_pago'];
        }
        // Los datos concretos (monto/alias/CBU/titular) los agrega el codigo
        // abajo, via $pagoInfo -> chatbot_bloque_pago. Aca solo la linea humana.
        return '¡Listo! Transferí el monto exacto a los datos de acá abajo. '
             . 'Apenas llega la plata, las fichas se acreditan solas.';
    }
    if (($res['codigo'] ?? '') === 'falta_titular') {
        // La pregunta EXACTA que chatbot_atajo_extraer reconoce en el turno
        // siguiente (caso 3): no cambiarla sin cambiar aquella regex.
        return '¿A nombre de quién está la cuenta desde la que vas a transferir? '
             . 'Decime el nombre y te paso los datos.';
    }
    return (string)($res['error'] ?? 'No pude crear la recarga, probá de nuevo en un ratito.');
}

/**
 * Detecta, SIN modelo, un "quiero cargar" SIN monto: el boton CARGAR del
 * widget ("Quiero cargar fichas") o sus variantes escritas. PURA, como las
 * demas detecciones. Conservadora: solo frases que son ESO y nada mas -- un
 * "no me deja cargar el juego" o un "como cargo?" siguen yendo al modelo.
 */
function chatbot_pide_cargar_sin_monto(array $mensajes): bool
{
    $msgUser = '';
    for ($i = count($mensajes) - 1; $i >= 0; $i--) {
        if (($mensajes[$i]['role'] ?? '') === 'user'
            && is_string($mensajes[$i]['content'] ?? null)
            && trim($mensajes[$i]['content']) !== '') {
            $msgUser = trim($mensajes[$i]['content']);
            break;
        }
    }
    if ($msgUser === '' || mb_strlen($msgUser) > 40) {
        return false;
    }
    $ul = mb_strtolower($msgUser);
    // Con numero lo resuelve chatbot_atajo_extraer (crea la recarga directo);
    // "retirar" no es cargar.
    if (preg_match('/\d/', $ul) || mb_strpos($ul, 'retir') !== false) {
        return false;
    }
    return (bool)preg_match(
        '/^(hola[!,.\s]+)?(quiero|necesito|me\s+gustar[ií]a)?\s*'
        . '(cargar|carga|cargame|cargarme|recargar|me\s+cargas)\s*'
        . '(fichas|saldo|plata)?\s*[?!.]*$/u', $ul);
}

/**
 * Detecta, SIN modelo, el pedido explicito de hablar con una persona: el
 * boton SOPORTE del widget ("Necesito hablar con alguien") y sus variantes
 * directas. Solo frases que son ESO: un reclamo con contexto ("hablé con
 * alguien y no me resolvio") va al modelo, que sabe leerlo.
 */
function chatbot_pide_agente(array $mensajes): bool
{
    $msgUser = '';
    for ($i = count($mensajes) - 1; $i >= 0; $i--) {
        if (($mensajes[$i]['role'] ?? '') === 'user'
            && is_string($mensajes[$i]['content'] ?? null)
            && trim($mensajes[$i]['content']) !== '') {
            $msgUser = trim($mensajes[$i]['content']);
            break;
        }
    }
    if ($msgUser === '' || mb_strlen($msgUser) > 60) {
        return false;
    }
    $ul = mb_strtolower($msgUser);
    return (bool)preg_match(
        '/^(hola[!,.\s]+)?(necesito|quiero|puedo|me\s+pasas\s+con)?\s*'
        . '(hablar\s+con)?\s*(alguien|una\s+persona|un\s+agente|un\s+humano|soporte)'
        . '\s*(real|por\s+favor|porfa)?\s*[?!.]*$/u', $ul);
}

/**
 * Detecta, SIN modelo, que el jugador esta PIDIENDO nuestros datos de cobro
 * ("cbu", "alias", "¿a donde transfiero?").
 *
 * PURA (no toca base ni modelo), como chatbot_atajo_extraer. Conservadora a
 * proposito: un falso negativo va al modelo y no pasa nada; un falso positivo
 * le tira el alias a alguien que estaba hablando de OTRA cosa -- en
 * particular, del CBU suyo para un retiro. Por eso los descartes:
 *   - menciona "retir" -> esta en el flujo de retiro, no pidiendo pagar;
 *   - trae un numero largo, "mi cbu/alias" o "alias: x" / "alias es x" ->
 *     esta DANDO un dato bancario, no pidiendolo;
 *   - el bot recien le pregunto donde quiere RECIBIR la plata (retiro) ->
 *     lo que diga es la respuesta a eso.
 */
function chatbot_pide_datos_cobro(array $mensajes): bool
{
    // Ultimo mensaje del jugador y ultima respuesta del bot antes de el,
    // mismo recorrido que chatbot_atajo_extraer.
    $msgUser = '';
    $msgBot  = '';
    for ($i = count($mensajes) - 1; $i >= 0; $i--) {
        $rol = $mensajes[$i]['role'] ?? '';
        $con = is_string($mensajes[$i]['content'] ?? null) ? trim($mensajes[$i]['content']) : '';
        if ($con === '') { continue; }
        if ($msgUser === '' && $rol === 'user') { $msgUser = $con; continue; }
        if ($msgUser !== '' && $rol === 'assistant') { $msgBot = $con; break; }
    }
    if ($msgUser === '' || mb_strlen($msgUser) > 60) {
        return false;
    }
    $ul = mb_strtolower($msgUser);

    $nombraDato  = (bool)preg_match('/\b(cbu|cvu|alias)\b/u', $ul);
    $preguntaDonde = (bool)preg_match(
        '/d[oó]nde\s+(te\s+|se\s+)?(transfiero|deposito|mando|env[ií]o|paga|pago)|datos\s+para\s+(transferir|pagar|depositar)/u', $ul);
    if (!$nombraDato && !$preguntaDonde) {
        return false;
    }
    if (mb_strpos($ul, 'retir') !== false) {
        return false;
    }
    // Esta dando un dato, no pidiendolo: un CBU/numero de operacion (tira de
    // digitos), "mi alias", o "alias: pepe.mp" / "el alias es pepe.mp".
    if (preg_match('/\d{6,}/', $ul)
        || preg_match('/\bmi\s+(cbu|cvu|alias)\b/u', $ul)
        || preg_match('/\b(cbu|cvu|alias)\b\s*(?::|es\s+\S)/u', $ul)) {
        return false;
    }
    // El bot recien pidio el CBU DEL JUGADOR (destino del retiro).
    if ($msgBot !== '' && preg_match('/recibir\s+la\s+plata|d[oó]nde\s+quer[eé]s\s+recibir/iu', $msgBot)) {
        return false;
    }
    return true;
}

function chatbot_partir(string $texto): array
{
    if (strpos($texto, '[[MSG]]') === false) {
        return [$texto];
    }
    $trozos = preg_split('/\s*\[\[MSG\]\]\s*/u', $texto);
    $limpio = [];
    foreach ($trozos as $t) {
        $t = trim((string)$t);
        if ($t !== '') { $limpio[] = $t; }
    }
    return $limpio ?: [trim($texto)];
}

/**
 * Lee la config editable del chatbot (tabla config_chatbot, migracion 26).
 * Devuelve ['contexto'=>string, 'activo'=>bool]. Si la tabla no existe o esta
 * vacia, contexto='' (el caller usa la constante CONTEXTO) y activo=true, para
 * que el chat siga andando aunque no se haya corrido la migracion.
 */
function chatbot_config(PDO $pdo): array
{
    $def = ['contexto' => '', 'activo' => true,
            'bot_nombre' => '', 'bot_tono' => '', 'juego_desc' => '', 'reglas_extra' => ''];
    try {
        // SELECT * : la tabla pudo no tener aún las columnas de campos
        // (migracion 28 sin correr) -> se leen con ?? y quedan en ''.
        $row = $pdo->query("SELECT * FROM config_chatbot WHERE id = 1 LIMIT 1")
                   ->fetch(PDO::FETCH_ASSOC);
        if (!$row) { return $def; }
        return [
            'contexto'     => trim((string)($row['contexto'] ?? '')),
            'activo'       => (int)($row['activo'] ?? 1) === 1,
            'bot_nombre'   => trim((string)($row['bot_nombre'] ?? '')),
            'bot_tono'     => trim((string)($row['bot_tono'] ?? '')),
            'juego_desc'   => trim((string)($row['juego_desc'] ?? '')),
            'reglas_extra' => trim((string)($row['reglas_extra'] ?? '')),
        ];
    } catch (Throwable $e) {
        // Sin tabla (migracion no corrida) -> comportamiento de siempre.
        return $def;
    }
}

/**
 * Bloque de contexto con la fecha/hora actual de Argentina, en español y sin
 * depender del locale del server. El modelo lo usa para ubicarse en el tiempo
 * (día de la semana, fin de semana, horarios).
 */
function chatbot_fecha_ar(): string
{
    try {
        $ahora = new DateTime('now', new DateTimeZone('America/Argentina/Buenos_Aires'));
    } catch (Throwable $e) {
        return '';
    }
    $dias  = ['Sunday' => 'domingo', 'Monday' => 'lunes', 'Tuesday' => 'martes',
              'Wednesday' => 'miércoles', 'Thursday' => 'jueves', 'Friday' => 'viernes',
              'Saturday' => 'sábado'];
    $meses = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio',
              'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    $dia    = $dias[$ahora->format('l')] ?? $ahora->format('l');
    $mes    = $meses[(int)$ahora->format('n')] ?? $ahora->format('F');
    $finde  = in_array($ahora->format('l'), ['Saturday', 'Sunday'], true);

    return "FECHA Y HORA ACTUAL (Argentina, zona America/Argentina/Buenos_Aires):\n"
         . "Hoy es " . $dia . " " . $ahora->format('j') . " de " . $mes . " de "
         . $ahora->format('Y') . ", " . $ahora->format('H:i') . " hs"
         . ($finde ? " (es fin de semana)." : ".")
         . "\nUsá esto si te preguntan la fecha/hora o para cosas que dependan del"
         . " día (promos de finde, horarios de atención, etc.). No lo menciones si"
         . " no viene al caso.";
}

/**
 * La conversacion (clave) de este chat, RESUELTA IGUAL que crm_conversacion_id.
 *
 * El usuario si vino en este post; si no, el chat identificado de ESTA sesion
 * (un turno anterior); y recien si nunca se identifico, anon:<sid>.
 *
 * Ese fallback del medio es lo que arregla el apagado del bot. El widget scrapea
 * el nombre del header de la plataforma y a veces postea SIN usuario (recien
 * cargada la pagina, antes de resolverlo). crm_registrar_turno igual mete el
 * turno en el chat CON NOMBRE (crm_conversacion_id sigue la sesion). Si aca
 * cayeramos al anon:<sid>, el bot miraria una fila distinta de la que el CRM
 * apaga (el CRM apaga el chat con nombre), y seguiria respondiendo un chat que
 * el agente apago a proposito. El mismo criterio de los dos lados, o el toggle
 * no apaga nada. Por eso ahora recibe PDO.
 */
function chatbot_clave_conv(PDO $pdo, string $sessionId, string $usuario): string
{
    if ($usuario !== '') { return mb_substr($usuario, 0, 50); }
    $sid = substr($sessionId, 0, 64);
    if ($sid === '') { return ''; }
    try {
        $st = $pdo->prepare(
            "SELECT usuario FROM conversaciones
              WHERE session_id = ? AND usuario IS NOT NULL AND usuario <> ''
              ORDER BY actualizada_en DESC LIMIT 1"
        );
        $st->execute([$sid]);
        $u = $st->fetchColumn();
        if ($u !== false && $u !== null && (string)$u !== '') {
            return mb_substr((string)$u, 0, 50);
        }
    } catch (Throwable $e) {
        // Sin la columna/tabla: caemos al anon, como siempre.
    }
    return 'anon:' . $sid;
}

/**
 * RECONEXION AUTOMATICA de la IA tras una derivacion sin atender.
 *
 * El problema (visto con clientes reales): el bot deriva a un humano, apaga su
 * IA para ese chat, y si el agente no la reactiva, el jugador que vuelve a
 * escribir mas tarde queda hablando con una pared -- solo recibe el mensaje
 * fijo, para siempre.
 *
 * Aca, si la IA esta apagada POR UNA DERIVACION (derivada_en no es NULL) y ya
 * pasaron los minutos configurados, el bot retoma: reactiva ia_activa y borra
 * la marca de derivada, y este mismo turno responde normal.
 *
 * SOLO reconecta derivaciones. Si el operador apago la IA a mano desde el CRM
 * (ia_activa=0 pero derivada_en NULL), se respeta: la apago a proposito.
 *
 * Devuelve true si reconecto. Best-effort: sin la migracion 49 (derivada_en)
 * no puede saber si fue derivacion, asi que no reconecta -- como antes.
 */
function chatbot_reconectar_derivacion(PDO $pdo, string $sessionId, string $usuario): bool
{
    $clave = chatbot_clave_conv($pdo, $sessionId, $usuario);
    if ($clave === '') { return false; }

    $min = function_exists('cfg_crm') ? (int)cfg_crm($pdo, 'ia_reconectar_min') : 30;
    if ($min <= 0) { return false; }   // 0 = reconexion apagada

    try {
        // Se hace en un solo UPDATE condicional (no leer-despues-escribir): dos
        // mensajes del jugador entrando a la vez no reconectan dos veces ni se
        // pisan. Devuelve 1 fila solo si de verdad estaba derivada y ya vencio.
        /* El ancla es ia_silencio_en (migracion 60), NO derivada_en: al
           atender, el CRM BORRA derivada_en para bajar el badge, y con eso la
           condicion de abajo no se cumplia nunca -- el bot quedaba mudo para
           siempre. ia_silencio_en marca cuando se callo solo (porque entro un
           agente) y sobrevive a que se atienda la derivacion.
           Si el operador lo apago A MANO, ia_silencio_en queda NULL y el bot no
           se despierta: apagar con el switch sigue siendo para siempre. */
        $st = $pdo->prepare(
            "UPDATE conversaciones
                SET ia_activa = 1, ia_silencio_en = NULL
              WHERE clave = ?
                AND COALESCE(ia_activa, 1) = 0
                AND ia_silencio_en IS NOT NULL
                AND ia_silencio_en <= NOW() - INTERVAL ? MINUTE"
        );
        $st->execute([$clave, $min]);
        return $st->rowCount() > 0;
    } catch (Throwable $e) {
        // Sin la migracion 49 (derivada_en) no se puede distinguir derivacion
        // de apagado manual: no se reconecta, para no revivir un chat que el
        // operador apago a proposito.
        return false;
    }
}

/**
 * Avisa por Telegram que un jugador DERIVADO volvio a escribir, con lo que
 * escribio. Es lo que el operador pidio para poder atender a tiempo.
 *
 * Con FRENO: un aviso cada ~5 min por chat, no uno por mensaje -- un jugador
 * ansioso escribe diez veces seguidas (se ve en los chats reales) y no son
 * diez avisos. El texto dice en cuantos minutos lo retoma el bot, asi el
 * operador sabe el margen que tiene.
 */
/** Cada cuantos minutos, como MUCHO, se repite el aviso de "ya te contesta un
 *  agente". La primera vez informa; de la segunda en adelante solo molesta. */
const AVISO_AGENTE_MIN = 15;

/**
 * ¿Corresponde mandar el aviso de "en un momento te responde un agente"?
 *
 * Dos frenos, y el segundo importa mas que el primero:
 *
 *   1. Si un AGENTE ya escribio hace poco, NO. Prometerle que "en un momento
 *      te responde un agente" a alguien que acaba de recibir respuesta del
 *      agente no es redundante: lo contradice, y encima le ensucia el hilo al
 *      operador que esta tratando de leerlo.
 *
 *   2. Si no, una vez cada AVISO_AGENTE_MIN minutos.
 *
 * Ante un error de base devuelve TRUE: el aviso de mas es molesto, pero
 * quedarse callado cuando el jugador escribe a un bot apagado es peor -- se
 * queda sin saber si alguien lo esta leyendo.
 */
function chatbot_aviso_agente_toca(PDO $pdo, string $sessionId, string $usuario): bool
{
    if (!function_exists('crm_conversacion_id')) { return true; }
    try {
        $conv = crm_conversacion_id($pdo, $sessionId, $usuario !== '' ? $usuario : null);
        if ($conv <= 0) { return true; }

        /* Lo ultimo que se dijo del lado nuestro, sea agente o bot. Se miran
           los dos en UNA consulta porque la respuesta depende de cual fue:
           si hablo el agente, no se dice nada; si fue el aviso, se respeta el
           intervalo. */
        $st = $pdo->prepare(
            "SELECT rol, texto, creado_en,
                    TIMESTAMPDIFF(MINUTE, creado_en, NOW()) AS hace
               FROM mensajes
              WHERE conversacion_id = ? AND rol IN ('agente', 'bot')
              ORDER BY id DESC LIMIT 1"
        );
        $st->execute([$conv]);
        $ult = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ult) { return true; }          // nunca se dijo nada: que se diga

        if ((string)$ult['rol'] === 'agente') {
            /* El agente esta. No hay nada que prometer. */
            return false;
        }
        /* Fue el bot. Si lo ultimo que dijo NO es este aviso, el chat venia
           conversando normal y recien ahora se apago: corresponde avisar. */
        if (!str_contains((string)$ult['texto'], 'te responde un agente')) {
            return true;
        }
        return (int)$ult['hace'] >= AVISO_AGENTE_MIN;
    } catch (Throwable $e) {
        error_log('chatbot_aviso_agente_toca: ' . $e->getMessage());
        return true;
    }
}

/**
 * Lo que el bot sabe de la APP de este jugador (pedido del dueño,
 * 18/09/2026: "que el chatbot pueda validar si tiene o no tiene la app").
 * Se agrega al bloque IDENTIDAD del logueado. Best-effort: sin la columna o
 * ante un error, no se dice nada y el chat sigue.
 *
 * El estado del bono usa el mismo marcador que notif_app_instalada():
 * movimientos origen='bono_app' con monto=0 (esperando la carga) o monto>0
 * (ya pagado). Con el marcador puesto, el bot tiene la frase exacta que pidio
 * el dueño; sin este dato inventaba, o le ofrecia la descarga a quien ya la
 * tiene.
 */
function chatbot_bloque_estado_app(PDO $pdo, string $usuario): string
{
    try {
        $st = $pdo->prepare("SELECT tiene_app FROM usuarios WHERE username = ? LIMIT 1");
        $st->execute([$usuario]);
        $fila = $st->fetch(PDO::FETCH_ASSOC);
        if ($fila === false) { return ''; }

        $p = "\n- App de Android: " . (!empty($fila['tiene_app'])
                ? 'YA la tiene instalada. NO le ofrezcas descargarla.'
                : 'NO la tiene instalada.');

        $q = $pdo->prepare(
            "SELECT COALESCE(SUM(monto > 0), 0) AS pagado,
                    COALESCE(SUM(monto = 0), 0) AS marcado
               FROM movimientos WHERE usuario = ? AND origen = 'bono_app'"
        );
        $q->execute([$usuario]);
        $b = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int)($b['pagado'] ?? 0) > 0) {
            $p .= ' El bono por instalar la app YA se le acredito: no le prometas otro.';
        } elseif ((int)($b['marcado'] ?? 0) > 0) {
            /* DECIA SOLO "YA ESTA ACTIVO", y el bot lo tradujo a "ya esta
               cargado". Para el jugador "activo" y "acreditado" son lo mismo:
               va a mirar su saldo, no lo va a encontrar y va a volver enojado.
               Nahuel (19/09/2026): *"el bono deberia decir que esta pendiente o
               que ya esta cargado y se le va a acreditar en la proxima carga,
               deberia ser claro con ese tipo de cosas"*. Las dos mitades
               --que esta reservado Y cuando entra-- van juntas siempre. */
            $app = chatbot_bono_app_reservado($pdo, $usuario);
            $cuanto = $app['fichas'] > 0
                ? number_format($app['fichas'], 0, ',', '.') . ' fichas'
                : 'Su bono';
            $p .= ' BONO DE LA APP RESERVADO: ' . $cuanto . ' esperando. NO estan '
                . 'acreditadas y no las va a ver en su saldo. Las cobra con su PROXIMA '
                . 'CARGA, y las dos cosas se dicen JUNTAS: "estan reservadas" y "entran '
                . 'con tu proxima carga". Nunca digas solo "ya esta activo" ni "ya lo '
                . 'tenes": el jugador entiende que la plata esta y no la encuentra.';
            if (!$app['cargo_despues']) {
                $p .= ' Y la carga que lo cobra es una hecha DESPUES de instalar la app: '
                    . 'todavia no hizo ninguna. Si te dice que ya cargo, tiene razon pero '
                    . 'fue antes de instalarla -- no lo trates de equivocado, explicale que '
                    . 'con la proxima le entra solo.';
            }
        }
        return $p;
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * ¿Toca decirle al BLOQUEADO que lo vea un agente? Mismo esquema que
 * chatbot_aviso_agente_toca (y mismo motivo: la respuesta fija repetida en
 * cada mensaje es un robot escupiendo la misma frase quince veces), con dos
 * diferencias: el ancla es el texto del aviso de bloqueo, y si lo ultimo lo
 * dijo un agente tampoco se repite — el agente ya lo esta atendiendo.
 */
function chatbot_bloqueado_aviso_toca(PDO $pdo, string $sessionId, string $usuario): bool
{
    if (!function_exists('crm_conversacion_id')) { return true; }
    try {
        $conv = crm_conversacion_id($pdo, $sessionId, $usuario !== '' ? $usuario : null);
        if ($conv <= 0) { return true; }
        $st = $pdo->prepare(
            "SELECT rol, texto, TIMESTAMPDIFF(MINUTE, creado_en, NOW()) AS hace
               FROM mensajes
              WHERE conversacion_id = ? AND rol IN ('agente', 'bot')
              ORDER BY id DESC LIMIT 1"
        );
        $st->execute([$conv]);
        $ult = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ult) { return true; }
        if ((string)$ult['rol'] === 'agente') { return false; }
        if (!str_contains((string)$ult['texto'], 'lo tiene que revisar un agente')) {
            return true;
        }
        return (int)$ult['hace'] >= AVISO_AGENTE_MIN;
    } catch (Throwable $e) {
        error_log('chatbot_bloqueado_aviso_toca: ' . $e->getMessage());
        return true;
    }
}

function chatbot_avisar_derivada_escribio(PDO $pdo, string $sessionId, string $usuario, string $texto): void
{
    if (!function_exists('tg_evento')) { return; }
    if (vin_avisos_mudos($pdo, $usuario)) { return; }
    $clave = chatbot_clave_conv($pdo, $sessionId, $usuario);
    if ($clave === '') { return; }

    // Solo si fue una DERIVACION del bot (derivada_en), no un apagado manual
    // del operador: si lo apago a mano, probablemente ya lo esta atendiendo y
    // el aviso seria ruido. Sin la migracion 49 no se puede distinguir -> se
    // avisa igual (perder el aviso es peor que uno de mas).
    try {
        $st = $pdo->prepare("SELECT derivada_en FROM conversaciones WHERE clave = ? LIMIT 1");
        $st->execute([$clave]);
        $der = $st->fetchColumn();
        if ($der === false || $der === null) { return; }
    } catch (Throwable $e) { /* sin columna: se avisa igual */ }

    $min   = function_exists('cfg_crm') ? (int)cfg_crm($pdo, 'ia_reconectar_min') : 30;
    $quien = $usuario !== '' ? $usuario : 'un jugador sin identificar';
    $reco  = $min > 0
        ? 'El bot lo retoma solo si nadie lo atiende en ' . $min . ' min.'
        : 'El bot NO lo retoma solo: hay que atenderlo desde el CRM.';

    /* FRENO de 5 min por chat, a mano y no con el dedupe de tg_evento. El
       dedupe interno se destraba cuando cambia el CONTENIDO, y este aviso
       lleva lo que escribio el jugador -- que cambia en cada mensaje --, asi
       que sin este chequeo previo avisaria por cada linea. Aca se mira solo el
       TIEMPO del ultimo aviso de este chat: el primero pasa, los que siguen en
       los proximos 5 min no. */
    $claveAviso = 'derivada_msg:' . $clave;
    try {
        $st = $pdo->prepare(
            "SELECT 1 FROM tg_avisos WHERE clave = ? AND ultimo_en > NOW() - INTERVAL 5 MINUTE LIMIT 1"
        );
        $st->execute([$claveAviso]);
        if ($st->fetchColumn()) { return; }   // ya avise hace poco por este chat
    } catch (Throwable $e) {
        // Sin la tabla tg_avisos (migracion 50) no hay freno posible: se avisa
        // igual, que es el lado seguro (perder el aviso es peor que repetirlo).
    }

    tg_evento($pdo, 'derivacion', '💬 Un jugador derivado escribió', [
        'Jugador'   => $quien,
        'Escribió'  => mb_substr(trim($texto), 0, 300),
        'Nota'      => $reco,
        'Qué hacer' => 'CRM → Conversaciones, para responderle.',
    ], $claveAviso);
}

/**
 * ¿La IA está activa para ESTE chat? (conversaciones.ia_activa, migracion 27).
 * La conversacion se identifica igual que en el resto del CRM: por el usuario
 * si se conoce (clave = usuario), o por el session_id (clave = anon:<sid>).
 * true por defecto: si no hay fila todavia (chat nuevo) o falta la columna
 * (migracion no corrida), se comporta como siempre.
 */
function chatbot_ia_del_chat(PDO $pdo, string $sessionId, string $usuario): bool
{
    try {
        // La MISMA clave que crm_conversacion_id: si no, el bot leeria el estado
        // de una fila y el CRM apagaria otra (ver chatbot_clave_conv).
        $clave = chatbot_clave_conv($pdo, $sessionId, $usuario);
        if ($clave === '') { return true; }
        $st = $pdo->prepare("SELECT ia_activa FROM conversaciones WHERE clave = ? LIMIT 1");
        $st->execute([$clave]);
        $v = $st->fetchColumn();
        if ($v === false) { return true; }   // sin conversacion aun -> IA activa
        return (int)$v === 1;
    } catch (Throwable $e) {
        return true;   // sin columna (migracion no corrida) -> como siempre
    }
}

/**
 * Deriva la conversacion a una persona: la marca en el CRM y avisa por Telegram.
 *
 * Las tres cosas que hace, y por que cada una:
 *
 *  1. apaga la IA de ESTE chat (ia_activa = 0). Es la mas importante y la mas
 *     facil de olvidar: sin esto el bot le sigue contestando al jugador por
 *     encima del agente, los dos escriben a la vez y el jugador ve dos voces
 *     distintas. Derivar significa "yo me corro".
 *  2. deja la marca de derivada (migracion 49) + estado 'pendiente', que es lo
 *     que el CRM destaca y cuenta en el badge del rail.
 *  3. avisa por Telegram, si esta configurado.
 *
 * NUNCA tira: si la base o Telegram fallan, el jugador igual tiene que recibir
 * su "ya se lo paso". Un error tecnico aca no puede convertirse en un mensaje
 * de error en la cara del jugador que ya venia con un problema.
 */
function chatbot_derivar(PDO $pdo, string $usuario, string $sid, string $motivo): array
{
    $clave = chatbot_clave_conv($pdo, $sid, $usuario);
    if ($clave === '') {
        // Sin conversacion no hay a quien derivar ni donde marcarlo. Igual se
        // devuelve ok: que el modelo le diga que lo pasa, y el chat queda en el
        // CRM como cualquier otro.
        return ['ok' => true, 'aviso' => false];
    }

    $motivo = trim($motivo);
    if (mb_strlen($motivo) > 255) { $motivo = mb_substr($motivo, 0, 255); }

    $marcada = false;
    try {
        // Se derivan las dos cosas en un solo UPDATE. `derivada_en` solo se pisa
        // si estaba NULL (COALESCE): si el jugador insiste y el bot deriva dos
        // veces, la hora que le importa al agente es la de la PRIMERA vez que
        // se pidio ayuda, no la ultima.
        $st = $pdo->prepare(
            "UPDATE conversaciones
                SET ia_activa = 0,
                    estado = 'pendiente',
                    derivada_en = COALESCE(derivada_en, NOW()),
                    derivada_motivo = ?
              WHERE clave = ?"
        );
        $st->execute([$motivo !== '' ? $motivo : null, $clave]);
        $marcada = $st->rowCount() > 0;
    } catch (Throwable $e) {
        // Falta la migracion 49: se apaga la IA igual, que es lo critico.
        error_log('chatbot_derivar: ' . $e->getMessage());
        try {
            $pdo->prepare("UPDATE conversaciones SET ia_activa = 0, estado = 'pendiente' WHERE clave = ?")
                ->execute([$clave]);
            $marcada = true;
        } catch (Throwable $e2) {
            error_log('chatbot_derivar (respaldo): ' . $e2->getMessage());
        }
    }

    $aviso = false;
    try {
        if (function_exists('tg_avisar')) {
            // htmlspecialchars obligatorio: el motivo lo escribe el modelo y el
            // nombre lo eligio el jugador. Un "<" suelto y Telegram rechaza el
            // mensaje entero con 400 (parse_mode=HTML). Ver telegram_lib.php.
            $esc  = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
            $quien = $usuario !== '' ? '@' . $esc($usuario) : 'Jugador sin identificar';
            $txt  = "🔔 <b>El bot pidió ayuda</b>\n"
                  . $quien . "\n"
                  . ($motivo !== '' ? "\n" . $esc($motivo) . "\n" : '')
                  . "\nAbrilo en el CRM → Conversaciones (Pendientes).";
            $aviso = tg_avisar($txt, $pdo);
        }
    } catch (Throwable $e) {
        error_log('chatbot_derivar/telegram: ' . $e->getMessage());
    }

    // Lo que ve el MODELO. Se le dice que ya esta hecho para que no lo intente
    // de nuevo ni le prometa al jugador un tiempo de respuesta.
    return ['ok' => true, 'derivada' => $marcada, 'aviso_enviado' => $aviso,
            'mensaje' => 'Listo, la conversacion quedo marcada para un agente. '
                       . 'Decile que ya se la pasaste, sin prometer cuanto va a tardar.'];
}

// ===========================================================================
//  NUCLEO (testeable: no toca red ni DB por si mismo, recibe closures)
// ===========================================================================

/**
 * Corre la conversacion resolviendo las herramientas que pida el modelo.
 * $llamarModelo(array $mensajes): array  -> ['http'=>int,'data'=>array,'raw'=>string]
 * $ejecutarTool(string $nombre, array $args): array
 * Devuelve el texto final. Lanza excepcion con mensaje util si Cohere falla.
 */
/**
 * Deja el resultado de una herramienta como lo quiere Cohere.
 *
 * Cohere v2 convierte cada tool result en un DOCUMENTO, y en un documento el
 * campo `id` tiene que ser un string. Si una herramienta devuelve
 * ['id' => 123] (un autoincrement, por ejemplo), la API contesta
 *     "a tool result outputs id field must be a string"
 * y el chat se cae entero, aunque la accion en la base haya salido perfecta.
 *
 * Se arregla aca y no en cada herramienta: cualquier tool que devuelva un id
 * numerico -hoy o el año que viene- pasa por este colador.
 */
function tool_salida_limpia($v, int $prof = 0)
{
    if (!is_array($v) || $prof > 5) {
        return $v;
    }
    $limpio = [];
    foreach ($v as $k => $item) {
        if ($k === 'id' && (is_int($item) || is_float($item))) {
            $item = (string)$item;
        } elseif (is_array($item)) {
            $item = tool_salida_limpia($item, $prof + 1);
        }
        $limpio[$k] = $item;
    }
    return $limpio;
}

function procesar_chat(array $mensajes, callable $llamarModelo, callable $ejecutarTool, int $maxRondas): string
{
    for ($ronda = 0; $ronda < $maxRondas; $ronda++) {
        $r = $llamarModelo($mensajes);
        if (($r['http'] ?? 0) !== 200) {
            $data = $r['data'] ?? [];
            // Formato OpenAI: {"error":{"message":"..."}}. Se deja el de
            // Cohere ({"message":"..."}) de respaldo por si alguna vez se
            // vuelve a apuntar a otra API.
            $detalle = $data['error']['message']
                    ?? (is_string($data['message'] ?? null) ? $data['message'] : null)
                    ?? ('HTTP ' . ($r['http'] ?? '?'));
            throw new RuntimeException('IA: ' . $detalle);
        }
        // OpenAI-compatible: el turno viene en choices[0].message (Cohere lo
        // ponia directo en message).
        $msg = $r['data']['choices'][0]['message'] ?? [];
        $toolCalls = $msg['tool_calls'] ?? [];

        if (!$toolCalls) {
            return ia_texto($msg);
        }

        // Eco del turno del asistente: hay que devolverle sus tool_calls tal
        // cual, o el modelo no sabe a que pedido corresponde cada resultado.
        // `content` va aunque sea null: algunos modelos rechazan el mensaje
        // si falta la clave.
        // La API pide devolver el mensaje del asistente tal como llegó antes
        // de enviar los resultados de las funciones. Preservamos los campos
        // adicionales del protocolo (además de content y tool_calls).
        $mensajes[] = array_merge($msg, ['role' => 'assistant']);

        // Ejecutar cada herramienta y devolver el resultado
        foreach ($toolCalls as $tc) {
            $nombre = $tc['function']['name'] ?? '';
            $args   = json_decode($tc['function']['arguments'] ?? '{}', true);
            if (!is_array($args)) { $args = []; }
            $salida = $ejecutarTool($nombre, $args);
            $mensajes[] = [
                'role'         => 'tool',
                'tool_call_id' => (string)($tc['id'] ?? ''),
                'content'      => json_encode(tool_salida_limpia($salida), JSON_UNESCAPED_UNICODE),
            ];
        }
    }
    // Demasiadas vueltas sin respuesta final
    return 'Estoy teniendo un problema para completar tu pedido. ¿Podés repetirlo?';
}

/**
 * El texto de la respuesta del modelo.
 *
 * Se contemplan las DOS formas a proposito: en la API compatible con OpenAI
 * `content` es un string, pero los modelos con vision (qwen-vl-*) a veces lo
 * devuelven como array de bloques [{type:"text", text:"..."}] -- que era
 * ademas el formato de Cohere. Aceptar las dos evita que un cambio de modelo
 * desde config deje al chat mudo.
 */
function ia_texto(array $msg): string
{
    $c = $msg['content'] ?? '';
    $texto = '';
    if (is_string($c)) {
        $texto = $c;
    } elseif (is_array($c)) {
        foreach ($c as $b) {
            if (is_string($b)) {
                $texto .= $b;
            } elseif (is_array($b) && isset($b['text'])) {
                $texto .= (string)$b['text'];
            }
        }
    }
    return trim($texto) !== '' ? trim($texto) : 'No pude generar una respuesta, intenta de nuevo.';
}

/**
 * Despacha la herramienta pedida.
 *
 * $usuarioVerificado sale del JWT que valido el server, NO de la charla. Las
 * herramientas que mueven plata usan ese y solo ese: lo que el modelo pasa en
 * $args viene, en ultima instancia, de lo que el jugador escribio.
 */
function ejecutar_tool(PDO $pdo, string $nombre, array $args, string $usuarioSesion = '', bool $sesionVerificada = false, string $sid = ''): array
{
    if (function_exists('gp_trace')) { gp_trace("señal: tool=$nombre usuario_sesion='$usuarioSesion' verif=" . (int)$sesionVerificada . " args=" . json_encode($args, JSON_UNESCAPED_UNICODE)); }  // TRACE TEMPORAL

    /* Derivar a un humano. Marca la conversacion en el CRM y le avisa al
       agente por Telegram.

       El orden importa: PRIMERO se marca en la base y DESPUES se avisa. Si
       fuera al reves y el marcado fallara, el agente recibiria un Telegram
       apuntando a una conversacion que en el CRM no aparece como pendiente --
       la buscaria y no la encontraria. Asi, en el peor caso queda marcada sin
       aviso, que es visible igual al abrir el CRM. */
    if ($nombre === 'pasar_a_agente') {
        $esperaMin = 0;
        $motivo = trim((string)($args['motivo'] ?? ''));
        $quien  = $usuarioSesion !== '' ? $usuarioSesion : 'un visitante sin cuenta';

        $marcada = false;
        try {
            if (function_exists('crm_conversacion_id') && $sid !== '') {
                $convId = crm_conversacion_id($pdo, $sid, $usuarioSesion !== '' ? $usuarioSesion : null);
                if ($convId) {
                    /* DERIVAR YA NO APAGA LA IA. Se avisa al agente y se marca
                       la conversacion, pero el bot SIGUE ATENDIENDO: puede
                       resolverle una carga, pasarle el alias o contestarle el
                       saldo mientras el agente llega.
                       Antes se apagaba aca, y el resultado era un jugador
                       hablandole a una pared: en el chat de holaJorge443 (12/9)
                       pidio retirar ~20 veces entre las 04:25 y las 06:45 y
                       siempre recibio la misma frase enlatada. El bot se calla
                       cuando el agente ESCRIBE DE VERDAD (crm.php, accion
                       'responder'), que es cuando hay alguien del otro lado.
                       EL QUE INSISTE VUELVE A SONAR. Antes esto era
                       "WHERE derivada_en IS NULL": una sola marca y un solo
                       aviso por derivacion. El 13/9/2026 un jugador pidio
                       hablar con alguien cuatro veces en 31 minutos y salio un
                       unico Telegram, el primero; se paso por alto y quedo
                       esperando con la plata ya transferida. Ahora se reavisa
                       cada DERIVACION_REAVISO_MIN.
                       `derivada_en` NO se pisa en el reaviso: es desde cuando
                       espera, y es lo que el operador mira para priorizar.
                       `derivada_aviso_en` (migracion 61) lleva la cuenta de los
                       pings, que es otra cosa. */
                    $reavisoMin = DERIVACION_REAVISO_MIN;
                    try {
                        $upd = $pdo->prepare(
                            "UPDATE conversaciones
                                SET derivada_en = COALESCE(derivada_en, NOW()),
                                    derivada_motivo = ?,
                                    derivada_aviso_en = NOW()
                              WHERE id = ?
                                AND (derivada_aviso_en IS NULL
                                     OR derivada_aviso_en <= NOW() - INTERVAL ? MINUTE)"
                        );
                        $upd->execute([mb_substr($motivo, 0, 255), $convId, $reavisoMin]);
                        $marcada = $upd->rowCount() > 0;
                        // Desde cuando espera, para que el aviso lo diga.
                        $q = $pdo->prepare(
                            "SELECT TIMESTAMPDIFF(MINUTE, derivada_en, NOW()) FROM conversaciones WHERE id = ?"
                        );
                        $q->execute([$convId]);
                        $esperaMin = (int)$q->fetchColumn();
                    } catch (Throwable $e) {
                        /* Sin la migracion 61 no existe derivada_aviso_en: se
                           cae al comportamiento viejo (un aviso por derivacion),
                           que es peor pero sigue avisando. */
                        $upd = $pdo->prepare(
                            "UPDATE conversaciones
                                SET derivada_en = NOW(), derivada_motivo = ?
                              WHERE id = ? AND derivada_en IS NULL"
                        );
                        $upd->execute([mb_substr($motivo, 0, 255), $convId]);
                        $marcada = $upd->rowCount() > 0;
                    }
                }
            }
        } catch (Throwable $e) {
            // Sin la migracion 49 las columnas no existen. La derivacion sigue
            // siendo util: el agente ve el chat igual, solo que sin destacar.
            error_log('pasar_a_agente: no pude marcar la conversacion: ' . $e->getMessage());
        }

        if ($marcada && function_exists('tg_evento')) {
            // La nota dice en cuanto lo retoma el bot: el operador lo sabe, pero
            // desde el PRIMER aviso -- que es el que se ve siempre -- para saber
            // el margen que tiene antes de que la IA vuelva sola.
            $recoMin = function_exists('cfg_crm') ? (int)cfg_crm($pdo, 'ia_reconectar_min') : 30;
            $titulo = $esperaMin >= DERIVACION_REAVISO_MIN
                ? '⏰ INSISTE: sigue esperando un agente'
                : '🙋 Te derivaron una conversación';
            $nota = ($esperaMin >= DERIVACION_REAVISO_MIN
                        ? 'Espera hace ' . $esperaMin . ' min y volvio a pedirlo. '
                        : '')
                  . 'El bot le sigue atendiendo lo que pueda y se calla apenas le escribas.'
                  . ($recoMin > 0
                        ? ' Si despues no volves a escribir en ' . $recoMin . ' min, lo retoma solo.'
                        : ' Una vez que le escribas, no lo retoma solo: el chat queda tuyo.');
            /* Un bloqueado que pide un agente tampoco suena el Telegram: la
               conversación queda marcada en el CRM igual (eso pasa arriba y no
               se toca), pero no se interrumpe a nadie. Ver
               chatbot_avisos_mudos(). */
            if (!vin_avisos_mudos($pdo, $usuarioSesion)) {
                tg_evento($pdo, 'derivacion', $titulo, [
                    'Jugador' => $quien,
                    'Motivo'  => $motivo !== '' ? $motivo : '(no lo dijo)',
                    'Nota'    => $nota,
                ]);
            }
        }

        /* Al modelo se le confirma SIEMPRE, aunque el marcado haya fallado: lo
           que tiene que hacer despues es lo mismo (avisarle al jugador y no
           seguir intentando resolverlo solo), y decirle que fallo lo empujaria
           a improvisar otra cosa. */
        return ['ok' => true, 'derivada' => true,
                'mensaje' => 'Listo, un agente lo va a ver: deciselo al jugador. ESE tema no lo '
                           . 'sigas vos. Pero NO te vayas: si te pide otra cosa que si podes '
                           . 'resolver (una carga, el alias, el saldo, leerle un comprobante), '
                           . 'atendelo igual mientras el agente llega.'];
    }

    if ($nombre === 'cargar_al_juego') {
        if ($usuarioSesion === '') {
            return ['ok' => false, 'codigo' => 'sin_sesion',
                    'error' => 'Para cargar fichas al juego tenés que iniciar sesión primero.'];
        }
        if (fichas_exige_token() && !$sesionVerificada) {
            return ['ok' => false, 'codigo' => 'sin_sesion',
                    'error' => 'Necesito que inicies sesión en la página para poder cargarte fichas.'];
        }
        $r = fichas_pedir_carga($pdo, $usuarioSesion, (int)($args['cantidad'] ?? 0), 'chatbot');
        if (function_exists('gp_trace')) { gp_trace("carga: resultado -> " . json_encode($r, JSON_UNESCAPED_UNICODE)); }  // TRACE TEMPORAL
        return $r;
    }

    if ($nombre === 'consultar_saldo') {
        return fichas_consultar($pdo, $usuarioSesion);
    }

    if ($nombre === 'consultar_link_referido') {
        // La sesion manda, como en todas: el link es de QUIEN ESTA HABLANDO.
        $u = $usuarioSesion !== '' ? $usuarioSesion : trim((string)($args['usuario'] ?? ''));
        if ($u === '') {
            return ['ok' => false, 'codigo' => 'falta_usuario',
                    'error' => 'Falta el nombre de usuario del juego. Pedilo.'];
        }
        if (!function_exists('ref_codigo_de') || !function_exists('cfg_crm_activo')) {
            return ['ok' => false, 'error' => 'El plan de referidos no esta disponible.'];
        }
        if (!cfg_crm_activo($pdo, 'ref_activo')) {
            return ['ok' => false, 'codigo' => 'plan_apagado', 'error' =>
                'El plan de referidos no esta activo por ahora. Decile que hoy no hay '
                . 'plan de invitaciones, sin prometer que va a volver.'];
        }
        /* Solo clientes REALES: generarle codigo a un nombre que no existe
           llena la tabla de basura y, peor, un premio que apunta a nadie. */
        $st = $pdo->prepare("SELECT 1 FROM usuarios WHERE username = ? LIMIT 1");
        $st->execute([$u]);
        if (!$st->fetchColumn()) {
            return ['ok' => false, 'codigo' => 'sin_usuario',
                    'error' => 'Ese usuario no existe. Pedile el nombre exacto con el que juega.'];
        }
        $cod = ref_codigo_de($pdo, $u);
        if ($cod === '') {
            return ['ok' => false, 'error' => 'No pude generar el link. Que lo pida de nuevo en un rato.'];
        }
        $monto = (int)round((float)cfg_crm($pdo, 'ref_bono_monto'));
        return ['ok' => true,
                'link' => ref_link($cod),
                'bono_por_amigo' => $monto,
                'mensaje' => 'Pasale ESTE link tal cual, en su propia linea. Gana '
                    . $monto . ' en bonos por cada amigo que se registre con el link '
                    . 'y haga su primera carga.'];
    }

    if ($nombre === 'retirar_del_juego') {
        if ($usuarioSesion === '') {
            return ['ok' => false, 'codigo' => 'sin_sesion',
                    'error' => 'Para retirar tenés que iniciar sesión primero.'];
        }
        if (fichas_exige_token() && !$sesionVerificada) {
            return ['ok' => false, 'codigo' => 'sin_sesion',
                    'error' => 'Necesito que inicies sesión en la página para registrar el retiro.'];
        }
        $todo = !empty($args['todo']);
        $r = fichas_pedir_retiro($pdo, $usuarioSesion, (int)($args['cantidad'] ?? 0), 'chatbot',
                                 $todo, trim((string)($args['cbu_o_alias'] ?? '')));

        /* SALDO VIEJO -> LO MIRA UNA PERSONA, Y ESO NO SE LE DELEGA AL MODELO.
           `saldo_incierto` significa que el espejo no está lo bastante fresco
           como para desmentir al jugador. La regla del prompt le dice al bot
           cómo contestarlo, pero DERIVAR no puede depender de que la obedezca:
           el que queda esperando es alguien que dice tener plata y no puede
           sacarla, que es exactamente el caso en el que nadie quiere que el
           bot improvise.
           Se llama a la misma herramienta de siempre en vez de repetir acá su
           lógica (marcar la conversación, avisar por Telegram, no reavisar de
           más): una derivación que no avisa igual que las otras es una
           derivación que nadie ve. */
        if (($r['codigo'] ?? '') === 'saldo_incierto') {
            try {
                ejecutar_tool($pdo, 'pasar_a_agente',
                              ['motivo' => 'Pidió retirar ' . (int)($args['cantidad'] ?? 0)
                                         . ' y el saldo que tenemos espejado está viejo'],
                              $usuarioSesion, $sesionVerificada, $sid);
            } catch (Throwable $e) {
                error_log('retirar_del_juego/saldo_incierto: no pude derivar: ' . $e->getMessage());
            }
        }
        return $r;
    }
    if ($nombre === 'identificar_usuario') {
        $u = trim((string)($args['usuario'] ?? ''));
        if ($u === '') { return ['ok' => false, 'error' => '¿Cuál es tu usuario del juego?']; }
        /* TIENE QUE PARECER UN USUARIO. Esto no validaba nada, y el modelo le
           pasaba lo que el jugador hubiera escrito: en produccion quedo una
           conversacion cuya clave es "No tengo cuenta, quiero crear una" (la
           frase entera del jugador, 7/9/2026). No es cosmetico -- la clave de
           la conversacion ES el usuario (migracion 08), asi que esa persona
           quedo en un chat fantasma, separada del suyo, y toda recarga o
           consulta que hiciera despues apuntaba a un usuario inexistente.
           Un usuario del juego es una sola palabra. Si no lo parece, no se
           registra nada y se le vuelve a preguntar. */
        if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $u)) {
            return ['ok' => false, 'codigo' => 'usuario_invalido',
                    'error' => '¿Cuál es tu usuario del juego? '
                             . 'Es una sola palabra, sin espacios.'];
        }
        $st = $pdo->prepare("SELECT tiene_app FROM usuarios WHERE username = ? LIMIT 1");
        $st->execute([$u]);
        $fila = $st->fetch(PDO::FETCH_ASSOC);
        /* tiene_app viaja con la identificacion (pedido del dueño, 18/09/2026):
           sin este dato el bot le ofrecia descargar la app a quien ya la tiene,
           o hablaba del bono sin saber si aplica.

           Y VIAJA CON LA INSTRUCCION, no solo con el booleano. El bloque de
           IDENTIDAD --que si trae las reglas de que decir-- solo se arma para
           el jugador que el widget ya identifico; el que llega anonimo y se
           identifica ACA recibia un `tiene_app: true` pelado y ninguna regla
           sobre que hacer con el. Un dato sin instruccion lo completa el modelo
           como puede, y de ahi salen las respuestas raras sobre la app y el
           bono. Se reusa la MISMA funcion que el bloque de identidad para que
           las dos puertas digan lo mismo. */
        $guia = $fila !== false ? trim(chatbot_bloque_estado_app($pdo, $u), " \n-") : '';
        return ['ok' => true, 'usuario' => $u, 'existe' => $fila !== false,
                'tiene_app' => $fila !== false && !empty($fila['tiene_app']),
                'que_decir'  => $guia];
    }
    if ($nombre === 'crear_cuenta') {
        // Ya tiene sesion: no hay nada que crear. Sin esto, un jugador logueado
        // que escribe "quiero otra cuenta" se lleva un alta que nadie pidio.
        if ($usuarioSesion !== '') {
            return ['ok' => false, 'codigo' => 'ya_logueado',
                    'error' => 'Ya tenes una cuenta y estas usando esa sesion.'];
        }

        // Alta apagada desde el CRM. Se chequea ACA y no solo en la landing:
        // son dos puertas al mismo lugar y el interruptor tiene que cerrar
        // las dos, si no el agente apaga el registro y el chat sigue creando.
        if (!cfg_crm_activo($pdo, 'registro_activo')) {
            // El bot promete "un agente lo va a ayudar": que sea verdad. Sin
            // este aviso, el jugador esperaba a alguien que nunca se entero.
            // Best-effort y con clave de dedupe: un aviso, no uno por reintento.
            try {
                require_once __DIR__ . '/telegram_lib.php';
                if (function_exists('tg_evento')) {
                    tg_evento($pdo, 'salud', '✋ Piden cuenta con el registro cerrado', [
                        'Qué pasó'  => 'Un jugador pidió una cuenta por el chat y el registro está apagado.',
                        'Qué hacer' => 'Atenderlo por el CRM, o prender "Alta de cuentas nuevas" en Configuración.',
                    ], 'registro_cerrado_chat');
                }
            } catch (Throwable $e) {
                error_log('telegram registro_cerrado: ' . $e->getMessage());
            }
            return ['ok' => false, 'codigo' => 'registro_cerrado',
                    'error' => 'Por ahora no se estan creando cuentas nuevas. '
                             . 'Decile que un agente lo va a ayudar.'];
        }

        $u = trim((string)($args['usuario'] ?? ''));
        if ($u === '') {
            return ['ok' => false, 'codigo' => 'falta_usuario',
                    'error' => 'Falta el nombre de usuario que quiere.'];
        }

        // DEFENSA DURA contra el nombre inventado. El jugador dice "haceme una
        // cuenta" sin dar nombre, y el modelo -- en vez de preguntar -- inventa
        // uno generico ("nuevojugador123", "jugador123") y lo crea. Visto en
        // produccion (12/9). El prompt le pide preguntar, pero Qwen lo saltea.
        // Aca se rechazan esos placeholders: la cuenta NO se crea, y se le
        // ordena al modelo pedir el nombre de verdad. Un jugador que quisiera
        // llamarse asi es rarisimo y puede elegir otro; el dano de crear cuentas
        // con nombres que la persona no eligio es peor.
        /* EL NOMBRE TIENE QUE HABERLO DICHO EL JUGADOR. La lista de
           placeholders de abajo atrapa los genéricos ("jugador123") pero no
           los plausibles, y el 05/10/2026 se vio justo eso en producción: a
           "no tengo cuenta, quiero crear una" el bot contestó "dale, ya te la
           estoy creando" y creó `holaJuanperez584`. Nadie pidió ese nombre.

           Acá no se adivina si parece inventado: se mira si está en lo que el
           jugador escribió. El historial llega en el mismo request. */
        /* ¿ES UN NOMBRE O ES UNA FRASE? Va ANTES de mirar el historial, porque
           el mensaje entero del jugador SÍ está en el historial: fue la salida
           que encontró el modelo cuando se le exigió que el nombre viniera de
           él (`holaNotengocuentaquierocrearuna548`, visto en producción). Las
           dos preguntas juntas son la defensa; cada una sola tiene su hueco. */
        if (function_exists('alta_nombre_parece_frase') && alta_nombre_parece_frase($u)) {
            return ['ok' => false, 'codigo' => 'nombre_no_pedido',
                    'error' => '¿Qué nombre de usuario querés para tu cuenta? Una sola palabra.'];
        }

        $histTool = $GLOBALS['CB_HISTORIAL'] ?? [];
        if (function_exists('alta_nombre_lo_dijo_el_jugador')
            && !alta_nombre_lo_dijo_el_jugador($u, is_array($histTool) ? $histTool : [])) {
            return ['ok' => false, 'codigo' => 'nombre_no_pedido',
                    'error' => '¿Qué nombre de usuario querés para tu cuenta?'];
        }

        if (function_exists('alta_nombre_es_placeholder') && alta_nombre_es_placeholder($u)) {
            // `error` player-safe: el modelo lo suele mostrar tal cual, y en este
            // caso lo correcto ES preguntarle el nombre. La cuenta NO se creo
            // (ok:false); con este texto el modelo relaya la pregunta y no
            // inventa. NADA de instrucciones internas ni nombres de herramientas.
            return ['ok' => false, 'codigo' => 'nombre_inventado',
                    'error' => '¿Qué nombre de usuario querés para tu cuenta?'];
        }

        /* ¿ESTE CHAT YA TIENE UN ALTA EN CURSO? Va ANTES de generar el nombre,
           y es lo unico que evita cuentas duplicadas.

           Cuando el chat mandaba el nombre crudo, el modelo llamando dos veces
           a la herramienta chocaba contra el 409 ("ese usuario ya existe") y no
           pasaba nada. Ahora cada llamada genera un nombre NUEVO y unico por
           construccion, asi que nada choca: dos llamadas serian dos cuentas.
           O sea que esta guarda no es un extra, es lo que sostiene al resto.

           Y se pregunta por el SID del chat, no por el usuario: preguntar por
           el nombre no serviria justamente porque cada vuelta trae uno
           distinto. Se acota a 30 minutos para que un alta trabada no lo deje
           sin poder pedir cuenta para siempre.

           `entrega_sid` es de la migracion 35; sin ella la consulta explota y
           se sigue por el camino de siempre, que termina en el 409 de abajo. */
        // Normalizado EXACTAMENTE como lo guarda alta_encolar (trim + 64), si no
        // la comparacion falla justo con los sid largos y la guarda no guarda
        // nada. Los de hoy son UUID de 36, pero eso es una casualidad del
        // widget, no una garantia.
        $sidAlta = mb_substr(trim($sid), 0, 64);
        if ($sidAlta !== '') {
            try {
                /* TAMBIEN LAS 'ok' (16/09/2026). La guarda cubria solo
                   pendiente/procesando, y con el fast-path un alta queda 'ok'
                   en segundos: el modelo re-llamando ("no me llego nada", o
                   un segundo pedido en el mismo chat) caia mas abajo,
                   generaba OTRO nombre -- unico por construccion, asi que
                   nada choca -- y creaba una SEGUNDA cuenta. Las 'error'
                   siguen afuera a proposito: ahi no se creo nada y el
                   reintento es legitimo. */
                $qs = $pdo->prepare(
                    "SELECT id, usuario, estado FROM altas
                      WHERE entrega_sid = ?
                        AND estado IN ('pendiente', 'procesando', 'ok')
                        AND pedido_en > (NOW() - INTERVAL 30 MINUTE)
                      ORDER BY id DESC LIMIT 1"
                );
                $qs->execute([$sidAlta]);
                $prev = $qs->fetch();
                if ($prev && (string)$prev['estado'] === 'ok') {
                    return ['ok' => true, 'usuario' => (string)$prev['usuario'],
                            'id' => (int)$prev['id'], 'estado' => 'ok',
                            'mensaje' => 'La cuenta de este chat YA se creo (usuario '
                                       . (string)$prev['usuario'] . '). NO crees otra ni '
                                       . 'pidas otro nombre: los datos le aparecen solos '
                                       . 'en la pantalla.'];
                }
                if ($prev) {
                    return ['ok' => true, 'usuario' => (string)$prev['usuario'],
                            'id' => (int)$prev['id'], 'estado' => 'en_curso',
                            'mensaje' => 'Ya hay una cuenta creandose en este mismo chat. '
                                       . 'NO pidas otro nombre ni la vuelvas a crear: '
                                       . 'decile que ya esta en camino.'];
                }
            } catch (Throwable $e) {
                error_log('chatbot crear_cuenta (alta en curso): ' . $e->getMessage());
            }
        }

        /* TOPE DE CUENTAS POR PERSONA (por IP; default 2, ver altas_lib).
           Va despues de la guarda por sid: preguntar por un alta que este
           chat ya tiene en curso no es pedir otra cuenta. Distinto del freno
           por hora de abajo (que en el chat sigue apagado a proposito): esto
           no es "espera un rato", es una regla del negocio — dos cuentas por
           persona y listo. El CRM no pasa por aca: un agente puede crear la
           excepcion a mano si corresponde. */
        $ip = alta_ip();
        if (alta_tope_cuentas_superado($pdo, $ip) !== null) {
            // `error` player-safe, como los otros: el modelo lo relaya tal
            // cual. Sin nombres de columnas ni "IP" — decirle al que abusa
            // como lo detectamos es regalarle la vuelta.
            return ['ok' => false, 'codigo' => 'tope_cuentas',
                    'error' => 'Ya tenés el máximo de cuentas permitido, así que no se puede '
                             . 'crear otra. Entrá con la que ya tenés; si no te acordás el '
                             . 'usuario o la clave, decime y te ayudo con eso.'];
        }

        /* EL CELULAR DE UN BLOQUEADO NO ABRE CUENTAS NUEVAS. Es la pieza que
           corta la cadena (vin_bloqueado_por_senal existia desde la migracion
           69 pero NADIE la llamaba): bloquear las cuentas de hoy no sirve si
           la persona se crea la siguiente en dos minutos desde el mismo
           aparato — que es exactamente lo que venia pasando. El device_id
           llega con el turno (ver $GLOBALS arriba); sin el, la señal no
           existe y el alta sigue — el freno nunca puede alcanzar a un
           navegador limpio de un jugador nuevo. */
        $devAlta = (string)($GLOBALS['CB_DEVICE_ID'] ?? '');
        /* TOPE POR DISPOSITIVO (18/09/2026): dos cuentas por instalacion y la
           siguiente se rechaza SOLA — el freno automatico que no espera a que
           un operador bloquee a nadie. */
        if ($devAlta !== '' && function_exists('alta_tope_dispositivo_superado')) {
            $topeDev = alta_tope_dispositivo_superado($pdo, $devAlta);
            if ($topeDev !== null) {
                return ['ok' => false, 'codigo' => 'tope_cuentas', 'error' => $topeDev];
            }
        }
        if ($devAlta !== '' && function_exists('vin_bloqueado_por_senal')
            && vin_bloqueado_por_senal($pdo, ['device_id' => $devAlta]) !== null) {
            return ['ok' => false, 'codigo' => 'bloqueado',
                    'error' => 'No se puede crear una cuenta desde acá. '
                             . 'Decile que su caso lo tiene que revisar un agente.'];
        }

        /* EL NOMBRE SE GENERA IGUAL QUE EN LA LANDING: holaJuan123, siempre.

           DECISION DEL DUEÑO (16/09/2026), y revierte la de esa misma mañana:
           "no me importa que si se llaman Juan el usuario siempre sea
           holajuan123, siempre y cuando sea rapido. Como la landing. Necesito
           que falle lo menos posible."

           Vale la pena dejar escrito por que, porque el camino intermedio
           --respetar el nombre elegido si esta libre-- parecia lo mejor de los
           dos mundos y resulto ser lo peor:

           `alta_nombre_tomado()` solo ve NUESTRO espejo. El username es unico
           en TODA la plataforma, entre todos los agentes, asi que "libre para
           nosotros" no dice nada sobre el panel. Un nombre como "Javierso" o
           "Bejarano" pasaba el chequeo, se encolaba, y recien ahi la plataforma
           decia que no. Y ese "no" salia caro: el bot iba al formulario con el
           mismo nombre, el WAF le tapaba el formulario, y el motivo real
           quedaba enterrado bajo "no aparecio el formulario de alta". El alta
           se reintentaba igual, fallaba igual, y con el backoff de 5/20/60
           minutos el jugador esperaba horas para nada.

           Con prefijo y tres digitos al azar el choque global es
           practicamente imposible: el alta sale por el camino rapido (la API,
           2 a 10 segundos) y no toca nunca el formulario, que es donde vive el
           WAF. Las altas de la landing venian saliendo asi desde el 6/9/2026 y
           nunca dieron este problema -- de eso se trata "como la landing".

           Lo que se paga es el nombre elegido. El jugador se entera del suyo
           al final, cuando el sistema le muestra usuario y clave con la cuenta
           ya creada, y para entonces la tiene andando. */
        $u = alta_usuario_disponible($pdo, $u);

        // SIN freno POR HORA en el chat, a proposito ($ip ya se leyo arriba,
        // para el tope de cuentas). El que pide una cuenta por aca ya esta
        // hablando con nosotros: contestarle "espera una hora" es perder al
        // cliente en la puerta. Si algun dia hay abuso, se mira la cola y se
        // prende ALTAS_POR_IP_HORA en config.local.php.

        // La clave la genera el server, NUNCA el jugador ni el modelo: si se la
        // pidieramos por chat, queda escrita en `mensajes` para siempre y a la
        // vista de cualquier agente que abra la conversacion en el CRM.
        $clave = alta_clave_nueva();

        $r = alta_encolar($pdo, [
            'usuario'  => $u,
            'password' => $clave,
            'origen'   => 'chatbot',
            'ip'       => $ip,
            // La clave queda guardada para entregarsela al jugador RECIEN
            // cuando el bot confirme el alta, y atada al session_id de este
            // chat para que no se la lleve otro.
            'entrega_clave' => $clave,
            'entrega_sid'   => $sid,
        ]);

        if (!empty($r['cuerpo']['ok'])) {
            /* Plan de referidos: si el amigo llego con un link compartido, el
               widget arrastro el codigo (?ref= -> localStorage -> body
               `ref_codigo`) y se anota en el alta -- ANTES este camino no lo
               capturaba: el que se registraba POR EL CHAT perdia el bono de
               quien lo invito, aunque hubiera entrado por el link. La
               validacion completa vive en ref_anotar_en_alta (la misma del
               formulario de la landing). Best-effort. */
            $refCod = (string)($body['ref_codigo'] ?? '');
            if ($refCod !== '' && ($r['cuerpo']['id'] ?? 0)) {
                try {
                    require_once __DIR__ . '/referidos_lib.php';
                    ref_anotar_en_alta($pdo, (int)$r['cuerpo']['id'], $refCod, $u);
                } catch (Throwable $e) {
                    error_log('chatbot crear_cuenta ref: ' . $e->getMessage());
                }
            }
            /* EL TIEMPO SE PROMETE SEGUN COMO VENGA LA COLA, no siempre igual.
               EL CASO (16/09/2026): el bot le dijo a un jugador "en un par de
               minutos te aparecen los datos" y la cuenta no salio -- el alta
               choco contra el challenge del WAF y quedo 15 minutos esperando el
               rescate automatico. El jugador se quedo mirando el chat.

               Ese "par de minutos" NO estaba en este mensaje: lo invento el
               modelo, y es razonable que lo haga, porque encolar es instantaneo
               y nada le decia lo contrario. La cuenta la crea OTRO sistema (el
               bot de Playwright contra el panel), y de ese lado el chat no sabia
               nada.

               Asi que ahora se lo decimos. Con la cola sana el plazo es cierto y
               tranquiliza; con la cola demorada, prometerlo es lo peor que se
               puede hacer -- el jugador nuevo que no vuelve es el que esperaba
               algo que no llego.

               NO se le miente al jugador ni se le esconde: se le dice que esta
               en camino y que si tarda lo agarra un agente, que es exactamente
               lo que pasa. */
            $atraso = function_exists('alta_cola_atraso') ? alta_cola_atraso($pdo) : 0;
            $demorada = $atraso >= (defined('ALTA_DEMORA_MIN') ? ALTA_DEMORA_MIN : 3);

            /* Y QUE EL OPERADOR SE ENTERE EN ESE MOMENTO. Hasta hoy este aviso
               lo disparaban la landing, el sondeo del widget y el cron del
               colector -- el chat no, la misma asimetria que tenia el nombre de
               usuario. Es justo el lugar donde hace mas falta: es el unico
               canal donde a alguien se le acaba de PROMETER algo.
               Best-effort y deduplicado por alta: no agrega una sola llamada
               HTTP si no hay nada trabado (consulta y vuelve). */
            if ($demorada && function_exists('alta_avisar_trabadas')) {
                try { alta_avisar_trabadas($pdo); } catch (Throwable $e) {
                    error_log('chatbot crear_cuenta (aviso cola): ' . $e->getMessage());
                }
            }

            // OJO: NO se devuelve la password. A esta altura la cuenta todavia
            // no existe en el panel; el bot la crea despues y puede fallar. El
            // widget sondea alta_estado.php y la muestra cuando este confirmada.
            return ['ok' => true, 'usuario' => $u,
                    'id' => (int)($r['cuerpo']['id'] ?? 0),
                    'estado' => 'en_curso',
                    'demorada' => $demorada,
                    'mensaje' => $demorada
                        ? 'Alta pedida, PERO la cola viene demorada. NO le prometas '
                          . 'ningun tiempo ni le digas "unos minutos". Decile que la '
                          . 'cuenta esta en camino, que los datos le van a aparecer '
                          . 'aca mismo apenas este lista, y que si tarda un agente lo '
                          . 'va a ayudar.'
                        : 'Alta pedida. Se esta creando en la plataforma; cuando este '
                          . 'lista se le muestran los datos aca mismo. Podes decirle '
                          . 'que suele tardar un par de minutos.'];
        }

        // 409: puede ser "nombre tomado" o "ese alta YA esta en la cola". No
        // es lo mismo: si el alta en curso es LA DE ESTE CHAT (mismo sid), el
        // jugador esta reintentando su propio pedido -- doble click, o el
        // modelo llamo la herramienta de nuevo. Contestarle "ese nombre esta
        // ocupado, elegi otro" ahi lo empuja a crearse una SEGUNDA cuenta
        // duplicada. Se le devuelve el alta original para que siga esperandola.
        if ((int)($r['http'] ?? 0) === 409) {
            $idPrev  = (int)($r['cuerpo']['id'] ?? 0);
            $estPrev = (string)($r['cuerpo']['estado'] ?? '');
            if ($idPrev > 0 && $sid !== ''
                && in_array($estPrev, ['pendiente', 'procesando'], true)) {
                try {
                    $qS = $pdo->prepare("SELECT entrega_sid FROM altas WHERE id = ?");
                    $qS->execute([$idPrev]);
                    if ((string)$qS->fetchColumn() === $sid) {
                        return ['ok' => true, 'usuario' => $u, 'id' => $idPrev,
                                'estado' => 'en_curso',
                                'mensaje' => 'Esa cuenta ya la pediste en este mismo chat '
                                           . 'y se esta creando. NO pidas otro nombre: '
                                           . 'decile que ya esta en camino.'];
                    }
                } catch (Throwable $e) {
                    // Sin la migracion 35 no hay entrega_sid: sigue el camino
                    // de siempre ("ocupado").
                }
            }
            return ['ok' => false, 'codigo' => 'ocupado',
                    'error' => 'Ese nombre de usuario ya esta ocupado. Pedile otro.'];
        }
        if (($r['cuerpo']['codigo'] ?? '') === 'tenant_sin_configurar') {
            return ['ok' => false, 'codigo' => 'tenant_sin_configurar',
                    'error' => 'Este canal todavía no está habilitado para crear cuentas. Avisale al administrador para que termine la configuración.'];
        }
        /* EL MOTIVO VA REDACTADO PARA EL JUGADOR, no crudo.
           El modelo relata estos errores con sus palabras, y con el texto
           tecnico se los inventa: con "Usuario invalido: 4 a 64 caracteres..."
           llego a decirle a alguien que «"Rodrigo" tiene menos de 4
           caracteres» --siete letras-- y lo dejo sin saber que hacer. Un texto
           ya listo para mostrar es lo unico que el modelo no puede empeorar.

           Y despues del saneado este camino casi no deberia darse: el nombre
           llega con el alfabeto y el largo que alta_validar() pide. Si igual
           pasa, es algo del panel y no del nombre -- asi que no se le pide
           otro nombre al jugador, se reintenta, que es lo que corresponde. */
        return ['ok' => false, 'codigo' => 'invalido',
                'error' => 'No pude crear la cuenta en este momento. '
                         . 'Decile que espere unos segundos y lo intentas de nuevo.'];
    }
    if ($nombre === 'crear_recarga') {
        // La sesion MANDA, igual que en fichas/retiro: un jugador logueado es
        // real aunque el espejo `usuarios` todavia no lo tenga. El 'usuario'
        // del modelo solo se usa en el flujo anonimo. El ultimo parametro dice
        // "este usuario es de confianza" (vino de una sesion verificada): asi
        // rl_crear_recarga no lo rechaza por no estar en el espejo caido.
        $u = $usuarioSesion !== '' ? $usuarioSesion : trim((string)($args['usuario'] ?? ''));
        return rl_crear_recarga($pdo, $u, (int)($args['coins'] ?? 0),
                                (string)($args['titular'] ?? ''),
                                $usuarioSesion !== '' && $sesionVerificada);
    }
    if ($nombre === 'consultar_recarga') {
        $ref = (string)($args['referencia_o_usuario'] ?? $args['referencia'] ?? $args['usuario'] ?? '');
        $r = rl_consultar($pdo, $ref);

        /* LA PLATA ENTRO PERO QUEDO TRABADA: eso se avisa SOLO, sin esperar a
           que el jugador pida un agente. Es el unico caso donde el operador
           puede resolverlo en segundos -- el pago esta ahi, con nombre y monto,
           solo falta decir de quien es -- y donde el jugador, si no se entera
           nadie, se queda mirando un "todavia no me figura" que es falso.
           Con clave de dedupe: un aviso por pago, no uno por pregunta. El
           jugador nervioso pregunta cinco veces. */
        $tr = $r['pago_trabado'] ?? null;
        if ($tr && !empty($tr['hay']) && function_exists('tg_evento')
            && !vin_avisos_mudos($pdo, (string)($r['usuario'] ?? ''))) {
            /* tipo 'revision' (el interruptor que el operador ya conoce) y la
               clave de dedupe en el 5to parametro: un aviso por PAGO, no uno
               por pregunta -- el que espera su plata pregunta cinco veces. */
            tg_evento($pdo, 'revision',
                '💸 Hay plata trabada y el jugador la esta esperando', [
                    'Jugador'          => (string)($r['usuario'] ?? '-'),
                    'Pidio'            => '$' . (string)($r['monto_pedido'] ?? '-'),
                    'Pago que no casa' => '$' . number_format((float)$tr['monto'], 2, ',', '.')
                                        . ' de ' . ($tr['titular'] !== '' ? $tr['titular'] : '(sin nombre)'),
                    'Esperando'        => ($tr['desde_min'] !== null ? $tr['desde_min'] . ' min' : '-'),
                    'Que hacer'        => 'CRM > Comprobantes sin resolver: asignaselo o descartalo.',
                ], 'pago_trabado:' . $tr['id_unico']);
        }
        return $r;
    }
    if ($nombre === 'informar_transferencia') {
        // La sesion manda; el parametro 'usuario' es solo para el flujo anonimo
        // (igual que crear_recarga). La plata SIEMPRE va a la recarga de ESE
        // usuario, nunca a otro: declarar datos ajenos no desvia nada.
        $u = $usuarioSesion !== '' ? $usuarioSesion : trim((string)($args['usuario'] ?? ''));
        if ($u === '') {
            return ['ok' => false, 'codigo' => 'falta_usuario', 'error' =>
                'Falta el nombre de usuario del juego para buscar su recarga. Pedilo.'];
        }
        if (!function_exists('rl_declarar_pago')) {
            return ['ok' => false, 'error' => 'Funcion no disponible (falta actualizar recargas_lib.php).'];
        }
        return rl_declarar_pago($pdo, $u,
            (string)($args['titular'] ?? ''), (string)($args['nro_transaccion'] ?? ''),
            null, 'chat');
    }
    if ($nombre === 'verificar_comprobante') {
        $u = $usuarioSesion !== '' ? $usuarioSesion : trim((string)($args['usuario'] ?? ''));
        $adj = chatbot_ultimo_adjunto($pdo, $u, $sid);
        if ($adj === null) {
            return ['ok' => false, 'codigo' => 'sin_adjunto', 'error' =>
                'No hay ningun comprobante subido en este chat. Que lo suba con el '
                . 'boton del clip (abajo a la izquierda del chat).'];
        }
        if (!function_exists('vision_extraer_comprobante') || !vision_disponible()) {
            return ['ok' => false, 'codigo' => 'sin_vision', 'error' =>
                'Recibi el comprobante, pero el lector automatico no esta disponible. '
                . 'No le pidas que vuelva a transferir ni que reenvie el archivo; deja el caso '
                . 'para revision de un agente.'];
        }
        $v = vision_extraer_comprobante($adj['ruta']);
        if (empty($v['ok'])) {
            return $v;
        }
        $d = $v['datos'];
        if (empty($d['es_comprobante'])) {
            return ['ok' => false, 'codigo' => 'no_parece_comprobante', 'error' =>
                'La imagen subida no parece un comprobante de transferencia. Pedile '
                . 'una captura clara del comprobante.'];
        }
        if ($u === '') {
            return ['ok' => false, 'codigo' => 'falta_usuario', 'extraido' => $d, 'error' =>
                'Lei el comprobante, pero falta el nombre de usuario del juego para '
                . 'saber de quien es la recarga. Pedilo.'];
        }
        if (!function_exists('rl_declarar_pago')) {
            return ['ok' => false, 'error' => 'Funcion no disponible (falta actualizar recargas_lib.php).'];
        }
        /* LA HUELLA DEL ARCHIVO, ademas de lo que se leyo. Es la señal que
           agarra al que reenvia LA MISMA foto aunque la vision lea mal, o
           aunque el comprobante no traiga numero de operacion -- que es un
           tercio de los casos (medido el 18/09/2026). sha1_file no: SHA-256
           porque esto identifica algo que decide plata y no cuesta mas. */
        $huellaImg = '';
        try {
            if (!empty($adj['ruta']) && is_file($adj['ruta'])) {
                $h = @hash_file('sha256', $adj['ruta']);
                if (is_string($h)) { $huellaImg = $h; }
            }
        } catch (Throwable $e) { /* sin huella se sigue igual: es una señal mas */ }

        $r = rl_declarar_pago($pdo, $u, (string)$d['remitente'], (string)$d['nro_transaccion'],
                              $d['monto'] !== null ? (float)$d['monto'] : null, 'imagen',
                              (string)($d['fecha'] ?? ''), $huellaImg);

        /* COMPROBANTE VIEJO (pedido del dueño, 18/09/2026). La vision ahora
           devuelve la fecha normalizada (AAAA-MM-DD [HH:MM]); si se pudo leer
           y la operacion es de hace mas de 24 horas, el bot lo dice. 24 hs
           porque una transferencia real llega por el mail del banco en
           minutos: un comprobante de ayer que "todavia no entro" no esta
           demorado, esta reciclado. Solo un aviso — la plata la decide el
           matcher; y una fecha que no parsea no acusa a nadie. */
        $fechaCmp = trim((string)($d['fecha'] ?? ''));
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/', $fechaCmp, $m)) {
            $ts = mktime(isset($m[4]) ? (int)$m[4] : 12, isset($m[5]) ? (int)$m[5] : 0, 0,
                         (int)$m[2], (int)$m[3], (int)$m[1]);
            if ($ts !== false && checkdate((int)$m[2], (int)$m[3], (int)$m[1])
                && $ts < time() - 24 * 3600) {
                $r['alertas'] = $r['alertas'] ?? [];
                $r['alertas'][] = 'COMPROBANTE VIEJO: la transferencia es del ' . $fechaCmp
                    . ', hace mas de un dia. Una transferencia real se acredita en minutos: '
                    . 'decile que ese comprobante es viejo y que esta recarga necesita una '
                    . 'transferencia nueva.';
            }
        }

        // Lo leido viaja al modelo para que se lo confirme al jugador
        // ("veo tu transferencia de $500 desde la cuenta de Juan Perez...").
        $r['comprobante_leido'] = [
            'monto'           => $d['monto'],
            'remitente'       => $d['remitente'],
            'nro_transaccion' => $d['nro_transaccion'],
            'fecha'           => $d['fecha'],
            'entidad'         => $d['entidad'],
            'cuit'            => $d['cuit'] ?? '',
            'cbu_origen'      => $d['cbu_origen'] ?? '',
            'confianza'       => $d['confianza'] ?? 'media',
        ];
        if (($d['confianza'] ?? '') === 'baja') {
            $r['alertas'] = $r['alertas'] ?? [];
            $r['alertas'][] = 'LECTURA DE BAJA CONFIANZA: los datos visuales no alcanzan para aceptar ni rechazar el comprobante; requiere revisión humana.';
        }
        return $r;
    }
    return ['ok' => false, 'error' => 'herramienta desconocida'];
}

/**
 * Ultima imagen/PDF que el jugador subio a ESTE chat (subir.php la guardo en
 * api/uploads/ y la registro en mensajes.meta). La conversacion se busca igual
 * que en el resto del CRM: por clave = usuario, clave = anon:<sid> o por el
 * session_id enganchado a la conversacion. Devuelve
 * ['ruta'=>archivo local, 'tipo'=>'imagen'|'pdf'] o null si no hay nada
 * (se miran solo las ultimas 24 h: un comprobante de la semana pasada ya no
 * es "el comprobante que te acabo de mandar").
 */
function chatbot_ultimo_adjunto(PDO $pdo, string $usuario, string $sid): ?array
{
    try {
        $cond = [];
        $par  = [];
        if ($usuario !== '') {
            $cond[] = 'c.clave = ?';
            $par[]  = mb_substr($usuario, 0, 50);
        }
        if ($sid !== '') {
            $cond[] = 'c.clave = ?';
            $par[]  = 'anon:' . substr($sid, 0, 64);
            $cond[] = 'c.session_id = ?';
            $par[]  = substr($sid, 0, 64);
        }
        if (!$cond) {
            return null;
        }
        $st = $pdo->prepare(
            "SELECT m.meta FROM mensajes m
              JOIN conversaciones c ON c.id = m.conversacion_id
             WHERE (" . implode(' OR ', $cond) . ")
               AND m.rol='user' AND m.meta IS NOT NULL
               AND m.creado_en >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
             ORDER BY m.id DESC LIMIT 8"
        );
        $st->execute($par);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $meta) {
            $a = json_decode((string)$meta, true);
            if (!is_array($a) || empty($a['url'])) {
                continue;
            }
            $tipo = (string)($a['tipo'] ?? '');
            if ($tipo !== 'imagen' && $tipo !== 'pdf') {
                continue;
            }
            // basename() corta cualquier ruta rara: solo archivos DE uploads.
            $ruta = __DIR__ . '/uploads/' . basename((string)$a['url']);
            if (is_file($ruta)) {
                return ['ruta' => $ruta, 'tipo' => $tipo];
            }
        }
    } catch (Throwable $e) {
        error_log('chatbot_ultimo_adjunto: ' . $e->getMessage());
    }
    return null;
}


// ===========================================================================
//  Infra: llamada HTTP a Cohere y limite por IP
// ===========================================================================

/** POST a Cohere v2 /chat. Devuelve ['http'=>int,'data'=>array,'raw'=>string]. */
/**
 * Una vuelta contra Qwen, por su modo compatible con OpenAI.
 *
 * Es el MISMO formato que usa OpenAI: POST {base}/chat/completions, la
 * respuesta viene en choices[0].message, y los errores en error.message
 * (Cohere los ponia en message, a secas -- de ahi que el manejo de errores
 * tambien cambie).
 */
/**
 * ¿Corre el chat sobre Claude? Solo si hay un modelo claude configurado
 * (CHAT_MODEL) Y una key de Anthropic con pinta de real. Puro (no toca red ni
 * config global) para poder testearlo. Sin CHAT_MODEL, el chat es Qwen como
 * siempre -- las instalaciones que no lo configuran no cambian en nada.
 */
function ia_chat_claude_activo(string $model, string $key): bool
{
    return $model !== ''
        && stripos($model, 'claude') === 0
        && strlen(trim($key)) > 20;
}

function ia_chat(string $key, array $mensajes, array $tools): array
{
    $base   = rtrim((string)cfg('QWEN_BASE_URL', QWEN_BASE_DEF), '/');
    $modelo = (string)cfg('QWEN_MODEL', QWEN_MODEL_DEF);

    $cuerpo = [
        'model'       => $modelo,
        'messages'    => $mensajes,
        'temperature' => 0.3,
        'max_tokens'  => MAX_TOKENS,
    ];
    // Sin herramientas no se manda la clave: algunos modelos rechazan un
    // `tools` vacio en vez de ignorarlo.
    if ($tools) { $cuerpo['tools'] = $tools; }

    /* PRIMARIO: GPT de OpenAI cuando OPENAI_API_KEY está configurada. Si no
       se indicó otro GPT, usa gpt-5.4-mini, aunque CHAT_MODEL conserve el
       Claude anterior. GPT-5.4 mini admite Chat Completions y function
       calling. Se usa reasoning_effort=none y max_completion_tokens para
       mantener baja la latencia/coste y reservar el limite para texto visible.
       Si falla por cuota, key o transporte, el flujo sigue por Qwen y Cohere. */
    $openaiModel = ia_chat_model_actual();
    $openaiKey   = ia_key_openai();
    if (ia_chat_openai_activo($openaiModel, $openaiKey)) {
        $oc = $cuerpo;
        $oc['model'] = $openaiModel;
        unset($oc['temperature'], $oc['max_tokens']);
        $oc['max_completion_tokens'] = MAX_TOKENS;
        $oc['reasoning_effort'] = 'none';
        try {
            $ro = ia_chat_post(OPENAI_CHAT_BASE . '/chat/completions', $openaiKey, $oc, [], 45);
            if ($ro['http'] === 200) { return $ro; }
            $errorOpenAI = (string)($ro['data']['error']['message'] ?? 'sin detalle');
            error_log('chatbot: OpenAI (' . $openaiModel . ') dio HTTP ' . $ro['http']
                    . '; sigo con Qwen de respaldo. Error: '
                    . mb_substr($errorOpenAI, 0, 300));
            ia_chat_aviso_respaldo('Qwen ' . $modelo, (int)$ro['http'], false);
        } catch (Throwable $e) {
            $ro = ['http' => 0, 'data' => ['error' => ['message' => $e->getMessage()]], 'raw' => ''];
            error_log('chatbot: OpenAI no respondio (' . $e->getMessage() . '); sigo con Qwen');
            ia_chat_aviso_respaldo('Qwen ' . $modelo, 0, false);
        }
        // Ante cualquier rechazo o caída del proveedor principal se intenta
        // el respaldo existente; el error de GPT solo se devuelve si tambien
        // fallan Qwen y Cohere.
    }

    /* PRIMARIO: Claude, si esta configurado (CHAT_MODEL=claude-... y
       ANTHROPIC_API_KEY). Mucho mejor coherencia para un bot que maneja plata.
       Va por el endpoint compatible con OpenAI, asi que solo cambia el modelo,
       la base y la key -- el formato de mensajes/tools/respuesta es el mismo.
       Si Claude rechaza (cuota/key/modelo malo) o no contesta, NO se cae el
       chat: se avisa y sigue con Qwen de respaldo (el bloque de abajo). */
    $claudeModel = ia_chat_model_actual();
    // ia_key_anthropic(): la clave del CLIENTE si cargo una en el panel del
    // dueño, si no la ANTHROPIC_API_KEY global. Es el unico lugar donde entra
    // la clave por cliente -- el respaldo Qwen de abajo usa siempre la global
    // ($key), porque una clave de Anthropic contra DashScope da 401.
    $claudeKey   = ia_key_anthropic();
    if (ia_chat_claude_activo($claudeModel, $claudeKey)) {
        $cc = $cuerpo; $cc['model'] = $claudeModel;
        // Una key de Anthropic a nivel ORGANIZACION (no scopeada a un workspace)
        // hace que el endpoint compatible exija el header anthropic-workspace-id
        // -- si no, contesta 400. Se pasa desde la config; con una key ya
        // scopeada a un workspace no hace falta y se deja vacio.
        $claudeHeaders = [];
        $ws = trim((string)cfg('ANTHROPIC_WORKSPACE_ID', ''));
        if ($ws !== '') { $claudeHeaders[] = 'anthropic-workspace-id: ' . $ws; }
        try {
            $rc = ia_chat_post(CLAUDE_COMPAT_BASE . '/chat/completions', $claudeKey, $cc, $claudeHeaders, 45);
            if ($rc['http'] === 200) { return $rc; }
            error_log('chatbot: Claude (' . $claudeModel . ') dio HTTP ' . $rc['http']
                    . '; sigo con Qwen de respaldo. Respuesta de Claude: '
                    . mb_substr((string)($rc['raw'] ?? ''), 0, 400));
            ia_chat_aviso_respaldo('Qwen ' . $modelo, (int)$rc['http'], false, 'Claude');
        } catch (Throwable $e) {
            error_log('chatbot: Claude no respondio (' . $e->getMessage() . '); sigo con Qwen');
            ia_chat_aviso_respaldo('Qwen ' . $modelo, 0, false, 'Claude');
        }
    }

    $url = $base . '/chat/completions';
    /* Los errores de transporte (especialmente los timeouts) también tienen
       que activar los respaldos. Antes curl_exec lanzaba la excepción y el
       turno terminaba ahí, después de esperar los 60 s del modelo principal. */
    try {
        $r = ia_chat_post($url, $key, $cuerpo, [], 45);
    } catch (Throwable $e) {
        $r = ['http' => 0,
              'data' => ['error' => ['message' => $e->getMessage()]],
              'raw' => ''];
        error_log('chatbot: Qwen principal no respondió (' . $e->getMessage()
                . '); pruebo los respaldos');
    }
    if ($r['http'] === 200) { return $r; }

    /* RESPALDO. Un 401/403 no es "el jugador pregunto algo raro": es la CUENTA
       (key invalida o cuota agotada). El 5/9 Qwen corto qwen-plus con "The
       free quota has been exhausted" y el chat quedo mudo. Clave: en DashScope
       la cuota gratis es POR MODELO, asi que otro modelo Qwen del MISMO
       endpoint, con la MISMA key, el MISMO system-prompt (el contexto) y las
       MISMAS tools sigue andando IGUAL -- misma conversacion, misma logica de
       herramientas, mismo formato de respuesta. Por eso el respaldo son otros
       modelos Qwen ANTES que cualquier proveedor distinto: es "el mismo Qwen",
       solo con un modelo que todavia tiene cuota.

       OJO cuales: el chat DEPENDE de tool-calling (cargar fichas, recargas).
       qwen-vl-max IGNORA las tools -- responde en prosa y nunca llama la
       herramienta ("conversa igual, que es peor"). Por eso el respaldo por
       defecto es qwen-turbo / qwen-max, que SI emiten tool_calls, y NO
       qwen-vl-max. La vision (leer comprobantes) no la hace el modelo del
       chat: la hace Claude Haiku aparte (verificar_comprobante), asi que al
       chat no le hace falta un modelo con vision, le hace falta uno con tools.

       401/403 (cuenta/cuota) y los errores de transporte (HTTP 0) disparan
       el respaldo. Un 429 o un 5xx siguen siendo transitorios: el jugador
       reintenta y no cambiamos de modelo por un pico de trafico. */
    if (!in_array($r['http'], [0, 401, 403], true)) { return $r; }

    error_log('chatbot: el modelo primario (' . $modelo . ') fallo '
            . ($r['http'] === 0 ? '(error de transporte)' : '(HTTP ' . $r['http'] . ', cuota o key)')
            . '; pruebo los respaldos');

    // 1) Otros modelos Qwen: mismo endpoint, misma key, mismo contexto y tools.
    $detalleQwen = strtolower((string)($r['data']['error']['message'] ?? '') . ' '
        . (string)($r['raw'] ?? ''));
    $cuotaQwenAgotada = str_contains($detalleQwen, 'quota')
        || str_contains($detalleQwen, 'exhausted')
        || str_contains($detalleQwen, 'insufficient_quota');
    // Si el proveedor confirma que se agotó la cuota, cambiar de modelo Qwen
    // no puede resolverlo y solo agrega demoras. Saltar directamente a Cohere;
    // Qwen sigue disponible para el lector de comprobantes si se repone cuota.
    $alternos = $cuotaQwenAgotada ? [] : array_values(array_filter(array_map('trim',
        explode(',', (string)cfg('QWEN_FALLBACK', QWEN_FALLBACK_DEF)))));
    foreach ($alternos as $alt) {
        if ($alt === '' || strcasecmp($alt, $modelo) === 0) { continue; }
        $c = $cuerpo; $c['model'] = $alt;
        try {
            $ra = ia_chat_post($url, $key, $c, [], 18);
        } catch (Throwable $e) {
            error_log('chatbot: respaldo Qwen ' . $alt . ' no respondió ('
                    . $e->getMessage() . '); sigo con el próximo');
            continue;
        }
        if ($ra['http'] === 200) {
            ia_chat_aviso_respaldo('Qwen ' . $alt, (int)$r['http'], true);
            return $ra;
        }
        error_log('chatbot: respaldo Qwen ' . $alt . ' tampoco (HTTP ' . $ra['http'] . ')');
    }

    // 2) Ultimo recurso, proveedor DISTINTO: Cohere por su endpoint compatible
    //    con OpenAI (mismo cuerpo, mismo formato). Cambia el caracter del bot
    //    -- por algo se migro a Qwen -- pero es preferible a un chat mudo.
    //    Solo si TODOS los modelos Qwen tambien fallaron (cuenta entera caida).
    $keyCo = (string)cfg('COHERE_API_KEY');
    if ($keyCo !== '' && strlen($keyCo) >= 20) {
        $baseCo = rtrim((string)cfg('COHERE_COMPAT_BASE', 'https://api.cohere.ai/compatibility/v1'), '/');
        $modCo  = (string)cfg('COHERE_COMPAT_MODEL', 'command-r-08-2024');
        $c = $cuerpo; $c['model'] = $modCo;
        try {
            $rc = ia_chat_post($baseCo . '/chat/completions', $keyCo, $c, [], 18);
        } catch (Throwable $e) {
            error_log('chatbot: el respaldo Cohere no respondió (' . $e->getMessage() . ')');
            $rc = ['http' => 0, 'data' => [], 'raw' => ''];
        }
        if ($rc['http'] === 200) {
            ia_chat_aviso_respaldo('Cohere ' . $modCo, (int)$r['http'], false, 'Qwen');
            return $rc;
        }
        error_log('chatbot: el respaldo Cohere tampoco respondio (HTTP ' . $rc['http'] . ')');
    }

    // Nada respondio: se devuelve el error ORIGINAL, que describe el problema
    // real de la cuenta primaria (p. ej. "free quota has been exhausted").
    return $r;
}


/** Avisa por Telegram, UNA vez mientras dure, que el chat corre en respaldo.
 * Best-effort: nunca rompe el turno. */
function ia_chat_aviso_respaldo(
    string $cual,
    int $httpPrimario,
    bool $mismoQwen,
    string $proveedorPrincipal = 'Qwen'
): void
{
    error_log('chatbot: corriendo sobre el respaldo ' . $cual
            . ' (el primario dio HTTP ' . $httpPrimario . ')');
    try {
        if (function_exists('tg_evento') && isset($GLOBALS['pdo'])) {
            tg_evento($GLOBALS['pdo'], 'salud', '⚠️ El chat está usando un modelo de respaldo', [
                'Respaldo'  => $cual,
                'Qué pasa'  => $httpPrimario === 0
                    ? 'El proveedor principal no respondió a tiempo; el chat pasó a un modelo de respaldo.'
                    : 'El modelo principal del chat rechazó la llamada (HTTP '
                      . $httpPrimario . ': cuota agotada o key inválida).',
                'Impacto'   => $mismoQwen
                    ? 'Es otro modelo del mismo proveedor Qwen: mismo contexto y herramientas.'
                    : 'El chat cambió de ' . $proveedorPrincipal . ' a ' . $cual
                      . '; conserva contexto y herramientas, pero puede responder distinto.',
                'Qué hacer' => $httpPrimario === 0
                    ? 'Revisar la conectividad o el estado de ' . $proveedorPrincipal . '.'
                    : 'Revisar la cuota/facturación de ' . $proveedorPrincipal . '.',
            ], 'chatbot_respaldo:' . $cual);
        }
    } catch (Throwable $e) {
        error_log('chatbot aviso respaldo: ' . $e->getMessage());
    }
}


/** Un POST crudo a una API de chat compatible con OpenAI.
 *
 *  El handle de curl se REUSA entre llamadas del mismo turno (static): un
 *  turno con herramientas son 2-4 POSTs seguidos al mismo endpoint, y abrir
 *  conexion nueva cada vez paga TCP+TLS de nuevo contra un servidor lejano
 *  (DashScope intl, ~medio segundo por ronda). Con el handle vivo, curl
 *  mantiene la conexion y las rondas siguientes salen por la que ya esta
 *  abierta. Entre requests PHP no persiste nada (FPM resetea los static),
 *  asi que no hay conexiones colgadas que cuidar. */
function ia_chat_post(string $url, string $key, array $cuerpo, array $extraHeaders = [], int $timeout = 60): array
{
    static $ch = null;
    if ($ch === null) {
        $ch = curl_init();
    }
    // Los headers se fijan ENTEROS en cada llamada (no se acumulan): asi un
    // header extra de una llamada (p. ej. el workspace de Claude) no se filtra a
    // la siguiente (el respaldo Qwen, que no lo lleva).
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
        'Authorization: Bearer ' . $key,
    ];
    foreach ($extraHeaders as $h) { if (trim((string)$h) !== '') { $headers[] = $h; } }
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($cuerpo, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => max(1, $timeout),
        CURLOPT_CONNECTTIMEOUT => min(10, max(1, $timeout)),
    ]);
    $raw  = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);

    if ($raw === false) {
        // Conexion rota: tirar el handle para que la proxima llamada del
        // turno (el respaldo, u otra ronda) arranque con conexion nueva en
        // vez de reintentar sobre una muerta.
        curl_close($ch);
        $ch = null;
        throw new RuntimeException('No se pudo contactar al modelo: ' . $err);
    }
    $data = json_decode($raw, true);
    return ['http' => $http, 'data' => is_array($data) ? $data : [], 'raw' => $raw];
}

/**
 * Limite de tasa por IP con archivo temporal.
 *
 * ERA UN LIMITE GLOBAL SIN QUERERLO. Con `$_SERVER['REMOTE_ADDR']` y el sitio
 * detras de Cloudflare, la "IP" es el edge de la CDN: la comparten todos los
 * jugadores. O sea que `limite_por_ip(20, 60)` no dejaba pasar 20 mensajes por
 * minuto POR PERSONA sino 20 en total entre todos -- con 2.980 conversaciones
 * abiertas, el mensaje 21 de cualquiera se comia un 429.
 *
 * Y no deja rastro: el jugador ve que el chat no contesta y se va. Encontrado
 * el 16/09/2026 tirando del hilo de los vinculos falsos por IP.
 */
function limite_por_ip($max, $ventanaSeg)
{
    require_once __DIR__ . '/ip_cliente.php';
    $ip = ip_cliente() ?: 'desconocida';
    $f  = sys_get_temp_dir() . '/chatbot_rl_' . md5($ip);
    $ahora = time();
    $hits = array();
    if (is_file($f)) {
        foreach (explode(',', (string)@file_get_contents($f)) as $t) {
            if ($t !== '' && (int)$t > $ahora - $ventanaSeg) {
                $hits[] = (int)$t;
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

/**
 * Lo que el jugador TIENE PENDIENTE de cobrar, para el bloque de IDENTIDAD.
 *
 * POR QUE EXISTE (Nahuel, 18/09/2026, item 4): *"el bot habla mal con respecto
 * a los bonos y la app; debe consultar todo eso, bonos activos"*.
 *
 * Y tenia razon de una forma concreta: el chat NO MIRABA `bonos_pendientes` en
 * ningun lado. Un jugador que gano 500 en la ruleta preguntaba "¿y mis fichas?"
 * y el bot no tenia el dato -- asi que improvisaba. Peor todavia desde hoy, que
 * NINGUN bono se acredita sin una carga: sin este bloque el bot no puede
 * explicar por que el premio no esta en el saldo, que es exactamente la
 * pregunta que va a recibir.
 *
 * Es el mismo dato que muestra la ficha del CRM (bono_pendiente_total), dicho
 * en la forma en que el bot tiene que repetirlo.
 */
/**
 * EL BONO DE BIENVENIDA DE ESTE JUGADOR, dicho para el prompt.
 *
 * EL PEDIDO (Nahuel, 18/09/2026): *"no quiero que una persona venga desde una
 * landing que no tiene bono y el bot le diga: tenes un 50% de bono de
 * bienvenida. El bot debe consultar antes eso."*
 *
 * Hasta hoy el bot no tenia como consultarlo: el porcentaje salia del texto
 * libre que el operador escribe en las indicaciones, uno solo para todos. La
 * acreditacion, en cambio, YA era por landing desde hace tiempo
 * (`landings.bono_pct`). O sea que el que promete y el que paga leian cosas
 * distintas, y con dos landings con bonos distintos eso se volvia una promesa
 * incumplida garantizada.
 *
 * Ahora los dos llaman a `rl_bono_bienvenida_pct()`.
 *
 * SE DICE LAS DOS COSAS, no solo la buena: cuando NO le toca bono, el bloque
 * lo dice explicitamente. Callarse no alcanza -- el operador puede tener
 * escrito "50% en tu primera carga" en las indicaciones, y sin una linea que
 * lo contradiga el bot lo repite igual.
 *
 * Y solo se menciona si es su PRIMERA carga: a quien ya cargo no le toca, y
 * ofrecerselo seria la misma promesa incumplida al reves. Ante la duda
 * (`rl_es_primera_carga` devuelve null) se trata como que no.
 */
function chatbot_bloque_bienvenida(PDO $pdo, string $usuario): string
{
    $usuario = trim($usuario);
    if ($usuario === '') { return ''; }
    if (!function_exists('rl_bono_bienvenida_pct')) { return ''; }
    try {
        $primera = function_exists('rl_es_primera_carga')
                 ? rl_es_primera_carga($pdo, $usuario) : null;
        if ($primera !== 1) {
            /* Ya cargo alguna vez (o no se pudo saber). No se dice nada del
               bono de bienvenida, y se aclara para que no lo saque del texto
               del operador. */
            return "
- BONO DE BIENVENIDA: a este jugador NO le corresponde "
                 . "(el de bienvenida es solo para la PRIMERA carga). No se lo "
                 . "ofrezcas ni se lo menciones como algo que va a recibir.";
        }
        $pct = rl_bono_bienvenida_pct($pdo, $usuario);
        if ($pct <= 0) {
            return "
- BONO DE BIENVENIDA: este jugador NO tiene. Entro por una "
                 . "promocion que no da bono de bienvenida. NO le ofrezcas "
                 . "ninguno, NO le digas un porcentaje, y si el pregunta por un "
                 . "bono de bienvenida deci que esa promo no lo incluye. Esto "
                 . "manda sobre cualquier promo escrita mas arriba.";
        }
        return "
- BONO DE BIENVENIDA: le corresponde un " . $pct . "% sobre su "
             . "PRIMERA carga, y se acredita solo cuando carga. Ese es el "
             . "numero exacto: no digas otro.";
    } catch (Throwable $e) {
        error_log('chatbot_bloque_bienvenida: ' . $e->getMessage());
        return '';
    }
}

/**
 * EL BONO POR INSTALAR LA APP: cuanto tiene reservado y si ya hizo la carga
 * que lo cobra. Devuelve ['fichas' => int, 'cargo_despues' => bool].
 *
 * El bono NO vive en `bonos_pendientes`: instalar la app deja un marcador en
 * `movimientos` (origen 'bono_app', monto 0) y lo cobra la primera carga
 * posterior -- notif_app_bono_liberar(), enganchado en los TRES caminos de
 * acreditacion (transferencia, boton Depositos del juego, y la carga a mano
 * del CRM). Cuando se paga queda otro movimiento del mismo origen con monto
 * mayor a 0, y ese es el fin de la historia.
 *
 * `cargo_despues` es la pieza que faltaba y la que destraba la conversacion:
 * si el jugador cargo ANTES de instalar, esa carga no cuenta, pero el contesta
 * con toda razon que "si, ya cargue". Sin este dato el bot solo puede repetir
 * la pregunta. Paso el 19/09/2026 con holadaianjauregui878: cargo 02:30,
 * instalo 02:39, y estuvo media hora preguntando por fichas que estaban
 * esperando una carga que todavia no habia hecho.
 *
 * Usa publicidad_sql_cargas(), LA definicion de "una carga" en todo el CRM
 * (ver CLAUDE.md): escribir otra aca haria que el bot y Finanzas contaran
 * cosas distintas.
 */
function chatbot_bono_app_reservado(PDO $pdo, string $usuario): array
{
    $nada = ['fichas' => 0, 'cargo_despues' => false];
    $usuario = trim($usuario);
    if ($usuario === '') { return $nada; }
    try {
        $st = $pdo->prepare(
            "SELECT COALESCE(SUM(monto > 0), 0) AS pagado,
                    COALESCE(SUM(monto = 0), 0) AS marcado,
                    MIN(creado_en)              AS marcado_en
               FROM movimientos WHERE usuario = ? AND origen = 'bono_app'"
        );
        $st->execute([$usuario]);
        $b = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        // Pagado o sin marcador: no hay nada reservado que contar.
        if ((int)($b['pagado'] ?? 0) > 0 || (int)($b['marcado'] ?? 0) === 0) { return $nada; }

        $fichas = 0;
        if (function_exists('cfg_crm')) {
            $fichas = max(0, (int)(cfg_crm($pdo, 'app_bono_fichas') ?? 0));
        }
        if ($fichas <= 0) { return $nada; }

        $cargoDespues = false;
        $marcadoEn = (string)($b['marcado_en'] ?? '');
        if ($marcadoEn !== '' && function_exists('publicidad_sql_cargas')) {
            $cargas = publicidad_sql_cargas();
            $sc = $pdo->prepare("SELECT 1 FROM ($cargas) c WHERE c.usuario = ? AND c.cuando > ? LIMIT 1");
            $sc->execute([$usuario, $marcadoEn]);
            $cargoDespues = (bool)$sc->fetchColumn();
        }
        return ['fichas' => $fichas, 'cargo_despues' => $cargoDespues];
    } catch (Throwable $e) {
        // Sin la columna, sin config o ante cualquier error: el chat sigue.
        return $nada;
    }
}

function chatbot_bloque_bonos(PDO $pdo, string $usuario): string
{
    $usuario = trim($usuario);
    if ($usuario === '') { return ''; }
    try {
        $st = $pdo->prepare(
            "SELECT tipo, COUNT(*) AS cant, COALESCE(SUM(valor),0) AS suma
               FROM bonos_pendientes
              WHERE usuario = ? AND estado = 'pendiente'
              GROUP BY tipo"
        );
        $st->execute([$usuario]);
        $fichas = 0; $pct = 0; $giros = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['tipo'] === 'fichas') { $fichas += (int)$r['suma']; }
            if ($r['tipo'] === 'pct')    { $pct    += (int)$r['cant']; }
            if ($r['tipo'] === 'giro')   { $giros  += (int)$r['cant']; }
        }
        $partes = [];
        if ($fichas > 0) { $partes[] = number_format($fichas, 0, ',', '.') . ' fichas'; }
        if ($pct > 0)    { $partes[] = $pct . ($pct === 1 ? ' bono de porcentaje' : ' bonos de porcentaje'); }
        if ($giros > 0)  { $partes[] = $giros . ($giros === 1 ? ' giro de ruleta' : ' giros de ruleta'); }

        /* EL BONO DE LA APP TAMBIEN VA ACA, y faltaba.
           No vive en `bonos_pendientes` sino como un marcador en `movimientos`
           (origen 'bono_app', monto 0), asi que esta lista --que las reglas
           fijas le presentan al bot como "el dato exacto"-- no lo incluía.
           El resultado es el chat de holadaianjauregui878 el 19/09/2026: tenía
           1.000 fichas reservadas por la app y la única linea del contexto que
           las mencionaba decía "YA ESTA ACTIVO", que el bot le tradujo como
           "ya está acreditado". Un bono que el jugador tiene que poder
           preguntar por su monto no puede faltar en la lista de sus bonos. */
        $app = chatbot_bono_app_reservado($pdo, $usuario);
        if ($app['fichas'] > 0) {
            $partes[] = number_format($app['fichas'], 0, ',', '.') . ' fichas por instalar la app';
        }
        if (!$partes) { return ''; }

        $txt = "\n- BONOS PENDIENTES: tiene " . implode(' + ', $partes) . ' esperando. '
             . 'RESERVADOS, no acreditados: NO estan en su saldo y no los va a ver ahi. '
             . 'Se acreditan SOLOS con su proxima carga. Si pregunta por que no los ve, '
             . 'decile exactamente eso -- no es un error ni se le perdio nada. '
             . 'Y NO le digas que "ya estan cargados" ni "ya los tenes": todavia no.';

        /* LA TRAMPA DE "PRIMERA CARGA" vs "LA PROXIMA". El bono de la app lo
           dispara una carga hecha DESPUES de instalar. Si el jugador ya cargo
           antes de instalarla, contestar "si" a "¿ya hiciste tu primera
           carga?" es verdad y no cobra igual -- y ahi la conversacion se traba,
           que es literalmente lo que paso. Con este dato el bot puede decir
           cual es el paso que falta en vez de repetir la pregunta. */
        if ($app['fichas'] > 0 && !$app['cargo_despues']) {
            $txt .= ' OJO CON EL DE LA APP: lo paga una carga hecha DESPUES de instalarla, '
                  . 'y todavia no hizo ninguna. Si te dice que ya cargo, no lo contradigas: '
                  . 'esa carga fue ANTES de instalar y por eso no lo cobro. Decile que con la '
                  . 'proxima carga le entra solo.';
        }
        return $txt;
    } catch (Throwable $e) {
        // Sin la migracion 33 no hay bonos pendientes: el chat sigue igual.
        return '';
    }
}
