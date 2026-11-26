# -*- coding: utf-8 -*-
"""t_waf_reintento.py -- que un challenge del WAF no cueste 5 o 15 minutos.

EL PROBLEMA (medido el 18/09/2026 en produccion). El WAF (ServicePipe) desafia
de a ratos y contesta 200 con HTML. Cada vez que eso pasaba, la tarea entera se
abandonaba y se reintentaba "en la proxima vuelta" -- que para el espejo de
saldos son 5 minutos y para el libro 15. En una hora de log:

    20:14:14  espejo de saldos: challenge del WAF
    20:20:08  espejo de saldos: challenge del WAF
    20:25:14  espejo de saldos: challenge del WAF
    20:25:15  saldos activos:   challenge del WAF

TRES de seis pasadas muertas. Un jugador recien creado estuvo veinte minutos
sin aparecer en el CRM y el operador tuvo que cargarle a mano.

POR QUE REINTENTAR ES SEGURO, que es lo unico que hace esto posible: un
challenge PRUEBA que la request no llego al backend -- la contesto el WAF, que
esta delante. Repetirla no puede duplicar nada.

Y POR QUE SOLO EN LECTURAS, que es lo que este archivo vigila de verdad: en un
aprobar, un rechazar o un retiro, una respuesta ilegible NO prueba que no haya
pasado nada, y reintentar a ciegas paga dos veces. El test posicional del final
falla si alguien envuelve una escritura con esto.

    python t_waf_reintento.py
"""
import ast, io, os, sys

RUTA = os.path.join('colector', 'aprobar_cargas.py')
fuente = io.open(RUTA, encoding='utf-8').read()
arbol = ast.parse(fuente)

ok = 0
fallas = 0


def chequear(que, cond, detalle=''):
    global ok, fallas
    if cond:
        ok += 1
        print('  OK    %s' % que)
    else:
        fallas += 1
        print('  FALLA %s   %s' % (que, detalle))


# ---------------------------------------------------------------------------
# Se saca leer_json del archivo y se corre de verdad, con un panel de mentira.
# ---------------------------------------------------------------------------
fn = next(n for n in arbol.body
          if isinstance(n, ast.FunctionDef) and n.name == 'leer_json')


class DesafioWAF(RuntimeError):
    pass

class LimitePanel(RuntimeError):
    def __init__(self, mensaje, retry_after_s=0):
        super().__init__(mensaje)
        self.retry_after_s = retry_after_s


class Panel:
    """Un panel que contesta lo que se le diga, y cuenta cuantas veces le
    preguntaron. `respuestas` es una lista: 'waf' es un challenge."""

    def __init__(self, respuestas):
        self.respuestas = list(respuestas)
        self.pedidos = 0
        self.despejes = 0

    # lo que aprobar_cargas llama como ctx.request.get(...)
    @property
    def request(self):
        return self

    def get(self, url, **kw):
        self.pedidos += 1
        r = self.respuestas.pop(0) if self.respuestas else 'ok'
        if r == 'waf':
            raise DesafioWAF('el panel devolvio HTML (challenge del WAF)')
        return {'dato': r}


def correr(respuestas, intentos=3):
    panel = Panel(respuestas)
    dormido = {'s': 0.0}

    class _Log:
        def info(self, *a, **k): pass
        def warning(self, *a, **k): pass

    ns = {
        '_json': lambda x: x,
        'DesafioWAF': DesafioWAF,
        'LimitePanel': LimitePanel,
        'WAF_LECTURA_INTENTOS': intentos,
        'WAF_ESPERAS_S': [0, 0, 0],   # sin dormir: el test mide intentos, no relojes
        # El contador de challenges de la pasada, que leer_json incrementa para
        # que salud_colector.php sepa cuanto nos esta peleando el WAF.
        'PASADA': {'challenges': 0},
        '_panel_lectura_permitida': lambda que: True,
        '_panel_lectura_ok': lambda: None,
        '_pausar_panel': lambda motivo, retry_after_s=0: 120,
        'time': type('t', (), {'sleep': staticmethod(
            lambda s: dormido.__setitem__('s', dormido['s'] + s))}),
        '_despejar_waf': lambda ctx: (setattr(ctx, 'despejes', ctx.despejes + 1), True)[1],
        'log': _Log(),
    }
    exec(compile(ast.Module(body=[fn], type_ignores=[]), '<t>', 'exec'), ns)
    global ns_ultimo
    ns_ultimo = ns
    try:
        d = ns['leer_json'](panel, 'http://x', 'prueba')
        return panel, d, None
    except Exception as e:
        return panel, None, e


