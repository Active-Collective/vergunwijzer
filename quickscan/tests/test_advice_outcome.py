import json
import time
import unittest
from unittest.mock import patch

from src.controllers import advies_controller as AdviesController
from src.services.llm_service import AdviceCancelled, LlmService
from src.services.mq_service import LlmWorkerError
from tests import INSTELLINGEN


def judged(*onderdelen, relevant=True):
    return {
        "relevant": relevant,
        "toelichting": "",
        "onderdelen": [
            {"onderdeel": naam, "uitkomst": uitkomst, "aanvraagwaarde": "1 m", "toelichting": "t"}
            for naam, uitkomst in onderdelen
        ],
    }


ARTIKELEN = [
    {"sleutel": "a", "titel": "16.2.2 Hoofdgebouwen", "tekst": "Dakkapel Een dakkapel mag worden gebouwd met dien verstande dat: 1.breedte"},
    {"sleutel": "b", "titel": "16.2.3 Bijgebouwen, aan- en uitbouwen en overkappingen", "tekst": "a.bijgebouwen mogen buiten het bouwvlak"},
]


class SelectieVangnetTest(unittest.TestCase):
    def test_a_dormer_gets_the_article_with_the_dormer_rules_when_the_model_missed_it(self):
        voorstel = {"a": {"voorstel": False, "reden": ""}, "b": {"voorstel": True, "reden": "x"}}
        uit = LlmService.aanvullen(voorstel, ARTIKELEN, "Het plaatsen van een dakkapel aan de voorzijde")
        self.assertTrue(uit["a"]["voorstel"])

    def test_the_model_choice_stands_when_it_already_has_the_dormer_article(self):
        voorstel = {"a": {"voorstel": True, "reden": "x"}, "b": {"voorstel": False, "reden": ""}}
        self.assertEqual(voorstel, LlmService.aanvullen(dict(voorstel), ARTIKELEN, "dakkapel"))

    def test_an_extension_gets_the_main_building_article_unless_it_is_an_outbuilding(self):
        arts = [{"sleutel": "h", "titel": "13.2.2 Hoofdgebouwen", "tekst": ""}, {"sleutel": "t", "titel": "13.2.3 Toevoegingen aan het hoofdgebouw", "tekst": ""}]
        start = lambda: {"h": {"voorstel": False, "reden": ""}, "t": {"voorstel": True, "reden": "x"}}
        self.assertTrue(LlmService.aanvullen(start(), arts, "Uitbouw aan de achterzijde van de woning")["h"]["voorstel"])
        self.assertFalse(LlmService.aanvullen(start(), arts, "Bijgebouw met een uitbouw")["h"]["voorstel"])


