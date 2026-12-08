import unittest

from src.services import plan_toets, vergunningvrij_toets

REGEL = (
    "Voor het bouwen van hoofdgebouwen geldt dat: a.deze uitsluitend binnen een bouwvlak mogen worden gebouwd; "
    "b.ter plaatse van de aanduiding 'maximum bouwhoogte' de bouwhoogte niet meer mag bedragen dan aangegeven; "
    "c.het aantal woningen niet meer mag bedragen dan het bestaande aantal woningen tenzij anders aangegeven; "
    "d.het bepaalde onder c. is niet van toepassing op de woningen zoals opgenomen in bijlage 1 van deze regels; "
    "e.ter plaatse van Warande 85 geldt dat de geluidwaarde binnen de woningen niet meer mag bedragen dan 33 dB."
)


def dit(uit, label):
    return next(o for o in uit["onderdelen"] if o["onderdeel"] == label)


def advies(*onderdelen):
    return {"relevant": True, "onderdelen": [{"onderdeel": o, "uitkomst": "handmatig", "toelichting": "llm"} for o in onderdelen]}


class PlanToetsTest(unittest.TestCase):
    def test_parts_follow_the_letters_and_ignore_references(self):
        delen = plan_toets.onderdelen(REGEL)
        self.assertEqual(["a", "b", "c", "d", "e"], list(delen))
        self.assertTrue(delen["d"].startswith("het bepaalde onder c."))

    def test_address_bound_part_does_not_apply_elsewhere(self):
        uit = plan_toets.toepassen(advies("e"), REGEL, "straat: Warande, huisnummer: 45")
        self.assertEqual("niet_van_toepassing", dit(uit, "e")["uitkomst"])
        self.assertIn("Warande 85", dit(uit, "e")["toelichting"])

        zelfde = plan_toets.toepassen(advies("e"), REGEL, "straat: Warande, huisnummer: 85")
        self.assertEqual("handmatig", dit(zelfde, "e")["uitkomst"])

    def test_designation_is_not_an_address(self):
        uit = plan_toets.toepassen(advies("b"), REGEL, "straat: Warande, huisnummer: 45")
        self.assertEqual("handmatig", dit(uit, "b")["uitkomst"])

    def test_number_of_homes_follows_the_application_form(self):
        nee = plan_toets.toepassen(advies("c"), REGEL, "- Verandert het aantal woningen of wooneenheden door de werkzaamheden? nee")
        self.assertEqual("voldoet", dit(nee, "c")["uitkomst"])
        self.assertEqual("aanvraag", dit(nee, "c")["bron"])

        ja = plan_toets.toepassen(advies("c"), REGEL, "- Verandert het aantal woningen of wooneenheden door de werkzaamheden? ja")
        self.assertEqual("handmatig", dit(ja, "c")["uitkomst"])

        onbekend = plan_toets.toepassen(advies("c"), REGEL, "geen formulier")
        self.assertEqual("llm", dit(onbekend, "c")["toelichting"])


DUBBEL = (
    "Op deze gronden mag worden gebouwd en gelden de volgende regels: a.op de gronden mogen ten behoeve van de in lid 16.1genoemde "
    "bestemming uitsluitend bouwwerken, geen gebouwen zijnde, worden gebouwd met een bouwhoogte van ten hoogste 2  m; "
    "b.ten behoeve van de andere, voor deze gronden geldende bestemming(en) mag uitsluitend worden gebouwd, indien het bouwplan "
    "betrekking heeft op vervanging of verandering van bestaande bouwwerken."
)


HOOGTE_REGEL = (
    "Voor het bouwen van hoofdgebouwen geldt dat: a.deze uitsluitend binnen een bouwvlak mogen worden gebouwd; "
    "b.het aantal woningen niet meer mag bedragen dan het bestaande aantal woningen; "
    "c.de goot- en bouwhoogte van het hoofdgebouw niet meer mag bedragen dan 1 meter hoger dan de bestaande goot- en "
    "bouwhoogte van het hoofdgebouw ten tijde van het ter inzage leggen van het ontwerp van dit plan met uitzondering "
    "ter plaatse van de aanduiding 'maximum bouwhoogte (m)'; d.het bepaalde onder c. is niet van toepassing op bijlage 1."
)