ns_ultimo = {}


print('\n=== 0. UN detector del 200 falso, con TODAS las firmas ===')
# EL 200 FALSO ES EL PROBLEMA ENTERO: ServicePipe no devuelve 403, devuelve 200
# con una pagina que redirige. Mirar el codigo HTTP no sirve; hay que mirar el
# cuerpo.
#
# Estaba escrito CUATRO VECES con reglas distintas, y ninguna de las cuatro
# reconocia la firma del <noscript> con refresh -- que el test del deposito
# exige desde hace semanas. Un challenge con esa forma no se detectaba: no se
# reintentaba, y la carga caia en 'revisar' esperando a una persona en vez de
# salir sola. Con poco volumen se nota poco; escalando es la diferencia entre
# una bandeja vacia y una llena de cosas que se resolvian solas.
_ech = next(n for n in arbol.body
            if isinstance(n, ast.FunctionDef) and n.name == 'es_challenge')
nsd = {}
exec(compile(ast.Module(body=[_ech], type_ignores=[]), '<t>', 'exec'), nsd)
es_challenge = nsd['es_challenge']

for firma, cuerpo in [
    ('doctype html',        '<!DOCTYPE html><html><body>...</body></html>'),
    ('el nombre del WAF',   '<div>Powered by ServicePipe</div>'),
    ('la URL del desafio',  '<html><script src="/exhkqyad123.js"></script></html>'),
    ('noscript + refresh',  '<html><head><noscript><meta http-equiv="refresh" '
                            'content="0; url=/abc"></noscript></head></html>'),
]:
    chequear('reconoce la firma: %s' % firma, es_challenge(cuerpo) is True,
             'si no se reconoce, no se reintenta y la operacion queda esperando a una persona')

# Cloudflare documenta cf-mitigated: challenge como marca de todas sus
# Challenge Pages, incluso cuando el cuerpo cambia. La señal es independiente
# del HTML y permite clasificar también respuestas 403.
chequear('reconoce la cabecera oficial de Cloudflare aunque el cuerpo sea opaco',
         es_challenge('respuesta opaca', {'cf-mitigated': 'challenge'}) is True)
chequear('no confunde otros valores de cf-mitigated con un challenge',
         es_challenge('{"status":0}', {'cf-mitigated': 'none'}) is False)

# Y LO QUE NO ES CHALLENGE, que importa igual o mas: repetir una escritura solo
# es seguro cuando SABEMOS que no llego al backend.
for que, cuerpo in [
    ('la respuesta buena del panel', '{"status":0,"result":{}}'),
    ('un error del backend en JSON', '{"status":1,"error_message":"Unauthorized"}'),
    ('una pagina de error cualquiera', '<html><body>502 Bad Gateway</body></html>'),
    ('un cuerpo vacio', ''),
]:
    chequear('NO confunde con challenge: %s' % que, es_challenge(cuerpo) is False,
             'reintentar algo que si llego al backend es lo unico que paga dos veces')

print('\n=== 1. Lo normal no cambia ===')
panel, d, err = correr(['ok'])
chequear('sin challenge, una sola llamada', panel.pedidos == 1 and err is None,
         'pedidos=%s' % panel.pedidos)

print('\n=== 2. Un challenge suelto se reintenta y sale ===')
panel, d, err = correr(['waf', 'ok'])
chequear('el segundo intento devuelve el dato', err is None and d == {'dato': 'ok'},
         'err=%s d=%s' % (err, d))
chequear('y fueron dos llamadas, no una', panel.pedidos == 2, 'pedidos=%s' % panel.pedidos)
chequear('el primer reintento NO recarga la pagina', panel.despejes == 0,
         'recargar el panel son ~3 s; el challenge suelto no los necesita')

print('\n=== 3. Si insiste, se despeja con el navegador ===')
# `ctx.request` no ejecuta JavaScript: puede llevar la cookie de clearance que
# ya tiene, pero no conseguir una nueva. Se fuerza una renovacion en Chromium
# cuando la rafaga persiste y luego quedan lecturas para recuperarse.
panel, d, err = correr(['waf', 'waf', 'waf', 'ok'], intentos=4)
chequear('el cuarto intento sale', err is None and d == {'dato': 'ok'})
chequear('y antes se recargo la pagina del panel UNA vez', panel.despejes == 1,
         'despejes=%s' % panel.despejes)