class AdviceOutcomeTest(unittest.TestCase):
    def test_a_part_judged_in_code_stays_next_to_the_models_own_split(self):
        result = judged(("a", "handmatig"), ("a.2", "handmatig"))
        result["onderdelen"][0]["bron"] = "aanvraag"
        advice = LlmService.format_advice({"12.2.2": result}, "")
        self.assertIn("12.2.2 a:", advice)
        self.assertIn("12.2.2 a.2:", advice)

    def test_a_part_without_code_judgement_still_gives_way_to_its_own_split(self):
        advice = LlmService.format_advice({"12.2.2": judged(("c", "handmatig"), ("c.2", "voldoet"))}, "1 m")
        self.assertNotIn("12.2.2 c:", advice)
        self.assertIn("12.2.2 c.2:", advice)

    def test_no_applicable_article_says_nothing_was_tested(self):
        advice = LlmService.format_advice({"16.2.3": judged(relevant=False)}, "")
        self.assertIn("er is niets getoetst", advice)
        self.assertNotIn("niet in strijd", advice)

    def test_a_failed_article_is_still_listed_for_manual_testing(self):
        advice = LlmService.format_advice({"16.2.3": None}, "")
        self.assertIn("moet handmatig worden getoetst op: 16.2.3", advice)

    def test_strijdig_wins_over_handmatig_and_voldoet(self):
        advice = LlmService.format_advice({
            "12.2.3": judged(("c.7", "voldoet"), ("c.2", "handmatig"), ("c.8", "strijdig")),
        }, "1 m")

        self.assertIn("ga in overleg met stedenbouw", advice)

    def test_handmatig_items_block_a_plain_approval_and_are_listed(self):
        advice = LlmService.format_advice({
            "12.2.3": judged(("c.7", "voldoet"), ("c.2", "handmatig")),
            "12.1": judged(relevant=False),
        }, "1 m")

        self.assertIn("handmatig worden getoetst op: 12.2.3 c.2", advice)
        self.assertNotIn("in overeenstemming", advice)
        self.assertIn("**1. Toepasselijke regelgeving**\n12.2.3\n", advice)

    def test_niet_van_toepassing_is_hidden_and_does_not_block_approval(self):
        advice = LlmService.format_advice({
            "12.2.3": judged(("a", "niet_van_toepassing"), ("c.7", "voldoet")),
            "12.2.5": judged(("a", "niet_van_toepassing")),
        }, "1 m")

        self.assertIn("in overeenstemming met de geldende regelgeving", advice)
        self.assertNotIn("12.2.3 a", advice)
        self.assertIn("**1. Toepasselijke regelgeving**\n12.2.3\n", advice)

    def test_verdict_without_a_concrete_request_value_becomes_handmatig(self):
        result = judged(("c.1", "strijdig"))
        result["onderdelen"][0]["aanvraagwaarde"] = "niet opgegeven"

        advice = LlmService.format_advice({"12.2.3": result}, "hoogte 1 m")

        self.assertNotIn("ga in overleg", advice)
        self.assertIn("handmatig worden getoetst op: 12.2.3 c.1", advice)

    def test_copied_limit_value_is_not_accepted_as_request_value(self):
        result = judged(("c.2", "strijdig"), ("c.7", "voldoet"))
        result["onderdelen"][0]["aanvraagwaarde"] = "1/2 van de dakvlakbreedte"
        result["onderdelen"][1]["aanvraagwaarde"] = "1,5 meter"

        advice = LlmService.format_advice({"12.2.3": result}, "Dakkapel voorzijde. Hoogte dakkapel 1,5 meter.")

        self.assertIn("12.2.3 c.2: **handmatig**", advice)
        self.assertIn("12.2.3 c.7: **voldoet**", advice)

    def test_only_voldoet_is_an_approval(self):
        advice = LlmService.format_advice({"13.2.2": judged(("d", "voldoet"))}, "1 m")

        self.assertIn("in overeenstemming met de geldende regelgeving", advice)

    def test_failed_rule_and_unknown_outcome_count_as_handmatig(self):
        advice = LlmService.format_advice({
            "13.2.2": judged(("a", "misschien")),
            "13.2.5": None,
        })

        self.assertIn("handmatig worden getoetst op: 13.2.2 a, 13.2.5", advice)

    def test_no_relevant_article_is_not_an_approval(self):
        advice = LlmService.format_advice({"12.1": judged(relevant=False)})

        self.assertIn("er is niets getoetst", advice)
        self.assertNotIn("in overeenstemming", advice)

    def test_generate_advice_uses_one_llm_call_per_rule_and_no_summary_call(self):
        responses = [
            json.dumps(judged(("c.7", "voldoet"))),
            json.dumps(judged(relevant=False)),
        ]
        with patch.object(LlmService, "__init__", return_value=None), patch.object(
            LlmService, "generate", side_effect=responses
        ) as generate:
            advice = LlmService().generate_advice(
                {"12.2.3 Toevoegingen": "dakkapel regels", "12.1 Omschrijving": "tekst"},
                "hoogte 1 m",
                "omschrijving",
                "gemma4:e4b",
            )

        self.assertEqual(2, generate.call_count)
        self.assertIn("in overeenstemming", advice)


    def advies_voor(self, activiteit):
        from tests.test_dakkapel_toets import REGEL
        reactie = json.dumps(judged(("c.1", "voldoet"), ("c.2", "voldoet"), ("c.7", "voldoet")))
        with patch.object(LlmService, "__init__", return_value=None), patch.object(
            LlmService, "generate", return_value=reactie
        ):
            return LlmService().generate_advice(
                {"12.2.3 Toevoegingen aan het hoofdgebouw": REGEL},
                "Dakkapel voorzijde, 2,70 m breed (1/2e deel van het totale dakvlak), 1,75 m hoog.",
                "omschrijving",
                "gemma4:e4b",
                vergunningvrij={"activity": activiteit},
            )

    def test_dormer_without_measurements_is_not_judged_on_the_applicants_own_claim(self):
        advice = self.advies_voor("dakkapel")

        for lid in ("c.1", "c.2", "c.7"):
            self.assertIn(f"12.2.3 Toevoegingen aan het hoofdgebouw {lid}: **handmatig**", advice)
        self.assertNotIn("**voldoet**", advice)

    def test_other_activities_keep_the_model_judgement_of_the_dormer_article(self):
        advice = self.advies_voor("aan_en_uitbouw")

        self.assertIn("c.2: **voldoet**", advice)

    def test_code_decides_a_numeric_comparison_even_when_the_model_contradicts_itself(self):
        parsed = {"relevant": True, "onderdelen": [
            {"onderdeel": "b", "uitkomst": "strijdig", "aanvraagwaarde": "7,5 m", "vergelijking": "maximum",
             "grenswaarde_getal": 12, "aanvraagwaarde_getal": 7.5, "toelichting": "overschrijdt 12 m niet, maar ..."},
            {"onderdeel": "c", "uitkomst": "voldoet", "aanvraagwaarde": "3,1", "vergelijking": "maximum",
             "grenswaarde_getal": 1, "aanvraagwaarde_getal": 3.1, "toelichting": ""},
            {"onderdeel": "d", "uitkomst": "voldoet", "aanvraagwaarde": "9", "vergelijking": "maximum",
             "grenswaarde_getal": 70, "aanvraagwaarde_getal": 9, "toelichting": "verzonnen waarde"},
        ]}

        result = LlmService.compare_in_code(
            parsed,
            "b. bouwhoogte ten hoogste 12 m; c. niet meer dan 1 m hoger; d. maximaal 70%",
            "nieuwe_gebouwhoogte:7.5 | goothoogte_verschil: 3.1 meter",
        )
        uitkomsten = {o["onderdeel"]: o["uitkomst"] for o in result["onderdelen"]}

        self.assertEqual({"b": "voldoet", "c": "strijdig", "d": "handmatig"}, uitkomsten)
        self.assertIn("7,5 ≤ 12", result["onderdelen"][0]["toelichting"])


    def vergelijk(self, regel, aanvraag, vergelijking, grens, waarde):
        parsed = {"relevant": True, "onderdelen": [
            {"onderdeel": "a", "uitkomst": "voldoet", "aanvraagwaarde": str(waarde), "vergelijking": vergelijking,
             "grenswaarde_getal": grens, "aanvraagwaarde_getal": waarde, "toelichting": "model"},
        ]}
        return LlmService.compare_in_code(parsed, regel, aanvraag)["onderdelen"][0]

    def test_values_in_different_units_stay_manual(self):
        # 2700 mm tegen 1,75 m zou anders "strijdig" (maximum) of "voldoet" (minimum) worden.
        for vergelijking in ("maximum", "minimum"):
            o = self.vergelijk("de hoogte mag niet meer bedragen dan 1,75 m", "dakkapel 2700 mm hoog", vergelijking, 1.75, 2700)
            self.assertEqual("handmatig", o["uitkomst"])
            self.assertIn("verschillende eenheden", o["toelichting"])
        # 50% tegen 0,5
        o = self.vergelijk("niet meer dan 0,5 van de dakvlakbreedte", "50% van het dakvlak", "maximum", 0.5, 50)
        self.assertEqual("handmatig", o["uitkomst"])

    def test_normal_ratios_are_still_calculated(self):
        o = self.vergelijk("de hoogte mag niet meer bedragen dan 1,75 m", "hoogte 2,5 m", "maximum", 1.75, 2.5)
        self.assertEqual("strijdig", o["uitkomst"])
        o = self.vergelijk("de afstand mag niet minder bedragen dan 0,5 m", "afstand 0,8 m", "minimum", 0.5, 0.8)
        self.assertEqual("voldoet", o["uitkomst"])

    def test_a_direction_that_contradicts_the_rule_text_stays_manual(self):
        # De regel zegt "niet minder dan 0,5"; het model zegt "maximum".
        o = self.vergelijk("de afstand mag niet minder bedragen dan 0,5 m", "afstand 0,3 m", "maximum", 0.5, 0.3)
        self.assertEqual("handmatig", o["uitkomst"])
        self.assertIn("minimum", o["toelichting"])
        o = self.vergelijk("de hoogte bedraagt ten hoogste 12 m", "hoogte 9 m", "minimum", 12, 9)
        self.assertEqual("handmatig", o["uitkomst"])

    def test_the_direction_is_read_from_the_words_just_before_the_number(self):
        regel = "a. de hoogte mag niet meer bedragen dan 3 m; b. de afstand bedraagt ten minste 2 m; c. de diepte is 4 m"
        self.assertEqual("maximum", LlmService.richting_in_regel(regel, 3))
        self.assertEqual("minimum", LlmService.richting_in_regel(regel, 2))
        self.assertIsNone(LlmService.richting_in_regel(regel, 4))
        self.assertIsNone(LlmService.richting_in_regel("niet meer dan 2 m en niet minder dan 2 m", 2))

    def test_a_boolean_is_not_a_number(self):
        o = self.vergelijk("niet meer dan 1 m", "hoogte 1 m", "maximum", True, 1.0)
        self.assertEqual("handmatig", o["uitkomst"])

    def test_a_failing_code_check_makes_the_rule_manual_instead_of_failing_the_advice(self):
        reactie = json.dumps(judged(("a", "voldoet"), ("b", "strijdig")))
        with patch.object(LlmService, "__init__", return_value=None), patch.object(
            LlmService, "generate", return_value=reactie
        ), patch.object(LlmService, "compare_in_code", side_effect=ValueError("kapot")):
            advice = LlmService().generate_advice({"13.2.2 Hoofdgebouwen": "tekst"}, "x", "y", "gemma4:e4b")

        self.assertIn("13.2.2 Hoofdgebouwen a: **handmatig**", advice)
        self.assertIn("13.2.2 Hoofdgebouwen b: **handmatig**", advice)
        self.assertNotIn("**voldoet**", advice)
        self.assertNotIn("**strijdig**", advice)

    def test_a_failing_vergunningvrij_check_only_leaves_that_section_out(self):
        reactie = json.dumps(judged(("a", "voldoet")))
        with patch.object(LlmService, "__init__", return_value=None), patch.object(
            LlmService, "generate", return_value=reactie
        ), patch.object(LlmService, "vergunningvrij_resultaat", side_effect=TypeError("kapot")):
            advice = LlmService().generate_advice({"13.2.2 Hoofdgebouwen": "tekst"}, "hoogte 1 m", "y", "gemma4:e4b", vergunningvrij={"activity": "dakkapel"})

        self.assertIn("13.2.2 Hoofdgebouwen a: **voldoet**", advice)
        self.assertNotIn("Vergunningvrij bouwen", advice)

    def test_an_expired_job_stops_before_the_next_rule_instead_of_keeping_the_gpu_busy(self):
        reactie = json.dumps(judged(("a", "voldoet")))
        with patch.object(LlmService, "__init__", return_value=None), patch.object(
            LlmService, "generate", return_value=reactie
        ) as generate:
            with self.assertRaises(AdviceCancelled):
                LlmService().generate_advice(
                    {"13.2.2 Hoofdgebouwen": "tekst", "13.2.5 Overige bebouwing": "tekst"}, "hoogte 1 m", "y", "gemma4:e4b",
                    afbreken=iter([False, True]).__next__,
                )

        self.assertEqual(1, generate.call_count)

    def test_without_a_cancel_callback_every_rule_is_judged(self):
        reactie = json.dumps(judged(("a", "voldoet")))
        with patch.object(LlmService, "__init__", return_value=None), patch.object(
            LlmService, "generate", return_value=reactie
        ) as generate:
            LlmService().generate_advice({"13.2.2 Hoofdgebouwen": "tekst", "13.2.5 Overige bebouwing": "tekst"}, "hoogte 1 m", "y", "gemma4:e4b")

        self.assertEqual(2, generate.call_count)

    def test_parent_member_is_dropped_when_its_sub_members_are_judged(self):
        advice = LlmService.format_advice({
            "13.2.3": judged(("c", "strijdig"), ("c.2", "voldoet"), ("c.10", "voldoet")),
        }, "1 m")

        self.assertNotIn("13.2.3 c:", advice)
        self.assertIn("in overeenstemming", advice)


    def test_article_proposal_returns_choice_and_reason_per_known_article(self):
        antwoord = json.dumps({
            "w|13.2.3": {"voorstel": True, "reden": "Dakkapel valt onder toevoegingen."},
            "w|13.1": {"voorstel": False, "reden": "Alleen een omschrijving."},
            "verzonnen": {"voorstel": True, "reden": "?"},
        })
        with patch.object(LlmService, "__init__", return_value=None), patch.object(
            LlmService, "generate", return_value=antwoord
        ) as generate:
            voorstel = LlmService().propose_articles(
                [{"sleutel": "w|13.2.3", "titel": "13.2.3 Toevoegingen", "tekst": "c.een dakkapel"},
                 {"sleutel": "w|13.1", "titel": "13.1 Bestemmingsomschrijving", "tekst": "wonen"}],
                "", "Het plaatsen van een dakkapel", "", "gemma4:e4b",
            )

        self.assertEqual({"w|13.2.3", "w|13.1"}, set(voorstel))
        self.assertTrue(voorstel["w|13.2.3"]["voorstel"])
        self.assertEqual("Alleen een omschrijving.", voorstel["w|13.1"]["reden"])
        # Elk artikel is verplicht in het schema, zodat het model er geen overslaat.
        self.assertEqual(["w|13.2.3", "w|13.1"], generate.call_args.kwargs["format"]["required"])

    def test_article_proposal_drops_a_parent_when_a_sub_article_is_chosen(self):
        artikelen = [{"sleutel": "b|4.2", "titel": "Bedrijf - Haven · 4.2 Bouwregels"}, {"sleutel": "b|4.2.1", "titel": "Bedrijf - Haven · 4.2.1 Gebouwen"},
                     {"sleutel": "b|4.3", "titel": "4.3 Gebruik"}]
        voorstel = LlmService.zonder_kopartikelen({
            "b|4.2": {"voorstel": True, "reden": "x"},
            "b|4.2.1": {"voorstel": True, "reden": "y"},
            "b|4.3": {"voorstel": True, "reden": "z"},
        }, artikelen)

        self.assertFalse(voorstel["b|4.2"]["voorstel"])
        self.assertTrue(voorstel["b|4.2.1"]["voorstel"])
        self.assertTrue(voorstel["b|4.3"]["voorstel"])

    def test_article_summary_lists_the_lettered_parts(self):
        samenvatting = LlmService.artikel_samenvatting(
            "Voor toevoegingen gelden: a.een kelder mag worden gebouwd; b.een koekoek mag; c.een dakkapel mag worden gebouwd"
        )

        self.assertIn("c. een dakkapel", samenvatting)
        self.assertEqual("Korte tekst.", LlmService.artikel_samenvatting("Korte tekst."))

    def test_article_proposal_endpoint_rejects_missing_articles(self):
        from flask import Flask

        from src.controllers.advies_controller import advies_bp

        app = Flask(__name__)
        app.register_blueprint(advies_bp)

        response = app.test_client().post("/api/propose_articles", json={"artikelen": []})

        self.assertEqual(400, response.status_code)



