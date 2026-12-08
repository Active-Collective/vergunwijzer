"""Rekent de maatvoeringsleden van een dakkapelregel uit, zonder LLM.

De grenswaarden komen uit de regeltekst van het plan zelf (bijv. artikel 12.2.3 c:
"1.bij een achtergevel ... niet meer bedragen dan 2/3 ...; 7.gemeten vanaf de voet ...
1,75 m; ..."). Wat niet te herkennen of niet opgegeven is, blijft bij het LLM.
"""
import re
from fractions import Fraction

_CLAUSE = re.compile(r"\b([a-z])\.\s*een dakkapel mag worden gebouwd", re.I)
_LID = re.compile(r"(?<![\d,/])(\d{1,2})\.(?=\s*[a-zA-Z])")
_GRENS = re.compile(r"niet (meer|minder) bedragen dan\s+(\d+/\d+|\d+(?:,\d+)?)")


def _getal(waarde):
    if waarde in (None, ""):
        return None
    try:
        return float(str(waarde).replace(",", "."))
    except ValueError:
        return None


def _m(waarde):
    return f"{waarde:g}".replace(".", ",") + " m"


def leden(text):
    """[(label, soort, grens)] voor de herkende dakkapelleden, bijv. ("c.7", "hoogte", 1.75)."""
    clause = _CLAUSE.search(text or "")
    if not clause:
        return []

    letter = clause.group(1).lower()
    rest = text[clause.end():]
    stukken = _LID.split(rest)
    gevonden = []
    for nummer, lid_tekst in zip(stukken[1::2], stukken[2::2], strict=False):
        lid = lid_tekst.lower()
        grens = _GRENS.search(lid)
        if not grens:
            continue
        waarde = grens.group(2)
        if "breedte" in lid and "achtergevel" in lid:
            soort = "breedte_achter"
        elif "breedte" in lid and "voorgevel" in lid:
            soort = "breedte_voor"
        elif "voet van de dakkapel" in lid and "hoogte" in lid:
            soort = "hoogte"
        elif "dakvoet" in lid:
            soort = "dakvoet"
        elif "daknok" in lid:
            soort = "nok"
        elif "zijkanten van de dakkapel" in lid and "dakvlak" in lid:
            soort = "zijkanten"
        else:
            continue
        grenswaarde = Fraction(waarde) if "/" in waarde else _getal(waarde)
        label = f"{letter}.{nummer}"
        # De RP-tekst bevat leden soms twee keer; het eerste exemplaar telt.
        if label not in {bestaand for bestaand, _, _ in gevonden}:
            gevonden.append((label, soort, grenswaarde))

    return gevonden


_GETAL = r"(\d+(?:[.,]\d+)?)\s*(?:meter|m)\b"
_MATEN_UIT_TEKST = {
    "hoogte": rf"hoogte van de dakkapel (?:is|bedraagt)\s*{_GETAL}",
    # "afstand tot de bovenkant van de dakkapel" is de afstand bovenkant dakkapel tot nok (zo gebruiken de behandelaars het).
    "afstand_nok": rf"bovenzijde[^.]*?dak ?nok[^.]*?\b(?:is|bedraagt)\s*{_GETAL}|afstand tot de bovenkant[^.]*?\b(?:is|bedraagt)\s*{_GETAL}",
    "afstand_dakvoet": rf"onderzijde van de dakkapel tot de onderzijde van de dakvoet[^.]*?\b(?:is|bedraagt)\s*{_GETAL}|afstand tot de onderzijde[^.]*?\b(?:is|bedraagt)\s*{_GETAL}",
    "afstand_zijkanten": rf"afstand (?:tot|van) de zijkant(?:en)?[^.]*?\b(?:is|bedraagt)\s*{_GETAL}|zijkant(?:en)?\s+(?:een\s+)?afstand van\s*{_GETAL}",
}


def maten_uit_tekst(tekst):
    """Dakkapelmaten uit vrije tekst ("De afstand tot de zijkant is 0,8 meter"), voor als de
    behandelaar de maatvelden leeg liet. Alleen zinnen die we ondubbelzinnig herkennen; een
    percentage van het dakvlak telt als breedte. Zonder het woord dakkapel: niets."""
    tekst = tekst or ""
    if "dakkapel" not in tekst.lower():
        return {}
    maten = {veld: next(g for g in m.groups() if g) for veld, patroon in _MATEN_UIT_TEKST.items() if (m := re.search(patroon, tekst, re.I))}
    voor = re.search(r"\bvoor(?:kant|zijde|gevel|dakvlak)", tekst, re.I)
    achter = re.search(r"\bachter(?:kant|zijde|gevel|dakvlak)", tekst, re.I)
    if bool(voor) != bool(achter):
        maten["gevel"] = "voor" if voor else "achter"
    percentage = re.search(r"(\d+(?:[.,]\d+)?)\s*% van (?:het|de) (?:voor|achter)?dakvlak", tekst, re.I)
    if percentage and "gevel" in maten:
        maten["breedte"], maten["dakvlakbreedte"] = percentage.group(1), "100"
    return maten


