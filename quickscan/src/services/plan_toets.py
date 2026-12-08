"""Toetsen in code voor onderdelen waarvan het antwoord niet bij het LLM hoeft te liggen.

- Een onderdeel "ter plaatse van Warande 85 ..." geldt alleen voor dat adres; voor een
  aanvraag op een ander adres is het niet van toepassing.
- "Het aantal woningen mag niet meer bedragen dan het bestaande aantal" volgt uit het
  DSO-antwoord "Verandert het aantal woningen of wooneenheden ...? nee/ja".
- Een dubbelbestemming (waterkering, archeologie) begint met "ten behoeve van de in lid X genoemde
  bestemming uitsluitend bouwwerken, geen gebouwen zijnde ... ten hoogste 2 m": dat gaat over
  bouwwerken voor die bestemming zelf. Een gebouw valt onder het volgende onderdeel.
- Het onderdeel "ten behoeve van de andere bestemming(en) mag uitsluitend worden gebouwd, indien ..." geldt voor
  elk gebouw op die dubbelbestemming: altijd handmatig toetsen, ook als het model het weglaat.
- "De goot- en bouwhoogte mag niet meer bedragen dan 1 meter hoger dan de bestaande" wordt uit de ingevulde
  hoogtes (huidig en na verbouwing) berekend.
- "... binnen een bouwvlak" (liggen binnen het bouwvlak) is op de tekening te zien en blijft altijd handmatig; het
  model laat dit onderdeel soms weg of zet het op niet van toepassing.
- Een onderdeel dat alleen geldt "ter plaatse van de aanduiding 'vrijstaand'" (aaneengebouwd, twee aaneen, gestapeld,
  specifieke bouwaanduiding) is niet van toepassing als het adres een andere aanduiding heeft.
- Een onderdeel dat het model dubbel teruggeeft telt één keer.
"""
import re

from src import app_config

_LETTER = re.compile(r"(?:^|(?<=[\s;:]))([a-z])\.(?=\s*\S)")
# Hoofdletter na "ter plaatse van": een adres, niet "de aanduiding ...".
_ADRES_IN_REGEL = re.compile(r"ter plaatse van ((?:[A-Z][\w'\-]*\s)+?)(\d+[a-zA-Z]?)\b")
_ADRES_AANVRAAG = re.compile(r"straat:\s*([^,]+?),\s*huisnummer:\s*(\d+[a-zA-Z]?)", re.I)
_EIGEN_DOEL = re.compile(r"ten behoeve van de in lid\s*\d+(?:\.\d+)*\s*genoemde bestemming uitsluitend bouwwerken,\s*geen gebouwen zijnde", re.I)
_HOGER_DAN_BESTAAND = re.compile(r"niet meer (?:mag )?bedragen dan\s+(\d+(?:[.,]\d+)?)\s*(?:m|meter)\s+hoger dan de bestaande", re.I)
# De frontend stuurt "Bestaand_goothoogte:5.6,nieuwe_goothoogte:…"; daarna zijn alle komma's punten geworden.
_GETAL = r"(\d+(?:\.\d+)?)?"
_HOOGTES = re.compile(
    rf"Bestaand_goothoogte:\s*{_GETAL}[.,]\s*nieuwe_goothoogte:\s*{_GETAL}[.,]\s*"
    rf"bestaande_gebouwhoogte:\s*{_GETAL}[.,]\s*nieuwe_gebouwhoogte:\s*{_GETAL}", re.I)
# Alleen het onderdeel dat zelf zegt dat er binnen het bouwvlak gebouwd moet worden ("deze uitsluitend binnen een
# bouwvlak mogen worden gebouwd"), niet een onderdeel dat het bouwvlak noemt bij een aanduiding of voorwaarde.
_BOUWVLAK = re.compile(r"[^;:.]{0,60}?binnen (?:een|het) bouwvlak (?:mogen worden gebouwd|gebouwd)", re.I)


def _bouwvlak_oordeel():
    return ("handmatig", None, app_config.get("tekst.bouwvlak"))


