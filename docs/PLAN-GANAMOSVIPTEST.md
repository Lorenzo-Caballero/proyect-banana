# Plan de integración: GanamosViptest

## Objetivo

Crear un entorno de pruebas de CRM para GanamosVIP con la misma experiencia del
CRM Ganamos Online, pero con almacenamiento, credenciales, sesión, bots y datos
separados por plataforma y cliente. No ejecutar cargas ni retiros durante esta
fase.

## Reglas de aislamiento

1. El CRM identifica la plataforma desde la configuración del tenant, nunca
   desde un parámetro modificable del navegador.
2. `GanamosViptest` tendrá su propia fila de cliente, base `gp_ganamosviptest`,
   credenciales y token. No reutilizar la configuración de raíz, Nahuel,
   Leandro ni otra cuenta.
3. El proveedor GanamosVIP tendrá rutas y normalizadores propios. Nunca se
   enviarán sus credenciales a los endpoints de Ganamos Online.
4. Si la plataforma de un tenant no está configurada o no coincide con el
   adaptador del worker, el worker debe quedar detenido y mostrar el motivo.
5. La tabla local de jugadores solo se poblará desde la cuenta y plataforma
   configuradas para ese tenant.

## Plan por etapas

### 1. Preparar el tenant aislado

- Ruta prevista: `ganamoscrm.online/ganamosviptest/`.
- Crear una base exclusiva y un operador administrador propio.
- Incorporar una selección explícita de plataforma al panel de clientes.
- Mantener desactivados los workers hasta que el conector VIP esté listo; el
  aprovisionador actual usa rutas de Ganamos Online y no debe recibir un tenant
  VIP por error.

### 2. Conector GanamosVIP

- Configurar el panel de agentes que funcionó en la sesión autorizada y el host
  de API indicado por el panel, `ganamosvip-api.net`.
- Guardar credenciales y token únicamente en la configuración segura del
  tenant, cifrados y asociados criptográficamente al ID del tenant y al tipo
  de secreto.
- Cada cliente pega su propio token desde la configuración de su CRM, con su
  usuario administrador. El token se guarda en la fila de ese tenant; el CRM
  solo muestra si existe, nunca vuelve a mostrar el valor.
- Implementar un adaptador separado para autenticación, listado/sincronización
  y creación de jugadores.
- Mantener los endpoints descubiertos en el frontend como una ruta de
  compatibilidad hasta confirmar cuáles están cubiertos por la API oficial.

### 3. Pruebas sin dinero

- Verificar que el login identifica al agente correcto.
- Leer la lista vacía y comprobar que sigue vacía en el CRM.
- Con confirmación en el momento de enviar, crear un usuario de prueba y
  verificar su ID, login y aparición solo en `GanamosViptest`.
- Probar consultas de saldo y lectura de movimientos sin crear transacciones.
- No probar cargas ni retiros mientras no haya fichas de test y un flujo
  autorizado específico.

### 4. Globo de chat

- Comprobar el mecanismo admitido por GanamosVIP para incorporar el widget.
- El widget actual se inyecta en el entorno proxificado de Ganamos Online.
  Para GanamosVIP hace falta soporte de inserción del proveedor o un dominio de
  jugador autorizado. El CRM por sí solo no puede agregar un globo a una página
  de terceros.

### 5. Activación

- Desplegar primero solo el tenant de prueba.
- Comprobar aislamiento de base, colas, sesiones, sincronización, login y chat.
- Habilitar cada operación financiera únicamente después de validar su ruta y
  autenticación oficial, con idempotencia y control de resultado ambiguo.

## Evidencia reunida

- La lista de Jugadores en la sesión autorizada del panel hizo `GET
  /api/backoffice/v1/users` y respondió `200` con `count: 0` e `items: []`.
  Esto prueba qué consulta usa la interfaz, pero no autoriza al CRM a usar la
  sesión web del agente como API ni documenta el formato/permiso de ese endpoint.
- El buscador del panel ejecutó `GET
  /api/backoffice/v1/users?offset=0&limit=25&username=…&roles[]=player&statuses[]=ACTIVE`
  para una cuenta inexistente y no devolvió resultados. Es una consulta del
  backoffice autenticado; la Bot API no documenta su autenticación servidor a
  servidor.
- Repetí una lectura sin credenciales del mismo path en el host que el panel
  indica para tokens (`https://ganamosvip-api.net`): respondió `404` con TLS
  válido. El endpoint administrativo del panel no está expuesto en el host de
  Bot API documentado. No hice búsquedas masivas de rutas.
- No se envió ninguna creación de usuario desde el panel y no se creó ningún
  jugador durante esta revisión.
- El panel indica que los tokens deben enviarse a `ganamosvip-api.net`. Ese host
  resuelve y responde por HTTPS; la raíz devuelve `404`. `ganamos.net`, citado
  por el PDF, no resolvió durante la comprobación.
- El aprovisionador local fija actualmente los dominios de Ganamos Online;
  sincronización, alta y fichas también usan rutas de esa plataforma.
- Pruebas locales: `t_registro_tenant.js` 23/23 y `t_bot_tenant.php` 63/63.
  `t_config_tenant.php` no pudo conectarse a MySQL local (no hay servidor
  escuchando en `127.0.0.1:3306`).
- Revisión remota del 29/11/2026: `/opt/goldpaw` sigue en `617caf2` y mantiene
  43 cambios locales/no versionados. Se conservaron intactos. El repositorio
  candidato está en la rama aislada `codex/ganamosviptest`, basada en el último
  `origin/main` (`d9d003c`); se reconciliaron los cambios locales y del VPS en
  los archivos compartidos, sin reemplazar el submódulo `bot` ni las copias de
  seguridad del servidor.
