"""Toetst of een bouwwerk vergunningvrij kan worden gebouwd, zonder LLM.

De eisen komen uit de regeltekst zelf: het artikel "Uitzonderingen op vergunningplicht" uit
het omgevingsplan (bijbehorend bouwwerk, dakkapel in het voordakvlak) en artikel 2.29
van het Besluit bouwwerken leefomgeving (dakkapel in het achterdakvlak). Wat niet uit de aanvraag te
bepalen is (op de grond staand, achtererfgebied, welstand) blijft handmatig. Het oordeel staat naast de
toets aan het bestemmingsplan en verandert het eindoordeel daarvan niet: ook bij vergunningvrij bouwen
blijft het omgevingsplan van toepassing.
"""
import re

from src import app_config
from src.services import plan_toets

# Welk onderdeel (a., b., ...) van het artikel bij welke categorie hoort: het begin van de onderdeeltekst.
_CATEGORIEEN = {
    "dakkapel_achter": ("bbl", "Bbl art. 2.29", re.compile(r"^een dakkapel in het achterdakvlak", re.I), "Dakkapel in het achterdakvlak"),
    "dakkapel_voor": ("omgevingsplan", "Omgevingsplan art. 22.27", re.compile(r"^een dakkapel in het voordakvlak", re.I), "Dakkapel in het voordakvlak of een naar openbaar gebied gericht zijdakvlak"),
    "bijbehorend": ("omgevingsplan", "Omgevingsplan art. 22.27", re.compile(r"^een bijbehorend bouwwerk", re.I), "Bijbehorend bouwwerk (aanbouw, uitbouw of bijgebouw)"),
}
_EIS = re.compile(r"(?:^|(?<=[\s;:]))(\d{1,2})(?:°)?\.\s+(?=\S)")
_GETAL = r"(\d+(?:,\d+)?)"


def _getal(waarde):
    try:
        return float(str(waarde).replace(",", "."))
    except (TypeError, ValueError):
        return None


def _m(waarde):
    return f"{waarde:g}".replace(".", ",") + " m"


def eisen(onderdeel_tekst):
    """[(nummer, tekst)] van "…als wordt voldaan aan de volgende eisen: 1°. …; 2. …"; alleen een oplopende reeks vanaf 1."""
    _, _, na = (onderdeel_tekst or "").partition("volgende eisen")
    posities, volgende = [], 1
    for m in _EIS.finditer(na):
        if int(m.group(1)) == volgende:
            posities.append((volgende, m.start(), m.end()))
            volgende += 1
    resultaat = []
    for i, (nummer, _, einde) in enumerate(posities):
        stop = posities[i + 1][1] if i + 1 < len(posities) else len(na)
        tekst = re.sub(r"[;\s]+en$", "", na[einde:stop].strip(" ;."))
        resultaat.append((nummer, re.sub(r"^en\s+", "", tekst)))
    return resultaat