AANDUIDING_REGEL = (
    "Voor het bouwen van hoofdgebouwen geldt dat: a.deze uitsluitend binnen een bouwvlak mogen worden gebouwd, met dien verstande dat:"
    "1.ter plaatse van de aanduiding 'aaneengebouwd' uitsluitend aaneengebouwde woningen mogen worden gebouwd;"
    "2.ter plaatse van de aanduiding 'vrijstaand' uitsluitend vrijstaande woningen mogen worden gebouwd;"
    "3.ter plaatse van de aanduiding 'twee aaneen' uitsluitend twee aaneengebouwde woningen mogen worden gebouwd; "
    "b.deze uitsluitend in de vorm van grondgebonden woningen binnen een bouwvlak met de 'specifieke bouwaanduiding - 1' of "
    "'specifieke bouwaanduiding - 2' mogen worden gebouwd; c.het aantal woningen niet meer mag bedragen dan het bestaande."
)


class AanduidingTest(unittest.TestCase):
    def test_variants_for_other_designations_do_not_apply_to_the_address(self):
        uit = plan_toets.toepassen(advies("a.1", "a.2", "a.3", "b"), AANDUIDING_REGEL, "dakopbouw", ["twee-aaneen"])
        self.assertEqual(["niet_van_toepassing", "niet_van_toepassing", "handmatig", "niet_van_toepassing"],
                         [dit(uit, l)["uitkomst"] for l in ("a.1", "a.2", "a.3", "b")])
        self.assertIn("twee aaneen", dit(uit, "a.1")["toelichting"])

    def test_nothing_changes_when_the_designations_of_the_address_are_unknown(self):
        uit = plan_toets.toepassen(advies("a.1", "a.2", "b"), AANDUIDING_REGEL, "dakopbouw", [])
        self.assertEqual(["handmatig"] * 3, [dit(uit, l)["uitkomst"] for l in ("a.1", "a.2", "b")])

    def test_other_designations_such_as_maximum_height_are_left_to_the_model(self):
        regel = "c.de bouwhoogte bedraagt ten hoogste 9 m met uitzondering van 'maximum bouwhoogte'; d.ter plaatse van de aanduiding 'maximum bouwhoogte (m)' geldt iets"
        uit = plan_toets.toepassen(advies("c", "d"), regel, "dakopbouw", ["twee-aaneen"])
        self.assertEqual(["handmatig", "handmatig"], [dit(uit, l)["uitkomst"] for l in ("c", "d")])


class BouwvlakTest(unittest.TestCase):
    def test_the_building_plot_check_stays_manual_even_when_the_model_skips_or_dismisses_it(self):
        weggelaten = plan_toets.toepassen(advies("b", "c"), HOOGTE_REGEL, "dakopbouw")
        self.assertEqual(["a", "b", "c"], [o["onderdeel"] for o in weggelaten["onderdelen"]])
        self.assertEqual("handmatig", weggelaten["onderdelen"][0]["uitkomst"])

        n_v_t = advies("a", "c")
        n_v_t["onderdelen"][0]["uitkomst"] = "niet_van_toepassing"
        self.assertEqual("handmatig", plan_toets.toepassen(n_v_t, HOOGTE_REGEL, "dakopbouw")["onderdelen"][0]["uitkomst"])

    def test_a_part_that_only_mentions_the_building_plot_is_not_the_building_plot_check(self):
        regel = ("a.deze uitsluitend binnen een bouwvlak mogen worden gebouwd; "
                 "b.deze uitsluitend in de vorm van grondgebonden woningen binnen een bouwvlak met de 'specifieke bouwaanduiding - 1' mogen worden gebouwd; "
                 "c.gebouwen en overkappingen worden binnen het bouwvlak gebouwd")
        uit = plan_toets.toepassen(advies("a", "b"), regel, "dakopbouw")
        self.assertEqual("BOUWVLAK-CONTROLE", dit(uit, "a")["toelichting"])
        self.assertEqual("llm", dit(uit, "b")["toelichting"])
        self.assertEqual("handmatig", dit(uit, "c")["uitkomst"])

    def test_the_building_plot_check_is_added_when_the_model_only_split_the_part(self):
        uit = plan_toets.toepassen(advies("a.1", "a.2"), HOOGTE_REGEL, "dakopbouw")
        self.assertEqual(["a", "a.1", "a.2"], [o["onderdeel"] for o in uit["onderdelen"]])
        self.assertEqual("BOUWVLAK-CONTROLE", dit(uit, "a")["toelichting"])

    def test_the_models_own_split_of_a_part_is_left_alone(self):
        uit = plan_toets.toepassen(advies("a.1", "a.2"), HOOGTE_REGEL, "dakopbouw")
        self.assertEqual(["llm", "llm"], [dit(uit, "a.1")["toelichting"], dit(uit, "a.2")["toelichting"]])


