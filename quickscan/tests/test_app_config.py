import json
import unittest

from src import app_config


def _gemeente(**veld):
    return {"bouwvlak_plan_ids": [], "overgeslagen_plan_ids": [], "paraplu_plan_id": "x", "ignore_omgevingsplannen": [], **veld}


MQ = {"host": "broker.example.test", "poort": 5672, "tls": False, "queue": "llm_queue", "heartbeat": 30}


class ValidatieTest(unittest.TestCase):
    def test_the_broker_setting_needs_all_fields_with_the_right_types(self):
        app_config.valideer("mq", json.dumps(MQ))
        with self.assertRaises(app_config.ConfigOngeldig) as fout:
            app_config.valideer("mq", json.dumps({k: v for k, v in MQ.items() if k != "queue"}))
        self.assertEqual(["queue"], fout.exception.ontbrekend)
        with self.assertRaises(app_config.ConfigOngeldig) as fout:
            app_config.valideer("mq", json.dumps({**MQ, "poort": "5672", "tls": "nee"}))
        self.assertEqual(["poort", "tls"], fout.exception.onbekend)

    def test_the_broker_setting_is_optional_in_a_request(self):
        with app_config.gebruik({"mq": {"waarde": json.dumps(MQ), "versie": 3}}):
            self.assertEqual(MQ, app_config.optioneel_json("mq"))
        with app_config.gebruik({"prompt.haalbaarheid": "Brief {content}"}):
            self.assertIsNone(app_config.optioneel_json("mq"))

    def test_a_prompt_must_keep_exactly_its_placeholders(self):
        app_config.valideer("prompt.haalbaarheid", "Schrijf een brief over {content}.")
        with self.assertRaises(app_config.ConfigOngeldig) as fout:
            app_config.valideer("prompt.haalbaarheid", "Schrijf een brief.")
        self.assertEqual(["content"], fout.exception.ontbrekend)
        with self.assertRaises(app_config.ConfigOngeldig) as fout:
            app_config.valideer("prompt.haalbaarheid", "Brief {content} voor {naam}.")
        self.assertEqual(["naam"], fout.exception.onbekend)

    def test_escaped_braces_and_format_specs_are_fine(self):
        app_config.valideer("prompt.haalbaarheid", 'JSON-voorbeeld {{"a": 1}} en {content:>3}')
        with self.assertRaises(app_config.ConfigOngeldig):
            app_config.valideer("prompt.haalbaarheid", "Losse { accolade {content}")

    def test_json_keys_need_their_fields_and_types(self):
        app_config.valideer("gemeente", json.dumps(_gemeente()))
        with self.assertRaises(app_config.ConfigOngeldig) as fout:
            app_config.valideer("gemeente", json.dumps({"paraplu_plan_id": "x"}))
        self.assertIn("bouwvlak_plan_ids", fout.exception.ontbrekend)
        with self.assertRaises(app_config.ConfigOngeldig):
            app_config.valideer("gemeente", json.dumps(_gemeente(paraplu_plan_id=5)))
        with self.assertRaises(app_config.ConfigOngeldig):
            app_config.valideer("gemeente", "geen json")

    def test_numbers_and_switches_are_validated_per_field(self):
        goed = {"num_ctx": 4096, "num_predict": 512, "think": False}
        app_config.valideer("llm.parameters", json.dumps(goed))
        for kapot in ({**goed, "num_ctx": 0}, {**goed, "num_ctx": True}, {**goed, "think": "nee"}, {**goed, "num_predict": "5"}):
            with self.assertRaises(app_config.ConfigOngeldig):
                app_config.valideer("llm.parameters", json.dumps(kapot))
        with self.assertRaises(app_config.ConfigOngeldig):
            app_config.valideer("tekst.vergunningvrij", json.dumps({"vergunningvrij": "a", "niet_vergunningvrij": " ", "controleer": "c"}))
        with self.assertRaises(app_config.ConfigOngeldig):
            app_config.valideer("tekst.bouwvlak", "twee\nregels")

    def test_json_keys_describe_their_shape(self):
        self.assertEqual({"num_ctx": "getal", "num_predict": "getal", "think": "ja_nee"}, app_config.vorm_van("llm.parameters")["velden"])
        self.assertEqual("lijst", app_config.vorm_van("gemeente")["velden"]["bouwvlak_plan_ids"])
        self.assertEqual("tekst", app_config.vorm_van("gemeente")["velden"]["paraplu_plan_id"])
        self.assertIsNone(app_config.vorm_van("prompt.toets"))

    def test_the_schema_lists_every_key_with_its_rules(self):
        regels = {regel["key"]: regel for regel in app_config.schema()}
        self.assertEqual(["content"], regels["prompt.haalbaarheid"]["placeholders"])
        self.assertEqual("prompt", regels["prompt.haalbaarheid"]["groep"])
        self.assertEqual("json", regels["gemeente"]["type"])
        self.assertTrue(regels["prompt.toets"]["omschrijving"])
        self.assertEqual(["3. Advies genereren"], regels["prompt.toets"]["stappen"])
        self.assertEqual("Conclusies vergunningvrij bouwen", regels["tekst.vergunningvrij"]["titel"])
        for sleutel in app_config.sleutels():
            self.assertIn(sleutel, app_config.TITELS)
        for sleutel, namen in app_config.PROMPT_PLACEHOLDERS.items():
            self.assertEqual(set(namen), set(regels[sleutel]["placeholder_uitleg"]), sleutel)
        self.assertEqual(["4. Vooroverleg-document"], regels["prompt.haalbaarheid"]["stappen"])
        self.assertNotIn("llm.model", regels)  # het model is van Laravel


