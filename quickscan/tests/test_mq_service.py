import json
import os
import ssl
import sys
import types
import unittest
from unittest.mock import patch

pika_stub = types.SimpleNamespace(
    PlainCredentials=lambda *args, **kwargs: None,
    BasicProperties=lambda **kwargs: types.SimpleNamespace(**kwargs),
    BlockingConnection=lambda *args, **kwargs: None,
    ConnectionParameters=lambda *args, **kwargs: None,
    SSLOptions=lambda *args, **kwargs: None,
)
sys.modules.setdefault('pika', pika_stub)
dotenv_stub = types.SimpleNamespace(load_dotenv=lambda *args, **kwargs: None)
sys.modules.setdefault('dotenv', dotenv_stub)

from src.services.mq_service import LlmWorkerError, LlmWorkerUnavailableError, MqService


class FakeMethod:
    def __init__(self, message_count=0, consumer_count=0, queue='callback-queue'):
        self.message_count = message_count
        self.consumer_count = consumer_count
        self.queue = queue


class FakeQueueResult:
    def __init__(self, message_count=0, consumer_count=0, queue='callback-queue'):
        self.method = FakeMethod(message_count=message_count, consumer_count=consumer_count, queue=queue)


class FakeChannel:
    def __init__(self, queue_states):
        self.queue_states = list(queue_states)
        self.published = []
        self.is_open = True

    def queue_declare(self, queue='', exclusive=False, passive=False):
        if exclusive:
            return FakeQueueResult(queue='callback-queue')

        if self.queue_states:
            state = self.queue_states.pop(0)
        else:
            state = {'message_count': 0, 'consumer_count': 0}

        return FakeQueueResult(message_count=state['message_count'], consumer_count=state['consumer_count'])

    def basic_consume(self, queue, on_message_callback, auto_ack=True):
        self.on_message_callback = on_message_callback

    def basic_publish(self, exchange, routing_key, properties, body):
        self.published.append({
            'exchange': exchange,
            'routing_key': routing_key,
            'properties': properties,
            'body': json.loads(body),
        })


class FakeConnection:
    def __init__(self, channel, on_process=None):
        self._channel = channel
        self._on_process = on_process
        self.is_open = True

    def channel(self):
        return self._channel

    def process_data_events(self, time_limit):
        if self._on_process:
            self._on_process(time_limit)


class MqServiceTest(unittest.TestCase):
    def test_broker_certificate_and_identity_are_verified(self):
        with patch.dict(os.environ, {'RABBITMQ_CA_FILE': ''}):
            service = MqService()
        self.assertEqual(ssl.CERT_REQUIRED, service.ssl_context.verify_mode)
        self.assertTrue(service.ssl_context.check_hostname)
        meegeleverd = os.path.join(os.path.dirname(__file__), '../src/certs/rabbitmq-ca.pem')
        if os.path.exists(meegeleverd):  # alleen in de eigen omgeving; de publieke export valt terug op het systeemarchief
            self.assertEqual(1, len(service.ssl_context.get_ca_certs()))

    def test_missing_custom_ca_fails_closed(self):
        with patch.dict(os.environ, {'RABBITMQ_CA_FILE': '/missing/rabbitmq-ca.pem'}):
            with self.assertRaises(FileNotFoundError):
                MqService()

    def build_service(self, queue_states, on_process=None):
        service = MqService()
        channel = FakeChannel(queue_states)
        connection = FakeConnection(channel, on_process=on_process)
        service.connection = connection
        service.channel = channel
        service.callback_queue = 'callback-queue'
        service.response = None
        service.corr_id = None
        return service

    def test_ask_fails_fast_when_queue_has_no_consumers(self):
        service = self.build_service([{'message_count': 0, 'consumer_count': 0}])

        with self.assertRaises(LlmWorkerUnavailableError):
            service.ask('hello', timeout=1)

        self.assertEqual([], service.channel.published)

    def test_ask_fails_when_consumer_disappears_during_wait(self):
        service = self.build_service([
            {'message_count': 0, 'consumer_count': 1},
            {'message_count': 1, 'consumer_count': 0},
        ])

        with self.assertRaises(LlmWorkerUnavailableError):
            service.ask('hello', timeout=1)

        self.assertEqual('llm_queue', service.channel.published[0]['routing_key'])

    def test_worker_errors_are_redacted(self):
        service = self.build_service([{'message_count': 0, 'consumer_count': 1}])
        service.connection._on_process = lambda _: setattr(service, 'response', {
            'response': None, 'error': {'code': 'llm_generation_failed', 'detail': 'SECRET PROMPT'},
        })
        with self.assertRaisesRegex(ValueError, '^De LLM-worker kon de modelaanroep niet uitvoeren.$'):
            service.ask('hello', timeout=1)

    def test_known_worker_error_codes_give_a_specific_message(self):
        for code, text in [('model_not_found', 'ontbreekt'), ('llm_timeout', 'te traag'), ('prompt_too_long', 'te lang')]:
            with self.subTest(code=code):
                service = self.build_service([{'message_count': 0, 'consumer_count': 1}])
                service.connection._on_process = lambda _, code=code, service=service: setattr(service, 'response', {
                    'response': None, 'error': {'code': code, 'detail': 'SECRET PROMPT'},
                })
                with self.assertRaises(LlmWorkerError) as raised:
                    service.ask('hello', timeout=1)
                self.assertEqual(code, raised.exception.code)
                self.assertIn(text, str(raised.exception))
                self.assertNotIn('SECRET', str(raised.exception))

    def test_unanswered_requests_expire_with_the_client_timeout(self):
        service = self.build_service([{'message_count': 0, 'consumer_count': 1}])
        service.connection._on_process = lambda _: setattr(service, 'response', {'response': 'ok'})
        service.ask('hello', timeout=30, num_predict=512)
        published = service.channel.published[0]
        self.assertEqual('30000', published['properties'].expiration)
        self.assertEqual(512, published['body']['num_predict'])

    def test_a_closed_channel_triggers_a_reconnect(self):
        service = self.build_service([])
        service.channel.is_open = False
        fresh = FakeChannel([{'message_count': 0, 'consumer_count': 1}])
        fresh_connection = FakeConnection(fresh, on_process=lambda _: setattr(service, 'response', {'response': 'ok'}))

        def reconnect():
            service.connection = fresh_connection
            service.channel = fresh
            service.callback_queue = 'callback-queue'

        with patch.object(service, 'start_connection', side_effect=reconnect) as start:
            self.assertEqual('ok', service.ask('hello', timeout=1))
        start.assert_called_once()

    def test_malformed_response_remains_an_error(self):
        service = self.build_service([{'message_count': 0, 'consumer_count': 1}])
        service.connection._on_process = lambda _: setattr(service, 'response', {})
        with self.assertRaisesRegex(ValueError, "zonder 'response'-veld"):
            service.ask('hello', timeout=1)

    def test_ask_returns_worker_response(self):
        service = self.build_service([
            {'message_count': 0, 'consumer_count': 1},
        ])

        def on_process(_time_limit):
            service.response = {'response': 'advies'}

        service.connection._on_process = on_process

        response = service.ask('hello', timeout=1)

        self.assertEqual('advies', response)