class HoogteTest(unittest.TestCase):
    def uitkomst(self, hoogtes):
        # Zoals de frontend het stuurt, na het omzetten van komma's naar punten.
        tekst = "Bestaand_goothoogte:{}.nieuwe_goothoogte:{}.bestaande_gebouwhoogte:{}.nieuwe_gebouwhoogte:{} | activiteit: Aan- en uitbouw".format(*hoogtes)
        return dit(plan_toets.toepassen(advies("c"), HOOGTE_REGEL, tekst), "c")

    def test_no_height_difference_meets_the_rule(self):
        c = self.uitkomst(("5.6", "5.6", "5.6", "5.6"))
        self.assertEqual("voldoet", c["uitkomst"])
        self.assertTrue(c["toelichting"].endswith("(berekend)"))

    def test_more_than_one_metre_higher_is_strijdig(self):
        c = self.uitkomst(("3", "6.1", "", ""))
        self.assertEqual("strijdig", c["uitkomst"])
        self.assertIn("+3,1 m", c["toelichting"])

    def test_exactly_one_metre_meets_and_a_missing_height_stays_manual(self):
        self.assertEqual("voldoet", self.uitkomst(("5", "6", "7", "8"))["uitkomst"])
        self.assertEqual("handmatig", self.uitkomst(("5", "5", "", ""))["uitkomst"])

    def test_without_heights_the_llm_decides(self):
        self.assertEqual("handmatig", self.uitkomst(("", "", "", ""))["uitkomst"])


class DubbelbestemmingTest(unittest.TestCase):
    def test_structures_for_the_double_zoning_itself_do_not_apply_to_a_building(self):
        uit = plan_toets.toepassen(advies("a", "b"), DUBBEL, "Het bouwen van een dakopbouw op een bestaand gebouw")
        self.assertEqual(["niet_van_toepassing", "handmatig"], [o["uitkomst"] for o in uit["onderdelen"]])
        self.assertEqual("aanvraag", uit["onderdelen"][0]["bron"])

    def test_without_a_building_in_the_application_the_llm_decides(self):
        uit = plan_toets.toepassen(advies("a", "b"), DUBBEL, "Plaatsen van een erfafscheiding")
        self.assertEqual("handmatig", uit["onderdelen"][0]["uitkomst"])

    def test_conditions_for_building_on_the_double_zoning_are_checked_by_hand_even_when_the_llm_skips_them(self):
        uit = plan_toets.toepassen(advies("a"), DUBBEL, "dakopbouw")
        b = next(o for o in uit["onderdelen"] if o["onderdeel"] == "b")
        self.assertEqual("handmatig", b["uitkomst"])
        self.assertEqual(["a", "b"], [o["onderdeel"] for o in uit["onderdelen"]])

    def test_a_part_returned_twice_counts_once(self):
        uit = plan_toets.toepassen(advies("a", "b", "a", "b"), DUBBEL, "dakopbouw")
        self.assertEqual(["a", "b"], [o["onderdeel"] for o in uit["onderdelen"]])

