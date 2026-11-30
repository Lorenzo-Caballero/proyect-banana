<?php
/**
 * Comprobaciones estáticas de la frontera entre Ganamos Online y GanamosVIP.
 * Ejecutar con: php t_plataforma_tenant.php
 */
declare(strict_types=1);

$ok = 0; $fail = 0;
function plataforma_check(string $label, bool $pass): void {
    global $ok, $fail;
    if ($pass) { $ok++; echo "OK    $label\n"; }
    else { $fail++; echo "FALLA $label\n"; }
}

$migration = file_get_contents(__DIR__ . '/panel/sql/18_plataforma_juego.sql');
$panelApi = file_get_contents(__DIR__ . '/panel/panel.php');
$panelUi = file_get_contents(__DIR__ . '/panel/panel.html');
$provisioner = file_get_contents(__DIR__ . '/panel/provisionar.php');
$tenantResolver = file_get_contents(__DIR__ . '/api/db.php');
$integrationApi = file_get_contents(__DIR__ . '/api/crm_integracion.php');
$vipApi = file_get_contents(__DIR__ . '/api/ganamosvip_api.php');
$crmUi = file_get_contents(__DIR__ . '/landing/crm.html');
$vipMigration = file_get_contents(__DIR__ . '/panel/sql/19_ganamosvip_api.sql');

plataforma_check('la migración conserva Online como valor por defecto',
    str_contains($migration, "DEFAULT 'ganamos_online'")
    && str_contains($migration, "SET plataforma_juego = 'ganamos_online'"));
plataforma_check('el panel valida los proveedores permitidos',
    str_contains($panelApi, "['ganamos_online', 'ganamos_vip']"));
plataforma_check('VIP solo se puede crear como producto CRM',
    str_contains($panelApi, 'GanamosVIP solo está habilitado para el producto CRM'));
plataforma_check('la UI identifica el proveedor y advierte que el conector está en validación',
    str_contains($panelUi, 'Conector en validación')
    && str_contains($panelUi, 'GanamosVIP'));
plataforma_check('el resolver obtiene el proveedor desde el registro del tenant, no del request',
    str_contains($tenantResolver, 'c.plataforma_juego')
    && str_contains($tenantResolver, "\$GLOBALS['TENANT_GAME_PLATFORM']")
    && !str_contains($tenantResolver, "\$_GET['plataforma_juego']"));
plataforma_check('el aprovisionador detiene workers Online para tenant VIP',
    str_contains($provisioner, 'detener_workers_ganamos_online((string)$c[\'slug\'])')
    && str_contains($provisioner, 'GanamosVIP: workers pausados')
    && str_contains($provisioner, 'continue;'));
plataforma_check('el corte del worker solo retira el sincronizador conocido y nombres del tenant',
    str_contains($provisioner, 'strpos($cmd, \'sync_usuarios.py\') === false')
    && str_contains($provisioner, "['peticiones-', 'recaudador-', 'altas-', 'altas-waf-']"));
plataforma_check('estado de integración identifica proveedor y host oficial configurado',
    str_contains($integrationApi, "'integracion_disponible' => \$plataforma === 'ganamos_online'")
    && str_contains($integrationApi, "'host_api' => \$plataforma === 'ganamos_vip' ? 'ganamosvip-api.net'")
    && str_contains($integrationApi, "'vip_secret_store_ready' => \$plataforma === 'ganamos_vip' && \$vipSecretStoreReady"));
plataforma_check('backend rechaza guardar credenciales Online dentro de tenant VIP',
    str_contains($integrationApi, 'La integración GanamosVIP todavía no está habilitada'));
plataforma_check('UI oculta formulario Online y credenciales en tenant VIP',
    str_contains($crmUi, 'id="gnVipAviso"')
    && str_contains($crmUi, 'id="gnOnlineCampos"')
    && str_contains($crmUi, 'const esVip = d.plataforma_juego === "ganamos_vip"'));
plataforma_check('la creación guarda plataforma en la fila del cliente cuando está migrada',
    str_contains($panelApi, '$colsPlatform = $hayPlataformaJuego ? \'plataforma_juego,\' : \'\'')
    && str_contains($panelApi, '\'plataforma_juego\' => $plataformaJuego'));
plataforma_check('la migración reserva token, sesión, agente y fecha de validación por tenant',
    str_contains($vipMigration, 'agente_api_key_enc')
    && str_contains($vipMigration, 'agente_api_password_enc')
    && str_contains($vipMigration, 'agente_api_session_enc')
    && str_contains($vipMigration, 'agente_api_agent_id')
    && str_contains($vipMigration, 'agente_api_verificado_en'));
plataforma_check('secretos VIP se cifran con AES-GCM y el test de agente guarda sesión cifrada',
    str_contains($vipApi, "'aes-256-gcm'")
    && str_contains($integrationApi, 'ganamosvip_secret_encrypt($pass, (int)$cliente[\'id\'], \'agent_password\')')
    && str_contains($integrationApi, 'agente_password=NULL,agente_api_password_enc=?')
    && str_contains($integrationApi, 'ganamosvip_secret_encrypt($sesion[\'session\'], (int)$cliente[\'id\'], \'agent_session\')'));
