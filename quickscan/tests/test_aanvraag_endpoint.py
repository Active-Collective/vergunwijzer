import os
import unittest
from unittest.mock import patch

from flask import Flask

os.environ.setdefault("API_KEY", "test-key")

from src.auth import protect_blueprint
from src.controllers.aanvraag_controller import aanvraag_bp
from src.services.dso.aanvragen.dso_aanvragen_service import DSOAanvraagError


class AanvraagEndpointTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        app = Flask(__name__)
        protect_blueprint(aanvraag_bp)
        app.register_blueprint(aanvraag_bp)
        cls.client = app.test_client()

    @patch("src.controllers.aanvraag_controller.DSOAanvraagService.get_aanvraag")
    def test_source_not_found_is_a_typed_404_without_a_500(self, get_aanvraag):
        get_aanvraag.side_effect = DSOAanvraagError(
            "Application not found",
            status_code=404,
            code="source_not_found",
            retryable=False,
        )

        response = self.client.get(
            "/api/aanvraag/2034844",
            headers={"x-api-key": "test-key"},
        )

        self.assertEqual(404, response.status_code)
        self.assertEqual("source_not_found", response.json["errors"][0]["code"])
        self.assertFalse(response.json["errors"][0]["retryable"])

    @patch("src.controllers.aanvraag_controller.DSOAanvraagService.get_aanvraag")
    def test_healthy_application_response_remains_compatible(self, get_aanvraag):
        get_aanvraag.return_value = "<xml />"

        response = self.client.get(
            "/api/aanvraag/6375622",
            headers={"x-api-key": "test-key"},
        )

        self.assertEqual(200, response.status_code)
        self.assertEqual("6375622", response.json["verzoek_id"])
        self.assertEqual("<xml />", response.json["xml_content"])


if __name__ == "__main__":
    unittest.main()
