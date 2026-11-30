#!/usr/bin/env python3
"""
aprobar_cargas.py — Aprueba solas las cargas que el jugador pide desde el boton
                    "Depositos" de la plataforma, cuando la transferencia ya
                    entro y se puede probar cual es.

EL AGUJERO QUE TAPA
El jugador tiene dos formas de cargar fichas:

  camino B (el nuestro)  chatbot -> alias -> transfiere -> mail -> pagos.php
                         -> el matcher la casa contra la tabla `recargas`

  camino A (este)        boton "Depositos" DENTRO de la plataforma -> la
                         solicitud queda en el panel de agentes -> transfiere
                         -> un agente la aprueba A MANO

El camino A no lo procesaba nadie, y no es que tardara: los pagos de ese camino
NO PUEDEN CASAR NUNCA. El matcher cruza cada transferencia contra `recargas`, y
una carga pedida desde la plataforma no crea ninguna fila ahi. Por construccion
caen todas en `pagos.estado='revision'` y se acumulan.

DE DONDE SALE ESTE ARCHIVO
Reemplaza a ganamos_bot.py + ganamos_conciliador.py, que hacian esto y nunca se
prendieron. El motivo estaba en su propio docstring: "regala fichas sin
verificar transferencias reales, solo tiene sentido despues de sumar el modulo
de verificacion por mail". Ese modulo (colector de mails + tabla `pagos` + el
matcher) ya existe, asi que ahora si se puede.

Lo que cambia respecto de aquellos:

  - La DECISION no esta aca. El worker es un brazo: lee el panel, manda la
    lista al CRM, hace lo que le dicen e informa. Cruzar en Python significaba
    tener DOS matchers (colector/matcher.py y el de recargas_lib.php) que se
    fueron separando -- el de PHP aprendio distancia de edicion y el otro no.
  - Sin SESSION_COOKIE. Usa el contexto de Playwright con sesion persistida,
    igual que ejecutar_cargas.py y sync_bancos.py. Una cookie que alguien
    renueva a mano se vence de noche y el sistema se para en silencio.

ACA SE MUEVE PLATA. Los tres estados finales, igual que en ejecutar_cargas.py:

    aprobada -> el panel la acepto. Se consume la transferencia.
    error    -> el panel la RECHAZO, con certeza. Se SUELTA la transferencia
                para que respalde otra solicitud.
    revisar  -> no sabemos si entro. NO se suelta nada y no se reintenta:
                soltarla podria acreditarsela a otro mientras esta ya se
                aprobo, y reaprobar es acreditar dos veces.

Cualquier duda cae en 'revisar'. Que un operador pierda dos minutos es mucho
mas barato que acreditar dos veces.

NUNCA RECHAZA UNA SOLICITUD. Si pasa el tiempo y la plata no llego, la deja
marcada para que la mire una persona. El endpoint de rechazo del panel no esta
capturado, y rechazar es destructivo: si el mail del banco se demoro,
estariamos cancelando una carga que si se pago.

    python aprobar_cargas.py               una pasada
    python aprobar_cargas.py --ver         muestra que haria, sin tocar nada
    python aprobar_cargas.py --loop 60     cada 60 segundos

COMO DEJARLO CORRIENDO (cron del VPS, cada minuto)

    * * * * * flock -n /tmp/gp_panel.lock sh -c "docker cp \
              /opt/goldpaw/colector/. altas-ganamoscrm:/app/ && \
              docker exec -e MODE=LIVE altas-ganamoscrm python /app/aprobar_cargas.py" \
              >> /var/log/goldpaw-aprobar.log 2>&1

El `docker cp` en cada corrida es a proposito: estos scripts no estan dentro de
la imagen, asi que si alguien recrea el contenedor desaparecen. Copiarlos
siempre los mantiene al dia con lo que bajo el ultimo deploy.

Y se copia la CARPETA (`colector/.`), no el archivo suelto: estos workers ya
comparten un modulo (panel_url.py) y con el copiado archivo por archivo el
primero que agregue otro lo va a olvidar, dejando un ImportError que solo se ve
cuando el cron ya corrio.

EL LOCK ES COMPARTIDO CON ejecutar_cargas.py, Y TIENE QUE SEGUIR SIENDOLO.
`gp_panel.lock` es el mismo archivo en los dos crons, no uno por script. Los dos
corren cada minuto en el MISMO contenedor y levantan un navegador con la MISMA
sesion del panel; con locks separados nada impide que corran a la vez, y ahi
pasan dos cosas malas: dos logins simultaneos sobre la misma cuenta de agente
(la plataforma invalida uno) y dos procesos escribiendo el archivo de sesion al
reloguear, que lo puede dejar corrupto y tirar abajo a los dos.

Serializarlos no cuesta nada: cada uno tarda segundos. Si alguna vez se agrega
otro worker que toque el panel, va con este mismo lock.

.env:
    API_URL, API_KEY          API_KEY = BOT_API_KEY del server
    MODE                      DRY_RUN (default) | SAFE | LIVE
    TEST_USERS_WHITELIST      usuarios que SAFE si aprueba, separados por coma
    DIAS_VENTANA              dias hacia atras que se miran (default 30)
"""

import argparse
import json
import logging
import os
import random
import tempfile
from email.utils import parsedate_to_datetime
from urllib.parse import quote, urlencode
import sys
import time
from datetime import datetime, timedelta

from dotenv import load_dotenv
from playwright.sync_api import sync_playwright

# Los helpers de login viven en el bot (otro repo, montado al lado en la imagen
# `ganamos-bot`). Se importan en vez de copiarse: ahi esta resuelto el challenge
# del WAF y la sesion persistida.
for _ruta in ("/app", "/opt/goldpaw/bot", os.path.join(os.path.dirname(__file__), "..", "bot")):
    if os.path.isfile(os.path.join(_ruta, "bot_crear_jugador.py")):
        sys.path.insert(0, os.path.abspath(_ruta))
        break
try:
    import bot_crear_jugador as bot
except ImportError:
    sys.exit("No encuentro bot_crear_jugador.py (los helpers de login del panel).\n"
             "Este script corre dentro de la imagen `ganamos-bot`. Ver la cabecera.")

load_dotenv()
logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s",
                    datefmt="%d/%m %H:%M:%S")
log = logging.getLogger("aprobar")

# Salen de PANEL_URL (el .env del bot), que ya viene por `bot`: mover el panel
# tiene que ser UN cambio. Hardcodeados apuntaban a la instalacion vieja, donde
# esta sesion no vale, y no se aprobaba ninguna carga del camino A.
# La URL del panel sale de panel_url.resolver(): prefiere lo que exporte el bot
# y, si no lo exporta, la deduce del MISMO .env con el que se loguea. Ver el
# docblock de panel_url.py -- depender de `bot.PANEL_API` a secas tumbaba este
# worker con un AttributeError cuando la copia dentro del contenedor no tenia
# esa constante, y con el los dos caminos de carga.
from panel_url import resolver as _resolver_panel
PANEL_API, USERS_URL = _resolver_panel(bot)
SOLICITUDES  = f"{PANEL_API}/agent_admin/payment/requests/"

MODE = os.environ.get("MODE", "DRY_RUN").upper()
WHITELIST = [u.strip() for u in os.environ.get("TEST_USERS_WHITELIST", "").split(",") if u.strip()]

# type == 0 es deposito. El listado mezcla depositos y retiros, y aprobar un
# retiro por error SACA plata. Se filtra aca y otra vez del lado del server.
TIPO_DEPOSITO = 0
SOLICITUDES_POR_PAGINA = 50
SOLICITUDES_MAX_PAGINAS = int(os.environ.get("SOLICITUDES_MAX_PAGINAS", "200"))

# Cuanto tiene que llevar una transferencia sin poder asignarse para que valga
# la pena avisar. Tiene que ser mayor que el intervalo de este worker: si fuera
# mas corto, avisaria de pagos que la proxima pasada iba a resolver, que es
# exactamente la falsa alarma que se vino a sacar.
#
# 3 minutos con el worker corriendo cada minuto (ver DEPLOY.md) son tres
# pasadas completas antes de molestar a nadie. Del otro lado hay una persona
# que ya transfirio y esta esperando, asi que tampoco conviene estirarlo: el
# margen es para no avisar de mas, no para demorar el aviso que sirve.
MINUTOS_SIN_RESOLVER = int(os.environ.get("MINUTOS_SIN_RESOLVER", "3"))


class DesafioWAF(RuntimeError):
    """La respuesta no fue JSON: casi seguro un challenge del WAF (ServicePipe)
    en vez de la respuesta real. No se marca nada y se reintenta despues."""


class RespuestaPanelInvalida(RuntimeError):
    """El panel respondio, pero el payload no tiene la forma esperada."""


class LimitePanel(RuntimeError):
    """Ganamos aplico rate limit; no es un challenge y no se debe insistir."""

    def __init__(self, mensaje: str, retry_after_s: float = 0):
        super().__init__(mensaje)
        self.retry_after_s = max(0.0, float(retry_after_s or 0))


# Fusible persistente por colector. El estado queda en el volumen /datos para
# sobrevivir reinicios. Ante un rate limit o challenges consecutivos dejamos de
# consultar, respetamos Retry-After y no rotamos host/sesión para eludirlo.
PANEL_LIMITE_BASE_S = max(30, int(os.environ.get("PANEL_LIMITE_BASE_S", "120")))
PANEL_LIMITE_MAX_S = max(PANEL_LIMITE_BASE_S, int(os.environ.get("PANEL_LIMITE_MAX_S", "900")))
# Retry-After is a server instruction, not our exponential-backoff ceiling.
# Honor it (up to one day for a malformed/extreme response) even when it is
# longer than PANEL_LIMITE_MAX_S; otherwise the collector retries too early.
PANEL_RETRY_AFTER_MAX_S = max(PANEL_LIMITE_MAX_S, min(86400, int(os.environ.get("PANEL_RETRY_AFTER_MAX_S", "86400"))))
PANEL_WAF_BASE_S = max(30, int(os.environ.get("PANEL_WAF_BASE_S", "60")))
PANEL_LIMITE_HASTA = 0.0
PANEL_ESTADO_ARCHIVO = os.environ.get(
    "PANEL_ESTADO_ARCHIVO",
    "/datos/panel_rate_limit.json" if os.path.isdir("/datos")
    else os.path.join(tempfile.gettempdir(), "gp_panel_rate_limit.json"),
)


def _estado_panel_leer() -> dict:
    try:
        with open(PANEL_ESTADO_ARCHIVO, "r", encoding="utf-8") as f:
            d = json.load(f)
        return d if isinstance(d, dict) else {}
    except Exception:
        return {}


def _espera_panel_restante() -> int:
    estado = _estado_panel_leer()
    hasta_memoria = time.time() + max(0.0, PANEL_LIMITE_HASTA - time.monotonic())
    return max(0, int(max(float(estado.get("hasta_epoch") or 0), hasta_memoria) - time.time() + 0.999))