panel, d, err = correr(['waf', 'ok'], intentos=4)
chequear('pero una rafaga corta no paga esa recarga', panel.despejes == 0,
         'son 3 s y el caso normal se resuelve solo esperando')

print('\n=== 4. Si el WAF no afloja, se rinde (no queda girando) ===')
panel, d, err = correr(['waf'] * 9, intentos=4)
chequear('levanta DesafioWAF', isinstance(err, DesafioWAF), 'err=%r' % err)
chequear('despues de exactamente 4 intentos', panel.pedidos == 4,
         'pedidos=%s -- de mas se come el minuto del cron' % panel.pedidos)

# Y que quede contado: es lo que salud_colector.php usa para saber cuanto nos
# esta peleando el WAF, y lo que se ve en salud_bot.php sin entrar al VPS.
chequear('cada challenge queda contado para el indicador de salud',
         ns_ultimo.get('PASADA', {}).get('challenges', 0) == 4,
         'challenges=%s' % ns_ultimo.get('PASADA', {}).get('challenges'))

print('\n=== 4b. La espera CRECE, que es lo que deja pasar la rafaga ===')
# El 18/09 se bajo a una espera fija de 0,5 s razonando que "el challenge es por
# request y la siguiente pasa". El primer barrido con ese valor se quedo sin
# intentos en la pagina 1, con tres challenges en cinco segundos: se resolvian
# en el segundo intento POR la espera, no a pesar de ella.
esperas = [n for n in ast.walk(arbol)
           if isinstance(n, ast.Assign)
           and any(getattr(x, 'id', '') == 'WAF_ESPERAS_S' for x in n.targets)]
chequear('las esperas son una lista, no un numero fijo', len(esperas) == 1)
valores = [v.value for v in esperas[0].value.elts] if esperas else []
chequear('y cada una es mas larga que la anterior',
         len(valores) >= 3 and all(valores[i] < valores[i + 1]
                                   for i in range(len(valores) - 1)),
         'valores=%s' % valores)
chequear('la rafaga recibe pausas crecientes y cuatro oportunidades',
         len(valores) >= 4 and valores[0] >= 1.5,
         'con pausas cortas se agotaban los intentos durante la misma rafaga')

print('\n=== 4c. Una respuesta desconocida nunca parece un fin de lista ===')
_items = next(n for n in arbol.body
              if isinstance(n, ast.FunctionDef) and n.name == '_usuarios_items')
_estrictos = next(n for n in arbol.body
                  if isinstance(n, ast.FunctionDef) and n.name == '_usuarios_items_estrictos')
ns_items = {'RespuestaPanelInvalida': RuntimeError}
exec(compile(ast.Module(body=[_items, _estrictos], type_ignores=[]), '<t>', 'exec'), ns_items)
chequear('un [] del panel es una pagina vacia valida',
         ns_items['_usuarios_items_estrictos']([], 'test') == [])
try:
    ns_items['_usuarios_items_estrictos']({'error': 'login'}, 'test')
except RuntimeError:
    chequear('un JSON sin lista se rechaza, no se vuelve []', True)
else:
    chequear('un JSON sin lista se rechaza, no se vuelve []', False)
try:
    ns_items['_usuarios_items_estrictos']([{'balance': 1}], 'test')
except RuntimeError:
    chequear('filas sin usuario se rechazan', True)
else:
    chequear('filas sin usuario se rechazan', False)

_json_fn = next(n for n in arbol.body
                if isinstance(n, ast.FunctionDef) and n.name == '_json')
ns_json = {'es_challenge': es_challenge, 'DesafioWAF': DesafioWAF,
           'RespuestaPanelInvalida': type('RespuestaPanelInvalida', (RuntimeError,), {})}
exec(compile(ast.Module(body=[_json_fn], type_ignores=[]), '<t>', 'exec'), ns_json)
class RespuestaFake:
    def __init__(self, status, payload):
        self.status = status
        self.ok = 200 <= status < 300
        self.payload = payload
    def text(self): return str(self.payload)
    def json(self): return self.payload

try:
    ns_json['_json'](RespuestaFake(503, {'error': 'temporario'}))
except DesafioWAF:
    chequear('un HTTP 503 vuelve al circuito seguro de reintentos', True)
else:
    chequear('un HTTP 503 vuelve al circuito seguro de reintentos', False)
