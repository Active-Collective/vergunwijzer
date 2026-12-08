"""Prompts, teksten en gemeente-instellingen die bij elke aanvraag worden meegestuurd (Laravel is de eigenaar).

De code bevat bewust geen prompts of gemeentewaarden en bewaart ze niet: zonder `instellingen` in de aanvraag faalt elke aanroep.
Dit register legt alleen vast welke sleutels er zijn en aan welke regels ze moeten voldoen (placeholders, JSON-vorm).
"""
import json
import string
from contextlib import contextmanager
from contextvars import ContextVar

# Welke {placeholders} een prompt verplicht moet bevatten (alleen namen; de tekst komt uit de aanvraag).
PROMPT_PLACEHOLDERS = {
    "prompt.haalbaarheid": ("content",),
    "prompt.monument": ("street", "house_number", "monument_addresses"),
    "prompt.artikelvoorstel": (
        "standaard_regel", "original_application_details", "application_details", "extra_information", "lijst",
    ),
    "prompt.artikelvoorstel.standaard": ("titels",),
    "prompt.toets": (
        "key", "text", "plan_blok", "original_application_details", "application_details",
        "construction_designation", "extra_information",
    ),
    "prompt.toets.plan": ("plan_context",),
}

# Wat de quickscan voor elke placeholder invult, voor het beheerscherm (alleen uitleg, geen inhoud).
PLACEHOLDER_UITLEG = {
    "prompt.haalbaarheid": {
        "content": "Het gegenereerde advies voor de aanvraag.",
    },
    "prompt.monument": {
        "street": "Straatnaam van het adres in de aanvraag.",
        "house_number": "Huisnummer van het adres in de aanvraag.",
        "monument_addresses": "Adressen van de gemeentelijke monumenten, om mee te vergelijken.",
    },
    "prompt.artikelvoorstel": {
        "standaard_regel": "De regel uit 'prompt.artikelvoorstel.standaard', of leeg als er geen standaardartikelen zijn.",
        "original_application_details": "De oorspronkelijke aanvraagtekst, zoals de aanvrager hem schreef.",
        "application_details": "De aanvraag zoals de behandelaar hem heeft samengevat.",
        "extra_information": "Extra informatie die de behandelaar heeft toegevoegd.",
        "lijst": "De artikelen van het plan, elk met sleutel, titel en het begin van de tekst.",
    },
    "prompt.artikelvoorstel.standaard": {
        "titels": "Titels van de artikelen die standaard meegaan, gescheiden door komma's.",
    },
    "prompt.toets": {
        "key": "Sleutel van het artikel dat getoetst wordt.",
        "text": "Volledige tekst van dat artikel.",
        "plan_blok": "Het ingevulde blok uit 'prompt.toets.plan', of leeg als het plan geen begrippen of regels voor meten heeft.",
        "original_application_details": "De oorspronkelijke aanvraagtekst.",
        "application_details": "De aanvraag zoals de behandelaar hem heeft samengevat.",
        "construction_designation": "Het soort bouwwerk dat is aangevraagd, bijvoorbeeld een dakkapel.",
        "extra_information": "Extra informatie die de behandelaar heeft toegevoegd.",
    },
    "prompt.toets.plan": {
        "plan_context": "Begrippen en wijze van meten uit het plan die bij deze toets relevant zijn.",
    },
}

# JSON-sleutels: verwacht type van de waarde, of per veld het verwachte type.
JSON_SLEUTELS = {
    "gemeente": {
        "bouwvlak_plan_ids": list,
        "overgeslagen_plan_ids": list,
        "paraplu_plan_id": str,
        "ignore_omgevingsplannen": list,
    },
    "llm.parameters": {"num_ctx": int, "num_predict": int, "think": bool},
    "tekst.vergunningvrij": {"vergunningvrij": str, "niet_vergunningvrij": str, "controleer": str},
    # Verbinding met de berichtenbroker; gebruikersnaam, wachtwoord en CA-bestand blijven in de .env van de quickscan.
    "mq": {"host": str, "poort": int, "tls": bool, "queue": str, "heartbeat": int},
}

# Leesbare naam per sleutel voor het beheerscherm.
TITELS = {
    "gemeente": "Gemeentegegevens",
    "llm.parameters": "Modelparameters",
    "mq": "Berichtenbroker (RabbitMQ)",
    "prompt.artikelvoorstel": "Artikelvoorstel",
    "prompt.artikelvoorstel.standaard": "Standaardartikelen in het voorstel",
    "prompt.haalbaarheid": "Haalbaarheidsbeoordeling",
    "prompt.monument": "Monumentencontrole",
    "prompt.toets": "Toets per artikel",
    "prompt.toets.plan": "Plancontext bij de toets",
    "tekst.bouwvlak": "Toelichting handmatige bouwvlakcontrole",
    "tekst.vergunningvrij": "Conclusies vergunningvrij bouwen",
}