plataforma_check('el cliente API usa el host VIP fijo y mantiene la validación TLS',
    str_contains($vipApi, "https://ganamosvip-api.net")
    && str_contains($vipApi, 'CURLOPT_SSL_VERIFYPEER => true')
    && str_contains($vipApi, 'CURLOPT_SSL_VERIFYHOST => 2')
    && str_contains($vipApi, 'CURLOPT_FOLLOWLOCATION => false'));
plataforma_check('las rutas documentadas incluyen verificación, login, registro, saldo e historial',
    str_contains($vipApi, '/api/agent/verify-credentials')
    && str_contains($vipApi, '/api/user/login')
    && str_contains($vipApi, '/api/player/register')
    && str_contains($vipApi, '/api/fichas/saldo/')
    && str_contains($vipApi, '/api/fichas/historial/'));
plataforma_check('el CRM permite configurar VIP y verificar agente sin mostrar el token',
    str_contains($crmUi, 'id="gnVipApiKey"')
    && str_contains($crmUi, 'id="gnVipProbar"')
    && str_contains($crmUi, '$("#gnVipGuardar").disabled = !gnVipSecretStoreReady')
    && str_contains($integrationApi, '\'vip_key_cargada\' => $plataforma === \'ganamos_vip\''));
plataforma_check('solo el admin de cada tenant puede guardar su token',
    str_contains($integrationApi, "if (\$_SERVER['REQUEST_METHOD'] === 'POST') { \$operador = exigir_admin(); }")
    && str_contains($integrationApi, "WHERE db_nombre = ? AND estado = 'activo' LIMIT 1")
    && str_contains($integrationApi, 'ganamosvip_secret_encrypt($apiKey, (int)$cliente[\'id\'], \'api_key\')'));
$estadoIni = strpos($integrationApi, "if (\$_SERVER['REQUEST_METHOD'] === 'GET' && (\$_GET['accion'] ?? '') === 'estado') {");
$estadoFin = $estadoIni === false ? false : strpos($integrationApi, "if (\$_SERVER['REQUEST_METHOD'] === 'POST') {", $estadoIni);
$bloqueEstado = ($estadoIni !== false && $estadoFin !== false)
    ? substr($integrationApi, $estadoIni, $estadoFin - $estadoIni) : '';
plataforma_check('el estado del CRM informa si hay token sin devolverlo ni filtrar cookie/contraseña',
    $bloqueEstado !== ''
    && str_contains($bloqueEstado, "'vip_key_cargada' =>")
    && !str_contains($bloqueEstado, 'agente_api_key_enc')
    && !str_contains($bloqueEstado, 'agente_api_session_enc')
    && !str_contains($bloqueEstado, 'agente_api_password_enc'));

require_once __DIR__ . '/api/config.php';
require_once __DIR__ . '/api/ganamosvip_api.php';
putenv('CRM_SECRET_ENCRYPTION_KEY=test-only-random-encryption-key-0123456789');
try {
    $sealed = ganamosvip_secret_encrypt('vip-token-test', 901, 'api_key');
    plataforma_check('el cifrado VIP roundtrip recupera el token solo dentro del backend',
        ganamosvip_secret_decrypt($sealed, 901, 'api_key') === 'vip-token-test'
        && $sealed !== 'vip-token-test');
    $tampered = substr($sealed, 0, -1) . (substr($sealed, -1) === 'A' ? 'B' : 'A');
    $rejected = false;
    try { ganamosvip_secret_decrypt($tampered, 901, 'api_key'); }
    catch (GanamosVipApiException $e) { $rejected = true; }
    plataforma_check('el cifrado rechaza secretos alterados', $rejected);
    $rechazaOtroTenant = false;
    try { ganamosvip_secret_decrypt($sealed, 902, 'api_key'); }
    catch (GanamosVipApiException $e) { $rechazaOtroTenant = true; }
    plataforma_check('un secreto no se puede descifrar desde otro tenant', $rechazaOtroTenant);
    putenv('CRM_SECRET_ENCRYPTION_KEY=short');
    $rechazaClaveCorta = false;
    try { ganamosvip_secret_encrypt('secret-test', 901, 'api_key'); }
    catch (GanamosVipApiException $e) { $rechazaClaveCorta = true; }
    plataforma_check('el cifrado exige una clave maestra dedicada y suficientemente larga', $rechazaClaveCorta);
} catch (Throwable $e) {
    plataforma_check('el cifrado VIP roundtrip recupera el token solo dentro del backend', false);
    plataforma_check('el cifrado rechaza secretos alterados', false);
}
putenv('CRM_SECRET_ENCRYPTION_KEY');

printf("%s\n%d OK, %d fallas\n", str_repeat('-', 40), $ok, $fail);
exit($fail ? 1 : 0);