try:
    ns_json['_json'](RespuestaFake(401, {'error': 'sesion vencida'}))
except ns_json['RespuestaPanelInvalida']:
    chequear('un HTTP 401 no se confunde con lista vacia ni challenge', True)
else:
    chequear('un HTTP 401 no se confunde con lista vacia ni challenge', False)

f_activos = next(n for n in arbol.body
                 if isinstance(n, ast.FunctionDef) and n.name == 'refrescar_saldos_activos')
chequear('el barrido activo limita la rafaga de consultas al panel',
         any(isinstance(n, ast.Name) and n.id == 'ACTIVOS_PAUSA_S'
             for n in ast.walk(f_activos))
         and any(isinstance(n, ast.Attribute) and n.attr == 'sleep'
                 for n in ast.walk(f_activos)))

# ---------------------------------------------------------------------------
print('\n=== 5. NUNCA una escritura ===')
# La regla que sostiene todo esto. Escrito como test y no como comentario
# porque el dia que alguien "mejore" el reintento envolviendo un aprobar, el
# precio es una carga aprobada dos veces.
ESCRITURAS = ['aprobar', 'rechazar', 'retirar_del_jugador', 'fijar_bono', 'confirmar']
for nombre in ESCRITURAS:
    f = next((n for n in arbol.body
              if isinstance(n, ast.FunctionDef) and n.name == nombre), None)
    if f is None:
        chequear('existe %s()' % nombre, False, 'se renombro: revisar este test')
        continue
    usa = any(isinstance(n, ast.Name) and n.id == 'leer_json' for n in ast.walk(f))
    chequear('%s() no reintenta sola' % nombre, not usa,
             'una respuesta ilegible NO prueba que no haya pasado nada')

# Y del otro lado: que las lecturas SI lo usen, o este archivo no prueba nada.
print('\n=== 6. Y si en todas las lecturas ===')
for nombre, donde in [('_usuarios_paginas', 'el espejo de saldos'),
                      ('_libro_paginas', 'el libro de operaciones'),
                      ('refrescar_saldos_activos', 'el saldo de los que hablan ahora'),
                      ('revisar_stock', 'nuestro stock de fichas')]:
    f = next((n for n in arbol.body
              if isinstance(n, ast.FunctionDef) and n.name == nombre), None)
    usa = f is not None and any(isinstance(n, ast.Name) and n.id == 'leer_json'
                                for n in ast.walk(f))
    chequear('%s sobrevive un challenge' % donde, usa)

# Las solicitudes llevan el reintento a mano (conservan el chequeo de r.ok),
# asi que se busca distinto.
f = next(n for n in arbol.body
         if isinstance(n, ast.FunctionDef) and n.name == 'traer_solicitudes')
chequear('las cargas pendientes tambien',
         any(isinstance(n, ast.Name) and n.id == 'WAF_LECTURA_INTENTOS' for n in ast.walk(f)),
         'es la lectura de la plata: un challenge le cuesta un minuto al jugador')

# ---------------------------------------------------------------------------
print('\n=== 6b. La peticion (la plata) NO se frena por una pausa de WAF ===')
# "Las peticiones aparecen tarde": durante una pausa del WAF, traer_solicitudes
# se saltaba ENTERA --misma bolsa que los 3.000 saldos-- y el jugador quedaba
# invisible toda la escalada del fusible. Ahora usa _panel_lectura_prioritaria:
# un challenge de WAF se intenta igual (la siguiente request suele pasar), pero
# un rate_limit (429 + retry-after) si la frena.
chequear('traer_solicitudes usa la puerta PRIORITARIA, no la auxiliar',
         any(isinstance(n, ast.Name) and n.id == '_panel_lectura_prioritaria'
             for n in ast.walk(f)) and
         not any(isinstance(n, ast.Name) and n.id == '_panel_lectura_permitida'
                 for n in ast.walk(f)),
         'si vuelve a _panel_lectura_permitida, la pausa de saldos vuelve a tapar la plata')

import types
_fn = next(n for n in arbol.body
           if isinstance(n, ast.FunctionDef) and n.name == '_panel_lectura_prioritaria')

def _correr_prioritaria(restante, motivo):
    ns = {
        'PASADA': {},
        '_espera_panel_restante': lambda: restante,
        '_estado_panel_leer': lambda: {'motivo': motivo},
        'log': types.SimpleNamespace(warning=lambda *a, **k: None),
    }
    exec(compile(ast.Module([_fn], []), RUTA, 'exec'), ns)
    return ns['_panel_lectura_prioritaria']('solicitudes pendientes')