def maten_samenvoegen(ingevuld, extra_informatie):
    """Ingevulde maatvelden gaan voor; wat leeg is, vult de tekst van "Extra informatie" aan."""
    maten = {**maten_uit_tekst(extra_informatie), **{k: v for k, v in (ingevuld or {}).items() if v not in (None, "")}}
    return maten


def is_dakkapel(vergunningvrij, aanvraag_tekst):
    """Gaat de aanvraag over een dakkapel? De opgegeven activiteit wint; zonder activiteit telt de tekst."""
    activiteit = (vergunningvrij or {}).get("activity") if isinstance(vergunningvrij, dict) else None
    if activiteit:
        return activiteit == "dakkapel"
    return "dakkapel" in (aanvraag_tekst or "").lower()


def evaluate(text, maten, dakkapel=False):
    """Uitkomst per herkend dakkapellid zodra er dakkapelmaten zijn: berekend als de maat
    is opgegeven, anders handmatig (het model mag een ontbrekende maat niet invullen).
    Bij een dakkapel zonder enige maat (dakkapel=True) staan alle maatvoeringsleden op handmatig,
    zodat het model ze niet op een ongecontroleerde bewering van de aanvrager beoordeelt."""
    if not maten and not dakkapel:
        return []
    maten = maten or {}

    gevel = maten.get("gevel")
    resultaten = []
    for label, soort, grens in leden(text):
        resultaat = None
        ontbreekt = ("handmatig", None, "Niet opgegeven bij de dakkapelmaten; controleer op tekening.")
        if soort in ("breedte_voor", "breedte_achter"):
            if gevel not in ("voor", "achter"):
                resultaat = ontbreekt
            elif soort != f"breedte_{gevel}":
                resultaat = ("niet_van_toepassing", None, "Geldt voor een andere gevel dan opgegeven.")
            else:
                breedte, dakvlak = _getal(maten.get("breedte")), _getal(maten.get("dakvlakbreedte"))
                if not breedte or not dakvlak:
                    resultaat = ontbreekt
            if resultaat is None:
                maximum = float(grens) * dakvlak
                waarde = f"{_m(breedte)} van {_m(dakvlak)} dakvlak"
                uitkomst = "voldoet" if round(breedte, 3) <= round(maximum, 3) else "strijdig"
                resultaat = (uitkomst, waarde, f"Maximaal {grens} van {_m(dakvlak)} = {_m(round(maximum, 2))}; opgegeven {_m(breedte)}.")
        else:
            veld = {"hoogte": "hoogte", "dakvoet": "afstand_dakvoet", "nok": "afstand_nok", "zijkanten": "afstand_zijkanten"}[soort]
            waarde = _getal(maten.get(veld))
            # Bekend welk veld bij dit lid hoort: niet ingevuld = handmatig, ook als het model
            # elders in de aanvraag een getal vindt (bijv. een afstand als hoogte).
            if waarde is None:
                resultaat = ontbreekt
            elif soort == "hoogte":
                uitkomst = "voldoet" if round(waarde, 3) <= round(grens, 3) else "strijdig"
                toelichting = f"Maximaal {_m(grens)}; opgegeven {_m(waarde)}."
            else:
                uitkomst = "voldoet" if round(waarde, 3) >= round(grens, 3) else "strijdig"
                toelichting = f"Minimaal {_m(grens)}; opgegeven {_m(waarde)}."
            if resultaat is None:
                resultaat = (uitkomst, _m(waarde), toelichting)

        uitkomst, aanvraagwaarde, toelichting = resultaat
        resultaten.append({
            "onderdeel": label,
            "uitkomst": uitkomst,
            "aanvraagwaarde": aanvraagwaarde,
            "toelichting": toelichting + (" (berekend)" if uitkomst in ("voldoet", "strijdig") else ""),
            "bron": "berekend",
        })

    return resultaten


def merge(parsed, berekend):
    """Berekende uitkomsten vervangen die van het LLM voor hetzelfde lid."""
    if not berekend:
        return parsed

    sleutel = lambda label: re.sub(r"\s+", "", str(label or "")).lower()
    berekende_labels = {sleutel(o["onderdeel"]) for o in berekend}
    overige = [
        o for o in (parsed or {}).get("onderdelen") or []
        if sleutel(o.get("onderdeel")) not in berekende_labels
    ]

    natuurlijk = lambda o: [int(d) if d.isdigit() else d for d in re.split(r"(\d+)", sleutel(o.get("onderdeel")))]

    return {
        **(parsed or {}),
        "relevant": True,
        "toelichting": (parsed or {}).get("toelichting", ""),
        "onderdelen": sorted(overige + berekend, key=natuurlijk),
    }