if __name__ == '__main__':
    unittest.main()


class VerbindingInstellingenTest(unittest.TestCase):
    ENV = {'RABBITMQ_HOST': 'env.example.test', 'RABBITMQ_PORT': '5671', 'RABBITMQ_HEARTBEAT_SECONDS': '45'}

    def test_without_the_setting_the_env_is_used(self):
        from src import app_config
        from src.services.mq_service import verbinding_instellingen
        with patch.dict(os.environ, self.ENV), app_config.gebruik({'prompt.haalbaarheid': 'Brief {content}'}):
            self.assertEqual(
                {'host': 'env.example.test', 'poort': 5671, 'tls': True, 'queue': 'llm_queue', 'heartbeat': 45},
                verbinding_instellingen(),
            )

    def test_the_setting_from_the_request_wins_over_the_env(self):
        from src import app_config
        from src.services.mq_service import verbinding_instellingen
        mq = {'host': 'broker.example.test', 'poort': 5672, 'tls': False, 'queue': 'mijn_queue', 'heartbeat': 20}
        with patch.dict(os.environ, self.ENV), app_config.gebruik({'mq': {'waarde': json.dumps(mq), 'versie': 1}}):
            self.assertEqual(mq, verbinding_instellingen())

    def test_a_changed_address_replaces_the_shared_connection(self):
        from src import app_config
        service = MqService()
        channel = FakeChannel([{'message_count': 0, 'consumer_count': 1}])
        service.connection = FakeConnection(channel, on_process=lambda _: setattr(service, 'response', {'response': 'ok'}))
        service.channel = channel
        service.callback_queue = 'callback-queue'
        service._actief = ('oud.example.test', 5671, True, 60)
        mq = {'host': 'nieuw.example.test', 'poort': 5672, 'tls': False, 'queue': 'q', 'heartbeat': 20}
        with app_config.gebruik({'mq': {'waarde': json.dumps(mq), 'versie': 1}}), \
                patch.object(service, 'start_connection') as start:
            service.ask('hello', timeout=1)
        start.assert_called_once()


class VerbindingsstatusTest(unittest.TestCase):
    def fake_pika(self, verbinding=None, fout=None):
        class Fout(Exception):
            pass

        exceptions = types.SimpleNamespace(
            ProbableAuthenticationError=type('ProbableAuthenticationError', (Fout,), {}),
            ProbableAccessDeniedError=type('ProbableAccessDeniedError', (Fout,), {}),
            ChannelClosedByBroker=type('ChannelClosedByBroker', (Fout,), {}),
            AMQPError=type('AMQPError', (Fout,), {}),
        )

        def maak(*args, **kwargs):
            if fout:
                raise getattr(exceptions, fout)() if isinstance(fout, str) else fout
            return verbinding

        return types.SimpleNamespace(
            exceptions=exceptions, PlainCredentials=lambda *a, **k: None, SSLOptions=lambda *a, **k: None,
            ConnectionParameters=lambda *a, **k: None, BlockingConnection=maak,
        )

    def test_a_reachable_broker_reports_the_consumers(self):
        from src.services import mq_service
        kanaal = FakeChannel([{'message_count': 2, 'consumer_count': 1}])
        verbinding = FakeConnection(kanaal)
        with patch.object(mq_service, 'pika', self.fake_pika(verbinding)):
            status = mq_service.verbindingsstatus({'host': 'h', 'poort': 5672, 'tls': False, 'queue': 'q', 'heartbeat': 30})
        self.assertEqual({'bereikbaar': True, 'queue_bestaat': True, 'consumers': 1, 'berichten': 2}, status)

    def test_failures_give_a_short_message_without_details(self):
        from src.services import mq_service
        for fout, deel in (('ProbableAuthenticationError', 'Inloggen'), ('AMQPError', 'niet bereikbaar'), (ssl.SSLError('geheim'), 'TLS')):
            with patch.object(mq_service, 'pika', self.fake_pika(fout=fout)):
                status = mq_service.verbindingsstatus({'host': 'geheime.host', 'poort': 1, 'tls': True, 'queue': 'q', 'heartbeat': 30})
            self.assertFalse(status['bereikbaar'])
            self.assertIn(deel, status['fout'])
            self.assertNotIn('geheim', status['fout'])
