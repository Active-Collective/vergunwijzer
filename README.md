# VergunWijzer

VergunWijzer is een hulpmiddel voor gemeentelijke medewerkers die omgevingsvergunningaanvragen beoordelen. Het haalt de regels op die op de locatie van een aanvraag gelden, stelt de relevante artikelen voor, laat een taalmodel per artikel toetsen en geeft een gestructureerd advies met per onderdeel de uitkomst: voldoet, strijdig of handmatig toetsen. Maten die in code te vergelijken zijn, zoals de hoogte van een dakkapel, worden zonder taalmodel getoetst. De behandelaar blijft verantwoordelijk: het advies is een ondersteuning, geen besluit.

Dit is de open-sourcekopie onder de [EUPL 1.2](LICENSE).

## Onderdelen

| Map | Wat | Technisch |
| --- | --- | --- |
| [`frontend/`](frontend/README.md) | Beheeromgeving voor medewerkers: aanvragen, artikelselectie, kaart met bouwvlakken, advies, documentgeneratie en het scherm Instellingen waar de AI-prompts en instellingen worden beheerd | Laravel 13, Filament 5, Livewire, MariaDB, Redis en Horizon |
| [`quickscan/`](quickscan/README.md) | API die regelteksten ophaalt, artikelen selecteert, de toets uitvoert en documenten maakt. Bewaart zelf geen prompts of gemeentegegevens | Python, Flask, in Docker |

```
Browser ─► frontend (Laravel) ─► quickscan (Flask) ─► DSO en Ruimtelijke Plannen
              │                       │
        MariaDB, Redis          RabbitMQ ─► worker ─► Ollama (taalmodel)
```

De frontend is eigenaar van alle prompts en instellingen en stuurt ze bij elke aanvraag mee naar de quickscan. De RabbitMQ-broker, de worker en het model zitten niet in dit pakket (zie hieronder).

## Snel starten

Je hebt alleen Docker met Compose nodig. Eén `docker-compose.yml` in deze map start QuickScan, de frontend, de database en Redis samen; PHP, Composer en Node draaien in de container. De volledige stappen staan in de [installatiehandleiding](LEESMIJ.md): configuratie kopiëren, `composer install`, `docker compose up -d --wait`, migreren, de assets bouwen en de eerste gebruiker aanmaken. Daarna is de fictieve aanvraag `DEMO-0001` te laden. Het is een lokale demo; voor productie staan de aandachtspunten onderaan de handleiding.

## Wat zit erin en wat niet

| Functie | Wat deze kopie biedt | Wat gemeentelijke inzet vraagt |
| --- | --- | --- |
| Beheer en artikelselectie | Login, instellingen, fictieve aanvraag en bijbehorende fictieve regeltekst | Inrichting van rollen, werkprocessen en acceptatie |
| Aanvraagontvangst en zaaksysteem | Interfaces en standaardimplementaties zonder externe aansluiting | Implementaties voor de gebruikte koppelingen, inclusief veld-, zaak- en statusmapping |
| DSO en Ruimtelijke Plannen | QuickScan-code voor raadpleging van de bronnen | Eigen toegang, sleutels, waar van toepassing een PKIoverheid-certificaat en inrichting van bron- en gemeentegegevens |
| AI-advies | Aanvraag- en antwoordverwerking en zes fictieve voorbeeldprompts | RabbitMQ, een compatibele worker die de queue `llm_queue` leest, Ollama, een model, gevalideerde prompts en inhoudelijke acceptatie |
| Documentgeneratie | Documentservice en voorbeeldsjablonen | Sjablonen en gegevens die passen bij het gemeentelijke proces |

Deze kopie bevat fictieve demogegevens en voorbeeldconfiguratie. Productiegegevens, productieprompts, toegangsmiddelen, de concrete aanvraag- en zaaksysteemadapters en de worker zijn niet meegeleverd. Zonder broker, worker en model kun je de applicatie bekijken en de instellingen proberen, maar geen echt advies maken.

Gemeentelijke invoering vraagt kennis van vergunningprocessen, externe bronnen, interfaces en gegevensformaten, de inrichting van het zaaksysteem en digitale dossier, statusovergangen en acceptatie. Active Collective heeft expertise in die samenhang en ondersteunt gemeenten bij aansluiting, inrichting en toetsing.

## Bijdragen, vragen en beveiliging

De code is open source, maar voorlopig nemen we geen code van buiten het team aan: pull requests worden niet verwerkt. Een melding van een fout of een vraag mag wel, als issue in deze repository of per e-mail naar support@activecollective.nl, zonder code erbij. Beveiligingsmeldingen staan beschreven in [SECURITY.md](SECURITY.md).

## Licentie

Copyright (c) 2026 Active Collective. De broncode is beschikbaar onder de [EUPL 1.2](LICENSE) (European Union Public Licence); zie ook [NOTICE](NOTICE). Pakketten en bestanden van derden behouden hun eigen licentie; zie [afhankelijkheden van derden](THIRD_PARTY.md), waar ook de bestanden staan die niet onder de EUPL vallen.