def _toets_eis(tekst, maten, hoogte):
    """(uitkomst, toelichting) voor één eis."""
    t = tekst.lower()
    if "welstand" in t:
        return ("handmatig", "Controleer of het gebied of bouwwerk is aangewezen als zonder redelijke eisen van welstand.")
    if "plat dak" in t:
        return ("handmatig", "Controleer op tekening of de dakkapel een plat dak heeft.")
    if m := re.search(rf"onderzijde meer dan {_GETAL} m en minder dan {_GETAL} m boven de dakvoet", t):
        onder, boven = _getal(m.group(1)), _getal(m.group(2))
        waarde = _getal(maten.get("afstand_dakvoet"))
        if waarde is None:
            return ("handmatig", f"Afstand onderzijde tot dakvoet niet opgegeven (meer dan {_m(onder)} en minder dan {_m(boven)}).")
        ok = onder < waarde < boven
        return ("voldoet" if ok else "strijdig", f"Meer dan {_m(onder)} en minder dan {_m(boven)} boven de dakvoet; opgegeven {_m(waarde)}.")
    if m := re.search(rf"bovenzijde meer dan {_GETAL} m onder de daknok", t):
        grens, waarde = _getal(m.group(1)), _getal(maten.get("afstand_nok"))
        if waarde is None:
            return ("handmatig", f"Afstand bovenzijde tot daknok niet opgegeven (meer dan {_m(grens)}).")
        return ("voldoet" if waarde > grens else "strijdig", f"Meer dan {_m(grens)} onder de daknok; opgegeven {_m(waarde)}.")
    if m := re.search(rf"zijkanten meer dan {_GETAL} m van de zijkanten van het dakvlak", t):
        grens, waarde = _getal(m.group(1)), _getal(maten.get("afstand_zijkanten"))
        if waarde is None:
            return ("handmatig", f"Afstand zijkanten niet opgegeven (meer dan {_m(grens)}).")
        return ("voldoet" if waarde > grens else "strijdig", f"Meer dan {_m(grens)} van de zijkanten van het dakvlak; opgegeven {_m(waarde)}.")
    if m := re.search(rf"niet hoger dan {_GETAL} m", t):
        grens = _getal(m.group(1))
        waarde = _getal(maten.get("hoogte")) if "voet van de dakkapel" in t else hoogte
        if waarde is None:
            return ("handmatig", f"Hoogte niet opgegeven (ten hoogste {_m(grens)}).")
        return ("voldoet" if waarde <= grens else "strijdig", f"Ten hoogste {_m(grens)}; opgegeven {_m(waarde)}.")
    return ("handmatig", "Controleer op tekening: " + tekst[:160].rstrip() + ("…" if len(tekst) > 160 else ""))


def _blok(categorie, teksten, maten, hoogte):
    bron, artikel, begin, naam = _CATEGORIEEN[categorie]
    onderdelen = plan_toets.onderdelen(teksten.get(bron))
    letter = next((l for l, deel in onderdelen.items() if begin.match(deel)), None)
    if not letter:
        return None
    resultaat = []
    for nummer, tekst in eisen(onderdelen[letter]):
        uitkomst, toelichting = _toets_eis(tekst, maten, hoogte)
        resultaat.append({"onderdeel": f"{letter}.{nummer}", "uitkomst": uitkomst, "toelichting": toelichting + (" (berekend)" if uitkomst != "handmatig" else "")})
    if not resultaat:
        return None
    uitkomsten = {o["uitkomst"] for o in resultaat}
    conclusie = (
        "niet_vergunningvrij" if "strijdig" in uitkomsten
        else "controleer" if "handmatig" in uitkomsten
        else "vergunningvrij"
    )
    return {"naam": f"{naam} ({artikel} {letter})", "onderdelen": resultaat, "conclusie": conclusie}


def toets(teksten, activity, maten=None, hoogte=None, hoofdgebouw=False):
    """{"blokken": [...]} of None als er voor deze activiteit niets te toetsen is.

    teksten: {"bbl": tekst van art. 2.29, "omgevingsplan": tekst van art. 22.27}."""
    if not isinstance(teksten, dict) or not any(teksten.values()):
        return None
    maten = maten or {}
    hoogte = _getal(hoogte)
    if activity == "dakkapel":
        gevel = maten.get("gevel")
        categorieen = ["dakkapel_achter"] if gevel == "achter" else ["dakkapel_voor"] if gevel == "voor" else ["dakkapel_achter", "dakkapel_voor"]
    elif activity == "aan_en_uitbouw" and not hoofdgebouw:
        categorieen = ["bijbehorend"]
    else:
        return None
    blokken = [b for c in categorieen if (b := _blok(c, teksten, maten, hoogte))]
    return {"blokken": blokken} if blokken else None


def sectie(resultaat):
    """Tekst van "**4. Vergunningvrij bouwen**", of "" zonder resultaat."""
    if not resultaat or not resultaat.get("blokken"):
        return ""
    zinnen = app_config.get_json("tekst.vergunningvrij")
    regels = []
    for blok in resultaat["blokken"]:
        regels.append(f"{blok['naam']}: {zinnen[blok['conclusie']]}")
        regels += [f"- {o['onderdeel']}: **{o['uitkomst']}**. {o['toelichting']}" for o in blok["onderdelen"]]
    return "**4. Vergunningvrij bouwen**\n" + "\n".join(regels)
