import json
import logging
import os
import ssl
import threading
import time
import uuid

import pika

from src import app_config
from src.config import LLM_MODEL


class LlmWorkerUnavailableError(TimeoutError):
    pass


class LlmWorkerError(ValueError):
    """Foutmelding van de worker; `code` is een veilige code, nooit de prompt of providertekst."""

    MESSAGES = {
        'model_not_found': 'Het AI-model ontbreekt op de LLM-server.',
        'llm_timeout': 'De LLM-server reageerde te traag.',
        'prompt_too_long': 'De tekst is te lang voor het AI-model.',
    }

    def __init__(self, code):
        self.code = code
        super().__init__(self.MESSAGES.get(code, "De LLM-worker kon de modelaanroep niet uitvoeren."))


def _env_int(name, default):
    raw = os.getenv(name)
    if not raw:
        return default
    try:
        return int(raw)
    except ValueError:
        logging.warning("Invalid integer env var %s, using default %s", name, default)
        return default


def verbinding_instellingen():
    """Host, poort, TLS, queue en heartbeat: uit de instelling 'mq' van de aanvraag, anders uit de .env."""
    mq = app_config.optioneel_json('mq') or {}
    return {
        'host': mq.get('host') or os.environ.get('RABBITMQ_HOST', 'localhost'),
        'poort': mq.get('poort') or _env_int('RABBITMQ_PORT', 5671),
        'tls': mq.get('tls', True),
        'queue': mq.get('queue') or 'llm_queue',
        'heartbeat': mq.get('heartbeat') or _env_int('RABBITMQ_HEARTBEAT_SECONDS', 60),
    }


def _verbinding_parameters(instellingen, credentials, ssl_context, heartbeat, blocked_timeout, **extra):
    return pika.ConnectionParameters(
        instellingen['host'],
        instellingen['poort'],
        '/',
        credentials=credentials,
        ssl_options=pika.SSLOptions(ssl_context, instellingen['host']) if instellingen['tls'] else None,
        heartbeat=heartbeat,
        blocked_connection_timeout=blocked_timeout,
        **extra,
    )


def verbindingsstatus(instellingen=None):
    """Controleert zonder iets te versturen of de broker bereikbaar is en of de queue een consumer heeft.

    Meldt alleen een korte, veilige omschrijving: nooit het adres, de gebruikersnaam of tekst van de broker.
    """
    instellingen = instellingen or verbinding_instellingen()
    service = MqService()
    verbinding = None
    try:
        verbinding = pika.BlockingConnection(_verbinding_parameters(
            instellingen, service.credentials, service.ssl_context, 0, 5, socket_timeout=5, connection_attempts=1,
        ))
        kanaal = verbinding.channel()
        try:
            wachtrij = kanaal.queue_declare(queue=instellingen['queue'], passive=True)
        except pika.exceptions.ChannelClosedByBroker:
            return {'bereikbaar': True, 'queue_bestaat': False, 'consumers': 0, 'berichten': 0}
        return {
            'bereikbaar': True,
            'queue_bestaat': True,
            'consumers': getattr(wachtrij.method, 'consumer_count', 0),
            'berichten': getattr(wachtrij.method, 'message_count', 0),
        }
    except (pika.exceptions.ProbableAuthenticationError, pika.exceptions.ProbableAccessDeniedError):
        return {'bereikbaar': False, 'fout': 'Inloggen bij de broker mislukt: controleer de gebruikersnaam en het wachtwoord in de .env.'}
    except ssl.SSLError:
        return {'bereikbaar': False, 'fout': 'TLS-fout: controleer het CA-bestand, of de broker TLS gebruikt (instelling tls).'}
    except (pika.exceptions.AMQPError, OSError):
        return {'bereikbaar': False, 'fout': 'De broker is niet bereikbaar: controleer host, poort en of TLS aan of uit moet.'}
    except Exception:
        logging.exception("Onverwachte fout bij de MQ-statuscontrole")
        return {'bereikbaar': False, 'fout': 'Onbekende fout bij het verbinden met de broker.'}
    finally:
        try:
            if verbinding is not None and verbinding.is_open:
                verbinding.close()
        except Exception:
            pass