VV_OMGEVINGSPLAN = (
    "Het verbod, bedoeld in artikel 22.26, geldt niet voor de activiteiten, bedoeld in dat artikel, als die betrekking hebben op een van de volgende bouwwerken: "
    "a. een bijbehorend bouwwerk of een uitbreiding daarvan, als wordt voldaan aan de volgende eisen: 1. op de grond staand; 2. gelegen in achtererfgebied; "
    "3. op een afstand van meer dan 1 m vanaf openbaar toegankelijk gebied; 4. niet hoger dan 5 m; 5. de ligging van een verblijfsgebied, bij meer dan een bouwlaag, alleen op de eerste bouwlaag; "
    "en 6. niet voorzien van een dakterras, balkon of andere niet op de grond gelegen buitenruimte; "
    "b. een bouwwerk voor recreatief nachtverblijf, als wordt voldaan aan de volgende eisen: 1. op de grond staand; 2. niet hoger dan 5 m; en 3. de oppervlakte niet meer dan 70 m 2 ; "
    "c. een dakkapel in het voordakvlak of een naar openbaar toegankelijk gebied gekeerd zijdakvlak, als wordt voldaan aan de volgende eisen: "
    "1. gelegen in een gebied dat of een bouwwerk dat in het tijdelijke deel van dit omgevingsplan is aangewezen als gebied of bouwwerk waarvoor geen redelijke eisen van welstand van toepassing zijn; "
    "2. voorzien van een plat dak; 3. gemeten vanaf de voet van de dakkapel niet hoger dan 1,75 m; 4. onderzijde meer dan 0,5 m en minder dan 1 m boven de dakvoet; "
    "5. bovenzijde meer dan 0,5 m onder de daknok; en 6. zijkanten meer dan 0,5 m van de zijkanten van het dakvlak; "
    "d. een sport- of speeltoestel anders dan voor alleen particulier gebruik, als wordt voldaan aan de volgende eisen: 1. niet hoger dan 4 m; en 2. alleen functionerend met de zwaartekracht;"
)
VV_BBL = (
    "Onverminderd regels ... niet voor een omgevingsplanactiviteit voor zover de activiteit betrekking heeft op een van de volgende bouwwerken: "
    "a. een bouwwerk voor zover daaraan gewoon onderhoud wordt verricht en daarbij detaillering niet wijzigen; "
    "b. een dakkapel in het achterdakvlak of een niet naar openbaar toegankelijk gebied gekeerd zijdakvlak, als wordt voldaan aan de volgende eisen: "
    "1°. voorzien van een plat dak; 2°. gemeten vanaf de voet van de dakkapel niet hoger dan 1,75 m; 3°. onderzijde meer dan 0,5 m en minder dan 1 m boven de dakvoet; "
    "4°. bovenzijde meer dan 0,5 m onder de daknok; en 5°. zijkanten meer dan 0,5 m van de zijkanten van het dakvlak; "
    "c. een dakraam, daklicht, lichtstraat of soortgelijke daglichtvoorziening in een dak, als wordt voldaan aan de volgende eisen: 1°. x;"
)
VV_TEKSTEN = {"bbl": VV_BBL, "omgevingsplan": VV_OMGEVINGSPLAN}


def vv_uitkomsten(blok):
    return {o["onderdeel"]: o["uitkomst"] for o in blok["onderdelen"]}