class AdviceJobTimeoutTest(unittest.TestCase):
    def test_a_missing_or_old_job_counts_as_expired_and_a_fresh_one_does_not(self):
        with patch.object(AdviesController, "_read_job", return_value=None):
            self.assertTrue(AdviesController._job_is_verlopen("x"))
        with patch.object(AdviesController, "_read_job", return_value={"status": "pending", "created_at": time.time() - 951}):
            self.assertTrue(AdviesController._job_is_verlopen("x"))
        with patch.object(AdviesController, "_read_job", return_value={"status": "pending", "created_at": time.time() - 10}):
            self.assertFalse(AdviesController._job_is_verlopen("x"))

    def test_a_cancelled_job_writes_no_result_and_closes_the_connection(self):
        writes = []
        with patch.object(AdviesController, "LlmService") as llm, patch.object(
            AdviesController, "_write_job", side_effect=lambda *a: writes.append(a)
        ):
            llm.return_value.generate_advice.side_effect = AdviceCancelled("klaar")
            AdviesController._run_advice_job("j", {
                "relevant_rules": {}, "application_details": "", "original_application_details": "", "model": "m",
                "instellingen": INSTELLINGEN,
            })

        self.assertEqual([], writes)
        llm.return_value.mq_service.close_connection.assert_called_once()

    def test_a_result_for_a_job_that_was_removed_in_the_meantime_is_dropped(self):
        writes = []
        with patch.object(AdviesController, "LlmService") as llm, patch.object(
            AdviesController, "_read_job", return_value=None
        ), patch.object(AdviesController, "_write_job", side_effect=lambda *a: writes.append(a)):
            llm.return_value.generate_advice.return_value = "advies"
            AdviesController._run_advice_job("j", {
                "relevant_rules": {}, "application_details": "", "original_application_details": "", "model": "m",
                "instellingen": INSTELLINGEN,
            })

        self.assertEqual([], writes)


