import os
import unittest
from unittest.mock import patch

os.environ.setdefault("DSO_SUB_DOMAIN", "https://dso.example.test")
os.environ.setdefault("RP_SUB_DOMAIN", "https://rp.example.test")

from src.services.gemeente.ruimtelijke_plannen_service import RPService
from src.services.llm_service import LlmService

PLAN = {
    "plan-1": {
        "naam": "Woongebied Oost",
        "wijze_van_meten": {
            "2.2 de goothoogte van een bouwwerk": "vanaf het peil tot aan de bovenkant van de goot",
            "2.3 dakkapel en goothoogte": "dakkapellen worden buiten beschouwing gelaten, tenzij ze meer dan 50% van de breedte van het dakvlak beslaan",
        },
        "begrippen": {
            "dakkapel": "een dakvenster dat uit het dakvlak steekt",
            "uitbouw": "een bijbehorend bouwwerk",
            "zwembad": "iets met water",
            "dak": "te kort om mee te tellen",
        },
    }
}


class InleidendeRegelsTest(unittest.TestCase):
    def test_articles_one_and_two_are_split_on_their_numbers(self):
        regulations = {
            "1.1 plan:": "het bestemmingsplan",
            "1.71 uitbouw:": "een bijbehorend bouwwerk",
            "Artikel 2 Wijze van meten": "2.1 afstand 2.2 goothoogte",
            "2.3 dakkapel en goothoogte:": "dakkapellen tellen niet mee",
            "13.2.2 Hoofdgebouwen": "x",
            "2.2.1 niet hier": "x",
            "2.9 leeg:": "",
        }
        resultaat = RPService.splits_inleidende_regels(regulations)

        self.assertEqual({"plan": "het bestemmingsplan", "uitbouw": "een bijbehorend bouwwerk"}, resultaat["begrippen"])
        self.assertEqual({"2.3 dakkapel en goothoogte": "dakkapellen tellen niet mee"}, resultaat["wijze_van_meten"])

    def test_a_multi_page_plan_uses_the_first_two_chapter_pages(self):
        with patch.object(RPService, "get_regulations_from_url", side_effect=lambda url, plan_id=None: {"1.1 plan": "x"} if url.endswith("_1.1.html") else {"2.1 afstand": "y"}) as pagina:
            resultaat = RPService.get_plan_brede_artikelen("id", "https://rp.example/r_id_index.html")

        self.assertEqual(["https://rp.example/r_id_1.1.html", "https://rp.example/r_id_1.2.html"], [c.args[0] for c in pagina.call_args_list])
        self.assertEqual({"begrippen": {"plan": "x"}, "wijze_van_meten": {"2.1 afstand": "y"}}, resultaat)


class PlanContextTest(unittest.TestCase):
    def test_measuring_rules_are_complete_and_only_matching_terms_are_added(self):
        context = LlmService.plan_context(PLAN, "de goothoogte van een dakkapel", "uitbouw aan de achterzijde")

        self.assertIn("Plan Woongebied Oost", context)
        self.assertIn("2.3 dakkapel en goothoogte: dakkapellen worden buiten beschouwing gelaten", context)
        self.assertIn("- dakkapel: een dakvenster", context)
        self.assertIn("- uitbouw: een bijbehorend bouwwerk", context)
        self.assertNotIn("zwembad", context)
        self.assertNotIn("te kort", context)

    def test_without_plan_articles_the_prompt_is_unchanged(self):
        self.assertEqual("", LlmService.plan_context(None, "x", "y"))
        self.assertEqual("", LlmService.plan_context({"p": {"naam": "x"}}, "x", "y"))
        self.assertNotIn("wijze van meten", LlmService.rule_prompt("12.2.3", "tekst", "a", "b", "c", "d"))

    def test_the_context_goes_into_the_rule_prompt(self):
        prompt = LlmService.rule_prompt("13.2.3", "tekst", "a", "b", "c", "d", LlmService.plan_context(PLAN, "goothoogte", ""))
        self.assertIn("Begrippen en wijze van meten van het plan", prompt)
        self.assertIn("2.3 dakkapel en goothoogte", prompt)




class MojibakeHerstelTest(unittest.TestCase):
    """UTF-8 die als latin-1 is gelezen ("mÂ²") wordt hersteld, ook in oude cachebestanden."""

    def setUp(self):
        import tempfile
        from unittest.mock import patch

        self.tmpdir = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmpdir.cleanup)
        patcher = patch("src.services.gemeente.ruimtelijke_plannen_service._TEKST_CACHE_DIR", self.tmpdir.name)
        patcher.start()
        self.addCleanup(patcher.stop)

    @staticmethod
    def antwoord(tekst):
        import requests

        response = requests.Response()
        response.status_code = 200
        response._content = tekst.encode()
        response.headers["Content-Type"] = "text/html"  # zonder charset: requests leest dit als latin-1
        response.url = "https://rp.example.test/ruimtelijke-plannen/api/opvragen/v4/plannen/TEST"
        response.request = requests.Request("GET", response.url).prepare()
        return response

    def test_double_encoded_characters_are_repaired_and_correct_text_is_left_alone(self):
        from src.services.gemeente.ruimtelijke_plannen_service import herstel_mojibake

        self.assertEqual("400\u00a0m² per bedrijf", herstel_mojibake("400Â\u00a0mÂ² per bedrijf"))
        self.assertEqual("é en ë", herstel_mojibake("Ã© en Ã«"))
        self.assertEqual("m² en é, 6 m²", herstel_mojibake("m² en é, 6 mÂ²"))
        self.assertEqual("een losse Â blijft", herstel_mojibake("een losse Â blijft"))
        self.assertEqual("gewone tekst", herstel_mojibake("gewone tekst"))
        self.assertIsNone(herstel_mojibake(None))

    def test_a_page_without_charset_is_read_as_utf8_and_cached_correctly(self):
        import os
        from unittest.mock import patch

        from src.services.gemeente.ruimtelijke_plannen_service import RPService
        from src.services.request_budget import reset_request_budget, start_request_budget

        token = start_request_budget(85)
        self.addCleanup(reset_request_budget, token)
        with patch("src.services.gemeente.ruimtelijke_plannen_service.RP_HTTP.get", return_value=self.antwoord("niet meer dan 6 m²")):
            content = RPService.fetch_web_content("https://rp.example.test/plannen/TEST/teksten/_1_artikel")

        self.assertEqual("niet meer dan 6 m²", content)
        with open(os.path.join(self.tmpdir.name, os.listdir(self.tmpdir.name)[0]), encoding="utf-8") as f:
            self.assertEqual(content, f.read())

    def test_an_old_cache_file_with_garbled_characters_is_repaired_on_read(self):
        from unittest.mock import patch

        from src.services.gemeente.ruimtelijke_plannen_service import RPService, _tekst_cache_path
        from src.services.request_budget import reset_request_budget, start_request_budget

        token = start_request_budget(85)
        self.addCleanup(reset_request_budget, token)
        url = "https://rp.example.test/plannen/TEST/teksten/_1_artikel"
        with open(_tekst_cache_path(url), "w", encoding="utf-8") as f:
            f.write("meer dan 400Â\u00a0mÂ² per bedrijf")
        with patch("src.services.gemeente.ruimtelijke_plannen_service.RP_HTTP.get") as get:
            content = RPService.fetch_web_content(url)

        self.assertEqual("meer dan 400\u00a0m² per bedrijf", content)
        self.assertEqual(0, get.call_count)


if __name__ == "__main__":
    unittest.main()
