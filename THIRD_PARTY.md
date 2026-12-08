# Afhankelijkheden van derden

De licentie van VergunWijzer staat in [LICENSE](LICENSE). Pakketten van derden behouden hun eigen licenties. De exacte frontendversies staan in `frontend/composer.lock` en `frontend/package-lock.json`. De Python-afhankelijkheden staan in `quickscan/requirements.txt`. Filament- en Livewire-assets, waaronder het door Filament geleverde Inter-lettertype, komen via de leverancierspakketten bij de installatie.

Deze bronkopie bevat geen modelgewichten. De voorbeeldconfiguratie verwijst naar `gemma4:e4b`. Google vermeldt Apache 2.0 in de [Gemma 4-modelkaart](https://ai.google.dev/gemma/docs/core/model_card_4). Controleer bij gebruik of distributie van een model de voorwaarden van de exacte modelvariant en leverancier, zoals de [Gemma Terms of Use](https://ai.google.dev/gemma/terms) voor oudere Gemma-varianten.

De Nederlandse vertaaloverride voor Filament Shield valt onder de bijbehorende [MIT-vermelding](licenties/filament-shield-MIT.txt).

## Bestanden van derden in de bronkopie

- `quickscan/src/document_defaults/voorbeeld-referentie.docx` is het standaard referentiedocument van [pandoc](https://pandoc.org) (`reference.docx`, ongewijzigd). Dit bestand valt **niet** onder EUPL 1.2, maar onder de GPL, versie 2 of later, de hoofdlicentie van pandoc. Zie de [copyrightverklaring van pandoc](https://github.com/jgm/pandoc/blob/main/COPYRIGHT) en de [GPL 2.0](https://www.gnu.org/licenses/old-licenses/gpl-2.0.html). QuickScan gebruikt het alleen als stijlbron bij het omzetten van HTML naar Word. Een eigen referentiedocument in `quickscan/src/storage/example/example.docx` krijgt voorrang; dan wordt dit bestand niet meer gebruikt en kun je het verwijderen.
- `quickscan/src/document_defaults/voorbeeld-brief.docx` en `voorbeeld-brief-bedrijf.docx` zijn gemaakt met [python-docx](https://github.com/python-openxml/python-docx) (MIT-licentie, Copyright (c) 2013 Steve Canny) en bevatten het standaardsjabloon daarvan als basis. De tekst en de plaatsaanduidingen zijn van VergunWijzer.

## Delen die van Laravel en Laravel Sail afkomstig zijn

De frontend is gebouwd op het Laravel-skelet. Bestanden zoals `frontend/artisan`, `frontend/bootstrap/app.php`, `frontend/public/index.php`, de standaardconfiguratie in `frontend/config/` en de Docker-bestanden onder `frontend/docker/` (Laravel Sail) zijn afkomstig van Laravel en vallen onder de MIT-licentie, Copyright (c) Taylor Otwell. De licentietekst staat in [licenties/laravel-MIT.txt](licenties/laravel-MIT.txt).

## Bibliotheken die de browser tijdens het gebruik ophaalt

De kaart en de teksteditor laden hun bibliotheken bij het openen van een pagina van een CDN. Ze staan niet in de lockbestanden en zijn niet meegeleverd; zonder internetverbinding werken de kaart en de editor niet.

| Bibliotheek | Versie | Licentie | Waar |
|---|---|---|---|
| [Leaflet](https://leafletjs.com) | 1.9.3 | BSD-2-Clause | `frontend/resources/views/components/map.blade.php` (unpkg) |
| [Turf.js](https://turfjs.org) | 7.5.1 | MIT | idem (unpkg) |
| [Quill](https://quilljs.com) | 2.0.3 | BSD-3-Clause | `frontend/resources/views/forms/components/quill-editor.blade.php` (jsDelivr) |

De verwijzingen hebben een integriteitshash (SRI) en een vaste versie: de browser weigert een gewijzigd bestand. Wie de pagina's zonder externe verbindingen wil gebruiken, kan de bibliotheken zelf bundelen en de verwijzingen in die twee bestanden aanpassen.

## Bibliotheken onder de LGPL

Twee afhankelijkheden vallen onder de LGPL: `phpoffice/phpword` (LGPL-3.0, frontend) en `docxtpl` (LGPL-2.1, QuickScan). Ze worden bij de installatie als losse pakketten opgehaald en niet in deze repository meegeleverd of aangepast. Wie ze zelf meelevert in een gebouwd product, moet de LGPL-voorwaarden naleven, waaronder het vervangbaar houden van de bibliotheek. Drie Nette-pakketten (`nette/php-generator`, `nette/schema`, `nette/utils`) bieden BSD-3-Clause, GPL-2.0 of GPL-3.0 aan; hier geldt BSD-3-Clause.

## Gegevensbronnen

QuickScan raadpleegt externe bronnen: het DSO, Ruimtelijke Plannen en PDOK. Die vallen niet onder deze licentie. Voor het DSO en Ruimtelijke Plannen heb je zelf een sleutel nodig en gelden de gebruiksvoorwaarden van de aanbieder. Controleer die voordat je ze in productie gebruikt. De regelteksten die de bronnen leveren, zijn niet meegeleverd.

## Programma's in de images

De Docker-images installeren bij het bouwen programma's die onder eigen licenties vallen, onder meer pandoc (GPL-2.0+) in de QuickScan-image en ffmpeg en PHP-extensies in de frontend-image. Ze zitten niet in deze repository. Wie de gebouwde images zelf verspreidt, moet de voorwaarden van die onderdelen naleven.

