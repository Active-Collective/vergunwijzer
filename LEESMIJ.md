# VergunWijzer lokaal installeren

Twee onderdelen, elk met een eigen map en `README.md`:

| Map | Wat | Technisch |
|---|---|---|
| `quickscan/` | API die een aanvraag aan de regels op de locatie toetst | Python / Flask, draait in Docker |
| `frontend/` | Beheeromgeving voor medewerkers (aanvragen, artikelselectie, advies, instellingen) | Laravel 13 / Filament 5, draait in Docker (Laravel Sail-image) |

Zie de [README](README.md) voor de functies, aansluitingen en licenties.

## Wat je nodig hebt
Docker met Compose 2.20 of nieuwer. PHP, Composer en Node.js hoef je niet zelf te installeren: die draaien in de container.

## Starten

Alles draait vanuit de hoofdmap als één Docker Compose-project. Laravel bereikt QuickScan binnen Docker via de naam `quickscan`, ook op Linux. Het netwerk maakt Compose zelf aan.

```bash
cp quickscan/.env.example quickscan/.env
cp frontend/.env.example frontend/.env
docker compose run --rm --no-deps laravel.test composer install
docker compose run --rm --no-deps laravel.test php artisan key:generate
docker compose up -d --wait
docker compose exec -u sail laravel.test php artisan migrate --seed --force
docker compose exec -u sail laravel.test npm ci
docker compose exec -u sail laravel.test npm run build
docker compose exec -u sail laravel.test php artisan make:filament-user
docker compose exec -u sail laravel.test php artisan permission:assign-role super_admin 1
```

Open daarna http://localhost en log in. Het scherm **Instellingen** (alleen voor `super_admin`) toont alle instellingen, het PKIoverheid-certificaat en de status van de berichtenbroker. QuickScan staat op http://127.0.0.1:5003 (`/healthz`).

- De voorbeeldbestanden gebruiken voor `FLASK_API_KEY` (QuickScan) en `AI_API_KEY` (frontend) allebei `changeme123`, uitsluitend voor deze lokale demo. Wijzig je er één, wijzig dan ook de ander.
- Is poort 80 bezet, of kan jouw Docker (rootless of Podman) geen poort onder 1024 gebruiken, zet dan `APP_PORT=8080` en `APP_URL=http://localhost:8080` in `frontend/.env`. De QuickScan-poort wijzig je met `APP_PORT` in `quickscan/.env`.
- Op Linux: zet vóór de stappen hierboven `export WWWUSER=$(id -u) WWWGROUP=$(id -g)`, zodat bestanden van de container van jou blijven. De commando's met `docker compose exec` draaien daarom als gebruiker `sail` (`-u sail`); zonder die optie draaien ze als root en zijn de bestanden op jouw machine van root.
- De web-, QuickScan- en ontwikkelpoorten luisteren alleen op `127.0.0.1`. MariaDB, Redis en Mailpit zijn alleen bereikbaar binnen het Docker-netwerk. Horizon verwerkt de Laravel-wachtrij via Redis.
- Stoppen: `docker compose down` (met `-v` verdwijnt ook de database).
- De images worden bij het eerste gebruik gebouwd (ongeveer 3 GB voor de frontend). Heb je de code of de Dockerfiles gewijzigd, dan herbouw je met `docker compose build`. Meldt het bouwen dat er te weinig ruimte is, maak dan ruimte vrij of vergroot de schijfgrootte in de instellingen van Docker Desktop.

## Gebruikers en rollen

De eerste gebruiker krijgt hierboven de rol `super_admin`. Verder zijn er de rollen `Technisch beheer`, `Functioneel beheer` en `Behandelaar`. Iedere ingelogde gebruiker kan het beheerpaneel openen; wat iemand ziet en mag, bepalen de rollen en rechten (Filament Shield). Het scherm Instellingen en Horizon zijn alleen voor `super_admin`. Rollen en rechten beheer je onder **Beveiliging → Rollen**, of met `docker compose exec -u sail laravel.test php artisan permission:assign-role <rol> <gebruikers-id>`.

## Fictieve aanvraag bekijken