class MqService:

    def __init__(self):
        base_path = os.path.abspath(os.path.join(os.path.dirname(__file__), '../..'))

        # Verify both the broker's certificate chain and its server identity. Zonder RABBITMQ_CA_FILE: het meegeleverde
        # CA-bestand als dat er is (alleen in de eigen omgeving, de publieke export bevat het niet), anders het systeemarchief.
        meegeleverd = os.path.join(base_path, 'src/certs/rabbitmq-ca.pem')
        self.ssl_context = ssl.create_default_context(
            cafile=os.getenv('RABBITMQ_CA_FILE') or (meegeleverd if os.path.exists(meegeleverd) else None)
        )
        self.credentials = pika.PlainCredentials(
            os.getenv('RABBITMQ_DEFAULT_USER'),
            os.getenv('RABBITMQ_DEFAULT_PASS')
        )
        self.connection = None
        self.channel = None
        self._actief = None  # (host, poort, tls, heartbeat) van de open verbinding
        # Eén verbinding en één lopend verzoek per instantie: LlmService-instanties worden door threads gedeeld.
        self._lock = threading.Lock()

    @staticmethod
    def _sleutel(instellingen):
        return (instellingen['host'], instellingen['poort'], instellingen['tls'], instellingen['heartbeat'])

    def _connection_usable(self):
        # Een passieve queue_declare op een ontbrekende queue sluit het kanaal; de verbinding blijft dan open.
        return bool(self.connection and self.connection.is_open and self.channel and self.channel.is_open)

    def start_connection(self, instellingen=None):
        self.close_connection()
        instellingen = instellingen or verbinding_instellingen()
        self.connection = pika.BlockingConnection(_verbinding_parameters(
            instellingen,
            self.credentials,
            self.ssl_context,
            instellingen['heartbeat'],
            _env_int('RABBITMQ_BLOCKED_CONNECTION_TIMEOUT_SECONDS', 300),
        ))
        self._actief = self._sleutel(instellingen)
        self.channel = self.connection.channel()

        result = self.channel.queue_declare(queue='', exclusive=True)
        self.callback_queue = result.method.queue

        self.response = None
        self.corr_id = None

        self.channel.basic_consume(
            queue=self.callback_queue,
            on_message_callback=self.on_response,
            auto_ack=True
        )

    def on_response(self, ch, method, props, body):
        if self.corr_id == props.correlation_id:
            self.response = json.loads(body)

    def _get_queue_status(self, queue_name):
        result = self.channel.queue_declare(queue=queue_name, passive=True)
        return {
            'message_count': getattr(result.method, 'message_count', 0),
            'consumer_count': getattr(result.method, 'consumer_count', 0),
        }

    def _assert_queue_has_consumers(self, queue_name):
        queue_status = self._get_queue_status(queue_name)
        if queue_status['consumer_count'] < 1:
            raise LlmWorkerUnavailableError(
                f"LLM worker niet beschikbaar: queue '{queue_name}' heeft geen actieve consumer. "
                f"Controleer of de worker actief is en berichten van '{queue_name}' consumeert."
            )
        return queue_status

    def ask(self, message, llm_model=LLM_MODEL, timeout=900, think=None, format=None, num_ctx=None, num_predict=None):
        with self._lock:
            return self._ask(message, llm_model, timeout, think, format, num_ctx, num_predict)

    def _ask(self, message, llm_model, timeout, think, format, num_ctx, num_predict):
        instellingen = verbinding_instellingen()
        # Ook een gewijzigde instelling (ander adres of poort) moet de gedeelde verbinding vervangen.
        if not self._connection_usable() or (self._actief is not None and self._actief != self._sleutel(instellingen)):
            self.start_connection()
        self.response = None
        self.corr_id = str(uuid.uuid4())
        queue_name = instellingen['queue']

        queue_status = self._assert_queue_has_consumers(queue_name)

        logging.info(
            f"[MqService] Publishing to '{queue_name}' | corr_id={self.corr_id} | model={llm_model} "
            f"| reply_to={self.callback_queue} | consumers={queue_status['consumer_count']}"
        )

        self.channel.basic_publish(
            exchange='',
            routing_key=queue_name,
            properties=pika.BasicProperties(
                reply_to=self.callback_queue,
                correlation_id=self.corr_id,
                # Geeft de client op, dan hoeft de worker het later niet meer uit te rekenen.
                expiration=str(int(timeout * 1000)),
            ),
            body=json.dumps({k: v for k, v in {
                'message': message,
                'model': llm_model,
                'think': think,
                'format': format,
                'num_ctx': num_ctx,
                'num_predict': num_predict,
            }.items() if v is not None})
        )

        deadline = time.monotonic() + timeout

        while self.response is None:
            remaining_seconds = deadline - time.monotonic()
            if remaining_seconds <= 0:
                break

            self.connection.process_data_events(time_limit=min(5, remaining_seconds))
            if self.response is None:
                self._assert_queue_has_consumers(queue_name)

        logging.info(f"[MqService] process_data_events klaar | response ontvangen: {self.response is not None}")

        if self.response is None:
            raise TimeoutError(
                f"Geen response ontvangen van de LLM worker binnen {timeout} seconden. "
                f"Controleer of de worker actief is en berichten van '{queue_name}' consumeert."
            )

        if self.response.get('error') is not None:
            # Worker errors are untrusted: only a known code is passed on, never prompts or provider details.
            error = self.response['error']
            code = error.get('code') if isinstance(error, dict) else None
            raise LlmWorkerError(code if code in LlmWorkerError.MESSAGES else None)

        response = self.response.get('response')

        if response is None:
            raise ValueError("LLM worker stuurde een response zonder 'response'-veld.")

        return response

    def close_connection(self):
        try:
            if self.connection and self.connection.is_open:
                self.connection.close()
        except Exception as error:  # verbinding al weg
            logging.debug("MQ-verbinding sluiten mislukt: %s", type(error).__name__)
        self.connection = None
        self.channel = None