# Aanduidingen die aangeven welk type woning ergens mag staan; andere aanduidingen (maximum bouwhoogte, ...) laten we met rust.
_TYPE_AANDUIDING = re.compile(r"^(aaneengebouwd|vrijstaand|twee aaneen|gestapeld|specifieke bouwaanduiding.*)$")
_LID_AANDUIDING = re.compile(r"^\s*ter plaatse van de aanduiding '([^']+)'", re.I)
_MET_AANDUIDINGEN = re.compile(r"binnen een bouwvlak met de ((?:'[^']+'(?:\s+of\s+)?)+)", re.I)
_LID = re.compile(r"(?<![\d,/])(\d{1,2})\.(?=\s*[a-zA-Z])")
_ANDERE_BESTEMMING = re.compile(r"ten behoeve van de andere,? voor deze gronden geldende bestemming", re.I)
_GEBOUW_IN_AANVRAAG = re.compile(r"dakkapel|dakopbouw|uitbouw|aanbouw|verdieping|gebouw|woning", re.I)
_AANTAL_WONINGEN_REGEL = re.compile(r"aantal woningen[^.;]*niet meer[^.;]*bestaande aantal", re.I)
_AANTAL_WONINGEN_DSO = re.compile(r"aantal woningen of wooneenheden[^?]*\?\s*(ja|nee)\b", re.I)


def onderdelen(text):
    """{letter: tekst} voor "inleiding a.… b.… c.…"; alleen een oplopende reeks vanaf a telt,
    zodat een verwijzing als "het bepaalde onder c." geen nieuw onderdeel start."""
    text = text or ""
    posities, volgende = {}, "a"
    for m in _LETTER.finditer(text):
        if m.group(1) == volgende:
            posities[volgende] = m.start(1)
            volgende = chr(ord(volgende) + 1)
    if len(posities) < 2:
        return {}
    letters = list(posities)
    return {
        letter: text[posities[letter] + 2: posities[letters[i + 1]] if i + 1 < len(letters) else len(text)].strip()
        for i, letter in enumerate(letters)
    }


def _norm(waarde):
    return re.sub(r"\s+", " ", waarde or "").strip().lower()


def _oordeel(deel, aanvraag_tekst):
    """(uitkomst, aanvraagwaarde, toelichting) of None als de code hier niets over zegt."""
    adres = _ADRES_IN_REGEL.search(deel)
    eigen = _ADRES_AANVRAAG.search(aanvraag_tekst or "")
    if adres and eigen:
        regel_adres = f"{adres.group(1).strip()} {adres.group(2)}"
        aanvraag_adres = f"{eigen.group(1).strip()} {eigen.group(2)}"
        if _norm(regel_adres) != _norm(aanvraag_adres):
            return ("niet_van_toepassing", None, f"Geldt alleen ter plaatse van {regel_adres}; de aanvraag betreft {aanvraag_adres}.")

    if _EIGEN_DOEL.search(deel) and _GEBOUW_IN_AANVRAAG.search(aanvraag_tekst or ""):
        return ("niet_van_toepassing", None,
                "Geldt voor bouwwerken, geen gebouwen, ten behoeve van deze bestemming zelf; voor een gebouw gelden de volgende onderdelen en de enkelbestemming.")

    if _ANDERE_BESTEMMING.search(deel):
        return ("handmatig", None, "Voorwaarden voor bouwen op deze dubbelbestemming (zie artikeltekst); controleer of de aanvraag daaraan voldoet.")

    hoger = _HOGER_DAN_BESTAAND.search(deel)
    if hoger:
        oordeel = _hoogte_oordeel(float(hoger.group(1).replace(",", ".")), aanvraag_tekst)
        if oordeel:
            return oordeel

    if _AANTAL_WONINGEN_REGEL.search(deel):
        antwoord = _AANTAL_WONINGEN_DSO.search(aanvraag_tekst or "")
        if antwoord and antwoord.group(1).lower() == "nee":
            return ("voldoet", "aantal woningen verandert niet",
                    "Volgens het aanvraagformulier verandert het aantal woningen niet.")
        if antwoord:
            return ("handmatig", "aantal woningen verandert",
                    "Volgens het aanvraagformulier verandert het aantal woningen; controleer het bestaande en nieuwe aantal.")
    return None