chequear('sin pausa activa: lee', _correr_prioritaria(0, 'waf') is True)
chequear('pausa por WAF: lee IGUAL (la siguiente request suele pasar)',
         _correr_prioritaria(120, 'waf') is True,
         'es la lectura de la plata; frenarla deja al jugador invisible minutos')
chequear('pausa por rate_limit: NO lee (el panel dijo 429, pegarle empeora)',
         _correr_prioritaria(120, 'rate_limit') is False)

# ---------------------------------------------------------------------------
print('\n=== 7. El espejo reintenta por PAGINA, no toda la lista ===')
# Son ~62 paginas y casi un minuto de trabajo: si el challenge pega en la 50,
# volver a empezar no entra en el minuto del cron.
f = next(n for n in arbol.body
         if isinstance(n, ast.FunctionDef) and n.name == '_usuarios_paginas')
dentro_del_while = any(
    any(isinstance(x, ast.Name) and x.id == 'leer_json' for x in ast.walk(n))
    for n in ast.walk(f) if isinstance(n, ast.While))
chequear('la llamada con reintento esta adentro del bucle', dentro_del_while,
         'envolver la funcion entera cuesta las 50 paginas que ya salieron bien')


# ---------------------------------------------------------------------------
print('\n=== 7b. El buen momento es para el que esta hablando ===')
# Medido el 18/09/2026: el barrido completo se trabo en la pagina 0 y quemo 12
# segundos de reintentos; justo despues, el refresco del unico jugador activo
# se comio el challenge tambien. En la pasada anterior, sin barrido en el
# medio, habia salido al primer intento.
#
# No hay dependencia entre los dos, asi que el orden es libre. Y si hay que
# elegir a quien le toca el buen momento, le toca al que esta hablando: su
# saldo es el que el bot va a usar para contestarle AHORA.
_main = next(n for n in arbol.body
             if isinstance(n, ast.FunctionDef) and n.name == 'main')
cuerpo_main = ast.get_source_segment(fuente, _main) or ''
i_act = cuerpo_main.find('refrescar_saldos_activos(ctx')
i_esp = cuerpo_main.find('sincronizar_usuarios(ctx, args.ver)')
chequear('los saldos de los activos van ANTES del barrido completo',
         i_act != -1 and i_esp != -1 and i_act < i_esp,
         'los otros 3.000 pueden esperar cinco minutos mas')

print('\n=== 8. El barrido tiene presupuesto de tiempo ===')
# MEDIDO EL 18/09/2026, primera hora con el reintento puesto: el WAF desafia
# cada 5-7 paginas, y con eso el barrido de 62 paginas paso de 53 a 68
# segundos. El cron corre cada minuto con `flock -w 45`, o sea que una pasada
# de mas de ~105 s le hace perder el turno a la siguiente -- y en esa siguiente
# van las cargas y los retiros, que es la plata.
f = next(n for n in arbol.body
         if isinstance(n, ast.FunctionDef) and n.name == '_usuarios_paginas')
fuente_fn = ast.get_source_segment(fuente, f) or ''
chequear('corta si se pasa del presupuesto', 'USUARIOS_MAX_SEG' in fuente_fn,
         'sin esto un dia peor de WAF le come la pasada a las cargas')
chequear('y guarda lo que alcanzo a leer',
         'completo = False' in fuente_fn and 'break' in fuente_fn)

print('\n=== 9. Y retoma donde quedo ===')
# Sin esto se leerian siempre las mismas primeras 1.500 filas y los ultimos
# --los jugadores mas nuevos, justo los que importan-- no se espejarian nunca.
chequear('arranca donde termino el anterior', '_pagina_inicial()' in fuente_fn)

# Y el otro motivo para retomar: que el WAF se plante en UNA pagina. Medido el
# 18/09: se planto en la 9 y agoto los cuatro intentos, y con eso se
# descartaban las nueve anteriores -- 450 jugadores que ya estaban leidos.
chequear('si el WAF se planta en una pagina, no se pierden las anteriores',
         'if not todos:' in fuente_fn and 'raise' in fuente_fn,
         'guardar 450 lecturas buenas es mejor que tirarlas')
chequear('y al llegar al final vuelve a cero',
         '_guardar_pagina(0)' in fuente_fn,
         'si no, las primeras paginas se quedan sin leer para siempre')

