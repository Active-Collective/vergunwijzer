# Quick Scan

API die een omgevingsvergunningaanvraag toetst aan de regels op de locatie. De API haalt regelteksten op uit het DSO (Omgevingsloket) en Ruimtelijke Plannen, selecteert de relevante artikelen en laat een LLM (via Ollama en RabbitMQ) per artikel toetsen. Maten die in code te toetsen zijn, zoals bij een dakkapel of vergunningvrij bouwen, worden zonder LLM getoetst.

## Structuur

- `app.py`: Flask-app en registratie van de blueprints
- `src/controllers/`: HTTP-endpoints (`*_controller.py`)
- `src/services/`: toetslogica, LLM- en documentservices; `dso/` en `gemeente/` voor de externe bronnen
- `src/config.py`: omgevingsvariabelen en logging; `src/app_config.py`: register van de instellingen die de frontend bij elke aanvraag meestuurt

## Configuratie

- `.env`: verbindingen en API-sleutels, zie `.env.example`.
- LLM-keten: de toets gaat via RabbitMQ naar een Ollama-worker die de queue `llm_queue` leest (de worker zit niet in deze repository). Host, poort, TLS, queue en heartbeat stelt de frontend in (instelling `mq`, in het scherm Instellingen; zonder die instelling gelden `RABBITMQ_HOST` en `RABBITMQ_PORT` uit `.env`). Gebruikersnaam, wachtwoord en CA-bestand blijven in `.env`. RabbitMQ 4 vereist een duurzame queue: laat de worker die met `durable=True` declareren.
- Prompts en gemeente-instellingen: deze repository bevat die inhoud niet en bewaart ze niet. De aanroeper stuurt ze per aanvraag mee (`instellingen`); zonder geldige instellingen geeft de API een fout. `GET /api/config/schema` toont wat er verwacht wordt.

- PKIoverheid-certificaat (nodig voor aanroepen naar het DSO): plaats het `.pfx`-bestand als `quickscan/src/data/certificaten/pkio.pfx` (de map `src` staat in de container; maak de mappen zelf aan) en zet `PKIO_PASSWORD` in `.env`. De vervaldatum zie je in het scherm Instellingen van de frontend. Zonder certificaat werken de DSO-aanroepen niet.
- RabbitMQ met een eigen CA: zet het CA-bestand als `quickscan/src/certs/rabbitmq-ca.pem` en `RABBITMQ_CA_FILE=/app/src/certs/rabbitmq-ca.pem` in `.env`. Zonder dat gebruikt de quickscan het systeemarchief; een broker zonder TLS stel je in met `tls: false` in de instelling `mq`.
- Monumentenlijst (optioneel): `quickscan/src/data/monumenten/monumentenlijst.json` met de lijsten `Gemeentelijkemonumentenlijst`, `Provincialemonumentenlijst` en `Rijksmonumentenlijst`, elk een lijst van `{"address": "Voorbeeldstraat 1"}`. Zonder bestand geldt er geen monumentcontrole.

## Lokaal draaien

Samen met de frontend: volg de installatiestappen in de [hoofdmap](../LEESMIJ.md), daar start één `docker compose up` alles. Alleen de QuickScan:

```bash
cp .env.example .env
docker compose up -d
```

De API is vanaf de host bereikbaar op `http://127.0.0.1:5003` en binnen het Docker-netwerk van het hele pakket op `http://quickscan:5003`. Beschermde endpoints verwachten de header `X-API-Key`.

- `GET /healthz`
- `GET /api/aanvraag/<verzoek_id>`
- `POST /api/get_regelteksten`
- `POST /api/generate_advice` start een advies en geeft een `job_id`
- `GET /api/advice_status/<job_id>` geeft het advies, of 202 zolang het loopt
- `POST /api/propose_articles`
- `POST /api/document/generate-vooroverleg-document`
- `POST /api/document/html_to_doc`
- `GET /api/config/schema`, `POST /api/config/validate`, `GET /api/config/certificaat` (vervaldatum van het DSO-certificaat) en `POST /api/config/mq/status` (is de broker bereikbaar en heeft de queue een consumer)

## Tests

```bash
docker compose exec app python -m unittest discover -s tests -t .
```

Een lintcontrole van de code buiten de container: `pip install ruff && ruff check .`.

## Bijdragen

De code is open source, maar voorlopig nemen we geen code van buiten het team aan: pull requests worden niet verwerkt. Een melding van een fout of een vraag mag wel, als issue of per e-mail naar support@activecollective.nl, zonder code erbij.

## Licentie

[EUPL-1.2](LICENSE), Copyright (c) 2026 Active Collective
