import json
import logging
import os
import re

from src import app_config
from src.config import LLM_MODEL
from src.services import dakkapel_toets, plan_toets, vergunningvrij_toets
from src.services.mq_service import MqService

logger = logging.getLogger(__name__)


class AdviceCancelled(Exception):
    """De adviesopdracht is verlopen of ingetrokken; de rest van de artikelen wordt niet meer beoordeeld."""


def standaard_model():
    """Terugval voor een aanroep zonder model; Laravel stuurt het model normaal altijd mee."""
    return LLM_MODEL


def llm_parameters():
    """num_ctx, num_predict en think uit de instellingen (llm.parameters); de ADVICE_*-env alleen als die ontbreekt."""
    try:
        return app_config.get_json("llm.parameters")
    except KeyError:
        return {
            "num_ctx": int(os.getenv("ADVICE_NUM_CTX", "12288")),
            "num_predict": int(os.getenv("ADVICE_NUM_PREDICT", "3072")),
            "think": os.getenv("ADVICE_RULE_THINK", "0") == "1",
        }


class LlmService:

    def __init__(self):
        self.mq_service = MqService()

    def generate(self, content, model=None, think=None, format=None, num_ctx=None, timeout=900, num_predict=None):
        template = """
        {content}
        """
        logger.debug("Formatting LLM prompt")
        template = template.format(content=content)
        logger.debug("Sending prompt to message queue")
        response = self.mq_service.ask(
            template,
            llm_model=model or standaard_model(),
            think=think,
            format=format,
            num_ctx=num_ctx,
            timeout=timeout,
            num_predict=num_predict,
        )
        logger.debug("Received LLM response")
        return response


    UITKOMSTEN = ("voldoet", "strijdig", "handmatig", "niet_van_toepassing")

    def generate_advice(self, relevant_rules, application_details, original_application_details, model, extra_information="", construction_designation="", measurements=None, plan_artikelen=None, vergunningvrij=None, afbreken=None):
        """Toetst elk artikel per onderdeel (lid) met drie mogelijke uitkomsten en
        bepaalt het eindoordeel in code uit die uitkomsten, in plaats van een tweede
        LLM-ronde die alle regels opnieuw beoordeelt."""
        if isinstance(relevant_rules, str):
            relevant_rules = json.loads(relevant_rules)
        elif not isinstance(relevant_rules, dict):
            raise ValueError(f"Expected relevant_rules to be a JSON string or object, got {type(relevant_rules)}")

        rule_schema = {
            "type": "object",
            "properties": {
                "relevant": {"type": "boolean"},
                "toelichting": {"type": "string"},
                "onderdelen": {
                    "type": "array",
                    "items": {
                        "type": "object",
                        "properties": {
                            "onderdeel": {"type": "string"},
                            "uitkomst": {"type": "string", "enum": list(self.UITKOMSTEN)},
                            "aanvraagwaarde": {"type": ["string", "null"]},
                            "vergelijking": {"type": "string", "enum": ["maximum", "minimum", "geen"]},
                            "grenswaarde_getal": {"type": ["number", "null"]},
                            "aanvraagwaarde_getal": {"type": ["number", "null"]},
                            "toelichting": {"type": "string"},
                        },
                        "required": ["onderdeel", "uitkomst", "aanvraagwaarde", "vergelijking", "grenswaarde_getal", "aanvraagwaarde_getal", "toelichting"],
                    },
                },
            },
            "required": ["relevant", "toelichting", "onderdelen"],
        }

        aanvraag_tekst = " ".join(
            str(part) for part in (application_details, original_application_details, extra_information) if part
        )
        judged = {}
        for key, rule in relevant_rules.items():
            # De opdracht is verlopen of ingetrokken (de client heeft al een fout gekregen): de rest hoeft niet meer,
            # anders blijft de GPU bezig voor een advies dat niemand meer ophaalt.
            if afbreken is not None and afbreken():
                raise AdviceCancelled("Advies afgebroken: de opdracht is verlopen of ingetrokken")
            logger.info("Evaluating advice rule %s", key)
            prompt = self.rule_prompt(
                key,
                self.rule_text(rule),
                application_details,
                original_application_details,
                extra_information,
                construction_designation,
                self.plan_context(plan_artikelen, self.rule_text(rule), aanvraag_tekst),
            )
            parsed = None
            # Zonder eigen maten (verwijst naar vergunningvrij bouwen): geen modelaanroep nodig, vast oordeel.
            if plan_toets.verwijst_naar_vergunningvrij(self.rule_text(rule)):
                judged[key] = plan_toets.vergunningvrij_oordeel()
                continue
            for attempt in range(3):
                try:
                    parsed = json.loads(self.generate(
                        prompt,
                        model,
                        think=llm_parameters()["think"],
                        format=rule_schema,
                        # De prompt per artikel is ±2-4k tokens; de worker weigert een prompt die niet in num_ctx past.
                        num_ctx=llm_parameters()["num_ctx"],
                        # JSON-oordeel: begrensd, zodat een generatie in een lus de GPU niet bezet houdt.
                        num_predict=llm_parameters()["num_predict"],
                    ))
                    break
                except (TimeoutError, ValueError, TypeError) as e:
                    logger.warning("LLM error for rule %s on attempt %s: %s", key, attempt + 1, e)
                    # Opnieuw proberen verandert hier niets: model ontbreekt of de prompt past niet in de context.
                    if getattr(e, "code", None) in ("model_not_found", "prompt_too_long"):
                        break
            if parsed is not None:
                try:
                    parsed = self.schoon_onderdeellabels(parsed)
                    parsed = self.compare_in_code(parsed, self.rule_text(rule), aanvraag_tekst)
                    # Adresgebonden onderdelen en het aantal woningen (uit het aanvraagformulier) in code.
                    parsed = plan_toets.toepassen(parsed, self.rule_text(rule), aanvraag_tekst, construction_designation)
                    # Opgegeven dakkapelmaten worden in code getoetst; die uitkomst wint van het LLM.
                    berekend = dakkapel_toets.evaluate(
                        self.rule_text(rule),
                        dakkapel_toets.maten_samenvoegen(measurements, extra_information),
                        dakkapel_toets.is_dakkapel(vergunningvrij, aanvraag_tekst),
                    )
                    if berekend:
                        parsed = dakkapel_toets.merge(parsed, berekend)
                except Exception:
                    # Een fout in de code-oordelen mag het advies niet laten mislukken, maar het modeloordeel
                    # blijft dan ongecontroleerd: alles van dit artikel gaat naar handmatig.
                    logger.exception("Code-oordelen voor rule %s mislukt; onderdelen op handmatig gezet", key)
                    parsed = self.alles_handmatig(parsed)
            if parsed is None:
                logger.warning("Skipping rule %s after 3 failed attempts", key)
                judged[key] = None
                continue
            logger.info(
                "Advice rule %s evaluated: relevant=%s onderdelen=%s",
                key,
                parsed.get("relevant"),
                [(o.get("onderdeel"), o.get("uitkomst"), o.get("aanvraagwaarde")) for o in parsed.get("onderdelen", [])],
            )
            judged[key] = parsed

        try:
            vergunningvrij_sectie = self.vergunningvrij_resultaat(vergunningvrij, measurements, extra_information)
        except Exception:
            # Niet-essentieel onderdeel: zonder deze sectie blijft het advies compleet.
            logger.exception("Vergunningvrij-toets mislukt; sectie weggelaten")
            vergunningvrij_sectie = None

        return self.format_advice(judged, aanvraag_tekst, vergunningvrij_sectie)

    @staticmethod
    def alles_handmatig(parsed):
        for onderdeel in (parsed or {}).get("onderdelen") or []:
            onderdeel["uitkomst"] = "handmatig"
            onderdeel["toelichting"] = "Automatische controle mislukt; controleer op tekening."
        return parsed

    @staticmethod
    def vergunningvrij_resultaat(vergunningvrij, measurements, extra_information):
        """Toets aan de vergunningvrije categorieën (Omgevingsplan art. 22.27, Bbl art. 2.29). vergunningvrij:
        {teksten: {bbl, omgevingsplan}, activity, hoofdgebouw, hoogte} uit de frontend."""
        if not isinstance(vergunningvrij, dict):
            return None
        return vergunningvrij_toets.toets(
            vergunningvrij.get("teksten"),
            vergunningvrij.get("activity"),
            dakkapel_toets.maten_samenvoegen(measurements, extra_information),
            vergunningvrij.get("hoogte"),
            bool(vergunningvrij.get("hoofdgebouw")),
        )

    @staticmethod
    def schoon_onderdeellabels(parsed):
        """Het model noemt een onderdeel soms "13.2.2 b" in plaats van "b". Met het artikelnummer ervoor passen de
        labels niet op die van de code (dubbele regels) en staat het nummer twee keer in het advies."""
        for onderdeel in (parsed or {}).get("onderdelen") or []:
            if isinstance(onderdeel, dict) and isinstance(onderdeel.get("onderdeel"), str):
                onderdeel["onderdeel"] = re.sub(r"^\s*\d+(?:\.\d+)+\s*", "", onderdeel["onderdeel"]).strip()
        return parsed

    # Woorden vlak voor een getal in de regeltekst die een maximum of een minimum aangeven.
    _MINIMUM = re.compile(r"niet minder|minimaal|minimum|ten minste|tenminste|ten minste|ten minst", re.I)
    _MAXIMUM = re.compile(r"niet meer|maximaal|maximum|ten hoogste|hoogstens|niet hoger|niet groter|niet langer|niet breder", re.I)
    _LID_GRENS = re.compile(r"[;:]|\.\s|(?<![\d,])\d{1,2}\.(?=[a-zA-Z])")
    # Bij een verhouding vanaf 100x (of tot 0,01x) horen grens en waarde vrijwel zeker niet bij dezelfde eenheid.
    EENHEID_VERHOUDING = 100

    @classmethod
    def richting_in_regel(cls, rule_text, grens):
        """"maximum" of "minimum" volgens de regeltekst rond dit getal, of None als dat niet eenduidig is."""
        tekst = str(rule_text or "")
        gevonden = set()
        for m in re.finditer(r"\d+(?:[.,]\d+)?", tekst):
            if float(m.group().replace(",", ".")) != float(grens):
                continue
            # Alleen het stuk binnen hetzelfde lid: een cue uit een eerder lid hoort niet bij dit getal.
            voor = cls._LID_GRENS.split(tekst[max(0, m.start() - 120):m.start()])[-1]
            min_pos = max((x.end() for x in cls._MINIMUM.finditer(voor)), default=-1)
            max_pos = max((x.end() for x in cls._MAXIMUM.finditer(voor)), default=-1)
            if min_pos != max_pos:
                gevonden.add("minimum" if min_pos > max_pos else "maximum")
        return gevonden.pop() if len(gevonden) == 1 else None

    @classmethod
    def compare_in_code(cls, parsed, rule_text, aanvraag_tekst):
        """Het model haalt grens- en aanvraagwaarde uit de tekst; voldoet/strijdig wordt
        hier berekend, zodat het model zichzelf niet kan tegenspreken. Beide getallen
        moeten in de bron staan (grens in de regel, aanvraagwaarde in de aanvraag).
        Handmatig blijft het bij: een getal dat niet in de bron staat, een ongeldig getal (bijv. een boolean),
        grens en waarde in verschillende eenheden (verhouding 100x of meer) en een richting die de regeltekst
        tegenspreekt."""
        def norm(getal):
            return str(float(getal))

        for onderdeel in parsed.get("onderdelen") or []:
            vergelijking = onderdeel.get("vergelijking")
            grens, waarde = onderdeel.get("grenswaarde_getal"), onderdeel.get("aanvraagwaarde_getal")
            if vergelijking not in ("maximum", "minimum"):
                continue
            if isinstance(grens, bool) or isinstance(waarde, bool):
                onderdeel["uitkomst"] = "handmatig"
                continue
            if not isinstance(grens, (int, float)) or not isinstance(waarde, (int, float)):
                continue
            if norm(grens) not in cls.numbers(rule_text) or norm(waarde) not in cls.numbers(aanvraag_tekst):
                onderdeel["uitkomst"] = "handmatig"
                continue
            if grens and waarde:
                verhouding = abs(waarde / grens)
                if verhouding >= cls.EENHEID_VERHOUDING or verhouding <= 1 / cls.EENHEID_VERHOUDING:
                    onderdeel["uitkomst"] = "handmatig"
                    onderdeel["toelichting"] = (
                        f"Grens {grens:g} en aanvraag {waarde:g} lijken in verschillende eenheden te staan; controleer op tekening."
                    )
                    continue
            richting = cls.richting_in_regel(rule_text, grens)
            if richting and richting != vergelijking:
                onderdeel["uitkomst"] = "handmatig"
                onderdeel["toelichting"] = f"De regeltekst noemt {grens:g} als {richting}; controleer op tekening."
                continue
            voldoet = waarde <= grens if vergelijking == "maximum" else waarde >= grens
            onderdeel["uitkomst"] = "voldoet" if voldoet else "strijdig"
            onderdeel["aanvraagwaarde"] = f"{waarde:g}".replace(".", ",")
            teken = ("≤" if voldoet else ">") if vergelijking == "maximum" else ("≥" if voldoet else "<")
            komma = lambda getal: f"{getal:g}".replace(".", ",")
            # De toelichting van het model kan het oordeel tegenspreken; vervang die door de berekening.
            onderdeel["toelichting"] = (
                f"{vergelijking.capitalize()} {komma(grens)}; aanvraag {komma(waarde)} "
                f"({komma(waarde)} {teken} {komma(grens)}). (vergeleken)"
            )
            onderdeel["bron"] = "vergeleken"

        return parsed

    @staticmethod
    def numbers(text):
        return {
            str(float(n.replace(",", ".")))
            for n in re.findall(r"\d+(?:[.,]\d+)?", str(text or ""))
        }

    def propose_articles(self, artikelen, application_details, original_application_details, extra_information, model, standaard=None):
        """Voorselectie van de te toetsen artikelen, met per artikel een korte reden.
        Werkt op de aanvraag zelf (omschrijving en toelichting); formuliervelden zijn optioneel.
        artikelen: [{"sleutel", "titel", "tekst"}]. Geeft {sleutel: {"voorstel", "reden"}}."""
        sleutels = [a["sleutel"] for a in artikelen]
        # Eén verplicht veld per artikel: met een lijst sloeg het model artikelen over.
        schema = {
            "type": "object",
            "properties": {
                sleutel: {
                    "type": "object",
                    "properties": {"voorstel": {"type": "boolean"}, "reden": {"type": "string"}},
                    "required": ["voorstel", "reden"],
                }
                for sleutel in sleutels
            },
            "required": sleutels,
        }
        lijst = "\n\n".join(
            f"[{a['sleutel']}] {a['titel']}\n{self.artikel_samenvatting(a.get('tekst'))}" for a in artikelen
        )
        standaard_titels = [a["titel"] for a in artikelen if a["sleutel"] in (standaard or [])]
        standaard_regel = (
            app_config.prompt("artikelvoorstel.standaard", titels=", ".join(standaard_titels)) if standaard_titels else ""
        )
        prompt = app_config.prompt(
            "artikelvoorstel",
            standaard_regel=standaard_regel,
            original_application_details=original_application_details,
            application_details=application_details,
            extra_information=extra_information,
            lijst=lijst,
        )
        antwoord = json.loads(self.generate(
            prompt,
            model,
            think=False,
            format=schema,
            num_ctx=llm_parameters()["num_ctx"],
            num_predict=llm_parameters()["num_predict"],
        ))

        voorstel = {
            sleutel: {"voorstel": bool(item.get("voorstel")), "reden": str(item.get("reden", "")).strip()}
            for sleutel, item in antwoord.items()
            if sleutel in sleutels and isinstance(item, dict)
        }
        voorstel = self.aanvullen(voorstel, artikelen, " ".join(str(x) for x in (application_details, original_application_details, extra_information) if x))
        return self.zonder_kopartikelen(voorstel, artikelen)

    @staticmethod
    def aanvullen(voorstel, artikelen, aanvraag_tekst):
        """Vangnet voor twee vaste fouten van het model: een dakkapel zonder het artikel met de dakkapelregels,
        en een uitbreiding van de woning zonder het artikel over hoofdgebouwen."""
        tekst = str(aanvraag_tekst or "").lower()
        gekozen = [a for a in artikelen if voorstel.get(a["sleutel"], {}).get("voorstel")]

        def toevoegen(kandidaten, reden):
            for a in kandidaten:
                if a["sleutel"] in voorstel:
                    voorstel[a["sleutel"]] = {"voorstel": True, "reden": reden}

        dakkapelregel = lambda a: re.search(r"dakkapel mag worden gebouwd", str(a.get("tekst")), re.I)
        if "dakkapel" in tekst and not any(dakkapelregel(a) for a in gekozen):
            toevoegen([a for a in artikelen if dakkapelregel(a)], "De aanvraag betreft een dakkapel; alleen dit artikel bevat de dakkapelregels.")

        uitbreiding = re.search(r"uitbouw|aanbouw|dakopbouw|optopping|verdieping", tekst) and not re.search(r"bijgebouw|schuur|garage|berging|carport|overkapping", tekst)
        woningartikel = lambda a: re.search(r"hoofdgebouwen|overige bebouwing|bijbehorend|bijgebouw", str(a.get("titel")), re.I)
        if uitbreiding and not any(woningartikel(a) for a in gekozen):
            toevoegen([a for a in artikelen if re.search(r"hoofdgebouwen", str(a.get("titel")), re.I)],
                      "Een uitbreiding van de woning valt onder het artikel over hoofdgebouwen.")
        return voorstel

    @staticmethod
    def artikel_samenvatting(tekst):
        """Begin van het artikel plus het begin van elk letteronderdeel (a., b., ...): zo ziet het model
        ook dat bijv. 12.2.3 over dakkapel, balkon en dakterras gaat, zonder de hele tekst."""
        tekst = re.sub(r"\s+", " ", str(tekst or ""))
        delen = re.split(r"(?:^|(?<=[\s;:]))([a-k])\.(?=\s*\S)", tekst)
        if len(delen) < 4:
            return tekst[:400]
        onderdelen = [f"{letter}. {deel.strip()[:60]}…" for letter, deel in zip(delen[1::2], delen[2::2], strict=False)]
        # ponytail: eerste voorkomen per letter; RP-teksten herhalen leden soms
        uniek = list(dict.fromkeys(onderdelen))
        return delen[0].strip()[:200] + "\n" + "\n".join(uniek[:12])

    @staticmethod
    def zonder_kopartikelen(voorstel, artikelen):
        """Een gekozen "4.2 Bouwregels" naast een gekozen "4.2.1 ..." valt af: het onderdeel is specifieker."""
        # Titels kunnen een bestemming als voorvoegsel hebben: "Bedrijf - Haven · 4.2 Bouwregels".
        nummer = lambda titel: (re.search(r"(?:^|·)\s*(\d+(?:\.\d+)*)\s", titel or "") or [None, None])[1]
        nummers = {a["sleutel"]: nummer(a.get("titel")) for a in artikelen}
        gekozen = [nummers[s] for s, v in voorstel.items() if v["voorstel"] and nummers.get(s)]
        for sleutel, v in voorstel.items():
            eigen = nummers.get(sleutel)
            if v["voorstel"] and eigen and any(n.startswith(eigen + ".") for n in gekozen):
                voorstel[sleutel] = {"voorstel": False, "reden": "Bovenliggend artikel; de gekozen onderdelen ervan worden getoetst."}
        return voorstel

    @staticmethod
    def rule_text(rule):
        if isinstance(rule, dict):
            if rule.get("rule_text"):
                return rule["rule_text"]
            if isinstance(rule.get("regels"), list):
                return "\n".join(rule["regels"])
            return rule.get("regels", rule)

        return rule

    @staticmethod
    def plan_context(plan_artikelen, rule_text="", aanvraag_tekst="", max_begrippen=10):
        """Artikel 2 (wijze van meten) van het plan volledig, plus de begrippen uit artikel 1 die in het artikel of
        de aanvraag voorkomen. plan_artikelen: {plan_id: {"naam", "begrippen": {term: tekst}, "wijze_van_meten": {kop: tekst}}}."""
        if not isinstance(plan_artikelen, dict):
            return ""
        tekst = f"{rule_text} {aanvraag_tekst}".lower()
        blokken = []
        for plan in plan_artikelen.values():
            if not isinstance(plan, dict):
                continue
            regels = [f"- {kop}: {uitleg}" for kop, uitleg in (plan.get("wijze_van_meten") or {}).items()]
            begrippen = [
                f"- {term}: {uitleg[:350]}"
                for term, uitleg in (plan.get("begrippen") or {}).items()
                if len(term) >= 4 and re.search(rf"(?<!\w){re.escape(term.lower())}(?!\w)", tekst)
            ][:max_begrippen]
            if not regels and not begrippen:
                continue
            blok = [f"Plan {plan.get('naam', '')}".strip()]
            if regels:
                blok += ["Wijze van meten:", *regels]
            if begrippen:
                blok += ["Begrippen:", *begrippen]
            blokken.append("\n".join(blok))
        return "\n\n".join(blokken)

    @staticmethod
    def rule_prompt(key, text, application_details, original_application_details, extra_information, construction_designation, plan_context=""):
        plan_blok = app_config.prompt("toets.plan", plan_context=plan_context) if plan_context else ""
        return app_config.prompt(
            "toets",
            key=key,
            text=text,
            plan_blok=plan_blok,
            original_application_details=original_application_details,
            application_details=application_details,
            construction_designation=construction_designation,
            extra_information=extra_information,
        )

    @classmethod
    def format_advice(cls, judged, aanvraag_tekst="", vergunningvrij=None):
        """Bouwt het advies in code: strijdig wint, anders handmatig, anders voldoet."""
        # Een artikel waarvan alle onderdelen niet van toepassing zijn, telt niet als toepasselijk.
        relevant = {
            key: result
            for key, result in judged.items()
            if result
            and result.get("relevant")
            and (
                not result.get("onderdelen")
                or any(o.get("uitkomst") != "niet_van_toepassing" for o in result["onderdelen"])
            )
        }
        failed = [key for key, result in judged.items() if result is None]

        lines = []
        uitkomsten = []
        handmatig = []
        for key, result in relevant.items():
            onderdelen = result.get("onderdelen") or []
            # Een onderdeel als geheel ("c") naast zijn leden ("c.2", "c.7") is dubbel en
            # leidt tot verkeerde koppelingen; de leden zijn leidend.
            labels = [re.sub(r"\s+", "", str(o.get("onderdeel") or "")).lower() for o in onderdelen]
            # Een oordeel dat de code zelf gaf (bron "aanvraag", bijv. het bouwvlak) blijft staan.
            onderdelen = [
                o for o, label in zip(onderdelen, labels, strict=False)
                if not label or o.get("bron") == "aanvraag" or not any(ander.startswith(label + ".") for ander in labels)
            ]
            if not onderdelen:
                # Toepasselijk artikel zonder onderdelen: niet als akkoord tellen.
                onderdelen = [{"onderdeel": "", "uitkomst": "handmatig", "toelichting": result.get("toelichting", "")}]
            for onderdeel in onderdelen:
                uitkomst = onderdeel.get("uitkomst")
                if uitkomst == "niet_van_toepassing":
                    continue
                if uitkomst not in cls.UITKOMSTEN:
                    uitkomst = "handmatig"
                # Een oordeel zonder concrete aanvraagwaarde is een gok; dat bepaalt nooit het advies.
                # Een oordeel telt alleen als elk getal uit de aanvraagwaarde ook in de aanvraag
                # staat; anders is het een gok of een overgenomen grenswaarde.
                # ponytail: alleen maatvoering is zo te bewijzen; vorm-eisen (dicht, plat dak) blijven handmatig
                waarde = cls.numbers(onderdeel.get("aanvraagwaarde"))
                if (
                    onderdeel.get("bron") not in ("berekend", "vergeleken", "aanvraag")
                    and uitkomst in ("voldoet", "strijdig")
                    and (not waarde or not waarde <= cls.numbers(aanvraag_tekst))
                ):
                    uitkomst = "handmatig"
                label = f"{key} {str(onderdeel.get('onderdeel') or '').strip().rstrip('.')}".strip()
                uitkomsten.append(uitkomst)
                if uitkomst == "handmatig":
                    handmatig.append(label)
                lines.append(f"- {label}: **{uitkomst}**. {onderdeel.get('toelichting', '').strip()}")

        for key in failed:
            uitkomsten.append("handmatig")
            handmatig.append(key)
            lines.append(f"- {key}: **handmatig**. Dit artikel kon niet automatisch worden beoordeeld.")

        toepasselijk = ", ".join(relevant) or "Geen van de meegegeven artikelen is als toepasselijk beoordeeld."
        beoordeling = "\n".join(lines) or "Er zijn geen onderdelen beoordeeld."

        if "strijdig" in uitkomsten:
            advies = "ga in overleg met stedenbouw en ruimtelijke ordening om te kijken of afwijken van de planregels mogelijk is."
        elif handmatig:
            advies = f"de aanvraag is niet in strijd met de getoetste onderdelen, maar moet handmatig worden getoetst op: {', '.join(handmatig)}."
        elif not relevant:
            advies = ("er is niets getoetst: geen van de gekozen artikelen past bij deze aanvraag. "
                      "Controleer de artikelselectie en kies het artikel dat bij dit bouwwerk hoort.")
        else:
            advies = "de aanvraag is in overeenstemming met de geldende regelgeving."

        return (
            f"**1. Toepasselijke regelgeving**\n{toepasselijk}\n\n"
            f"**2. Beoordeling**\n{beoordeling}\n\n"
            f"**3. Juridisch advies**\n{advies}"
            + (f"\n\n{vergunningvrij_toets.sectie(vergunningvrij)}" if vergunningvrij_toets.sectie(vergunningvrij) else "")
        )