class VergunningvrijToetsTest(unittest.TestCase):
    def test_requirements_are_read_from_the_article(self):
        deel = vergunningvrij_toets.plan_toets.onderdelen(VV_OMGEVINGSPLAN)["c"]
        self.assertEqual([1, 2, 3, 4, 5, 6], [n for n, _ in vergunningvrij_toets.eisen(deel)])
        deel = vergunningvrij_toets.plan_toets.onderdelen(VV_BBL)["b"]
        self.assertEqual(5, len(vergunningvrij_toets.eisen(deel)))

    def test_a_rear_dormer_uses_the_national_rules_and_is_judged_on_its_sizes(self):
        maten = {"gevel": "achter", "hoogte": "1,5", "afstand_dakvoet": "0,8", "afstand_nok": "0,6", "afstand_zijkanten": "0,7"}
        blok = vergunningvrij_toets.toets(VV_TEKSTEN, "dakkapel", maten)["blokken"][0]

        self.assertIn("Bbl art. 2.29 b", blok["naam"])
        self.assertEqual({"b.1": "handmatig", "b.2": "voldoet", "b.3": "voldoet", "b.4": "voldoet", "b.5": "voldoet"}, vv_uitkomsten(blok))
        self.assertEqual("controleer", blok["conclusie"])  # plat dak moet op tekening

    def test_the_conclusion_sentences_come_from_the_settings(self):
        blok = vergunningvrij_toets.toets(VV_TEKSTEN, "dakkapel", {"gevel": "achter", "hoogte": "1,5", "afstand_dakvoet": "0,5", "afstand_nok": "0,6", "afstand_zijkanten": "0,7"})

        self.assertIn(": ZIN-NIET", vergunningvrij_toets.sectie(blok))

    def test_a_dormer_that_is_too_close_to_the_ridge_is_not_permit_free(self):
        maten = {"gevel": "achter", "hoogte": "1,5", "afstand_dakvoet": "0,5", "afstand_nok": "0,6", "afstand_zijkanten": "0,7"}
        blok = vergunningvrij_toets.toets(VV_TEKSTEN, "dakkapel", maten)["blokken"][0]

        # "meer dan 0,5 m": precies 0,5 is niet genoeg.
        self.assertEqual("strijdig", vv_uitkomsten(blok)["b.3"])
        self.assertEqual("niet_vergunningvrij", blok["conclusie"])

    def test_a_front_dormer_uses_the_municipal_article_and_needs_welstand_manually(self):
        blok = vergunningvrij_toets.toets(VV_TEKSTEN, "dakkapel", {"gevel": "voor", "hoogte": "1,8"})["blokken"][0]

        self.assertIn("Omgevingsplan art. 22.27 c", blok["naam"])
        self.assertEqual("handmatig", vv_uitkomsten(blok)["c.1"])
        self.assertEqual("strijdig", vv_uitkomsten(blok)["c.3"])

    def test_without_a_known_side_both_sets_are_shown(self):
        blokken = vergunningvrij_toets.toets(VV_TEKSTEN, "dakkapel", {})["blokken"]
        self.assertEqual(2, len(blokken))

    def test_an_ancillary_building_is_checked_on_height_and_the_rest_is_manual(self):
        blok = vergunningvrij_toets.toets(VV_TEKSTEN, "aan_en_uitbouw", {}, hoogte="4,2")["blokken"][0]
        self.assertEqual("voldoet", vv_uitkomsten(blok)["a.4"])
        self.assertEqual("handmatig", vv_uitkomsten(blok)["a.2"])
        blok = vergunningvrij_toets.toets(VV_TEKSTEN, "aan_en_uitbouw", {}, hoogte="6")["blokken"][0]
        self.assertEqual("strijdig", vv_uitkomsten(blok)["a.4"])

    def test_nothing_is_checked_for_other_activities_or_without_the_texts(self):
        self.assertIsNone(vergunningvrij_toets.toets(VV_TEKSTEN, "dakopbouw"))
        self.assertIsNone(vergunningvrij_toets.toets(VV_TEKSTEN, "aan_en_uitbouw", hoofdgebouw=True))
        self.assertIsNone(vergunningvrij_toets.toets({}, "dakkapel", {"gevel": "achter"}))
        self.assertIsNone(vergunningvrij_toets.toets(None, "dakkapel"))
        self.assertEqual("", vergunningvrij_toets.sectie(None))

    def test_the_section_is_added_after_the_legal_advice_without_changing_the_verdict(self):
        from src.services.llm_service import LlmService

        resultaat = vergunningvrij_toets.toets(VV_TEKSTEN, "dakkapel", {"gevel": "achter", "hoogte": "1,5"})
        zonder = LlmService.format_advice({}, "")
        met = LlmService.format_advice({}, "", resultaat)

        self.assertTrue(met.startswith(zonder))
        self.assertIn("**4. Vergunningvrij bouwen**", met)
        self.assertIn("- b.2: **voldoet**", met)


class VergunningvrijTest(unittest.TestCase):
    TEKST = "Voor het bouwen van een bijbehorend bouwwerk en bouwwerken, geen gebouwen zijnde wordt in dit bestemmingsplan aangesloten bij de landelijk geldende regels voor vergunningvrij bouwen."

    def test_an_article_that_points_to_the_national_rules_is_recognised(self):
        self.assertTrue(plan_toets.verwijst_naar_vergunningvrij(self.TEKST))
        self.assertTrue(plan_toets.verwijst_naar_vergunningvrij(self.TEKST.replace(" ", "  ")))
        self.assertFalse(plan_toets.verwijst_naar_vergunningvrij("De bouwhoogte bedraagt ten hoogste 12 m."))
        self.assertFalse(plan_toets.verwijst_naar_vergunningvrij(None))

    def test_the_fixed_judgement_is_manual_and_not_nothing_tested(self):
        from src.services.llm_service import LlmService
        advies = LlmService.format_advice({"12.2.5 Overige bebouwing": plan_toets.vergunningvrij_oordeel()}, "")
        self.assertIn("**handmatig**", advies)
        self.assertIn("vergunningvrij bouwen", advies)
        self.assertNotIn("niets getoetst", advies)


if __name__ == "__main__":
    unittest.main()