def _pausar_panel(motivo: str, retry_after_s: float = 0) -> int:
    """Abre el fusible con backoff creciente y guarda su vencimiento en /datos."""
    global PANEL_LIMITE_HASTA
    ahora = time.time()
    estado = _estado_panel_leer()
    misma_racha = ahora - float(estado.get("ultimo_error_epoch") or 0) < 1800
    racha = min(8, int(estado.get("racha") or 0) + 1) if misma_racha else 1
    base = PANEL_LIMITE_BASE_S if motivo == "rate_limit" else PANEL_WAF_BASE_S
    demora = min(PANEL_LIMITE_MAX_S, base * (2 ** (racha - 1)))
    demora = max(demora, min(PANEL_RETRY_AFTER_MAX_S, int(retry_after_s or 0)))
    demora += random.randint(0, min(15, demora // 10))
    estado.update({"hasta_epoch": ahora + demora, "ultimo_error_epoch": ahora,
                   "racha": racha, "motivo": motivo})
    try:
        os.makedirs(os.path.dirname(PANEL_ESTADO_ARCHIVO) or ".", exist_ok=True)
        temporal = PANEL_ESTADO_ARCHIVO + ".tmp"
        with open(temporal, "w", encoding="utf-8") as f:
            json.dump(estado, f)
        os.replace(temporal, PANEL_ESTADO_ARCHIVO)
    except Exception as e:
        log.warning("panel: no pude persistir la pausa: %s", str(e)[:120])
    PANEL_LIMITE_HASTA = time.monotonic() + demora
    return demora


def _panel_lectura_permitida(que: str) -> bool:
    restante = _espera_panel_restante()
    if restante <= 0:
        return True
    if not PASADA.get("pausa_panel_reportada"):
        log.warning("panel: omito lecturas auxiliares por %d s tras el último bloqueo (%s)",
                    restante, que)
        PASADA["pausa_panel_reportada"] = True
    return False


def _panel_lectura_prioritaria(que: str) -> bool:
    """Como _panel_lectura_permitida pero para la lectura CRITICA: las
    solicitudes de carga, donde hay un jugador esperando que aparezca su
    deposito. La diferencia con las lecturas auxiliares (saldos, libro, stock):

      - Un rate_limit SI la frena. El panel contesto 429 con retry-after, o sea
        "pará": pegarle de nuevo solo empeora la pausa.
      - Un challenge de WAF NO. Es por request y la siguiente suele pasar sola
        (la misma razon por la que leer_json reintenta). Frenar las peticiones
        durante esa pausa dejaba al jugador INVISIBLE toda la escalada del
        fusible --minutos-- cuando un reintento la habria mostrado enseguida.
        Era la causa real de "las peticiones aparecen tarde": la lectura de la
        plata quedaba en la misma bolsa que los 3.000 saldos que pueden esperar.

    Si el intento igual choca, traer_solicitudes re-pausa con su propio manejo;
    no se pierde la proteccion, solo se deja de castigar al que espera plata."""
    restante = _espera_panel_restante()
    if restante <= 0:
        return True
    if _estado_panel_leer().get("motivo") == "rate_limit":
        if not PASADA.get("pausa_peticiones_reportada"):
            log.warning("panel: rate_limit activo (%ds), ni las solicitudes se leen (%s)",
                        restante, que)
            PASADA["pausa_peticiones_reportada"] = True
        return False
    return True   # pausa por WAF: la peticion se intenta igual (es la plata)


def _motivo_pausa_panel() -> str:
    return "rate_limit" if _estado_panel_leer().get("motivo") == "rate_limit" else "waf"


def _panel_lectura_ok() -> None:
    """Una lectura válida cierra la racha de fallos sin acortar la pausa vigente."""
    if _espera_panel_restante() > 0:
        return
    try:
        if os.path.exists(PANEL_ESTADO_ARCHIVO):
            os.remove(PANEL_ESTADO_ARCHIVO)
    except Exception:
        pass


def _retry_after(r) -> float:
    try:
        headers = getattr(r, "headers", {}) or {}
        valor = next((str(v).strip() for k, v in headers.items()
                      if str(k).lower() == "retry-after"), "")
        if valor.isdigit():
            return max(0.0, min(float(valor), PANEL_RETRY_AFTER_MAX_S))
        fecha = parsedate_to_datetime(valor)
        return max(0.0, min(fecha.timestamp() - time.time(), PANEL_RETRY_AFTER_MAX_S))
    except Exception:
        return 0.0


def url_cola() -> str:
    """De API_URL (.../gp-api/altas_cola.php) sacamos .../gp-api/peticiones_cola.php.

    La rama "/api/" quedo del hosting viejo; el prefijo /gp-api/ del VPS cae en
    el rsplit generico, que cambia solo el nombre del archivo y da lo mismo.
    """
    base = os.environ.get("API_URL", "")
    if "/api/" in base:
        return base.rsplit("/api/", 1)[0] + "/api/peticiones_cola.php"
    return base.rsplit("/", 1)[0] + "/peticiones_cola.php"


def es_challenge(cuerpo: str, headers=None) -> bool:
    """¿Este 200 lo contesto el WAF y no el panel?

    EL 200 FALSO ES EL PROBLEMA ENTERO. ServicePipe no devuelve 403: devuelve
    200 con una pagina HTML que ejecuta JavaScript y redirige. Mirar el codigo
    HTTP no sirve de nada -- hay que mirar el CUERPO.

    ESTABA ESCRITO CUATRO VECES CON REGLAS DISTINTAS (medido el 18/09/2026), y
    ninguna de las cuatro reconocia la firma del `<noscript>` con el refresh
    --que es la que el test del deposito exige desde hace semanas--. Un
    challenge con esa forma no se detectaba como challenge: no se reintentaba,
    y la carga terminaba en 'revisar' esperando a una persona en vez de salir
    sola. Con poco volumen se nota poco; escalando, es la diferencia entre una
    bandeja vacia y una bandeja llena de cosas que podrian haberse resuelto
    solas.

    Las cuatro firmas, todas vistas en produccion o en los incidentes:
      1. el documento arranca con <!doctype html> (el caso comun)
      2. dice "servicepipe" (el nombre del proveedor del WAF)
      3. lleva un /exhk... (la URL a la que redirige el desafio)
      4. un <noscript> con http-equiv=refresh (la variante sin JS)

    LO QUE NO ES CHALLENGE: HTML a secas. Se probo poner "empieza con <html" de
    red y el test del retiro lo freno, con razon -- una pagina de error o un
    redirect a login SI llegaron al backend, y reintentar eso es lo unico que
    puede pagar dos veces. Un challenge tiene firma reconocible; el resto es
    "no se que paso", y eso se resuelve yendo a 'revisar', no repitiendo.

    O sea: esta funcion decide si REPETIR es seguro, no si la respuesta sirve.
    Ante la duda devuelve False y el que llama tiene su propia red -- si no es
    JSON valido, igual termina en 'revisar'.
    """
    # Cloudflare identifica sus Challenge Pages con esta cabecera en todos
    # los tipos de challenge. ServicePipe puede no incluirla, por eso se
    # conserva tambien la deteccion por cuerpo para los challenges existentes.
    try:
        if str((headers or {}).get("cf-mitigated", "")).strip().lower() == "challenge":
            return True
    except Exception:
        pass
    if not cuerpo:
        return False
    cabeza = cuerpo.lstrip()[:2000].lower()
    if cabeza.startswith("<!doctype html"):
        return True
    if "servicepipe" in cabeza:
        return True
    if "/exhk" in cuerpo[:2000]:
        return True
    if "<noscript" in cabeza and "http-equiv" in cabeza and "refresh" in cabeza:
        return True
    return False


def _json(r):
    """Valida la respuesta del panel y detecta el challenge del WAF antes de
    intentar parsearla (si no, el error es un JSONDecodeError sin sentido)."""
    status = getattr(r, "status", 200)
    if status == 429:
        raise LimitePanel("Ganamos respondió HTTP 429 (rate limit)", _retry_after(r))
    try:
        txt = r.text()
    except Exception as e:
        raise DesafioWAF(f"no pude leer la respuesta: {e}")
    if es_challenge(txt, getattr(r, "headers", None)):
        raise DesafioWAF("el panel devolvio HTML (challenge del WAF)")
    # Un error JSON no es una lista vacia ni un saldo valido. Un 429 es un
    # limite explícito; 403/503 pueden ser un challenge temporal.
    if not getattr(r, "ok", 200 <= status < 300):
        # Las respuestas de limitacion/bloqueo temporal tambien son seguras de
        # reintentar: esta funcion solo se usa para lecturas.
        if status in (403, 503):
            raise DesafioWAF(f"el panel respondio HTTP {status} (bloqueo temporal)")
        if status == 400:
            try:
                cuerpo = r.json() or {}
                error = cuerpo.get("error_message") or cuerpo.get("message") or ""
            except Exception:
                error = ""
            if "too many requests" in str(error).lower():
                raise LimitePanel("Ganamos limitó las consultas: Too many requests", _retry_after(r))
        # El código solo no alcanza para distinguir una validación real del
        # panel de un 400 intermitente de su capa frontal. Guardamos una muestra
        # corta (nunca una respuesta completa con filas de jugadores) para que
        # el diagnóstico del siguiente incidente tenga la causa concreta.
        detalle = " ".join(txt.split())[:180]
        raise RespuestaPanelInvalida(
            f"el panel respondio HTTP {status}" + (f" | {detalle}" if detalle else "")
        )
    try:
        payload = r.json()
    except Exception:
        raise DesafioWAF(f"respuesta no-JSON del panel: {txt[:200]}")
    if isinstance(payload, dict):
        error = str(payload.get("error_message") or payload.get("message") or "")
        if "too many requests" in error.lower():
            raise LimitePanel("Ganamos limitó las consultas: Too many requests", _retry_after(r))
    return payload


WAF_INTENTOS = int(os.environ.get("WAF_INTENTOS", "5"))   # escrituras: primera + 4
WAF_LECTURA_INTENTOS = max(1, int(os.environ.get("WAF_LECTURA_INTENTOS", "3")))
# El WAF desafia en rafagas. A los reintentos se les da tiempo de aflojar; si
# persiste, Chromium navega al panel para renovar la cookie de clearance antes
# de las ultimas consultas. El espejo conserva pagina y retoma al cron siguiente
# si el presupuesto se termina: no pierde las filas que ya leyo.
WAF_ESPERAS_S = [2.0, 4.0, 7.0, 10.0]

# QUE PUDO HACER ESTA PASADA. Se llena sobre la marcha y se reporta al final a
# salud_colector.php, que es el que decide si amerita un Telegram.
#
# Existe porque las lecturas fallaban EN SILENCIO: con el WAF tapando el espejo
# el sistema sigue "andando" --el CRM abre, el chat contesta, las cargas se
# aprueban-- y lo unico que pasa es que los saldos envejecen. Los dos watchdogs
# que habia dan VERDE en ese escenario porque miran el worker y la cola, no lo
# que el worker pudo LEER.
PASADA = {"challenges": 0}


def _despejar_waf(ctx) -> bool:
    """Vuelve a cargar una pagina del panel para que el NAVEGADOR resuelva el
    challenge y refresque la cookie de clearance.

    `ctx.request` no ejecuta JavaScript: puede llevar la cookie que ya tiene,
    pero no puede conseguir una nueva. La pagina si -- es Chromium de verdad --
    y comparte el almacen de cookies del contexto, asi que apenas la resuelve
    las llamadas de la API vuelven a pasar.

    Best-effort: si no hay pagina abierta o el goto falla, se devuelve False y
    el que llamo reintenta igual (a veces el challenge es de una sola request).
    """
    try:
        pags = [q for q in ctx.pages if not q.is_closed()]
        if not pags:
            return False
        pag = pags[0]
        pag.goto(USERS_URL, wait_until="domcontentloaded", timeout=30_000)
        # La pagina debe tener tiempo real para ejecutar JS de clearance. Si el
        # challenge sigue visible, no fingimos que la cookie se renovo.
        for espera in (2500, 5000, 7500):
            pag.wait_for_timeout(espera)
            try:
                cuerpo = pag.content()
            except Exception:
                cuerpo = ""
            if cuerpo and not es_challenge(cuerpo):
                return True
        log.warning("el navegador sigue viendo el challenge del WAF al recuperar sesion")
        return False
    except Exception as e:
        log.info("no pude despejar el challenge: %s", str(e)[:120])
        return False


def leer_json(ctx, url: str, que: str, **kw):
    """Una LECTURA del panel que sobrevive un challenge del WAF.

    POR QUE EXISTE (18/09/2026). El WAF (ServicePipe) desafia de a ratos y
    contesta 200 con HTML. Hasta hoy eso abortaba la tarea entera y se
    reintentaba "en la proxima vuelta" -- que para el espejo de saldos son 5
    minutos, y para el libro 15. Medido esa tarde: TRES de seis pasadas del
    espejo murieron asi, y un jugador recien creado estuvo veinte minutos sin
    aparecer en el CRM.

    REINTENTAR ES SEGURO, Y ESE ES EL PUNTO: un challenge prueba que la request
    NO llego al backend (lo contesto el WAF, que esta delante). Repetirla no
    puede duplicar nada.

    POR ESO ESTO ES SOLO PARA LECTURAS. No envolver con esto un aprobar, un
    rechazar ni un retiro: ahi la respuesta ilegible no prueba que no haya
    pasado nada, y reintentar a ciegas paga dos veces. Esas siguen como estan.

    Tambien es barato: el challenge pega al principio (medido: a los 6 segundos
    de arrancar la pasada, no en la pagina 50), y una pasada normal dura 6-9
    segundos sobre un minuto de presupuesto. Dos reintentos entran de sobra.
    """
    if not _panel_lectura_permitida(que):
        raise LimitePanel(f"{que}: lectura pausada por el fusible del panel")
    ultimo = None
    for intento in range(1, WAF_LECTURA_INTENTOS + 1):
        try:
            data = _json(ctx.request.get(url, **kw))
            _panel_lectura_ok()
            return data
        except LimitePanel as e:
            demora = _pausar_panel("rate_limit", e.retry_after_s)
            log.warning("%s: pauso lecturas del panel por %d s (%s)", que, demora, e)
            raise
        except DesafioWAF as e:
            ultimo = e
            PASADA["challenges"] = PASADA.get("challenges", 0) + 1
            if intento >= WAF_LECTURA_INTENTOS:
                break
            # Separar reintentos deja terminar la rafaga; despues se fuerza una
            # renovacion de clearance en Chromium (ctx.request no ejecuta JS).
            time.sleep(WAF_ESPERAS_S[min(intento - 1, len(WAF_ESPERAS_S) - 1)])
            if intento == 2:
                _despejar_waf(ctx)
            log.info("%s: challenge del WAF, reintento (%d de %d)",
                     que, intento + 1, WAF_LECTURA_INTENTOS)
    demora = _pausar_panel("waf")
    log.warning("%s: abro el fusible del panel por %d s tras challenges repetidos",
                que, demora)
    raise ultimo if ultimo else DesafioWAF(que)


def traer_solicitudes(ctx, dias: int) -> tuple[list, list] | None:
    """Las solicitudes pendientes en el panel, separadas: (depositos, retiros).

    Devuelve None si la lectura fallo. La diferencia con ([], []) importa: []
    hace que el server cierre las que ya no figuran, y un error de red no puede
    disparar eso.

    Los RETIROS este worker NO los toca (aprobar un retiro saca plata: lo
    decide una persona), pero se devuelven aparte para AVISARLOS: el jugador
    puede pedir un retiro desde el boton de la plataforma y sin esto nadie se
    enteraba hasta que abria el panel a ojo.
    """
    if not _panel_lectura_prioritaria("solicitudes pendientes"):
        PASADA["peticiones"] = _motivo_pausa_panel()
        return None
    hoy = datetime.now().date()
    solicitudes_por_id = {}
    paginas_completas = False
    # Antes se consultaba solo page=0. Con más de 50 solicitudes abiertas, las
    # siguientes quedaban invisibles. Si la API no permite leer todas las
    # páginas, no se manda una lista parcial al CRM: su reconciliación de
    # ausentes podría interpretar el corte como aprobaciones o rechazos.
    for pagina in range(max(1, SOLICITUDES_MAX_PAGINAS)):
        params = {
            "date_from": (hoy - timedelta(days=dias)).isoformat(),
            # +1 día por el desfase de fechas que agrupa el panel.
            "date_to": (hoy + timedelta(days=1)).isoformat(),
            "count": SOLICITUDES_POR_PAGINA,
            "page": pagina,
        }
        data = None
        for intento in range(1, WAF_LECTURA_INTENTOS + 1):
            try:
                r = ctx.request.get(SOLICITUDES, params=params, timeout=30_000)
            except Exception as e:
                log.error("no pude leer solicitudes (página %d): %s", pagina, e)
                PASADA["peticiones"] = "error"
                return None
            if not r.ok:
                if r.status in (429, 400):
                    try:
                        _json(r)
                    except LimitePanel as e:
                        demora = _pausar_panel("rate_limit", e.retry_after_s)
                        PASADA["peticiones"] = "rate_limit"
                        log.warning("solicitudes: respeto el rate limit por %d s", demora)
                        return None
                    except Exception:
                        pass
                if r.status in (403, 503) and intento < WAF_LECTURA_INTENTOS:
                    if intento >= 2:
                        _despejar_waf(ctx)
                    else:
                        time.sleep(WAF_ESPERA_S)
                    log.warning("solicitudes página %d: HTTP %s, reintento %d/%d",
                                pagina, r.status, intento + 1, WAF_LECTURA_INTENTOS)
                    continue
                log.error("el panel respondió %s al listar solicitudes (página %d)",
                          r.status, pagina)
                PASADA["peticiones"] = "waf" if r.status in (403, 503) else "error"
                if r.status in (403, 503):
                    demora = _pausar_panel("waf")
                    log.warning("solicitudes: HTTP %s repetido; pauso el panel %d s",
                                r.status, demora)
                return None
            try:
                data = _json(r)
                _panel_lectura_ok()
                break
            except LimitePanel as e:
                demora = _pausar_panel("rate_limit", e.retry_after_s)
                PASADA["peticiones"] = "rate_limit"
                log.warning("solicitudes: Ganamos limitó las consultas; pauso lecturas %d s",
                            demora)
                return None
            except DesafioWAF:
                if intento >= WAF_LECTURA_INTENTOS:
                    demora = _pausar_panel("waf")
                    PASADA["peticiones"] = "waf"
                    log.warning("solicitudes: challenges persistentes; pauso el panel %d s",
                                demora)
                    raise
                if intento >= 2:
                    _despejar_waf(ctx)
                else:
                    time.sleep(WAF_ESPERA_S)
                log.info("solicitudes página %d: challenge WAF, reintento %d/%d",
                         pagina, intento + 1, WAF_LECTURA_INTENTOS)
        if data is None:
            PASADA["peticiones"] = "error"
            return None

        # Dos formas de respuesta: envuelta en `result` o directa.
        cuerpo = data.get("result") if isinstance(data.get("result"), dict) else data
        items = cuerpo.get("items") if isinstance(cuerpo, dict) else None
        if not isinstance(items, list):
            log.error("respuesta inesperada del panel (página %d): %s",
                      pagina, str(data)[:200])
            PASADA["peticiones"] = "error"
            return None
        if not items:
            paginas_completas = True
            break

        nuevos = 0
        for it in items:
            if isinstance(it, dict) and it.get("id") is not None:
                rid = str(it.get("id"))
                if rid not in solicitudes_por_id:
                    solicitudes_por_id[rid] = it
                    nuevos += 1
        if len(items) < SOLICITUDES_POR_PAGINA:
            paginas_completas = True
            break
        if nuevos == 0:
            log.error("la paginación del panel repitió la página %d; no envío una lista incompleta", pagina)
            PASADA["peticiones"] = "error"
            return None

    if not paginas_completas:
        log.error("solicitudes: se alcanzó el límite de %d páginas; no envío una lista incompleta",
                  max(1, SOLICITUDES_MAX_PAGINAS))
        PASADA["peticiones"] = "error"
        return None

    solicitudes, retiros = [], []
    for it in solicitudes_por_id.values():
        if not isinstance(it, dict):
            continue
        registro = {
            "id":         it.get("id"),
            "username":   it.get("username") or "",
            "amount":     it.get("amount") or 0,
            "name":       it.get("name") or "",
            "cbu":        it.get("cbu") or "",
            "created_at": it.get("created_at") or "",
            "type":       it.get("type"),
        }
        if it.get("type") != TIPO_DEPOSITO:
            # Un retiro. NO se aprueba (eso saca plata y lo decide una persona),
            # pero se junta para avisarlo por Telegram. El server dedup por id,
            # asi que listarlo cada minuto no repite el aviso.
            retiros.append(registro)
            continue
        solicitudes.append(registro)
    PASADA["peticiones"] = "ok"
    return solicitudes, retiros


def evaluar(ctx, solicitudes: list, dias: int) -> list:
    """Le manda la lista al CRM y vuelve con una decision por solicitud.

    Todo el cruce (monto, titular, huella CUIT/CBU, ventana de tiempo) pasa
    alla, con el mismo matcher que usa el camino B.
    """
    dest, key = url_cola(), os.environ.get("API_KEY", "")
    if not dest or not key:
        log.error("faltan API_URL o API_KEY en el .env")
        return []
    try:
        r = ctx.request.post(dest + "?accion=evaluar", headers={"X-API-Key": key},
                             data={"peticiones": solicitudes, "dias_ventana": dias})
        res = r.json()
    except Exception as e:
        log.error("no pude consultar al CRM: %s", e)
        return []
    if not res.get("ok"):
        log.error("el CRM rechazo la evaluacion: %s", str(res)[:300])
        return []
    if res.get("revisionadas"):
        log.warning("%s solicitud(es) ya no aparecen abiertas en Ganamos; quedan para revisar en el CRM",
                    res["revisionadas"])
    return res.get("datos") or []


def confirmar(ctx, request_id: int, estado: str, mensaje: str) -> None:
    """Cierra la solicitud del lado del CRM. Si esto falla, la solicitud queda
    'esperando' con la transferencia reclamada; la proxima vuelta se la devuelve
    igual y se reintenta -- que es el lado seguro."""
    try:
        ctx.request.post(url_cola() + "?accion=confirmar",
                         headers={"X-API-Key": os.environ.get("API_KEY", "")},
                         data={"request_id": request_id, "estado": estado,
                               "mensaje": mensaje[:250]})
    except Exception as e:
        log.error("  no pude confirmar la solicitud %s como %s: %s", request_id, estado, e)


def fijar_bono(ctx, request_id: int, pct: float) -> bool:
    """El % de bono va ANTES de aprobar: se calcula en el momento de la
    aprobacion y despues ya no se puede cargar."""
    url = f"{PANEL_API}/agent_admin/payment/requests/{request_id}/"
    try:
        r = ctx.request.patch(url, data={"bonus_percent": pct}, timeout=30_000)
        if not r.ok:
            log.warning("  no pude fijar el bono (%s), no apruebo esta vuelta", r.status)
            return False
        d = _json(r)
    except DesafioWAF as e:
        log.warning("  %s al fijar el bono, reintento despues", e)
        return False
    except Exception as e:
        log.warning("  fallo al fijar el bono: %s", e)
        return False
    if isinstance(d, dict) and d.get("status") not in (None, 0):
        log.warning("  el panel rechazo el bono: %s", str(d)[:200])
        return False
    return True


# operation 1 es RETIRO en la API del panel: saca del saldo del jugador y lo
# manda al del agente. Capturado el 13/9/2026 de un retiro real de $1, y la
# respuesta lo confirma sin ambiguedad -- trae from_user_id = el jugador y
# to_user_id = nosotros. El 0 (deposito) ya se conocia; este faltaba, y por eso
# el retiro nunca se habia podido automatizar.
OP_RETIRO = 1


def url_acciones() -> str:
    """De API_URL sacamos .../acciones_cola.php (la cola de saldo)."""
    base = (os.environ.get("API_URL", "") or "").split("?")[0]
    return base.rsplit("/", 1)[0] + "/acciones_cola.php"


def retirar_del_jugador(ctx, id_ganamos: int, monto: float) -> tuple[str, str]:
    """Saca fichas del jugador y las manda a nuestro saldo. (estado, detalle).

    ACA SE MUEVE PLATA EN LA DIRECCION MAS DELICADA: se le quita al jugador. Un
    falso 'hecha' le descuenta algo que nunca salio; un reintento de mas se lo
    descuenta dos veces. Por eso la semantica es la mas conservadora de todas:
    ante CUALQUIER duda -> 'revisar', que no devuelve ni descuenta nada y lo
    mira una persona.
    """
    url = f"{PANEL_API}/agent_admin/user/{int(id_ganamos)}/payment/"
    try:
        r = ctx.request.post(url, data={"operation": OP_RETIRO, "amount": int(round(monto))},
                             timeout=45_000)
    except Exception as e:
        return "revisar", f"no se pudo confirmar el retiro ({e})"

    try:
        cuerpo = r.text()
    except Exception:
        cuerpo = ""
    corto = cuerpo[:300]

    # Mismo detector de challenge que usa _json() en este archivo.
    cabeza = cuerpo.lstrip()[:500].lower()
    if es_challenge(cuerpo, getattr(r, "headers", None)):
        # El WAF contesto el: la request NO llego al backend, asi que no se
        # descontó nada. Se devuelve a la cola para reintentar -- no es
        # 'revisar' justamente porque aca SI sabemos que no paso nada.
        return "reintentar", f"el WAF corto el retiro | {corto}"

    if not r.ok:
        return "revisar", f"el panel respondio {r.status} | {corto}"

    # 2xx no alcanza: el resultado viene en el cuerpo (ver el deposito).
    try:
        d = json.loads(cuerpo)
    except Exception:
        return "revisar", f"respuesta ilegible del panel | {corto}"
    if not isinstance(d, dict) or d.get("status") not in (0, "0"):
        msg = (d.get("error_message") if isinstance(d, dict) else "") or ""
        return "revisar", f"la plataforma no hizo el retiro {msg} | {corto}".strip()

    return "hecha", f"retiro por API ({r.status}) {corto}".strip()


def conciliar(ctx, solo_ver: bool) -> int:
    """Cierra las acciones trabadas que el LIBRO dice que si se ejecutaron.

    POR QUE HACE FALTA: cuando el WAF corta un deposito, el worker recibe 200
    con el HTML del challenge, no puede confirmar y marca 'revisar' -- el lado
    seguro. Pero "no pude confirmar" no es "no paso": la request pudo llegar
    igual, y llega. Esas filas no se cierran nunca y ensucian la bandeja de lo
    que falta resolver con cosas ya resueltas. El costo real no es el ruido: es
    que el operador deje de creerle a la bandeja y cargue a mano lo que ya
    entro -- que es como se acreditan 35.000 dos veces.

    LA DECISION ES DEL SERVER, no de aca. Este worker solo pide que se haga,
    igual que con las peticiones de carga: dos criterios escritos en dos
    lenguajes se separan solos (paso con el matcher).

    Va DESPUES de sincronizar_libro() a proposito: con el libro recien traido,
    lo que se ejecuto hace un minuto ya figura.
    """
    key = os.environ.get("API_KEY", "")
    if not key or solo_ver or MODE == "DRY_RUN":
        return 0
    try:
        r = ctx.request.post(url_acciones() + "?accion=conciliar",
                             headers={"X-API-Key": key},
                             data={"dias": 7}, timeout=20_000)
        d = r.json() or {}
    except Exception as e:
        log.warning("conciliar: no pude pedirlo: %s", e)
        return 0
    n = int(d.get("cerradas") or 0)
    if n:
        for x in (d.get("detalle") or []):
            log.info("  conciliado #%s %s %s %s -> pago %s",
                     x.get("id"), x.get("usuario"), x.get("tipo"),
                     x.get("monto"), x.get("payment_id"))
        log.info("%d accion(es) cerradas contra el libro", n)
    return n


def una_pasada_retiros(ctx, solo_ver: bool) -> int:
    """Ejecuta los retiros que un operador YA APROBO en el CRM.

    POR QUE ACA Y NO EN EL WORKER DE DEPOSITOS: ese vive en otro repo y, al
    encontrar una accion de tipo 'retirar', la mandaba a 'revisar' con "lo
    resuelve un agente" -- o sea que un retiro aprobado cambiaba de estado y
    nunca se ejecutaba. La cola ahora entrega por tipo (?tipo=retirar), asi que
    los dos workers no se pelean la misma fila y este no necesita tocarse.

    La cola solo entrega retiros con aprobado = 1: sacarle plata a alguien es
    una decision de una persona, nunca de este worker.
    """
    key = os.environ.get("API_KEY", "")
    if not key:
        return 0
    try:
        r = ctx.request.get(url_acciones() + "?accion=pendientes&tipo=retirar&limite=10",
                            headers={"X-API-Key": key}, timeout=20_000)
        d = r.json() or {}
    except Exception as e:
        log.warning("retiros: no pude leer la cola: %s", e)
        return 0
    acciones = d.get("datos") or []
    if not acciones:
        return 0

    def marcar(id_accion, estado, msg):
        try:
            ctx.request.post(url_acciones() + "?accion=marcar",
                             headers={"X-API-Key": key},
                             data={"id": id_accion, "estado": estado, "mensaje": (msg or "")[:300]},
                             timeout=20_000)
        except Exception as e:
            log.error("retiros: no pude marcar %s como %s: %s", id_accion, estado, e)

    hechos = 0
    for a in acciones:
        idA   = int(a.get("id") or 0)
        usr   = (a.get("usuario") or "").strip()
        monto = float(a.get("monto") or 0)
        gid   = a.get("usuario_id")

        if not gid:
            # Sin el id de ganamos no hay a quien sacarle. NO es 'error': el
            # problema es nuestro (espejado), no del pedido.
            marcar(idA, "revisar", "sin id de ganamos: no se pudo identificar al jugador")
            continue
        if monto <= 0:
            marcar(idA, "revisar", "monto invalido")
            continue

        if solo_ver or MODE == "DRY_RUN":
            log.info("  [ver] retiro #%s %s $%s -> RETIRARIA", idA, usr, monto)
            continue

        estado, detalle = retirar_del_jugador(ctx, int(gid), monto)
        if estado == "hecha":
            log.info("  retiro #%s %s: -%s fichas del jugador", idA, usr, monto)
            hechos += 1
        else:
            log.warning("  retiro #%s %s: %s -> %s", idA, usr, estado, detalle)
        marcar(idA, estado, detalle)
    return hechos


def rechazar(ctx, request_id: int) -> tuple[str, str]:
    """Cancela la solicitud EN GANAMOS. Devuelve (estado, detalle).

    MISMO endpoint que aprobar, con status 0 en vez de 1. Capturado del panel
    el 13/9/2026 mirando que hace su boton de cancelar -- no adivinado, que en
    un endpoint de plata no es una diferencia menor: si status 0 hubiera sido
    otra cosa, "rechazar" podria haber terminado aprobando.

    OJO CON LOS DOS `status`: el del CUERPO QUE MANDAMOS es la accion (0
    rechaza, 1 aprueba); el del CUERPO QUE VUELVE es el codigo de resultado (0
    = salio bien). Se llaman igual y significan cosas distintas.

    Quien decide rechazar es una persona desde el CRM, no este worker: aca solo
    se ejecuta lo que el CRM ya marco, con la guarda de que no tenga una
    transferencia reclamada (eso lo chequean los dos lados).
    """
    url = f"{PANEL_API}/payment/deposit/{request_id}"
    # [goldpaw] El mismo agujero del challenge que tenia aprobar(): 200 + HTML
    # caia por el `except: pass` a 'cerrada', o sea "rechazada en ganamos"
    # cuando el rechazo nunca llego -- nosotros dejabamos de trackearla y la
    # solicitud seguia ABIERTA en el panel. Mismo arreglo: reintentar el
    # challenge (no llego al backend, es seguro) y 200 ilegible -> 'revisar'.
    cuerpo = ""
    for _i in range(WAF_INTENTOS):
        try:
            r = ctx.request.patch(url, data={"status": 0}, timeout=45_000)
        except Exception as e:
            # No se sabe si el panel alcanzo a procesarlo: se reintenta la proxima.
            return "revisar", f"no se pudo confirmar el rechazo ({e})"
        try:
            cuerpo = r.text()
        except Exception:
            cuerpo = ""
        if not es_challenge(cuerpo, getattr(r, "headers", None)):
            break
        # MISMOS INTENTOS Y MISMA ESPERA QUE UNA LECTURA, y por el mismo motivo:
        # un challenge prueba que la request no llego al backend. La espera
        # crece porque el WAF desafia de a rafagas -- se midio el 18/09 que
        # bajarla a un valor fijo chico gastaba los intentos adentro de la
        # misma rafaga.
        #
        # Que esto reintente bien es lo que decide, al escalar, si una carga
        # sale sola o cae en 'revisar' esperando a una persona.
        if _i >= WAF_INTENTOS - 1:
            return "revisar", f"el WAF corto el rechazo (challenge persistente) | {cuerpo[:300]}"
        time.sleep(WAF_ESPERAS_S[min(_i, len(WAF_ESPERAS_S) - 1)])
    corto = cuerpo[:300]

    if r.ok:
        # Mismo criterio que aprobar: 2xx no alcanza, el resultado viene en el
        # cuerpo. Un status != 0 significa que la API lo entendio y dijo que no.
        try:
            d = json.loads(cuerpo)
        except Exception:
            return "revisar", f"respuesta ilegible al rechazar ({r.status}) | {corto}"
        if not isinstance(d, dict) or d.get("status") not in (None, 0):
            st = d.get("status") if isinstance(d, dict) else "?"
            return "revisar", f"el panel no la rechazo (status={st}) {corto}".strip()
        return "cerrada", f"rechazada en ganamos por API ({r.status}) {corto}".strip()

    if 400 <= r.status < 500 and r.status not in (408, 429):
        return "revisar", f"el panel no acepto el rechazo ({r.status}) {corto}".strip()
    return "revisar", f"respuesta dudosa al rechazar ({r.status}) {corto}".strip()


def aprobar(ctx, request_id: int) -> tuple[str, str]:
    """Aprueba la carga en el panel. Devuelve (estado, detalle).

    [goldpaw] EL CHALLENGE DEL WAF, QUE ACA FALTABA (16/09/2026). El WAF
    contesta 200 con el HTML del challenge, y esta funcion hacia r.json()
    con un `except: pass` y caia a 'aprobada': el jugador pagaba, el server
    insertaba el movimiento y le avisaba "fichas acreditadas", y la
    plataforma nunca habia acreditado -- el MISMO bug de los depositos de
    PARA-FAUNO-deposito.md, que se arreglo en las altas y en los retiros
    pero no en este PATCH. Un challenge prueba que la request NO llego al
    backend, asi que reintentarla es seguro; si persiste -> 'revisar' (el
    reclamo del pago se conserva y lo mira una persona). Y un 200 con
    cuerpo ilegible NUNCA vuelve a ser 'aprobada': sin el status=0 del
    cuerpo no se da plata por hecha.
    """
    url = f"{PANEL_API}/payment/deposit/{request_id}"
    cuerpo = ""
    for _i in range(WAF_INTENTOS):
        try:
            r = ctx.request.patch(url, data={"status": 1}, timeout=45_000)
        except Exception as e:
            # No sabemos si el panel lo proceso antes de cortarse.
            return "revisar", f"no se pudo confirmar la aprobacion ({e})"
        try:
            cuerpo = r.text()
        except Exception:
            cuerpo = ""
        # Mismo detector que _json() y retirar_del_jugador().
        if not es_challenge(cuerpo, getattr(r, "headers", None)):
            break
        # MISMOS INTENTOS Y MISMA ESPERA QUE UNA LECTURA, y por el mismo motivo:
        # un challenge prueba que la request no llego al backend. La espera
        # crece porque el WAF desafia de a rafagas -- se midio el 18/09 que
        # bajarla a un valor fijo chico gastaba los intentos adentro de la
        # misma rafaga.
        #
        # Que esto reintente bien es lo que decide, al escalar, si una carga
        # sale sola o cae en 'revisar' esperando a una persona.
        if _i >= WAF_INTENTOS - 1:
            return "revisar", f"el WAF corto la aprobacion (challenge persistente) | {cuerpo[:300]}"
        time.sleep(WAF_ESPERAS_S[min(_i, len(WAF_ESPERAS_S) - 1)])
    corto = cuerpo[:300]

    if r.ok:
        # 2xx no alcanza: la API devuelve status != 0 para decir "lo entendi y
        # lo rechace". Eso NO se marca 'error' -- 'error' suelta la
        # transferencia, y si en realidad entro, otro se la lleva y el jugador
        # cobra dos veces. Ante la duda, que lo mire una persona.
        try:
            d = json.loads(cuerpo)
        except Exception:
            return "revisar", f"respuesta ilegible del panel ({r.status}) | {corto}"
        if not isinstance(d, dict) or d.get("status") not in (None, 0):
            st = d.get("status") if isinstance(d, dict) else "?"
            return "revisar", f"el panel respondio status={st} {corto}".strip()
        return "aprobada", f"aprobada por API ({r.status}) {corto}".strip()

    if 400 <= r.status < 500 and r.status not in (408, 429):
        # El panel RECHAZO el pedido y no lo proceso: soltar la transferencia es
        # correcto. 408/429 quedan afuera: son "reintentalo", no "lo rechace".
        return "error", f"el panel rechazo la aprobacion ({r.status}) {corto}".strip()

    # 5xx, 408, 429: pudo haberse procesado igual. Nunca 'error' aca.
    return "revisar", f"respuesta dudosa del panel ({r.status}) {corto}".strip()


def una_pasada(ctx, solo_ver: bool, dias: int) -> int:
    leido = traer_solicitudes(ctx, dias)
    if leido is None:
        return 0          # fallo la lectura: no se evalua nada
    solicitudes, retiros = leido

    # Los retiros se avisan aunque no haya nada que aprobar: es READ-ONLY (no
    # mueve plata) y el que pidio el retiro esta esperando del otro lado.
    avisar_retiros(ctx, retiros, solo_ver)

    decisiones = evaluar(ctx, solicitudes, dias)

    # Se informa SIEMPRE, aunque no haya nada que hacer. Sin esta linea una
    # corrida sana termina en silencio y no se distingue de una que murio a la
    # mitad -- justo lo que hay que poder mirar de un vistazo en el log.
    log.info("%d solicitud(es) pendientes en el panel, %d evaluada(s)",
             len(solicitudes), len(decisiones))
    hechas = 0

    for d in decisiones:
        rid    = int(d.get("request_id") or 0)
        que    = (d.get("decision") or "").strip()
        motivo = (d.get("motivo") or "").strip()
        usr    = (d.get("usuario") or "").strip()

        if que == "rechazar":
            # Lo pidio una persona desde el CRM; aca solo se ejecuta.
            if solo_ver or MODE == "DRY_RUN":
                log.info("  [ver] #%s %s -> RECHAZARIA en ganamos. %s", rid, usr, motivo)
                continue
            estado, detalle = rechazar(ctx, rid)
            if estado == "cerrada":
                log.info("  #%s %s: rechazada en ganamos", rid, usr)
            else:
                log.warning("  #%s %s: NO se pudo rechazar: %s", rid, usr, detalle)
            confirmar(ctx, rid, estado, detalle)
            continue

        if que != "aprobar":
            if que == "nada":
                # Ambiguo: necesita una persona. Siempre visible.
                log.warning("  #%s A REVISION: %s", rid, motivo)
            elif solo_ver or MODE == "DRY_RUN":
                # Mirando: se quiere ver POR QUE no se aprueba cada una. Es el
                # unico momento en que se puede confirmar que el freno funciona
                # -- que no aprueba antes de que entre la plata.
                log.info("  #%s espera: %s", rid, motivo)
            else:
                # Corriendo de verdad, cada minuto: seria una linea por
                # solicitud por minuto. Queda en debug.
                log.debug("  #%s espera: %s", rid, motivo)
            continue

        monto = float(d.get("monto") or 0)
        bono  = float(d.get("bono_pct") or 0)
        conf  = (d.get("confianza") or "").strip()

        if solo_ver or MODE == "DRY_RUN":
            log.info("  [ver] #%s %s $%s (%s) -> APROBARIA. %s", rid, usr, monto, conf, motivo)
            # OJO: el CRM ya reclamo la transferencia para esta solicitud. No se
            # aprueba nada, pero esa transferencia queda apartada hasta que la
            # solicitud se resuelva. Es lo correcto: si la soltaramos, dos
            # corridas de --ver seguidas la asignarian a solicitudes distintas.
            continue

        if MODE == "SAFE" and usr not in WHITELIST:
            log.info("  #%s %s: [SAFE] fuera de whitelist, no aprueba", rid, usr)
            continue

        if (bono > 0 or d.get("manual")) and not fijar_bono(ctx, rid, bono):
            # Sin confirmar: la solicitud sigue 'esperando' con su transferencia
            # reclamada y la proxima vuelta se reintenta entera.
            continue

        log.info("  #%s %s $%s (%s) %s", rid, usr, monto, conf, motivo)
        estado, detalle = aprobar(ctx, rid)
        confirmar(ctx, rid, estado, detalle)
        if estado == "aprobada":
            hechas += 1
            log.info("    OK -> %s", detalle[:120])
        else:
            log.warning("    %s -> %s", estado.upper(), detalle[:160])

    avisar_pendientes(ctx, solo_ver)
    return hechas


def avisar_pendientes(ctx, solo_ver: bool) -> None:
    """Pide al server que avise las transferencias que siguen sin resolverse.

    VA AL FINAL DE LA PASADA, y ese orden es el punto. Una transferencia que
    respalda una carga pedida desde el panel NO puede casar con el matcher de
    las recargas nuestras -- ese camino no crea fila en `recargas` -- asi que
    entra siempre como 'sin resolver'. Recien despues de que este worker hizo
    lo suyo se sabe si quedo algo de verdad huerfano.

    Antes el aviso salia apenas entraba el pago, y cada carga del boton
    "Depositos" disparaba una falsa alarma que se resolvia sola un minuto
    despues. Eso entrena a ignorar el aviso, que es lo que lo rompe el dia que
    sea de verdad.

    Si falla, se loguea y ya: no es parte de aprobar cargas y no puede tumbar
    una pasada que hizo bien su trabajo.
    """
    if solo_ver:
        log.info("(dry-run) no se piden los avisos de transferencias sin resolver")
        return
    key = os.environ.get("API_KEY", "")
    if not key:
        return
    try:
        r = ctx.request.post(url_cola() + "?accion=avisar_pendientes",
                             headers={"X-API-Key": key},
                             data={"minutos": MINUTOS_SIN_RESOLVER})
        d = r.json() or {}
        n = int(d.get("avisados") or 0)
        if n:
            log.warning("%d transferencia(s) sin resolver hace mas de %d min",
                        n, MINUTOS_SIN_RESOLVER)
    except Exception as e:
        log.warning("no pude pedir los avisos de pendientes: %s", e)


def avisar_retiros(ctx, retiros: list, solo_ver: bool) -> None:
    """Le pide al server que avise por Telegram los retiros pedidos desde la
    plataforma. El worker NO los aprueba (saca plata: lo hace una persona), solo
    avisa que hay uno esperando.

    El dedup vive del lado del server (una vez por id de solicitud), asi que
    esto se puede llamar en cada pasada sin repetir el aviso: la misma solicitud
    figura en el panel cada minuto hasta que un agente la resuelve.

    Si falla, se loguea y ya: avisar no es parte de aprobar cargas y no puede
    tumbar una pasada que hizo bien lo suyo.
    """
    if solo_ver:
        log.info("(dry-run) %d retiro(s) en el panel; no se piden avisos", len(retiros))
        return
    # SE LLAMA AUNQUE NO HAYA NINGUNO. Antes habia un `return` temprano con la
    # lista vacia, y con el espejo (migracion 64) eso rompe: el server cierra
    # los retiros que ya no aparecen en el panel, y "no aparece ninguno" es
    # justamente el caso en que se resolvio el ultimo. Sin esta llamada, ese
    # ultimo quedaba abierto para siempre en el CRM.
    # Solo se llama despues de una lectura EXITOSA del panel (traer_solicitudes
    # devolvio algo), asi que una lista vacia significa "no hay", no "no pude
    # leer".
    key = os.environ.get("API_KEY", "")
    if not key:
        return
    try:
        r = ctx.request.post(url_cola() + "?accion=avisar_retiros",
                             headers={"X-API-Key": key},
                             data={"retiros": retiros})
        d = r.json() or {}
        n = int(d.get("avisados") or 0)
        log.info("%d retiro(s) en el panel, %d aviso(s) nuevo(s) por Telegram",
                 len(retiros), n)
    except Exception as e:
        log.warning("no pude pedir los avisos de retiros: %s", e)


# 5 y no 10: es UNA request, y avisa cuando nos estamos quedando sin fichas
# para pagar. Enterarse diez minutos tarde de eso no tiene ninguna ventaja.
STOCK_CADA_MIN = int(os.environ.get("STOCK_CADA_MIN", "5"))
_STOCK_MARCA = "/tmp/gp_stock_visto"


def _url_stock() -> str:
    """De API_URL (.../gp-api/altas_cola.php) sacamos .../gp-api/stock_agente.php"""
    base = (os.environ.get("API_URL", "") or "").split("?")[0]
    return base.rsplit("/", 1)[0] + "/stock_agente.php"


def _stock_toca() -> bool:
    """True si paso STOCK_CADA_MIN desde la ultima lectura.

    Este worker arranca de cero cada minuto (lo lanza el cron), asi que el
    "hace cuanto" no puede vivir en memoria: va en la fecha de un archivo.
    Se mira cada 10 min y no en cada pasada porque el saldo baja de a poco y
    la respuesta del panel trae la lista de usuarios entera -- pedirla 1.440
    veces por dia para ver un numero que casi no se movio es puro gasto.
    """
    try:
        if os.path.isfile(_STOCK_MARCA):
            if (time.time() - os.path.getmtime(_STOCK_MARCA)) < STOCK_CADA_MIN * 60:
                return False
        open(_STOCK_MARCA, "w").close()
        return True
    except Exception:
        return True          # ante la duda, mirar: es una lectura, no un cobro


def revisar_stock(ctx, solo_ver: bool) -> None:
    """Lee NUESTRO saldo de fichas y se lo manda al server, que avisa si esta bajo.

    De donde sale el numero:
        GET {PANEL_API}/agent_admin/user/  ->  result.source_user.balance
    `source_user` es el agente que hace la request, o sea nosotros.

    OJO: esa misma respuesta trae `balance_sum` (la suma de los saldos de los
    JUGADORES) y `users[].balance` (el de uno suelto). Ninguno es nuestro stock
    y los tres son numeros plausibles -- verificado el 13/9/2026 contra el
    "Saldo" que muestra el panel en pantalla: source_user.balance = 233.911,10.

    Si algo falla, se loguea y ya. Mirar el stock no es parte de aprobar cargas
    y no puede tumbar una pasada que hizo bien lo suyo.
    """
    if solo_ver or not _panel_lectura_permitida("stock") or not _stock_toca():
        return
    # Mismo criterio que el libro (24/09/2026): ninguna salida por fallo se va
    # sin decir por que. Un estado que conserva el valor de la ultima vez que
    # anduvo convierte "hace hora y media que no leo" en "estaba bien".
    key = os.environ.get("API_KEY", "")
    if not key:
        PASADA["stock"] = "sin_key"
        log.warning("stock: no hay API_KEY en el entorno")
        return
    try:
        d = leer_json(ctx, PANEL_API + "/agent_admin/user/", "stock", timeout=20_000) or {}
        saldo = ((d.get("result") or {}).get("source_user") or {}).get("balance")
        if saldo is None:
            # La respuesta llego pero no trae el saldo: pasa cuando en vez del
            # JSON vuelve la pagina de login, o sea sesion caida.
            PASADA["stock"] = "sin_saldo"
            log.warning("stock: la respuesta no trae result.source_user.balance")
            return
    except LimitePanel as e:
        PASADA["stock"] = "rate_limit"
        log.warning("stock: respeto el limite del panel: %s", e)
        return
    except DesafioWAF as e:
        PASADA["stock"] = "waf"
        log.warning("stock: el panel devolvio un challenge: %s", e)
        return
    except Exception as e:
        PASADA["stock"] = "error_lectura"
        log.warning("stock: no pude leer el saldo del agente: %s", e)
        return

    # Un saldo ilegible NO se manda: del otro lado, un 0 inventado dispara el
    # aviso de "sin fichas" con la cuenta llena, y un aviso falso quema todos
    # los que vengan despues.
    try:
        r = ctx.request.post(_url_stock(), headers={"X-API-Key": key},
                             data={"saldo": float(saldo)}, timeout=20_000)
        d = r.json() or {}
        if d.get("aviso"):
            log.warning("stock BAJO: %s (avisa bajo %s) -- se mando el aviso",
                        d.get("saldo"), d.get("umbral"))
        else:
            log.info("stock de fichas: %s", d.get("saldo"))
        PASADA["stock"] = "ok"
    except Exception as e:
        log.warning("stock: no pude reportar el saldo: %s", e)


# ---------------------------------------------------------------------------
# El LIBRO: lo que la plataforma ejecuto de verdad
# ---------------------------------------------------------------------------
# 5 Y NO 15 (18/09/2026). El libro no es un dato de consulta: es lo que evita
# pagar un retiro dos veces. La pantalla de Retiros pendientes cruza cada
# pedido contra `operaciones_panel` y avisa *"esto ya figura hecho en el
# panel"*, asi que con 15 minutos de atraso un operador podia pagar a mano en
# el panel y otro aprobar el mismo pedido en el CRM sin ver el aviso -- que es
# exactamente lo que paso el 16/09 con tres de cuatro retiros.
# Cuesta 4-6 requests y un par de segundos, sobre un minuto de presupuesto.
LIBRO_CADA_MIN = int(os.environ.get("LIBRO_CADA_MIN", "5"))
LIBRO_DIAS     = int(os.environ.get("LIBRO_DIAS", "30"))
# En la pasada frecuente alcanza con solapar dos días: es suficiente para
# capturar depósitos/retiros recientes y sus cambios de estado. Releer 30 días
# cada cinco minutos gastaba hasta 15 páginas por tipo aunque nada histórico
# hubiera cambiado. Una reconciliación completa diaria recupera operaciones
# tardías y corrige cualquier hueco del tramo corto.
LIBRO_DIAS_RECIENTE = max(1, int(os.environ.get("LIBRO_DIAS_RECIENTE", "2")))
LIBRO_RECONCILIAR_CADA_H = max(1, int(os.environ.get("LIBRO_RECONCILIAR_CADA_H", "24")))
# El historial puede concentrar cientos de operaciones en dos días. Pedir 500
# por página reduce las lecturas consecutivas; el panel puede aplicar un tope
# propio y devolver 50, por eso la paginación sigue detectando páginas llenas.
LIBRO_POR_PAGINA = max(50, min(500, int(os.environ.get("LIBRO_POR_PAGINA", "500"))))
# Estas marcas deben sobrevivir al reinicio del contenedor. Si desaparecen,
# cada arranque repite el backfill de 30 días y vuelve a disparar el rate limit.
_ESTADO_COLECTOR = "/datos" if os.path.isdir("/datos") else tempfile.gettempdir()
_LIBRO_MARCA   = os.path.join(_ESTADO_COLECTOR, "gp_libro_visto")
_LIBRO_COMPLETO_MARCA = os.path.join(_ESTADO_COLECTOR, "gp_libro_completo_visto")
_LIBRO_COMPLETO_INTENTO = os.path.join(_ESTADO_COLECTOR, "gp_libro_completo_intento")
HISTORIAL      = f"{PANEL_API}/agent_admin/payment/requests/history/"


def _url_libro() -> str:
    """De API_URL (.../gp-api/altas_cola.php) sacamos .../gp-api/operaciones_panel.php"""
    base = (os.environ.get("API_URL", "") or "").split("?")[0]
    return base.rsplit("/", 1)[0] + "/operaciones_panel.php"


def _libro_toca() -> bool:
    """True si paso LIBRO_CADA_MIN desde la ultima sincronizacion.

    Mismo mecanismo que _stock_toca(): este worker arranca de cero cada minuto
    (lo lanza el cron), asi que el "hace cuanto" va en la fecha de un archivo y
    no en memoria. Lee los dos días recientes cada 5 min; los 30 días completos se concilian una vez al día.
    """
    try:
        if os.path.isfile(_LIBRO_MARCA):
            if (time.time() - os.path.getmtime(_LIBRO_MARCA)) < LIBRO_CADA_MIN * 60:
                return False
        open(_LIBRO_MARCA, "w").close()
        return True
    except Exception:
        return True          # ante la duda, sincronizar: es una lectura


def _libro_completo_toca() -> bool:
    """Pide una reconciliación larga, con enfriamiento ante fallos.

    La pasada de cada cinco minutos lee una ventana reciente. El espejo
    completo se ejecuta al menos cada LIBRO_RECONCILIAR_CADA_H horas. Se
    recuerda también el intento para que un bloqueo del WAF no dispare el
    backfill de 30 días en cada vuelta del cron.
    """
    intervalo = LIBRO_RECONCILIAR_CADA_H * 3600
    try:
        if os.path.isfile(_LIBRO_COMPLETO_MARCA):
            if time.time() - os.path.getmtime(_LIBRO_COMPLETO_MARCA) < intervalo:
                return False
        if os.path.isfile(_LIBRO_COMPLETO_INTENTO):
            if time.time() - os.path.getmtime(_LIBRO_COMPLETO_INTENTO) < intervalo:
                return False
        open(_LIBRO_COMPLETO_INTENTO, "w").close()
        return True
    except Exception:
        return False  # si no se puede leer/escribir el marcador, evitar el backfill


def _libro_completo_ok() -> None:
    """Sella la última reconciliación completa exitosa."""
    try:
        open(_LIBRO_COMPLETO_MARCA, "w").close()
        if os.path.exists(_LIBRO_COMPLETO_INTENTO):
            os.remove(_LIBRO_COMPLETO_INTENTO)
    except Exception as e:
        log.warning("libro: no pude sellar la reconciliación completa: %s", str(e)[:100])


def _libro_paginas(ctx, tipo: int, dias: int, max_paginas: int = 2000) -> list:
    """Todas las paginas del historial para un tipo (0 deposito, 1 retiro).

    PAGINAR NO ES OPCIONAL: el endpoint devuelve `count` filas por pagina, asi
    que sin esto una ventana con mas movimiento se corta en la primera y el
    libro quedaria con un agujero silencioso justo en los meses mas activos.

    Y EL TOPE DE PAGINAS ERA OTRO AGUJERO SILENCIOSO, del mismo tamaño que el
    que este docstring venia a evitar. Estaba en 60 paginas x 50 filas = 3.000,
    y el backfill de 400 dias lo alcanzo: al 19/09/2026 el libro tenia
    EXACTAMENTE 3.000 depositos, todos de noviembre de 2025, y CERO en los ocho
    meses siguientes -- mientras los retiros de esos mismos meses estaban
    completos (749 en diciembre, 476 en enero). Un negocio con retiros y sin
    depositos no existe: lo que faltaba era el historial, cortado a la mitad.

    Lo que lo hacia invisible es que el corte se veia igual que "no hay mas
    datos". El `while` terminaba y la funcion devolvia lo que tenia, y
    `sincronizar_libro` lo guardaba como si estuviera completo.

    DOS CAMBIOS, y el segundo importa mas que el primero:
      - el tope sube a 2.000 paginas (100.000 filas). Se subio en dos pasos y
        el aviso nuevo fue el que lo guio: con 400 paginas el backfill trajo
        20.000 depositos y AVISO que seguia truncado -- noviembre, diciembre y
        enero completos, febrero en adelante todavia en cero. Sin ese aviso se
        habria dado por terminado otra vez. La pasada normal mira 30 dias
        (~130 depositos, 3 paginas), asi que nunca se acerca al tope;
      - y si ALGUNA VEZ se alcanza, se avisa fuerte en vez de devolver en
        silencio. Un tope que se toca deja de ser un limite de seguridad y pasa
        a ser una mentira sobre los datos.

    Sigue habiendo un tope a proposito: sin el, una respuesta rara del panel
    (una pagina que siempre devuelve 50 filas iguales) dejaria el proceso
    girando para siempre y el cron del minuto no volveria a correr.
    """
    hoy = datetime.now().date()
    filas, pagina = [], 0
    while pagina < max_paginas:
        params = {
            "type": tipo,
            "date_from": (hoy - timedelta(days=dias)).isoformat(),
            # +1 dia de margen, mismo motivo que en una_pasada(): el server
            # agrupa por fecha con un desfasaje respecto del reloj local.
            "date_to": (hoy + timedelta(days=1)).isoformat(),
            "count": LIBRO_POR_PAGINA,
            "page": pagina,
        }
        # El challenge de ServicePipe contesta 200 con HTML, y seguir paginando
        # guardaria un libro incompleto como si estuviera completo. Se reintenta
        # la pagina; si igual no sale, leer_json levanta DesafioWAF y la
        # sincronizacion entera se corta, que es lo correcto.
        data = leer_json(ctx, HISTORIAL + "?" + urlencode(params),
                         f"libro (tipo {tipo}, pagina {pagina})", timeout=30_000) or {}
        cuerpo = data.get("result") if isinstance(data.get("result"), dict) else data
        items = cuerpo.get("items") if isinstance(cuerpo, dict) else None
        if not isinstance(items, list) or not items:
            break
        filas += [x for x in items if isinstance(x, dict)]
        if len(items) < 50:
            break
        pagina += 1

    # Se salio por el tope y no porque se acabaron los datos: el libro que se
    # va a guardar esta INCOMPLETO. No se puede corregir solo desde aca --hace
    # falta subir el tope o acortar la ventana-- pero callarlo es lo que dejo
    # ocho meses de depositos afuera sin que nadie se enterara.
    if pagina >= max_paginas:
        clase = "depositos" if tipo == 0 else "retiros"
        log.error("libro: TRUNCADO. Se alcanzo el tope de %d paginas (%d %s en "
                  "%d dias) y quedaron operaciones sin traer. El historial "
                  "anterior a la mas vieja de estas va a figurar en CERO, que "
                  "no es un dato: es una ausencia.",
                  max_paginas, len(filas), clase, dias)
        PASADA["libro_truncado"] = clase
    return filas


def sincronizar_libro(ctx, solo_ver: bool, dias: int = LIBRO_DIAS,
                      forzar: bool = False) -> None:
    """Espeja en nuestra base lo que la plataforma EJECUTO de verdad.

    POR QUE HACE FALTA. Finanzas contaba los retiros desde `acciones_saldo`,
    que es NUESTRA cola: solo tiene los que el jugador pide por el chat. El
    retiro pedido con el boton de adentro del juego, y el que el operador hace
    directo desde el panel, no pasan por ahi. Medido el 14/09/2026 sobre 60
    dias: el libro tenia 44 retiros por $157.630 y Finanzas veia 5 por $692.

    POR QUE SE PUEDE CONFIAR EN ESTE LIBRO. El endpoint ignora el parametro
    `status` y devuelve todo con status=1 porque no lista solicitudes con su
    resultado: lista OPERACIONES EJECUTADAS. Verificado buscando un deposito
    que rechazamos a mano (request_id 234314468) -- no esta, y sus ids vecinos
    si. Asi que estar en el libro prueba que la operacion se hizo.

    La lectura rutinaria consulta los últimos dos días cada cinco minutos y
    reconcilia 30 días una vez al día. El solapamiento captura operaciones
    nuevas y tardías sin pedir quince páginas históricas en cada vuelta; la
    pasada completa conserva la reparación de movimientos atrasados.

    Se mandan las dos clases. Los depositos no se usan todavia para sumar, pero
    son el control cruzado de los que el bot marco 'hecha' sin que la
    plataforma los registre -- que es el bug del documento para Fauno.

    Si algo falla se loguea y ya: esto no es parte de aprobar cargas y no puede
    tumbar una pasada que hizo bien lo suyo.
    """
    if solo_ver or not _panel_lectura_permitida("libro") or (not forzar and not _libro_toca()):
        return
    # ------------------------------------------------------------------
    # CADA SALIDA POR FALLO DEJA DICHO POR QUE, y esto no es prolijidad.
    #
    # Hasta el 24/09/2026 solo el camino del WAF y el del exito escribian
    # PASADA["libro"]. Las otras cuatro salidas se iban sin tocar nada, asi que
    # el estado quedaba con el valor de la ULTIMA vez que habia andado. En
    # salud_bot.php se leia:
    #
    #     libro   hace 93 min   estado: ok
    #
    # y eso es una frase que se contradice sola: "estuvo bien hace hora y
    # media". Era verdad hace hora y media, y desde entonces venia fallando
    # cada cinco minutos sin decir una palabra. Para saber cual de los cuatro
    # motivos era habia que ir al log del VPS.
    #
    # Es exactamente el fallo silencioso que este sistema vino a detectar,
    # adentro del sistema. El estado tiene que poder contradecir a la fecha.
    # ------------------------------------------------------------------
    key = os.environ.get("API_KEY", "")
    if not key:
        PASADA["libro"] = "sin_key"
        log.warning("libro: no hay API_KEY en el entorno")
        return

    reconciliacion_completa = forzar or dias != LIBRO_DIAS
    if not forzar and dias == LIBRO_DIAS:
        reconciliacion_completa = _libro_completo_toca()
        if not reconciliacion_completa:
            dias = LIBRO_DIAS_RECIENTE

    try:
        ops = _libro_paginas(ctx, 1, dias) + _libro_paginas(ctx, 0, dias)
    except LimitePanel as e:
        PASADA["libro"] = "rate_limit"
        log.warning("libro: %s. Lo retomo al vencer la pausa del panel.", e)
        return
    except DesafioWAF as e:
        PASADA["libro"] = "waf"
        log.warning("libro: %s. Lo sincronizo en la proxima vuelta.", e)
        return
    except Exception as e:
        PASADA["libro"] = "error_lectura"
        log.warning("libro: no pude leer el historial: %s", e)
        return

    if not ops:
        # CERO OPERACIONES EN 30 DIAS NO ES UN DATO, ES UNA AUSENCIA. Un casino
        # con movimiento no tiene un mes vacio: o el panel contesto raro, o la
        # sesion se cayo y devolvio una pagina de login. Antes esto se
        # registraba como info y se iba sin dejar rastro en el estado.
        PASADA["libro"] = "ok"
        log.info("libro: sin operaciones en la ventana de %d dias", dias)
        if reconciliacion_completa:
            _libro_completo_ok()
        return

    # Se manda la ventana ENTERA, no solo lo nuevo: del otro lado `payment_id`
    # es PK con upsert, asi que una pasada perdida se recupera sola en la
    # siguiente sin ningun estado que mantener de este lado.
    try:
        r = ctx.request.post(_url_libro(), headers={"X-API-Key": key},
                             data={"operaciones": ops}, timeout=60_000)
        d = r.json() or {}
        if not d.get("ok"):
            PASADA["libro"] = "rechazado"
            log.warning("libro: el server rechazo la sincronizacion: %s",
                        str(d.get("error"))[:120])
            return
        PASADA["libro"] = "ok"
        log.info("libro: %s operaciones (%s guardadas, %s ignoradas), desde %s",
                 d.get("recibidas"), d.get("guardadas"), d.get("ignoradas"),
                 d.get("libro_desde"))
        if reconciliacion_completa:
            _libro_completo_ok()
    except Exception as e:
        PASADA["libro"] = "error_reporte"
        log.warning("libro: no pude reportar las operaciones: %s", e)


# ---------------------------------------------------------------------------
# El ESPEJO DE SALDOS: cuanta plata tiene cada jugador AHORA
# ---------------------------------------------------------------------------
# POR QUE ESTA ACA Y NO EN sync_usuarios.py.
#
# `usuarios.balance` es el saldo real del jugador en ganamos, y de ahi salen el
# numero de la ficha del CRM, el que mira el chatbot para dejar retirar, y el
# que el operador usa para decidir cuanto pagar. Lo escribia UNA sola cosa: el
# contenedor `ganamos-bot-sync` (sync_usuarios.py, --loop 300).
#
# Ese contenedor esta APAGADO POR DEFECTO, y con razon: en el compose lleva
# `profiles: ["sync"]` porque usa su propio estado_sesion.json, o sea un SEGUNDO
# login con la misma cuenta de agente -- y los dos se patean la sesion. La
# eleccion era "saldos al dia" o "altas funcionando", nunca las dos.
#
# Peor: el chequeo de scripts/deploy-bot.sh solo avisa si ese contenedor EXISTE
# y esta caido. Si nunca se creo, no dice nada. O sea que el espejo podia estar
# muerto desde siempre en silencio, y el unico sintoma era el que reporto
# Nahuel el 15/09/2026: "el saldo del jugador tarda en actualizarse o no se
# actualiza".
#
# Este worker YA esta logueado -- con la sesion del creador, la misma -- y ya
# corre cada minuto. Leer el listado de usuarios es una lectura mas, como las
# que ya hace para el libro y para el stock: no agrega ningun login, asi que el
# problema de las dos sesiones desaparece.
USUARIOS_CADA_MIN = int(os.environ.get("USUARIOS_CADA_MIN", "15"))
# CUANTOS JUGADORES POR REQUEST. Es la palanca mas grande que tenemos contra el
# WAF, y estuvo en 50 por herencia: es lo que usaba sync_usuarios.py.
#
# CADA PAGINA ES UNA OPORTUNIDAD DE QUE NOS DESAFIEN. Con 3.073 jugadores,
# pasar de 50 a 500 por página bajó el padrón de 62 a 7 requests. El padrón
# completo corre cada 15 minutos; la lectura rápida por actividad evita volver
# a consultar al mismo jugador si no escribió ni tuvo movimientos nuevos.
#
# MEDIDO EN PRODUCCION el 18/09/2026 (3 muestras por tamaño):
#
#     count= 50   0,36 s/pagina  x 62 paginas  =  47 s el barrido
#     count=200   0,52 s/pagina  x 16 paginas  =  15 s
#     count=500   1,07 s/pagina  x  7 paginas  =  10 s
#
# El WAF ya está cortando el lote de 200 en la página 13. En tres muestras
# previas, 500 bajó el barrido a 7 requests y 10 s; usamos ese tamaño para
# quedar por debajo del umbral que ahora vemos en producción.
USUARIOS_POR_PAGINA = int(os.environ.get("USUARIOS_POR_PAGINA", "500"))
# La API de Ganamos puede aceptar un `count` grande y aun así devolver páginas
# chicas. Más importante: un barrido largo emite muchas lecturas consecutivas
# y es el patrón que dispara el rate limit. Repartimos el barrido entre vueltas
# del worker, guardando la próxima página en `_USUARIOS_PAGINA`.
# Leandro supera las 10.000 filas: 6 páginas por minuto agotaban el límite del
# panel antes de completar el padrón y el fusible pausaba también otras lecturas.
# Dos por vuelta distribuyen el mismo barrido en más minutos sin ráfagas; los
# saldos de usuarios activos siguen refrescándose en cada pasada del minuto.
USUARIOS_PAGINAS_POR_PASADA = max(1, int(os.environ.get("USUARIOS_PAGINAS_POR_PASADA", "2")))
USUARIOS_POR_POST = 300      # tamano del lote hacia nuestro server
USUARIOS_MAX_PAGINAS = 200   # 10.000 jugadores: freno duro, no un limite real
_USUARIOS_MARCA = os.path.join(_ESTADO_COLECTOR, "gp_usuarios_visto")

# CUANTO PUEDE DURAR UN BARRIDO ANTES DE CORTARLO Y SEGUIR EN LA PROXIMA.
#
# El cron corre cada minuto con `flock -w 45`, así que limitamos el espejo a 35
# segundos para no hacer esperar las cargas y los retiros. Con lotes de 500 el
# recorrido completo medido fue de unos 10 segundos; si el WAF lo corta, se
# guarda la página y se retoma en la próxima vuelta.
#
# CORTAR Y GUARDAR LO LEIDO ES HONESTO, y no lo era antes de la migracion 68:
# `saldo_visto_en` es POR FILA, asi que los jugadores que no se alcanzaron a
# leer conservan su fecha vieja y el CRM los sigue mostrando como viejos. Nadie
# queda marcado como recien leido sin haberlo sido. (El comentario de
# _usuarios_paginas decia lo contrario: es de cuando la fecha era una sola para
# toda la tabla.)
#
# Y no se pierde a nadie: se recuerda en que pagina quedo y la proxima arranca
# ahi. Sin eso siempre se leerian los mismos primeros 1.500 y los ultimos --los
# jugadores mas nuevos, justo los que importan-- no se espejarian nunca.
# EL PRESUPUESTO SE COMPARTE CON LAS CARGAS, aunque no lo parezca.
#
# `ejecutar_cargas.py` --el que deposita las fichas que el jugador ya pago--
# corre cada minuto y toma EL MISMO `flock /tmp/gp_panel.lock` que este worker,
# con `-w 45`: espera 45 segundos y si no lo consigue, PIERDE EL TURNO.
#
# Los 35 segundos cubren el espejo, además de las solicitudes, el libro, el
# stock y los retiros; si el recorrido tarda más se corta sin marcar como
# leídas las filas que todavía no se consultaron.
USUARIOS_MAX_SEG = int(os.environ.get("USUARIOS_MAX_SEG", "35"))
_USUARIOS_PAGINA = os.path.join(_ESTADO_COLECTOR, "gp_usuarios_pagina")


def _pagina_inicial() -> int:
    """Donde quedo el barrido anterior. 0 si termino o si la marca es vieja."""
    try:
        if not os.path.isfile(_USUARIOS_PAGINA):
            return 0
        # Una marca olvidada nunca puede dejar las primeras paginas sin leer
        # para siempre: pasada media hora se vuelve a empezar de cero.
        if (time.time() - os.path.getmtime(_USUARIOS_PAGINA)) > 1800:
            return 0
        return max(0, int(open(_USUARIOS_PAGINA).read().strip() or "0"))
    except Exception:
        return 0


def _guardar_pagina(pagina: int) -> None:
    try:
        with open(_USUARIOS_PAGINA, "w") as f:
            f.write(str(max(0, pagina)))
    except Exception:
        pass


def _url_usuarios() -> str:
    """De API_URL (.../gp-api/altas_cola.php) sacamos .../gp-api/usuarios_sync.php"""
    base = (os.environ.get("API_URL", "") or "").split("?")[0]
    if "/api/" in base:
        return base.rsplit("/api/", 1)[0] + "/api/usuarios_sync.php"
    return base.rsplit("/", 1)[0] + "/usuarios_sync.php"


def _usuarios_toca() -> bool:
    """True si paso USUARIOS_CADA_MIN desde el ultimo espejo.

    Mismo mecanismo que _libro_toca() y _stock_toca(): el worker arranca de cero
    en cada pasada del cron, asi que el "hace cuanto" vive en la fecha de un
    archivo y no en memoria. El padron completo se actualiza cada 15 minutos;
    los jugadores con actividad nueva se consultan en cada pasada del minuto,
    asi que su saldo habitual sigue demorando hasta un minuto.
    """
    try:
        # Si el barrido anterior se repartió o cortó, continuarlo en la vuelta
        # siguiente en vez de esperar otros 15 minutos. El cursor se reinicia
        # automáticamente si quedó abandonado por más de 30 minutos.
        if _pagina_inicial() > 0:
            return True
        if os.path.isfile(_USUARIOS_MARCA):
            if (time.time() - os.path.getmtime(_USUARIOS_MARCA)) < USUARIOS_CADA_MIN * 60:
                return False
        open(_USUARIOS_MARCA, "w").close()
        return True
    except Exception:
        return True          # ante la duda, espejar: es una lectura


def _usuario_normalizado(u: dict) -> dict:
    """Las mismas claves que espera usuarios_sync.php (y que mandaba el sync).

    `bonus` viaja pero del otro lado NO se pisa en un update: `usuarios.bonus`
    paso a ser nuestro contador interno (ruleta, CRM) y no tiene nada que ver
    con ningun campo del panel.
    """
    return {
        "id": u.get("id"),
        "username": u.get("username"),
        "balance": u.get("balance") or 0,
        "bonus": u.get("bonus_balance") or u.get("bonus") or 0,
        "total_deposits": u.get("total_deposits") or 0,
        "role": u.get("role"),
        "is_banned": bool(u.get("is_banned")),
        "creation_date": u.get("creation_date"),
    }


def _usuarios_items(data):
    """El listado viene anidado distinto segun la version del panel."""
    if isinstance(data, list):
        return data
    if isinstance(data, dict):
        for k in ("users", "items", "result", "data"):
            v = data.get(k)
            if isinstance(v, list):
                return v
            if isinstance(v, dict):
                r = _usuarios_items(v)
                if r is not None:
                    return r
    return None


def _usuarios_items_estrictos(data, que: str) -> list:
    """Distingue una pagina vacia real de un payload desconocido del panel.

    None significa que no encontramos una lista en la respuesta; solo [] es un
    fin de pagina valido. Confundir ambos deja parte de los saldos viejos y
    marca el espejo como exitoso.
    """
    items = _usuarios_items(data)
    if items is None:
        raise RespuestaPanelInvalida(f"{que}: respuesta sin lista de usuarios")
    if any(not isinstance(u, dict) for u in items):
        raise RespuestaPanelInvalida(f"{que}: la lista contiene filas invalidas")
    if any(not (u.get("username") or u.get("login")) for u in items):
        raise RespuestaPanelInvalida(f"{que}: una fila no tiene username")
    return items


def _usuarios_paginas(ctx) -> list:
    """Todos los jugadores del agente, paginados.

    Levanta DesafioWAF si el WAF se mete en el medio y no se deja despejar, y
    eso corta la pasada entera a proposito: media lista espejada se veria igual
    que una completa y dejaria saldos viejos marcados como recien leidos, que
    es justo la mentira que este espejo viene a sacar.

    EL REINTENTO VA POR PAGINA Y NO ALREDEDOR DE TODA LA FUNCION. Son ~62
    paginas y casi un minuto de trabajo: si el challenge pega en la 50, volver
    a empezar cuesta las 50 que ya salieron bien y no entra en el minuto del
    cron. Reintentando la pagina que fallo, un challenge cuesta una request.
    """
    me = leer_json(ctx, f"{PANEL_API}/user/check", "espejo de saldos", timeout=30_000)
    agent_id = ((me or {}).get("result") or {}).get("id")
    if not agent_id:
        raise DesafioWAF("el panel no dijo quienes somos (sin agent_id)")

    arranque = time.monotonic()
    # Se retoma donde quedo el barrido anterior si aquel se corto por tiempo.
    pagina = _pagina_inicial()
    if pagina:
        log.info("espejo de saldos: retomo en la pagina %d", pagina)
    todos, completo = [], True
    paginas_leidas = 0
    while pagina < USUARIOS_MAX_PAGINAS:
        if time.monotonic() - arranque > USUARIOS_MAX_SEG:
            log.warning("espejo de saldos: me pase de %d s en la pagina %d. Guardo "
                        "lo leido y sigo desde ahi en el proximo barrido.",
                        USUARIOS_MAX_SEG, pagina)
            _guardar_pagina(pagina)
            completo = False
            break
        url = (f"{PANEL_API}/agent_admin/user/?count={USUARIOS_POR_PAGINA}&page={pagina}"
               # La cuenta madre también puede ver a los agentes clientes.
               # Espejar toda la estructura mezclaba sus jugadores en el CRM
               # propio. Acá solo pertenecen los jugadores directos del agente.
               f"&user_id={agent_id}&is_banned=false&is_direct_structure=true")
        try:
            items = _usuarios_items_estrictos(
                leer_json(ctx, url, f"espejo de saldos (pagina {pagina})", timeout=45_000),
                f"espejo de saldos (pagina {pagina})")
        except DesafioWAF:
            # NO SE TIRA LO QUE YA SALIO BIEN. Medido el 18/09/2026: el WAF se
            # planto en la pagina 9 y agoto los cuatro intentos, y con eso se
            # descartaban las nueve paginas anteriores -- 450 jugadores que ya
            # estaban leidos. Se guarda lo que hay y la proxima pasada retoma
            # justo en la que fallo.
            #
            # Si ni la primera salio no hay nada que guardar, y ahi si conviene
            # que la excepcion suba: el que llama lo registra como "waf", que es
            # lo que el indicador de salud tiene que ver.
            if not todos:
                raise
            log.warning("espejo de saldos: el WAF se planto en la pagina %d. "
                        "Guardo las %d anteriores y retomo ahi.", pagina, pagina)
            _guardar_pagina(pagina)
            completo = False
            break
        except RespuestaPanelInvalida:
            if not todos:
                raise
            log.warning("espejo de saldos: respuesta invalida en pagina %d. "
                        "Guardo las %d anteriores y retomo ahi.", pagina, pagina)
            _guardar_pagina(pagina)
            completo = False
            break
        if not items:
            break
        todos += [_usuario_normalizado(u) for u in items]
        paginas_leidas += 1
        if len(items) < USUARIOS_POR_PAGINA:
            break
        pagina += 1
        if paginas_leidas >= USUARIOS_PAGINAS_POR_PASADA:
            log.info("espejo de saldos: reparto el barrido tras %d páginas; "
                     "continúo desde la página %d en la próxima vuelta",
                     paginas_leidas, pagina)
            _guardar_pagina(pagina)
            completo = False
            break
        time.sleep(0.4)      # gentil con el WAF, igual que el sync viejo
    # Se llego al final de la lista: el proximo barrido arranca de cero, asi las
    # primeras paginas tampoco se quedan sin leer cuando hubo que retomar.
    if completo:
        _guardar_pagina(0)
    return todos


ACTIVOS_MINUTOS = int(os.environ.get("ACTIVOS_MINUTOS", "3"))
ACTIVOS_TOPE    = int(os.environ.get("ACTIVOS_TOPE", "15"))
# Se consulta por actividad reciente y con tope. Antes se podían hacer 60 GET
# por pasada y se repetían jugadores durante 15 minutos aunque ya no estuvieran
# activos. El endpoint ordena por la señal más reciente.
ACTIVOS_PAUSA_S = float(os.environ.get("ACTIVOS_PAUSA_S", "0.2"))


def refrescar_saldos_activos(ctx, solo_ver: bool) -> None:
    """El saldo de los jugadores con actividad muy reciente.

    POR QUE EXISTE (Nahuel, 18/09/2026): *"muchas veces las personas dicen
    quiero retirar 5000 y el bot le dice no tenes 5000, tenes 1000, y eso es
    porque el saldo en el CRM no se esta actualizando lo suficientemente
    rapido"*. Y es exacto: `fichas_pedir_retiro()` decide con `usuarios.balance`,
    que es el espejo, y el espejo completo corre cada 5 minutos porque son ~62
    paginas y casi un minuto de trabajo. El jugador acaba de ganar, pide
    retirar, y el bot le discute con un numero viejo.

    Espejar los 3.000 mas seguido no entra en un minuto. Pero el panel deja
    pedir UN jugador (`?username=`, verificado el 18/09: devuelve 1 fila), asi
    que refrescar a los que estan activos cuesta una llamada por cabeza -- y
    los activos son un punado.

    Va en cada pasada del cron (un minuto), con ventana de 3 minutos y un tope
    de 15 usuarios. El endpoint filtra la actividad posterior a la última
    lectura exitosa, así que no vuelve a consultar al mismo jugador en cada
    pasada si no hubo novedades. Mantiene frescos los saldos sin repetir
    consultas innecesarias.

    Best-effort de punta a punta, igual que el espejo completo: esto no decide
    nada. Si falla, el espejo de los 5 minutos sigue siendo la red.
    """
    if not _panel_lectura_permitida("saldos por actividad reciente"):
        PASADA["activos"] = _motivo_pausa_panel()
        return
    key = os.environ.get("API_KEY", "")
    if solo_ver:
        return
    if not key:
        PASADA["activos"] = "sin_key"
        return
    try:
        r = ctx.request.get(
            f"{_url_usuarios()}?accion=activos&minutos={ACTIVOS_MINUTOS}&limite={ACTIVOS_TOPE}",
            headers={"X-API-Key": key}, timeout=30_000)
        if not r.ok:
            raise RespuestaPanelInvalida(f"lista de actividad respondio HTTP {r.status}")
        payload = r.json() or {}
        if not payload.get("ok"):
            raise RespuestaPanelInvalida("la consulta de actividad fue rechazada")
        nombres = payload.get("usuarios") if isinstance(payload, dict) else None
        if not isinstance(nombres, list):
            raise RespuestaPanelInvalida("usuarios activos respondio un payload inesperado")
    except Exception as e:
        PASADA["activos"] = "error_actividad"
        log.warning("saldos activos: no pude pedir la lista: %s", e)
        return
    if not nombres:
        PASADA["activos"] = "ok"
        return

    frescos = []
    # Cuantos jugadores seguidos se cayeron por el WAF. Un challenge suelto lo
    # arregla el reintento; si se cayeron tres al hilo el WAF esta cerrado y
    # seguir pidiendo 60 veces solo gasta el minuto de la pasada.
    seguidos = 0
    fallidos = 0
    for indice, nombre in enumerate(nombres):
        if indice and ACTIVOS_PAUSA_S > 0:
            time.sleep(ACTIVOS_PAUSA_S)
        try:
            url = (f"{PANEL_API}/agent_admin/user/?count=5&page=0"
                   f"&username={quote(str(nombre))}")
            items = _usuarios_items_estrictos(
                leer_json(ctx, url, f"saldo de {nombre}", timeout=20_000),
                f"saldo de {nombre}")
            for u in items:
                if not isinstance(u, dict):
                    continue
                # El filtro del panel es por prefijo, no exacto: se queda SOLO
                # el que coincide. Sin esto, pedir "juan" traeria "juan2" y le
                # escribiriamos a la fila equivocada el saldo de otro.
                un = str(u.get("username") or u.get("login") or "")
                if un.lower() == str(nombre).lower():
                    frescos.append(_usuario_normalizado(u))
                    break
        except LimitePanel as e:
            PASADA["activos"] = _motivo_pausa_panel()
            log.warning("saldos activos: paro el lote y respeto el rate limit: %s", e)
            break
        except DesafioWAF:
            seguidos += 1
            PASADA["activos"] = "waf"
            # leer_json abre el fusible cuando agota los reintentos. Las
            # lecturas siguientes ya no saldran al panel, asi que no sigamos
            # recorriendo la lista como si fueran nuevos fallos individuales.
            if _espera_panel_restante() > 0:
                break
            if seguidos >= 3:
                log.info("saldos activos: el WAF no afloja, dejo el resto "
                         "para la proxima (%d refrescado(s))", len(frescos))
                break
            # ANTES ESTE ERA UN `return` Y SE PERDIAN TODOS. Un challenge sobre
            # UN jugador no dice nada de los otros, y justamente el que sigue
            # puede ser el que esta pidiendo un retiro ahora mismo. Se lo saltea
            # a el y la lista sigue.
            log.info("saldos activos: %s quedo sin refrescar (WAF)", nombre)
            fallidos += 1
            continue
        except Exception as e:
            fallidos += 1
            log.info("saldos activos: %s -> %s", nombre, str(e)[:80])
        seguidos = 0

    if not frescos:
        PASADA.setdefault("activos", "error_lectura")
        return
    try:
        r = ctx.request.post(_url_usuarios(), headers={"X-API-Key": key},
                             data={"usuarios": frescos}, timeout=45_000)
        d = r.json() or {}
        if not r.ok or not d.get("ok"):
            PASADA["activos"] = "error_reporte"
            log.warning("saldos activos: el CRM no guardo el lote: %s",
                        str(d.get("error") or r.status)[:120])
            return
        log.info("saldos activos: %d de %d jugador(es) refrescado(s)",
                 int(d.get("guardados") or 0), len(nombres))
        PASADA["activos"] = "parcial" if fallidos else "ok"
    except Exception as e:
        PASADA["activos"] = "error_reporte"
        log.warning("saldos activos: no pude guardar: %s", e)


def sincronizar_usuarios(ctx, solo_ver: bool, forzar: bool = False) -> None:
    """Espeja el saldo de todos los jugadores en la tabla `usuarios`.

    Best-effort, como el libro y el stock: si falla se loguea y la pasada sigue.
    Aprobar cargas es lo que no puede fallar; esto es una comodidad que se
    arregla sola en la vuelta siguiente.
    """
    if solo_ver:
        return
    if not _panel_lectura_permitida("espejo completo"):
        PASADA["espejo"] = _motivo_pausa_panel()
        return
    if not forzar and not _usuarios_toca():
        return
    key = os.environ.get("API_KEY", "")
    if not key:
        PASADA["espejo"] = "sin_key"
        log.warning("espejo de saldos: no hay API_KEY en el entorno")
        return

    try:
        usuarios = _usuarios_paginas(ctx)
    except LimitePanel as e:
        PASADA["espejo"] = "rate_limit"
        log.warning("espejo de saldos: %s. Lo retomo al vencer la pausa del panel.", e)
        return
    except DesafioWAF as e:
        PASADA["espejo"] = "waf"
        log.warning("espejo de saldos: %s. Lo reintento en la proxima vuelta.", e)
        return
    except Exception as e:
        PASADA["espejo"] = "error_lectura"
        log.warning("espejo de saldos: no pude leer el listado: %s", e)
        return

    if not usuarios:
        # CERO JUGADORES NO ES UN DATO. Hay 3.000 en el panel: si vuelve vacio
        # es la sesion caida devolviendo una pagina de login, no un casino sin
        # gente.
        PASADA["espejo"] = "vacio"
        log.warning("espejo de saldos: el panel no devolvio NINGUN jugador")
        return

    guardados = 0
    try:
        for i in range(0, len(usuarios), USUARIOS_POR_POST):
            r = ctx.request.post(_url_usuarios(), headers={"X-API-Key": key},
                                 data={"usuarios": usuarios[i:i + USUARIOS_POR_POST]},
                                 timeout=60_000)
            d = r.json() or {}
            if not d.get("ok"):
                PASADA["espejo"] = "rechazado"
                log.warning("espejo de saldos: el server rechazo el lote: %s",
                            str(d.get("error"))[:120])
                return
            guardados += int(d.get("guardados") or 0)
    except Exception as e:
        PASADA["espejo"] = "error_guardado"
        log.warning("espejo de saldos: no pude guardar (%s guardados antes): %s",
                    guardados, e)
        return

    # 'parcial' es un barrido que se corto por presupuesto: se guardo lo leido y
    # se retoma, pero NO cuenta como lectura buena -- si solo hubiera parciales,
    # media tabla envejeceria sin que nadie lo note.
    PASADA["espejo"] = "parcial" if _pagina_inicial() else "ok"
    log.info("espejo de saldos: %d jugadores leidos, %d guardados",
             len(usuarios), guardados)


def _url_salud() -> str:
    """De API_URL (.../gp-api/altas_cola.php) sacamos .../gp-api/salud_colector.php"""
    base = (os.environ.get("API_URL", "") or "").split("?")[0]
    return base.rsplit("/", 1)[0] + "/salud_colector.php"


def reportar_salud(ctx, solo_ver: bool) -> None:
    """Le cuenta al server que pudo LEER esta pasada.

    POR QUE EXISTE: las lecturas fallaban en silencio. Con el WAF tapando el
    espejo, el sistema sigue "andando" --el CRM abre, el chat contesta, las
    cargas se aprueban-- y lo unico que pasa es que los saldos envejecen, el
    bot le discute el saldo a gente que si tiene plata, y un jugador recien
    creado no aparece. Los dos watchdogs que habia dan VERDE en ese escenario:
    miran el worker y la cola, no lo que el worker pudo leer.

    El que decide si eso amerita un Telegram es salud_colector.php, no este
    worker: la regla ("cuanto puede envejecer cada lectura antes de que se
    note") es del negocio y vive del lado del server, junto al dedupe que evita
    el aviso repetido.

    Best-effort y ULTIMO de la pasada: si esto falla no se pierde nada de lo
    que ya se hizo. Una pasada que no toco el libro simplemente no lo manda, y
    su fecha queda como estaba.
    """
    if solo_ver:
        return
    key = os.environ.get("API_KEY", "")
    if not key or not PASADA:
        return
    try:
        r = ctx.request.post(_url_salud(), headers={"X-API-Key": key},
                             data=PASADA, timeout=20_000)
        d = r.json() or {}
        for cual in (d.get("avisados") or []):
            # El server decide de que se trata (una lectura tapada por el WAF o
            # una tarea que dejo de correr) y arma el Telegram; aca solo queda
            # el rastro en el log, sin adivinar cual de los dos fue.
            log.warning("salud: avise por Telegram que '%s' hace rato que no funciona", cual)
    except Exception as e:
        log.info("salud: no pude reportar la pasada: %s", str(e)[:120])


def main() -> int:
    ap = argparse.ArgumentParser(description="Aprueba las cargas pedidas desde la plataforma")
    ap.add_argument("--loop", type=int, metavar="SEG", help="repetir cada SEG segundos")
    ap.add_argument("--ver", action="store_true", help="mostrar sin aprobar")
    ap.add_argument("--con-ventana", action="store_true", help="navegador a la vista")
    ap.add_argument("--libro", type=int, metavar="DIAS",
                    help="sincronizar el libro de operaciones ejecutadas hacia atras "
                         "DIAS dias y salir (para el backfill inicial)")
    ap.add_argument("--usuarios", action="store_true",
                    help="espejar AHORA el saldo de todos los jugadores y salir "
                         "(para verificar que el espejo anda)")
    ap.add_argument("--dias", type=int, default=int(os.environ.get("DIAS_VENTANA", "30")),
                    help="dias hacia atras que se miran (default 30)")
    args = ap.parse_args()

    if MODE not in ("DRY_RUN", "SAFE", "LIVE"):
        log.error("MODE invalido: %s. Usa DRY_RUN, SAFE o LIVE.", MODE)
        return 1
    log.info("modo %s%s", MODE, f" (whitelist: {', '.join(WHITELIST)})" if MODE == "SAFE" else "")
    if MODE == "SAFE" and not WHITELIST:
        log.warning("MODE=SAFE sin TEST_USERS_WHITELIST: no va a aprobar nada.")

    with sync_playwright() as p:
        browser, ctx = bot.nuevo_contexto(p, headless=not args.con_ventana, con_sesion=True)
        page = ctx.new_page()
        page.set_default_timeout(30_000)
        try:
            page.goto(USERS_URL, wait_until="domcontentloaded", timeout=45_000)
        except Exception:
            pass
        page.wait_for_timeout(2000)
        if bot.es_pantalla_login(page):
            log.info("sesion vencida, relogueando...")
            if not bot.login_automatico(page):
                log.error("no pude loguear.")
                browser.close()
                return 1
            bot.guardar_sesion(ctx, page)

        # Backfill del libro y afuera. Va DESPUES del login y ANTES del loop:
        # no aprueba ni rechaza nada, solo lee el historial y lo espeja, asi
        # que se puede correr con la cola llena y los jugadores jugando.
        if args.libro:
            sincronizar_libro(ctx, args.ver, dias=args.libro, forzar=True)
            browser.close()
            return 0

        # Igual que --libro: solo lee el panel y espeja, asi que se puede correr
        # con la cola llena y los jugadores jugando.
        if args.usuarios:
            sincronizar_usuarios(ctx, args.ver, forzar=True)
            browser.close()
            return 0

        while True:
            # Con --loop el proceso vive muchas vueltas: si no se limpia, la
            # vuelta 2 reportaria el resultado de la 1.
            PASADA.clear()
            PASADA["challenges"] = 0
            try:
                n = una_pasada(ctx, args.ver, args.dias)
                # Los retiros aprobados en el CRM, en la misma vuelta.
                nr = una_pasada_retiros(ctx, args.ver)
                if nr:
                    log.info("%d retiro(s) ejecutado(s)", nr)
                # El historial permite recuperar solicitudes que desaparecen
                # de la bandeja abierta cuando el agente las aprueba a mano.
                # Consultarlo antes de stock/espejo le da prioridad dentro del
                # presupuesto de llamadas del panel.
                sincronizar_libro(ctx, args.ver)
                # Justo DESPUES de traer el libro, que es cuando esta fresco.
                conciliar(ctx, args.ver)
                revisar_stock(ctx, args.ver)
                # EL SALDO DE LOS QUE ESTAN HABLANDO AHORA, que es el que el
                # bot va a usar para contestarles. Una llamada por cabeza, en
                # cada pasada: baja el peor caso de 5 minutos a 1.
                #
                # VA ANTES DEL BARRIDO COMPLETO, y eso es a proposito desde el
                # 18/09/2026. Medido ese dia: el barrido se trabo en la pagina
                # 0 y quemo 12 segundos de reintentos (21:04:13 a 21:04:25);
                # justo despues, el refresco de holadaniel925 --el unico
                # jugador activo-- se comio el challenge tambien. En la pasada
                # anterior, sin barrido en el medio, habia salido al primer
                # intento.
                #
                # No hay dependencia entre los dos, asi que el orden es libre.
                # Y si hay que elegir a quien le toca el buen momento, le toca
                # a quien tuvo actividad NUEVA desde la ultima lectura: su
                # saldo es el que el bot va a usar para contestarle AHORA. El
                # endpoint evita releerlo si no hubo novedad posterior.
                refrescar_saldos_activos(ctx, args.ver)
                # Y el espejo de todos. Va ULTIMO: es lo unico de la pasada que
                # no decide nada -- si tarda o falla, las cargas y los retiros
                # ya se resolvieron.
                sincronizar_usuarios(ctx, args.ver)
                if n:
                    log.info("%d carga(s) aprobada(s)", n)
            except DesafioWAF as e:
                # Sin marcar nada: se reintenta la vuelta que viene.
                PASADA.setdefault("espejo", "waf")
                log.warning("%s. Salteo esta vuelta.", e)
            # VA AFUERA DEL try/except A PROPOSITO: la pasada que MAS hace falta
            # reportar es justamente la que murio por el WAF.
            reportar_salud(ctx, args.ver)
            if not args.loop:
                break
            time.sleep(args.loop)
            if bot.es_pantalla_login(page):
                log.info("sesion vencida, relogueando...")
                if bot.login_automatico(page):
                    bot.guardar_sesion(ctx, page)

        browser.close()
    return 0


if __name__ == "__main__":
    sys.exit(main())
