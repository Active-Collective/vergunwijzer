import unittest

from src.services import dakkapel_toets
from src.services.llm_service import LlmService

# Letterlijk uit een omgevingsplan, artikel 12.2.3 (o.a. de "0,5 m.9." zonder puntkomma).
REGEL = (
    "a.erkers zijn toegestaan; c.een dakkapel mag worden gebouwd met dien verstande dat, voor zover de "
    "dakkapel niet vergunningvrij kan worden gerealiseerd, de volgende regels in acht worden genomen:"
    "1.bij een achtergevel of niet naar openbaar gebied gerichte zijgevel mag de breedte (tezamen of los) "
    "niet meer bedragen dan 2/3 van de betreffende dakvlakbreedte;2.bij een voorgevel of naar openbaar "
    "gebied gerichte zijgevel mag de breedte (tezamen of los) niet meer bedragen dan 1/2 van de betreffend, "
    "balkonse dakvlakbreedte;3.bij een zijgevel mogen geen kijkopeningen worden gecreëerd binnen 2 m tot een "
    "naburige erfgrens;5.de zijkanten worden dicht uitgevoerd;6.de dakkapel wordt voorzien van een plat dak, "
    "of bij een dakhelling met meer dan 60° desgewenst een aangekapte dakkapel;7.gemeten vanaf de voet van "
    "de dakkapel mag de hoogte niet meer bedragen dan 1,75 m;8.de afstand van de onderzijde van de dakkapel "
    "tot de onderzijde van de dakvoet mag niet minder bedragen dan 0,5 m.9.de afstand van de bovenzijde tot "
    "de daknok mag niet minder bedragen dan 0,5 m;10.de afstand van de zijkanten van de dakkapel tot de "
    "zijkanten van het dakvlak mag niet minder bedragen dan 0,5 m; d.dakterrassen zijn toegestaan"
)