def _naam(aanduiding):
    return re.sub(r"[\s\-]+", " ", str(aanduiding).lower()).strip()


def _aanduiding_oordeel(label, letter, deel, adres):
    """niet_van_toepassing als dit onderdeel (of lid) een typeaanduiding vraagt die het adres niet heeft."""
    if label == letter:
        genoemd = re.findall(r"'([^']+)'", (_MET_AANDUIDINGEN.search(deel) or [None, ""])[1])
        eerste = _LID_AANDUIDING.match(deel)
        genoemd = genoemd or ([eerste.group(1)] if eerste else [])
    else:
        lid = label[len(letter) + 1:]
        stukken = _LID.split(deel)
        tekst = next((t for n, t in zip(stukken[1::2], stukken[2::2], strict=False) if n == lid), "")
        eerste = _LID_AANDUIDING.match(tekst)
        genoemd = [eerste.group(1)] if eerste else []
    genoemd = [g for g in genoemd if _TYPE_AANDUIDING.match(_naam(g))]
    if genoemd and not any(_naam(g) in adres for g in genoemd):
        return ("niet_van_toepassing", None,
                f"Geldt alleen ter plaatse van {' of '.join(repr(g) for g in genoemd)}; dit adres heeft: {', '.join(sorted(adres))}.")
    return None


def _komma(waarde):
    return f"{waarde:g}".replace(".", ",")


def _hoogte_oordeel(grens, aanvraag_tekst):
    """(uitkomst, waarde, toelichting) uit de huidige en nieuwe goot- en bouwhoogte, of None zonder hoogtes."""
    m = _HOOGTES.search(aanvraag_tekst or "")
    if not m:
        return None
    bestaand_goot, nieuw_goot, bestaand_bouw, nieuw_bouw = (float(x) if x else None for x in m.groups())
    delen, verschillen = [], []
    for naam, oud, nieuw in (("goothoogte", bestaand_goot, nieuw_goot), ("bouwhoogte", bestaand_bouw, nieuw_bouw)):
        if oud is not None and nieuw is not None:
            verschillen.append(round(nieuw - oud, 3))
            delen.append(f"{naam} {_komma(oud)} → {_komma(nieuw)} m ({'+' if nieuw >= oud else ''}{_komma(round(nieuw - oud, 3))} m)")
    if not verschillen:
        return None
    waarde = "; ".join(delen)
    if any(v > grens for v in verschillen):
        return ("strijdig", waarde, f"{waarde}; maximaal {_komma(grens)} m hoger, tenzij de aanduiding 'maximum bouwhoogte' of 'maximum goothoogte' van toepassing is. (berekend)")
    if len(verschillen) < 2:
        return ("handmatig", waarde, f"{waarde}; de andere hoogte is niet ingevuld. Maximaal {_komma(grens)} m hoger dan de bestaande.")
    return ("voldoet", waarde, f"{waarde}; maximaal {_komma(grens)} m hoger dan de bestaande. (berekend)")


_VERGUNNINGVRIJ = re.compile(r"aangesloten\s+bij\s+de\s+landelijk\s+geldende\s+regels\s+voor\s+vergunningvrij\s+bouwen", re.I)


def verwijst_naar_vergunningvrij(rule_text):
    """Artikel "Overige bebouwing" zonder eigen maten: het sluit aan bij de landelijke regels voor vergunningvrij bouwen."""
    return bool(_VERGUNNINGVRIJ.search(rule_text or ""))