if __name__ == "__main__":
    unittest.main()


class OpnieuwProberenTest(unittest.TestCase):
    def aanroepen(self, fout):
        service = LlmService.__new__(LlmService)
        with patch.object(LlmService, "generate", side_effect=fout) as generate:
            service.generate_advice({"4.2.1 Gebouwen": "a. de bouwhoogte bedraagt ten hoogste 12 m"}, "x", "x", "model")
        return generate.call_count

    def test_a_missing_model_or_a_prompt_that_is_too_long_is_not_retried(self):
        self.assertEqual(1, self.aanroepen(LlmWorkerError("model_not_found")))
        self.assertEqual(1, self.aanroepen(LlmWorkerError("prompt_too_long")))

    def test_other_worker_errors_are_retried(self):
        self.assertEqual(3, self.aanroepen(LlmWorkerError("llm_timeout")))


class OnderdeelLabelTest(unittest.TestCase):
    def test_an_article_number_in_front_of_the_part_is_removed(self):
        parsed = {"onderdelen": [{"onderdeel": "13.2.2 a"}, {"onderdeel": "13.2.2 b, afdekking hoofdgebouw"}, {"onderdeel": "c.2"}, {"onderdeel": None}, {"onderdeel": "12.2.2"}]}
        labels = [o["onderdeel"] for o in LlmService.schoon_onderdeellabels(parsed)["onderdelen"]]
        self.assertEqual(["a", "b, afdekking hoofdgebouw", "c.2", None, ""], labels)
        self.assertIsNone(LlmService.schoon_onderdeellabels(None))
