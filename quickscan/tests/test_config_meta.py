import unittest
from unittest.mock import patch

from flask import Flask

from src import app_config
from src.controllers import advies_controller
from src.services.llm_service import llm_parameters, standaard_model

ENVELOP = {
    "prompt.haalbaarheid": {"waarde": "haalbaarheid {content}", "versie": 7},
    "llm.parameters": {"waarde": '{"num_ctx": 2048, "num_predict": 256, "think": true}', "versie": 4},
}


class ConfigMetaTest(unittest.TestCase):
    def test_the_default_model_is_the_env_value_for_a_request_without_a_model(self):
        with patch("src.services.llm_service.LLM_MODEL", "env:2b"):
            self.assertEqual("env:2b", standaard_model())

    def test_the_llm_parameters_come_from_the_request_with_the_env_as_last_resort(self):
        with app_config.gebruik(ENVELOP):
            self.assertEqual({"num_ctx": 2048, "num_predict": 256, "think": True}, llm_parameters())
        with patch.object(app_config, "_testwaarden", {}), patch.dict(
            "os.environ", {"ADVICE_NUM_CTX": "999", "ADVICE_NUM_PREDICT": "99", "ADVICE_RULE_THINK": "0"}
        ):
            self.assertEqual({"num_ctx": 999, "num_predict": 99, "think": False}, llm_parameters())

    def test_an_advice_job_records_the_model_and_the_prompt_versions_it_read(self):
        def adviseer(*args, **kwargs):
            app_config.prompt("haalbaarheid", content="x")
            return "advies"

        writes = []
        with patch.object(advies_controller, "LlmService") as llm, patch.object(
            advies_controller, "_write_job", side_effect=lambda job, inhoud: writes.append(inhoud)
        ), patch.object(advies_controller, "_read_job", return_value={"status": "pending", "created_at": 9e12}):
            llm.return_value.generate_advice.side_effect = adviseer
            advies_controller._run_advice_job("j", {
                "relevant_rules": {}, "application_details": "", "original_application_details": "", "model": "gekozen:9b",
                "instellingen": ENVELOP,
            })

        self.assertEqual(
            {"status": "done", "advice": "advies", "meta": {"model": "gekozen:9b", "prompt_versies": {"prompt.haalbaarheid": 7}}},
            writes[-1],
        )

    def test_the_finished_status_returns_the_meta(self):
        app = Flask(__name__)
        app.register_blueprint(advies_controller.advies_bp)
        job = {"status": "done", "advice": "a", "meta": {"model": "m", "prompt_versies": {"prompt.haalbaarheid": 7}}}
        with patch.object(advies_controller, "_read_job", return_value=job), patch.object(advies_controller, "_delete_job"):
            antwoord = app.test_client().get("/api/advice_status/12345678-1234-1234-1234-123456789abc")

        self.assertEqual(200, antwoord.status_code)
        self.assertEqual(job["meta"], antwoord.get_json()["meta"])

    def test_an_old_job_without_meta_still_returns_a_status(self):
        app = Flask(__name__)
        app.register_blueprint(advies_controller.advies_bp)
        with patch.object(advies_controller, "_read_job", return_value={"status": "done", "advice": "a"}), patch.object(
            advies_controller, "_delete_job"
        ):
            antwoord = app.test_client().get("/api/advice_status/12345678-1234-1234-1234-123456789abc")

        self.assertEqual(200, antwoord.status_code)
        self.assertIsNone(antwoord.get_json()["meta"])

    def test_the_article_proposal_returns_the_model_and_versions(self):
        def stel_voor(*args, **kwargs):
            app_config.prompt("haalbaarheid", content="x")
            return {"w|1": {"voorstel": True, "reden": "r"}}

        app = Flask(__name__)
        app.register_blueprint(advies_controller.advies_bp)
        with patch.object(advies_controller, "LlmService") as llm:
            llm.return_value.propose_articles.side_effect = stel_voor
            antwoord = app.test_client().post("/api/propose_articles", json={
                "artikelen": [{"sleutel": "w|1", "titel": "1 Titel"}], "model": "gekozen:9b", "instellingen": ENVELOP,
            })

        self.assertEqual(200, antwoord.status_code)
        self.assertEqual({"model": "gekozen:9b", "prompt_versies": {"prompt.haalbaarheid": 7}}, antwoord.get_json()["meta"])
        self.assertTrue(antwoord.get_json()["voorstel"]["w|1"]["voorstel"])

    def test_invalid_or_missing_settings_give_a_422_and_start_no_job(self):
        app = Flask(__name__)
        app.register_blueprint(advies_controller.advies_bp)
        basis = {"relevant_rules": {}, "application_details": "", "original_application_details": "", "model": "m"}
        kapot = {"prompt.haalbaarheid": {"waarde": "zonder placeholder", "versie": 1}}
        with patch.object(advies_controller, "_write_job") as schrijf, patch.object(advies_controller.threading, "Thread") as thread:
            zonder = app.test_client().post("/api/generate_advice", json=basis)
            ongeldig = app.test_client().post("/api/generate_advice", json={**basis, "instellingen": kapot})

        self.assertEqual(422, zonder.status_code)
        self.assertEqual(422, ongeldig.status_code)
        self.assertEqual("prompt.haalbaarheid", ongeldig.get_json()["key"])
        self.assertEqual(["content"], ongeldig.get_json()["ontbrekend"])
        schrijf.assert_not_called()
        thread.assert_not_called()

    def test_a_proposal_with_invalid_settings_gives_a_422(self):
        app = Flask(__name__)
        app.register_blueprint(advies_controller.advies_bp)
        with patch.object(advies_controller, "LlmService"):
            antwoord = app.test_client().post("/api/propose_articles", json={
                "artikelen": [{"sleutel": "w|1", "titel": "1 Titel"}],
                "instellingen": {"prompt.haalbaarheid": {"waarde": "x", "versie": 1}},
            })

        self.assertEqual(422, antwoord.status_code)


if __name__ == "__main__":
    unittest.main()