# Korte uitleg per sleutel voor het beheerscherm (alleen beschrijving, geen inhoud van de prompt).
OMSCHRIJVINGEN = {
    "prompt.haalbaarheid": "Beoordeling van de haalbaarheid van een aanvraag.",
    "prompt.monument": "Controle of een adres bij een monument hoort.",
    "prompt.artikelvoorstel": "Voorstel welke artikelen van het plan getoetst moeten worden.",
    "prompt.artikelvoorstel.standaard": "Regel over standaard meegenomen artikelen in het artikelvoorstel.",
    "prompt.toets": "Toets van een aanvraag aan één artikel.",
    "prompt.toets.plan": "Aanvullend blok met plancontext in de toets.",
    "gemeente": "Plan-id's en uitzonderingen van de gemeente (JSON).",
    "llm.parameters": "Contextgrootte, maximale lengte en denkmodus van het model bij het toetsen van artikelen.",
    "tekst.vergunningvrij": "Conclusiezinnen in het onderdeel Vergunningvrij bouwen.",
    "tekst.bouwvlak": "Toelichting als het bouwvlak handmatig op tekening gecontroleerd moet worden.",
    "mq": "Adres, poort, TLS, queue en heartbeat van de RabbitMQ-broker waarlangs de toets naar het LLM gaat. "
          "Gebruikersnaam, wachtwoord en CA-bestand staan in de .env van de quickscan. Niet ingesteld: de waarden uit de .env.",
}

REGELTEKSTEN = "1. Regelteksten ophalen"
ARTIKELEN = "2. Artikelen voorstellen"
ADVIES = "3. Advies genereren"
DOCUMENT = "4. Vooroverleg-document"

# In welke stap(pen) van de quickscan een sleutel wordt gebruikt; geen stap = nergens in gebruik.
STAPPEN = {
    "gemeente": [REGELTEKSTEN],
    "prompt.monument": [REGELTEKSTEN],
    "prompt.artikelvoorstel": [ARTIKELEN],
    "prompt.artikelvoorstel.standaard": [ARTIKELEN],
    "prompt.toets": [ADVIES],
    "prompt.toets.plan": [ADVIES],
    "tekst.vergunningvrij": [ADVIES],
    "tekst.bouwvlak": [ADVIES],
    "llm.parameters": [ARTIKELEN, ADVIES],
    "mq": [ARTIKELEN, ADVIES],
    "prompt.haalbaarheid": [DOCUMENT],
}

# Eenvoudige tekstsleutels zonder placeholders.
ENKELE_REGEL = ("tekst.bouwvlak",)

_instellingen = ContextVar("app_config_instellingen", default=None)  # {sleutel: (waarde, versie)} van de huidige aanvraag
_gebruikt = ContextVar("app_config_gebruikt", default=None)
_testwaarden = None  # alleen tests: vaste waarden zonder aanvraag


class ConfigOngeldig(ValueError):
    """De waarde voldoet niet aan de regels van deze sleutel."""

    def __init__(self, bericht, ontbrekend=(), onbekend=(), sleutel=None):
        super().__init__(bericht)
        self.sleutel = sleutel
        self.ontbrekend = list(ontbrekend)
        self.onbekend = list(onbekend)


def groep(key):
    return key.split(".")[0]


def type_van(key):
    return "json" if key in JSON_SLEUTELS else "tekst"


def omschrijving_van(key):
    return OMSCHRIJVINGEN.get(key)


def vorm_van(key):
    """Opbouw van een JSON-sleutel, zodat het beheerscherm per veld invoer kan tonen (None: gewone tekst)."""
    verwacht = JSON_SLEUTELS.get(key)
    if isinstance(verwacht, dict):
        soorten = {list: "lijst", int: "getal", bool: "ja_nee"}
        return {"type": "object", "velden": {veld: soorten.get(soort, "tekst") for veld, soort in verwacht.items()}}
    if verwacht is list:
        return {"type": "lijst"}
    return None


def placeholders_van(key):
    verplicht = PROMPT_PLACEHOLDERS.get(key)
    return list(verplicht) if verplicht is not None else None


def _type_ok(waarde, soort):
    if soort is bool:
        return isinstance(waarde, bool)
    if soort is int:
        return isinstance(waarde, int) and not isinstance(waarde, bool) and waarde > 0
    if soort is str:
        return isinstance(waarde, str) and bool(waarde.strip())
    return isinstance(waarde, soort)


