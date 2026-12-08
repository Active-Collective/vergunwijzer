import datetime
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import rsa
from cryptography.hazmat.primitives.serialization import pkcs12
from cryptography.x509.oid import NameOID
from flask import Flask

from src import app_config
from src.auth import protect_blueprint
from src.controllers.config_controller import config_bp
from src.services.dso.aanvragen.dso_aanvragen_service import DSOAanvraagService

KOP = {"x-api-key": "test-key"}  # tests/__init__ zet API_KEY


class ConfigApiTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        # De blueprint is een singleton: beveiligen en registreren kan maar één keer.
        app = Flask(__name__)
        protect_blueprint(config_bp)
        app.register_blueprint(config_bp)
        cls.client = app.test_client()

    def test_it_needs_the_api_key(self):
        self.assertEqual(403, self.client.get("/api/config/schema").status_code)
        self.assertEqual(403, self.client.post("/api/config/validate", json={}).status_code)
        self.assertEqual(200, self.client.get("/api/config/schema", headers=KOP).status_code)

    def test_the_schema_lists_the_expected_keys_without_values(self):
        items = {i["key"]: i for i in self.client.get("/api/config/schema", headers=KOP).get_json()["items"]}
        self.assertEqual({regel["key"] for regel in app_config.schema()}, set(items))
        self.assertEqual(["content"], items["prompt.haalbaarheid"]["placeholders"])
        self.assertNotIn("value", items["prompt.haalbaarheid"])

    def test_the_certificate_expiry_is_readable_without_the_key(self):
        sleutel = rsa.generate_private_key(public_exponent=65537, key_size=2048)
        naam = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, "voorbeeld")])
        nu = datetime.datetime.now(datetime.UTC)
        cert = (x509.CertificateBuilder().subject_name(naam).issuer_name(naam).public_key(sleutel.public_key())
                .serial_number(1).not_valid_before(nu).not_valid_after(nu + datetime.timedelta(days=40, hours=1))
                .sign(sleutel, hashes.SHA256()))
        with tempfile.TemporaryDirectory() as map_:
            pfx = Path(map_) / "pkio.pfx"
            pfx.write_bytes(pkcs12.serialize_key_and_certificates(
                b"x", sleutel, cert, None, serialization.BestAvailableEncryption(b"geheim")))
            with patch.object(DSOAanvraagService, "_pfx_path", str(pfx)), patch.object(DSOAanvraagService, "_pfx_password", "geheim"):
                data = self.client.get("/api/config/certificaat", headers=KOP).get_json()
        self.assertEqual({"aanwezig", "geldig_tot", "dagen", "onderwerp"}, set(data))
        self.assertEqual(40, data["dagen"])
        with patch.object(DSOAanvraagService, "_pfx_path", None):
            self.assertEqual({"aanwezig": False}, self.client.get("/api/config/certificaat", headers=KOP).get_json())
        self.assertEqual(403, self.client.get("/api/config/certificaat").status_code)

    def test_the_broker_status_needs_the_key_and_reports_without_secrets(self):
        self.assertEqual(403, self.client.post("/api/config/mq/status", json={}).status_code)
        mq = {"host": "h", "poort": 5672, "tls": False, "queue": "q", "heartbeat": 30}
        with patch("src.services.mq_service.verbindingsstatus", return_value={"bereikbaar": True, "consumers": 1}) as status:
            antwoord = self.client.post("/api/config/mq/status", headers=KOP, json=mq)
        self.assertEqual(200, antwoord.status_code)
        self.assertEqual({"bereikbaar": True, "consumers": 1}, antwoord.get_json())
        status.assert_called_once_with(mq)

    def test_the_broker_status_refuses_an_incomplete_body(self):
        antwoord = self.client.post("/api/config/mq/status", headers=KOP, json={"host": "h"})
        self.assertEqual(422, antwoord.status_code)

    def test_a_valid_value_is_accepted(self):
        antwoord = self.client.post("/api/config/validate", headers=KOP, json={"key": "prompt.haalbaarheid", "value": "Brief {content}"})
        self.assertEqual(200, antwoord.status_code)
        self.assertTrue(antwoord.get_json()["geldig"])

    def test_wrong_placeholders_are_refused_with_the_lists(self):
        antwoord = self.client.post("/api/config/validate", headers=KOP, json={"key": "prompt.haalbaarheid", "value": "Brief {naam}"})
        self.assertEqual(422, antwoord.status_code)
        data = antwoord.get_json()
        self.assertEqual(["content"], data["ontbrekend"])
        self.assertEqual(["naam"], data["onbekend"])

    def test_bad_requests_and_unknown_keys(self):
        self.assertEqual(404, self.client.post("/api/config/validate", headers=KOP, json={"key": "bestaat.niet", "value": "x"}).status_code)
        self.assertEqual(400, self.client.post("/api/config/validate", headers=KOP, json={"key": "prompt.haalbaarheid", "value": 5}).status_code)
        self.assertEqual(404, self.client.post("/api/config/validate", headers=KOP, json={"key": "llm.model", "value": "x"}).status_code)

    def test_internal_errors_do_not_leak(self):
        with patch.object(app_config, "schema", side_effect=RuntimeError("/geheim/pad wachtwoord=x")):
            antwoord = self.client.get("/api/config/schema", headers=KOP)
        self.assertEqual(500, antwoord.status_code)
        self.assertNotIn("geheim", antwoord.get_data(as_text=True))


if __name__ == "__main__":
    unittest.main()