Laad één optionele oefencasus:

```bash
docker compose exec -u sail laravel.test php artisan db:seed --class=DemoSeeder
```

Open **Aanvragen → DEMO-0001** voor de fictieve dakkapel en het bijbehorende artikel. Onder **Instellingen** staan zes voorbeeldprompts waarvan de placeholders zichtbaar zijn. De seeder voegt alleen ontbrekende prompts toe. De demo heeft geen externe accounts nodig. Voor een AI-antwoord zijn een broker, worker en model nodig. De oefencasus toont de bediening en de fictieve regeltekst. Het AI-oordeel is geen acceptatievoorbeeld.

## Wat wel en niet werkt zonder verdere inrichting
- **Werkt direct:** inloggen, het scherm Instellingen (waarden valideren via de quickscan, versiegeschiedenis), de huisstijl (naam, kleuren, logo). Test met `docker compose exec -u sail laravel.test php artisan test` (frontend) en `docker compose exec app python -m unittest discover -s tests -t .` (QuickScan).
- **Vraagt eigen toegang:** aanvragen ophalen uit het DSO (API-sleutel en PKIoverheid-certificaat), regelteksten van Ruimtelijke Plannen (sleutel), en een koppeling die aanvragen naar de webhook stuurt.
- **Vraagt eigen invulling:** eigen AI-prompts en gemeentegegevens. Die beheer je in het scherm Instellingen, waar per prompt staat welke placeholders verplicht zijn. De instelling `gemeente` heeft deze opbouw (fictief voorbeeld):

  ```json
  {"bouwvlak_plan_ids": [], "overgeslagen_plan_ids": [], "paraplu_plan_id": "NL.IMRO.0000.VoorbeeldParaplu", "ignore_omgevingsplannen": []}
  ```

  Het PKIoverheid-certificaat, een eigen CA voor RabbitMQ en een monumentenlijst plaats je zoals beschreven in de [QuickScan-README](quickscan/README.md).
- **Vraagt eigen infrastructuur:** een RabbitMQ-broker en een Ollama-worker die de queue `llm_queue` leest (de worker zit niet in dit pakket). Stel de verbinding in onder Instellingen, instelling `mq`. RabbitMQ 4 vereist een duurzame queue (`durable=True`).

Zonder deze laatste onderdelen kun je de applicatie bekijken en de instellingen proberen, maar geen echt advies maken.

## Voor productie

Deze Docker-opzet is bedoeld om lokaal te bekijken en te proberen. Voor een echte omgeving geldt:

- Zet in `frontend/.env` `APP_ENV=production`, `APP_DEBUG=false` en `LOG_LEVEL=warning`, en in `quickscan/.env` `APP_DEBUG=false`.
- Vervang alle voorbeeldsleutels (`changeme123`). Maak een sleutel met `openssl rand -hex 24`, gebruik dezelfde waarde voor `FLASK_API_KEY` en `AI_API_KEY`, en een eigen waarde voor `WEBHOOK_API_KEY`. Geef de database een eigen gebruiker en wachtwoord (`DB_USERNAME`, `DB_PASSWORD`) in plaats van `root` zonder wachtwoord.
- De frontend-image is de ontwikkelimage van Laravel Sail (ingebouwde PHP-server, debugtools). Bouw voor productie een eigen image, bijvoorbeeld PHP-FPM met een webserver, achter een reverse proxy met TLS. QuickScan draait al onder gunicorn.
- Houd de poorten op `127.0.0.1` of achter de proxy. De versies van `mariadb`, `redis` en `mailpit` staan vast in `frontend/docker-compose.yml`; werk ze bewust bij. Gebruik een echte mailserver in plaats van Mailpit.
- De kaart en de teksteditor laden bibliotheken van een CDN (zie [THIRD_PARTY.md](THIRD_PARTY.md)); bundel ze zelf als de omgeving geen internet heeft.

## Feedback
Een melding van een fout of een vraag mag, als issue in de repository van dit pakket of per e-mail naar support@activecollective.nl, zonder code erbij. Beveiligingsmeldingen: zie [SECURITY.md](SECURITY.md).