def valideer(key, value):
    """Gooit ConfigOngeldig als de waarde niet geldig is voor deze sleutel."""
    if not isinstance(value, str) or not value.strip():
        raise ConfigOngeldig("De waarde mag niet leeg zijn.")
    if key in PROMPT_PLACEHOLDERS:
        try:
            gebruikt = {naam for _, naam, _, _ in string.Formatter().parse(value) if naam is not None}
        except ValueError as fout:
            raise ConfigOngeldig(f"Ongeldige accolades in de prompt: {fout}.") from None
        verplicht = set(PROMPT_PLACEHOLDERS[key])
        if gebruikt != verplicht:
            raise ConfigOngeldig(
                "De placeholders kloppen niet.",
                ontbrekend=sorted(verplicht - gebruikt),
                onbekend=sorted(gebruikt - verplicht),
            )
    elif key in JSON_SLEUTELS:
        try:
            data = json.loads(value)
        except json.JSONDecodeError as fout:
            raise ConfigOngeldig(f"Geen geldige JSON: {fout.msg}.") from None
        verwacht = JSON_SLEUTELS[key]
        if isinstance(verwacht, dict):
            if not isinstance(data, dict):
                raise ConfigOngeldig("Verwacht een JSON-object.")
            ontbrekend = [veld for veld in verwacht if veld not in data]
            if ontbrekend:
                raise ConfigOngeldig("Verplichte velden ontbreken.", ontbrekend=ontbrekend)
            verkeerd = [veld for veld, soort in verwacht.items() if not _type_ok(data[veld], soort)]
            if verkeerd:
                raise ConfigOngeldig("Velden met een verkeerd type: " + ", ".join(verkeerd) + ".", onbekend=verkeerd)
        else:
            if not isinstance(data, verwacht) or not data or not all(isinstance(x, str) and x.strip() for x in data):
                raise ConfigOngeldig("Verwacht een niet-lege lijst met teksten.")
    elif key in ENKELE_REGEL and (len(value.splitlines()) != 1 or value != value.strip()):
        raise ConfigOngeldig("Verwacht één regel zonder spaties aan de randen.")


class InstellingOntbreekt(ConfigOngeldig, KeyError):
    """De aanvraag bevat de gevraagde instelling niet (ook een KeyError, voor code met een terugval)."""

    def __init__(self, sleutel):
        super().__init__(f"De instelling '{sleutel}' ontbreekt in de aanvraag.", ontbrekend=[sleutel], sleutel=sleutel)

    __str__ = Exception.__str__


def sleutels():
    return sorted(set(PROMPT_PLACEHOLDERS) | set(JSON_SLEUTELS) | set(ENKELE_REGEL) | set(OMSCHRIJVINGEN))


def schema():
    """Alle sleutels met groep, type, placeholders, vorm en omschrijving, voor het beheerscherm."""
    return [
        {
            "key": sleutel, "groep": groep(sleutel), "type": type_van(sleutel), "placeholders": placeholders_van(sleutel),
            "vorm": vorm_van(sleutel), "omschrijving": omschrijving_van(sleutel), "titel": TITELS.get(sleutel, sleutel), "stappen": STAPPEN.get(sleutel, []),
            "placeholder_uitleg": PLACEHOLDER_UITLEG.get(sleutel, {}),
        }
        for sleutel in sleutels()
    ]


def lees_instellingen(instellingen):
    """{sleutel: (waarde, versie)} uit de aanvraag. Onbekende sleutels worden genegeerd; bekende moeten geldig zijn."""
    if not isinstance(instellingen, dict) or not instellingen:
        raise ConfigOngeldig("De aanvraag bevat geen instellingen.")
    rijen = {}
    for sleutel, item in instellingen.items():
        if sleutel not in sleutels():
            continue
        waarde, versie = (item.get("waarde"), item.get("versie")) if isinstance(item, dict) else (item, None)
        try:
            valideer(sleutel, waarde)
        except ConfigOngeldig as fout:
            raise ConfigOngeldig(f"{sleutel}: {fout}", fout.ontbrekend, fout.onbekend, sleutel) from None
        rijen[sleutel] = (waarde, versie if isinstance(versie, int) and not isinstance(versie, bool) else None)
    return rijen


@contextmanager
def gebruik(instellingen):
    """Binnen het blok lezen get/prompt/gemeente uit deze instellingen. Gooit ConfigOngeldig als ze niet kloppen."""
    token = _instellingen.set(lees_instellingen(instellingen))
    try:
        yield
    finally:
        _instellingen.reset(token)


def use_rows(rows):
    """Voor tests: gebruik vaste waarden zonder aanvraag."""
    global _testwaarden
    _testwaarden = {sleutel: (waarde, None) for sleutel, waarde in rows.items()}


def _opzoeken(key):
    rijen = _instellingen.get()
    if rijen is None:
        rijen = _testwaarden or {}
    try:
        waarde, versie = rijen[key]
    except KeyError:
        raise InstellingOntbreekt(key) from None
    verzameling = _gebruikt.get()
    if verzameling is not None and versie is not None:
        verzameling[key] = versie
    return waarde, versie


def get(key):
    return _opzoeken(key)[0]


def get_json(key):
    return json.loads(get(key))


def prompt(name, /, **values):
    return get(f"prompt.{name}").format(**values)


def gemeente(key):
    return get_json("gemeente")[key]


def optioneel_json(key):
    """Een JSON-instelling uit de aanvraag, of None als de aanvraag hem niet meestuurt (voor sleutels met een terugval)."""
    try:
        return get_json(key)
    except InstellingOntbreekt:
        return None


@contextmanager
def versies_bijhouden():
    """Verzamelt {sleutel: versie-id} van alles wat binnen het blok uit de instellingen wordt gelezen."""
    verzameling = {}
    token = _gebruikt.set(verzameling)
    try:
        yield verzameling
    finally:
        _gebruikt.reset(token)