class DakkapelToetsTest(unittest.TestCase):
    def uitkomsten(self, maten):
        return {o["onderdeel"]: o["uitkomst"] for o in dakkapel_toets.evaluate(REGEL, maten)}

    def test_recognises_the_dimension_members_and_their_limits(self):
        leden = {label: (soort, float(grens)) for label, soort, grens in dakkapel_toets.leden(REGEL)}

        self.assertEqual(("breedte_achter", 2 / 3), leden["c.1"])
        self.assertEqual(("breedte_voor", 0.5), leden["c.2"])
        self.assertEqual(("hoogte", 1.75), leden["c.7"])
        self.assertEqual(("dakvoet", 0.5), leden["c.8"])
        self.assertEqual(("nok", 0.5), leden["c.9"])
        self.assertEqual(("zijkanten", 0.5), leden["c.10"])

    def test_measurements_are_read_from_the_free_text_of_extra_information(self):
        tekst = ("Het gaat om een dakkapel aan de voorkant. De dakkapel is 50% van het voordakvlak. "
                 "De afstand tot de zijkant is 0,8 meter. De hoogte van de dakkapel is 1,5 meter. "
                 "De afstand van de bovenzijde tot de dak nok is 0,3 meter. "
                 "De afstand van de onderzijde van de dakkapel tot de onderzijde van de dakvoet is 3,4 meter.")
        maten = dakkapel_toets.maten_uit_tekst(tekst)

        self.assertEqual({"gevel": "voor", "breedte": "50", "dakvlakbreedte": "100", "hoogte": "1,5",
                          "afstand_nok": "0,3", "afstand_dakvoet": "3,4", "afstand_zijkanten": "0,8"}, maten)
        uitkomsten = self.uitkomsten(maten)
        self.assertEqual(("voldoet", "voldoet", "strijdig", "voldoet", "voldoet", "niet_van_toepassing"),
                         tuple(uitkomsten[k] for k in ("c.2", "c.7", "c.9", "c.8", "c.10", "c.1")))
        self.assertEqual("0,5", dakkapel_toets.maten_uit_tekst("De dakkapel heeft aan de zijkanten een afstand van 0,5 meter tot de grens.")["afstand_zijkanten"])
        export = dakkapel_toets.maten_uit_tekst("het gaat om een dakkapel aan de voorkant. De afstand tot de onderzijde is 0,8 meter en de afstand tot de bovenkant van de dakkapel is 0,5 meter. ")
        self.assertEqual(("0,8", "0,5"), (export["afstand_dakvoet"], export["afstand_nok"]))
        # Geen dakkapel genoemd, of een vage uitspraak: niets afleiden.
        self.assertEqual({}, dakkapel_toets.maten_uit_tekst("De afstand tot de zijkant is 0,8 meter."))
        self.assertEqual({}, dakkapel_toets.maten_uit_tekst("De dakkapel is meer dan de helft van de dakvlak breedte."))

    def test_filled_in_fields_win_and_the_text_fills_the_gaps(self):
        tekst = "Dakkapel aan de voorkant. De afstand tot de onderzijde is 0,8 meter. De hoogte van de dakkapel is 1,5 meter."
        maten = dakkapel_toets.maten_samenvoegen({"gevel": "voor", "hoogte": "1,6", "afstand_nok": ""}, tekst)
        self.assertEqual("voor", maten["gevel"])
        self.assertEqual("1,6", maten["hoogte"])           # ingevuld wint van de tekst (1,5)
        self.assertEqual("0,8", maten["afstand_dakvoet"])  # uit de tekst
        self.assertNotIn("afstand_nok", maten)             # leeg veld en niets in de tekst
        self.assertEqual({}, dakkapel_toets.maten_samenvoegen(None, "geen maten"))

    def test_front_dormer_is_checked_against_half_and_back_rule_does_not_apply(self):
        uitkomsten = self.uitkomsten({
            "gevel": "voor", "breedte": "3", "dakvlakbreedte": "7",
            "hoogte": "1,5", "afstand_dakvoet": "0,3", "afstand_nok": "0,5", "afstand_zijkanten": "0,5",
        })

        self.assertEqual({
            "c.1": "niet_van_toepassing",
            "c.2": "voldoet",
            "c.7": "voldoet",
            "c.8": "strijdig",
            "c.9": "voldoet",
            "c.10": "voldoet",
        }, uitkomsten)

    def test_too_wide_back_dormer_is_strijdig_and_missing_values_stay_with_the_llm(self):
        uitkomsten = self.uitkomsten({"gevel": "achter", "breedte": "5", "dakvlakbreedte": "7"})

        self.assertEqual("strijdig", uitkomsten["c.1"])
        self.assertEqual("niet_van_toepassing", uitkomsten["c.2"])
        # Niet ingevulde maten worden handmatig, ook als het model elders een getal ziet.
        self.assertEqual({"c.7", "c.8", "c.9", "c.10"}, {k for k, v in uitkomsten.items() if v == "handmatig"})

    def test_duplicated_rule_text_gives_each_member_once(self):
        dubbel = REGEL + " " + REGEL[REGEL.index("7.gemeten"):]

        labels = [o["onderdeel"] for o in dakkapel_toets.evaluate(dubbel, {"hoogte": "1,5"})]

        self.assertEqual(len(labels), len(set(labels)))
        self.assertEqual(1, labels.count("c.7"))

    def test_dormer_without_any_measurement_leaves_every_dimension_member_manual(self):
        resultaten = {o["onderdeel"]: o["uitkomst"] for o in dakkapel_toets.evaluate(REGEL, {}, dakkapel=True)}

        self.assertEqual({"c.1", "c.2", "c.7", "c.8", "c.9", "c.10"}, set(resultaten))
        self.assertEqual({"handmatig"}, set(resultaten.values()))

    def test_without_measurements_other_activities_stay_with_the_llm(self):
        self.assertEqual([], dakkapel_toets.evaluate(REGEL, {}))
        self.assertEqual([], dakkapel_toets.evaluate(REGEL, None, dakkapel=False))

    def test_the_activity_decides_whether_it_is_a_dormer_and_the_text_is_the_fallback(self):
        self.assertTrue(dakkapel_toets.is_dakkapel({"activity": "dakkapel"}, ""))
        self.assertFalse(dakkapel_toets.is_dakkapel({"activity": "aan_en_uitbouw"}, "naast de dakkapel een aanbouw"))
        self.assertTrue(dakkapel_toets.is_dakkapel(None, "Een Dakkapel aan de voorzijde"))
        self.assertTrue(dakkapel_toets.is_dakkapel({"teksten": {}}, "realiseren van een dakkapel"))
        self.assertFalse(dakkapel_toets.is_dakkapel(None, "een aanbouw"))

    def test_article_without_dormer_rules_is_untouched(self):
        self.assertEqual([], dakkapel_toets.evaluate("13.2.2 a. binnen het bouwvlak", {"hoogte": "1"}))

    def test_calculated_members_replace_llm_guesses_and_skip_the_grounding_check(self):
        llm = {"relevant": True, "toelichting": "", "onderdelen": [
            {"onderdeel": "c.10", "uitkomst": "handmatig", "aanvraagwaarde": None, "toelichting": "?"},
            {"onderdeel": "c.5", "uitkomst": "handmatig", "aanvraagwaarde": None, "toelichting": "tekening"},
        ]}
        merged = dakkapel_toets.merge(llm, dakkapel_toets.evaluate(REGEL, {"afstand_zijkanten": "0,5"}))

        advice = LlmService.format_advice({"12.2.3": merged}, aanvraag_tekst="")

        self.assertIn("12.2.3 c.10: **voldoet**", advice)
        self.assertIn("12.2.3 c.5: **handmatig**", advice)
        self.assertLess(advice.index("c.5"), advice.index("c.10"))


if __name__ == "__main__":
    unittest.main()