- Aún no se aplicaron migraciones en el VPS ni se publicó la rama candidata.
  Antes de una publicación se debe desplegar mediante una lista explícita de
  archivos y backup, nunca con `git pull` en el árbol de producción modificado.
- Existe en producción `/etc/goldpaw/cripto.key`, con permisos `0640`, dueño
  root y grupo `www-data`. La clave no se imprimió ni se guardó en el repo.
  El adaptador VIP debe leer el mismo archivo persistente que el cifrado del
  colector y derivar una clave con contexto VIP independiente de `JWT_SECRET`.

## Estado

### Checklist

- [x] Definir tenant y base propios (`ganamosviptest` / `gp_ganamosviptest`).
- [x] Alinear el valor predeterminado del paquete automatizado a 1% por carga;
  las tasas guardadas por cliente existente se conservan.
- [x] Añadir plataforma explícita por cliente; clientes actuales conservan
  Ganamos Online por defecto.
- [x] Mostrar la plataforma en el panel de administración.
- [x] Fallar cerrado: el aprovisionador para los workers Online de un tenant
  VIP y muestra el motivo, sin reutilizar credenciales.
- [x] Bloquear el guardado de credenciales Online en el CRM VIP.
- [x] Añadir configuración VIP separada; la API key y la cookie se guardan
  cifradas, y el secreto no se devuelve al navegador.
- [x] Guardar también la contraseña de agente VIP cifrada y dejar nulo el campo
  de contraseña legacy que consume el worker de Ganamos Online.
- [x] Añadir un verificador de cuenta agente que no crea jugadores y abre la
  sesión de API documentada.
- [x] Preparar llamadas HTTPS para saldo, historial y registro; sin seguir
  redirecciones ni desactivar validación de certificados.
- [x] Mantener el formulario Online oculto en el CRM VIP.
- [ ] Aplicar migración y desplegar los cambios.
- [x] Confirmar la clave maestra persistente `/etc/goldpaw/cripto.key` en
  producción (32 bytes aleatorios codificados en base64, fuera del repo).
  El cifrado VIP deriva su propia clave contextual y no reutiliza `JWT_SECRET`.
- [ ] Crear el tenant y su operador CRM aislado.
- [ ] Validar sesión y una consulta protegida con el token emitido por el panel.
- [ ] Integrar el alta VIP con la tabla de usuarios y el flujo de registro CRM.
- [x] Agregar consulta puntual de solo lectura por ID: saldo e historial desde
  el CRM, con el token y la sesión cifrados del tenant.
- [x] Agregar alta puntual mediante el endpoint documentado /api/player/register,
  vinculada al agente del tenant; el CRM devuelve el ID, sin fingir un padrón.
- [x] Conectar cargas y retiros documentados por ID, con confirmación explícita
  y referencia única conservada cuando el resultado no se confirma. Aún no se
  enviaron movimientos reales ni se validó con fichas de prueba.
- [ ] Búsqueda por nombre/listado: el PDF no documenta esa operación. El filtro
  visto en el panel usa `/api/backoffice/v1/users`, pero falta una autenticación
  servidor a servidor confirmada para integrarlo. El CRM no muestra esa opción.
- [ ] Implementar y validar sincronización de saldos e historial tenant.
- [ ] Confirmar vía oficial la inclusión del globo de chat en la página VIP.
- [ ] Pruebas end-to-end sin dinero; alta de usuario solo tras confirmación en
  el momento de enviarla.

### Progreso de implementación local

Se añadieron localmente las migraciones 18 y 19, el selector de plataforma del
panel, la barrera del aprovisionador, la configuración VIP del CRM y el
adaptador para los endpoints documentados. La API key, la contraseña VIP y la
cookie se cifran con AES-256-GCM bajo una derivación contextual de
`/etc/goldpaw/cripto.key`. La clave maestra debe mantenerse estable: si se
cambia, los secretos dejan de poder descifrarse y hay que guardarlos otra vez.
Los archivos del proyecto ya tenían cambios sin commit;
estas modificaciones se aplicaron encima y no se limpió ni revirtió ningún
archivo preexistente.

**Aún no se creó ni desplegó `GanamosViptest`.** La rama `codex/ganamosviptest`
ya contiene la reconciliación local de código, los cambios del VPS seleccionados
y el esqueleto de plataforma/secretos VIP. La clave maestra de producción está
en `/etc/goldpaw/cripto.key` con permisos `0640` y es legible por PHP-FPM; aún
no se aplicaron migraciones ni se desplegó el código. La lista del panel se verificó en el
navegador y está vacía (`count: 0`), pero ese endpoint requiere autorización web
no documentada; no se copiarán cookies del navegador al CRM. No se probó la API
con el token (en la captura aparece enmascarado), no se creó ningún jugador y
no se hicieron cargas ni retiros. Siguen pendientes la sincronización oficial
de jugadores, enlazar altas a la tabla/landing, y confirmar el chat/widget. Por
eso el entorno todavía no puede considerarse funcional de punta a punta ni
desplegarse como reemplazo.

Hasta completar el adaptador, el tenant VIP debe permanecer en validación. No
se deben ofrecer como operativos en ese entorno el padrón/saldos, las altas
automáticas, depósitos/retiros, historial real ni chat contextual de jugador.
El aprovisionador ya detiene los workers de Ganamos Online para VIP; esa guarda
no equivale a una integración VIP ni a un bloqueo backend general de todas las
acciones del CRM.

El token no se incluye en este documento ni en el repositorio. No se leyó ni
se imprimió desde el navegador; deberá introducirse en el formulario del tenant
cuando esté desplegado.