class AanvraagInstellingenTest(unittest.TestCase):
    def setUp(self):
        self.envelop = {
            "prompt.haalbaarheid": {"waarde": "Haalbaarheid {content}", "versie": 4},
            "gemeente": {"waarde": json.dumps(_gemeente(paraplu_plan_id="P")), "versie": 9},
            "llm.model": {"waarde": "van-laravel:1b", "versie": 2},  # onbekend voor de quickscan: genegeerd
        }

    def test_values_are_read_from_the_request_and_not_kept_afterwards(self):
        with app_config.gebruik(self.envelop):
            self.assertEqual("Haalbaarheid X", app_config.prompt("haalbaarheid", content="X"))
            self.assertEqual("P", app_config.gemeente("paraplu_plan_id"))
            with self.assertRaises(app_config.InstellingOntbreekt):
                app_config.get("llm.model")
        self.assertIsNone(app_config._instellingen.get())
        self.assertNotEqual("Haalbaarheid {content}", app_config.get("prompt.haalbaarheid"))  # terug bij de testwaarden

    def test_the_versions_used_while_reading_are_collected(self):
        with app_config.gebruik(self.envelop), app_config.versies_bijhouden() as gebruikt:
            app_config.prompt("haalbaarheid", content="x")
            app_config.gemeente("paraplu_plan_id")
        self.assertEqual({"prompt.haalbaarheid": 4, "gemeente": 9}, gebruikt)

    def test_invalid_settings_are_refused_with_the_key_and_the_lists(self):
        kapot = {**self.envelop, "prompt.haalbaarheid": {"waarde": "Zonder placeholder", "versie": 4}}
        with self.assertRaises(app_config.ConfigOngeldig) as fout:
            with app_config.gebruik(kapot):
                pass
        self.assertEqual("prompt.haalbaarheid", fout.exception.sleutel)
        self.assertEqual(["content"], fout.exception.ontbrekend)

    def test_a_missing_setting_is_a_clear_error_and_still_a_key_error(self):
        with app_config.gebruik({"prompt.haalbaarheid": {"waarde": "x {content}", "versie": 1}}):
            with self.assertRaises(app_config.InstellingOntbreekt) as fout:
                app_config.get("gemeente")
        self.assertEqual("De instelling 'gemeente' ontbreekt in de aanvraag.", str(fout.exception))
        self.assertIsInstance(fout.exception, KeyError)
        self.assertEqual("gemeente", fout.exception.sleutel)

    def test_a_request_without_settings_is_refused(self):
        for leeg in (None, {}, "tekst", []):
            with self.assertRaises(app_config.ConfigOngeldig):
                with app_config.gebruik(leeg):
                    pass


if __name__ == "__main__":
    unittest.main()