def vergunningvrij_oordeel():
    """Vast oordeel voor zo'n artikel: handmatig, met de verwijzing waar het wel getoetst moet worden. Het model zag hier
    geen toetsbare eisen en gaf "niet relevant", waarna het advies zei dat er niets getoetst was."""
    return {
        "relevant": True, "toelichting": "", "in_strijd": False, "regels": [],
        "onderdelen": [{
            "onderdeel": "", "uitkomst": "handmatig", "aanvraagwaarde": None, "vergelijking": "geen",
            "grenswaarde_getal": None, "aanvraagwaarde_getal": None, "bron": "aanvraag",
            "toelichting": "Dit artikel heeft zelf geen maten en sluit aan bij de landelijke regels voor vergunningvrij bouwen "
                           "(Besluit bouwwerken leefomgeving) en het omgevingsplan (artikel 22.27). Toets daaraan; "
                           "die toets is nog niet automatisch.",
        }],
    }


def toepassen(parsed, rule_text, aanvraag_tekst, aanduidingen=None):
    """Vervangt de LLM-uitkomst van onderdelen waarvoor de code het antwoord weet."""
    adres = {_naam(a) for a in (aanduidingen if isinstance(aanduidingen, (list, tuple, set)) else []) if isinstance(a, str) and a}
    if not parsed or not parsed.get("onderdelen"):
        return parsed
    gezien, uniek = set(), []
    for onderdeel in parsed["onderdelen"]:
        sleutel = re.sub(r"\s+", "", str(onderdeel.get("onderdeel") or "")).lower()
        if sleutel not in gezien:
            gezien.add(sleutel)
            uniek.append(onderdeel)
    parsed["onderdelen"] = uniek
    delen = onderdelen(rule_text)
    if not delen:
        return parsed

    aanwezig, exact = set(), set()
    for onderdeel in parsed["onderdelen"]:
        label = re.sub(r"\s+", "", str(onderdeel.get("onderdeel") or "")).lower()
        letter = label.split(".")[0]
        aanwezig.add(letter)
        exact.add(label)
        if letter not in delen:
            continue
        # Alleen het onderdeel zelf (a), niet de eigen uitsplitsing van het model (a.1, a.2).
        oordeel = _bouwvlak_oordeel() if label == letter and _BOUWVLAK.match(delen[letter]) else None
        # Zonder bekende aanduidingen van het adres weten we niet welke varianten gelden.
        oordeel = oordeel or (_aanduiding_oordeel(label, letter, delen[letter], adres) if adres else None)
        # Een lid (a.2) heeft geen eigen regeltekst voor de overige toetsen; alleen het onderdeel zelf.
        oordeel = oordeel or (_oordeel(delen[letter], aanvraag_tekst) if label == letter else None)
        if oordeel:
            uitkomst, waarde, toelichting = oordeel
            onderdeel.update({"uitkomst": uitkomst, "aanvraagwaarde": waarde, "toelichting": toelichting, "bron": "aanvraag"})
    # Een onderdeel dat het model oversloeg maar waarover de code wel iets zegt, komt er alsnog bij.
    aantal = len(parsed["onderdelen"])
    for letter, deel in delen.items():
        # Het bouwvlak-onderdeel zelf (a) ontbreekt ook als het model alleen zijn uitsplitsing (a.1, a.2) gaf.
        if _BOUWVLAK.match(deel):
            oordeel = _bouwvlak_oordeel() if letter not in exact else None
        else:
            oordeel = _oordeel(deel, aanvraag_tekst) if letter not in aanwezig else None
        if oordeel:
            uitkomst, waarde, toelichting = oordeel
            parsed["onderdelen"].append({"onderdeel": letter, "uitkomst": uitkomst, "aanvraagwaarde": waarde,
                                         "vergelijking": "geen", "grenswaarde_getal": None, "aanvraagwaarde_getal": None,
                                         "toelichting": toelichting, "bron": "aanvraag"})
    if len(parsed["onderdelen"]) > aantal:
        natuurlijk = lambda o: [int(d) if d.isdigit() else d for d in re.split(r"(\d+)", re.sub(r"\s+", "", str(o.get("onderdeel") or "")).lower())]
        parsed["onderdelen"].sort(key=natuurlijk)
    return parsed
