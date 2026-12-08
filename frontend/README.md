# Vergunwijzer

Beheeromgeving voor gemeentelijke medewerkers die omgevingsvergunningaanvragen behandelen. Gebouwd met Laravel en Filament. De frontend heeft een webhook voor aanvraagnotificaties. Daarvoor is een aparte implementatie van de aanvraagkoppeling nodig. De frontend gebruikt QuickScan voor regeldata. Daarna ondersteunt de applicatie de toets en het advies: artikelselectie, kaart met bouwvlakken, AI-advies en documentgeneratie.

## Configuratie

- `.env`: verbindingen, API-sleutels en huisstijl, zie `.env.example`.
- Tabel `app_settings`: beheer eigen AI-prompts en instellingen in het scherm Instellingen (alleen voor `super_admin`). Het scherm toont per instelling in welke stap die wordt gebruikt en welke placeholders verplicht zijn. Wijzigingen worden bewaard als versie. De instellingen gaan per aanvraag mee naar QuickScan.

## Lokaal draaien

Volg de [installatiestappen in de hoofdmap](../LEESMIJ.md): één `docker compose up` start QuickScan, de frontend en de database samen.

## Tests

```bash
docker compose exec laravel.test php artisan test
```

## Bijdragen

De code is open source, maar voorlopig nemen we geen code van buiten het team aan: pull requests worden niet verwerkt. Een melding van een fout of een vraag mag wel, als issue of per e-mail naar support@activecollective.nl, zonder code erbij.

## Licentie

[EUPL-1.2](LICENSE), Copyright (c) 2026 Active Collective
