import json
import os
import tempfile

# Vóór de import van src: src/config.py laadt .env, maar overschrijft bestaande waarden niet.
os.environ["API_KEY"] = "test-key"
# Tests schrijven nooit in de echte RP-tekstcache van de repo.
os.environ["RP_TEKST_CACHE_DIR"] = tempfile.mkdtemp(prefix="rp_teksten_test_")

try:
    from src import app_config
except ModuleNotFoundError:
    # De CI-job test_unit draait zonder dependencies; die tests stubben zelf wat ze nodig hebben.
    app_config = None

# Wat Laravel normaal bij elke aanvraag meestuurt: {sleutel: {waarde, versie}}; ingevuld hieronder.
INSTELLINGEN = {}
INSTELLINGEN_FORM = {}

if app_config is not None:
    # Dummy-inhoud voor de instellingen; de echte prompts en gemeentewaarden staan alleen in de frontend.
    _RIJEN = {
        "prompt.haalbaarheid": "haalbaarheid: {content}",
        "prompt.monument": "monument? {street} {house_number} in {monument_addresses}",
        "prompt.artikelvoorstel": "voorstel: {standaard_regel} {original_application_details} {application_details} {extra_information}\n{lijst}",
        "prompt.artikelvoorstel.standaard": "standaard: {titels}",
        "prompt.toets": "toets {key}: {text}{plan_blok} {original_application_details} {application_details} {construction_designation} {extra_information}",
        "prompt.toets.plan": "\nBegrippen en wijze van meten van het plan\n{plan_context}\n",
        "tekst.vergunningvrij": json.dumps({
            "vergunningvrij": "ZIN-VRIJ", "niet_vergunningvrij": "ZIN-NIET", "controleer": "ZIN-CONTROLE",
        }),
        "tekst.bouwvlak": "BOUWVLAK-CONTROLE",
        "llm.parameters": json.dumps({"num_ctx": 4096, "num_predict": 512, "think": False}),
        "gemeente": json.dumps({
            "bouwvlak_plan_ids": [],
            "overgeslagen_plan_ids": ["NL.IMRO.9999.LEGACY-"],
            "paraplu_plan_id": "NL.IMRO.9999.PARAPLU-VG01",
            "ignore_omgevingsplannen": [],
        }),
    }
    app_config.use_rows(_RIJEN)
    INSTELLINGEN.update({sleutel: {"waarde": waarde, "versie": 1} for sleutel, waarde in _RIJEN.items()})
    INSTELLINGEN_FORM["instellingen"] = json.dumps(INSTELLINGEN)