# Las dos funciones de la marca se corren de verdad: son tres lineas y un
# archivo, pero si se equivocan el espejo se queda mirando media tabla.
import tempfile, time as _t
ns2 = {'os': os, 'time': _t}
for nombre in ('_pagina_inicial', '_guardar_pagina'):
    g = next(n for n in arbol.body
             if isinstance(n, ast.FunctionDef) and n.name == nombre)
    exec(compile(ast.Module(body=[g], type_ignores=[]), '<t>', 'exec'), ns2)
marca = os.path.join(tempfile.gettempdir(), 'gp_test_pagina')
ns2['_USUARIOS_PAGINA'] = marca
if os.path.exists(marca):
    os.remove(marca)
chequear('sin marca, arranca en la pagina 0', ns2['_pagina_inicial']() == 0)
ns2['_guardar_pagina'](37)
chequear('guarda y devuelve donde quedo', ns2['_pagina_inicial']() == 37)
ns2['_guardar_pagina'](0)
chequear('un barrido completo la vuelve a cero', ns2['_pagina_inicial']() == 0)
# Una marca olvidada no puede dejar las primeras paginas sin leer para siempre.
ns2['_guardar_pagina'](50)
os.utime(marca, (_t.time() - 3600, _t.time() - 3600))
chequear('una marca de hace una hora se ignora', ns2['_pagina_inicial']() == 0,
         'si no, un corte raro deja media tabla sin espejar para siempre')
os.remove(marca)

# ---------------------------------------------------------------------------
print('\n=== 10. Retry-After se respeta aunque supere el backoff local ===')
# PANEL_LIMITE_MAX_S limita nuestro backoff. No debe recortar la espera que el
# propio servidor pide: volver antes de Retry-After vuelve a provocar el WAF.
from email.utils import parsedate_to_datetime
import json as _json_std, random as _random_std, tempfile as _tempfile_std, time as _time_std
_ra = next(n for n in arbol.body
           if isinstance(n, ast.FunctionDef) and n.name == '_retry_after')
_pause = next(n for n in arbol.body
              if isinstance(n, ast.FunctionDef) and n.name == '_pausar_panel')
_state = next(n for n in arbol.body
              if isinstance(n, ast.FunctionDef) and n.name == '_estado_panel_leer')
class RespuestaRetryAfter:
    headers = {'Retry-After': '3600'}
ns_ra = {
    'getattr': getattr, 'next': next, 'str': str, 'float': float, 'max': max,
    'min': min, 'int': int, 'time': _time_std,
    'parsedate_to_datetime': parsedate_to_datetime,
    'PANEL_RETRY_AFTER_MAX_S': 86400,
}
exec(compile(ast.Module(body=[_ra], type_ignores=[]), '<t>', 'exec'), ns_ra)
espera_ra = ns_ra['_retry_after'](RespuestaRetryAfter())
chequear('un Retry-After de 3600 s no se recorta al límite local de 900',
         espera_ra == 3600, 'espera calculada=%s' % espera_ra)

_path_ra = os.path.join(_tempfile_std.gettempdir(), 'gp_test_retry_after.json')
if os.path.exists(_path_ra): os.remove(_path_ra)
ns_pause = {
    'os': os, 'json': _json_std, 'time': _time_std, 'random': _random_std,
    'PANEL_LIMITE_BASE_S': 120, 'PANEL_LIMITE_MAX_S': 900,
    'PANEL_RETRY_AFTER_MAX_S': 86400, 'PANEL_WAF_BASE_S': 60,
    'PANEL_ESTADO_ARCHIVO': _path_ra, 'PANEL_LIMITE_HASTA': 0.0,
    'log': type('L', (), {'warning': staticmethod(lambda *a, **k: None)})(),
}
exec(compile(ast.Module(body=[_state, _pause], type_ignores=[]), '<t>', 'exec'), ns_pause)
ns_pause['_estado_panel_leer'] = lambda: {}  # racha inicial determinista
delay_ra = ns_pause['_pausar_panel']('rate_limit', espera_ra)
chequear('el fusible persiste al menos la espera indicada por Ganamos',
         delay_ra >= 3600, 'pausa calculada=%s' % delay_ra)
if os.path.exists(_path_ra): os.remove(_path_ra)

print('\n---------------------------------------')
print('%d OK, %d fallas' % (ok, fallas))
sys.exit(1 if fallas else 0)
