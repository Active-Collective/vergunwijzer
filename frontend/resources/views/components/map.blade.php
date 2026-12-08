<div class="map-container" style="display: flex; gap: 20px;">
    <div id="map" wire:ignore></div>
</div>

<script src="https://unpkg.com/leaflet@1.9.3/dist/leaflet.js" integrity="sha384-okbbMvvx/qfQkmiQKfd5VifbKZ/W8p1qIsWvE1ROPUfHWsDcC8/BnHohF7vPg2T6" crossorigin="anonymous"></script>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.3/dist/leaflet.css" integrity="sha384-o/2yZuJZWGJ4s/adjxVW71R+EO/LyCwdQfP5UWSgX/w87iiTXuvDZaejd3TsN7mf" crossorigin="anonymous" />
<script src="https://unpkg.com/@turf/turf@7.5.1/turf.min.js" integrity="sha384-fGlxiSRJe28xk/Jqxiwk1lJzlwiZLAfpkOuvvnvBwtEyeDyoBW86I0nQK4OLmZ5M" crossorigin="anonymous"></script>

<script>
    let bouwvlakLayers = []; //array om de bouwvlakken in op te slaan
    let bouwvlakkenVisibility = {}; //zichtbaarheid van het bouwvlak

            let coordinates = @json($coordinates);
            let coordinatesType = @json($coordinatesType);
            let monument = @json($isMonument);
            let buildPlanes = @json($buildPlanes);

            const hasCoordinates = coordinatesType === 'Point'
                ? coordinates && Number.isFinite(coordinates.lat) && Number.isFinite(coordinates.lng)
                : coordinates && coordinates.length > 0;

            if (hasCoordinates) {
                // loop trough coordinates and check if they are valid

                var coordsArray = [];

                if (coordinatesType === 'Point') {
                    coordsArray.push([[coordinates]]);
                } else if (coordinatesType === 'multipolygon') {
                    coordinates.forEach((coord, index) => {
                        coordsArray.push(coord);
                    });
                } else {
                    coordsArray.push(coordinates);
                }

                // Scrollwiel zoomt pas na klikken in de kaart; anders kaapt de kaart het scrollen van de pagina.
                var map = L.map('map', { scrollWheelZoom: false });
                map.on('click', () => map.scrollWheelZoom.enable());
                map.on('mouseout', () => map.scrollWheelZoom.disable());
                // Breedte verandert na het laden (layout, zijbalk): anders blijven er grijze vlakken zonder
                // tegels en staat de locatie scheef. Opnieuw centreren tot de gebruiker zelf de kaart beweegt.
                let gebruikerBewoog = false;
                ['mousedown', 'wheel', 'touchstart', 'keydown'].forEach((e) =>
                    document.getElementById('map').addEventListener(e, () => gebruikerBewoog = true, { once: true, passive: true }));
                // ponytail: een paar keer na het laden opnieuw meten (CSS kan later binnenkomen, zoals via Vite),
                // plus bij een venstergrootte-wijziging. ResizeObserver als upgrade als dit niet volstaat.
                const herpas = () => {
                    map.invalidateSize();
                    if (!gebruikerBewoog && typeof centreerOpLocatie === 'function') centreerOpLocatie();
                };
                [300, 1000, 2500].forEach((ms) => setTimeout(herpas, ms));
                window.addEventListener('resize', herpas);
                // Stap of tabblad wisselen, zijbalk in- of uitklappen: de kaart was verborgen (breedte 0) of heeft een andere
                // breedte gekregen. Meet opnieuw zodra het element zelf van grootte verandert .
                if (typeof ResizeObserver !== 'undefined') new ResizeObserver(() => herpas()).observe(document.getElementById('map'));
                document.addEventListener('visibilitychange', () => { if (!document.hidden) setTimeout(herpas, 50); });

                var generalLegend = L.control({ position: 'topright' });

                // Ingeklapt: anders bedekt de legenda met vlakkenlijst een groot deel van de kaart.
                generalLegend.onAdd = function (map) {
                    var div = L.DomUtil.create('div', 'info legend');
                    div.style.backgroundColor = 'white';
                    div.style.padding = '6px 10px';
                    div.style.borderRadius = '5px';
                    div.style.fontSize = '12px';
                    div.style.maxWidth = '260px';

                    div.innerHTML = `
                        <details class="map-legenda">
                            <summary style="cursor: pointer; font-weight: 600;">Legenda</summary>
                            <div style="margin-top: 6px;">
                                <i style="background: green; width: 10px; height: 10px; display: inline-block;"></i> Locatie aanvraag<br>
                                <i style="background: grey; width: 10px; height: 10px; display: inline-block;"></i> Bouwvlakken<br>
                            </div>
                        </details>
                    `;
                    L.DomEvent.disableClickPropagation(div);
                    L.DomEvent.disableScrollPropagation(div);
                    return div;
                };

                generalLegend.addTo(map);

                // PDOK (Kadaster): gratis en zonder API-key. CARTO vraagt inmiddels een key en
                // toonde alleen nog "API KEY REQUIRED"-tegels.
                const pdokAttribution = 'Kaartgegevens &copy; <a href="https://www.kadaster.nl">Kadaster</a> / <a href="https://www.pdok.nl">PDOK</a>';
                const baseLayers = {
                    'Kaart': L.tileLayer('https://service.pdok.nl/brt/achtergrondkaart/wmts/v2_0/standaard/EPSG:3857/{z}/{x}/{y}.png', {
                        attribution: pdokAttribution,
                        maxNativeZoom: 19,
                        maxZoom: 21,
                    }),
                    'Luchtfoto': L.tileLayer('https://service.pdok.nl/hwh/luchtfotorgb/wmts/v1_0/Actueel_orthoHR/EPSG:3857/{z}/{x}/{y}.jpeg', {
                        attribution: pdokAttribution,
                        maxNativeZoom: 19,
                        maxZoom: 21,
                    }),
                };
                const overlays = {
                    'Perceelgrenzen': L.tileLayer.wms('https://service.pdok.nl/kadaster/kadastralekaart/wms/v5_0', {
                        layers: 'Perceel',
                        format: 'image/png',
                        transparent: true,
                        maxZoom: 21,
                        attribution: pdokAttribution,
                    }),
                };
                baseLayers['Kaart'].addTo(map);
                L.control.layers(baseLayers, overlays, { position: 'topleft' }).addTo(map);


                let polygons = []
                coordsArray.forEach((coords) => {
                    coords.forEach((coordArr) => {
                        if (coordinatesType === 'Point') {
                            polygons.push(L.circleMarker(
                                [coordinates.lat, coordinates.lng],
                                { color: 'green', fillColor: 'green', fillOpacity: 0.5, radius: 8 }
                            ).addTo(map));
                            return;
                        }

                        if (coordinatesType === 'MultiPolygon') {
                            coordArr =  coordArr[0];
                        }

                        let polygonCoordinates = coordArr.map(coord => [coord.lat, coord.lng]);
                         polygons.push(L.polygon(polygonCoordinates, {
                            color: 'green',
                            fillColor: 'green',
                            fillOpacity: 0.5,
                        }).addTo(map));

                    });
                });



                // Midden van alle percelen samen, met wat ruimte eromheen; een punt op vaste zoom.
                var centreerOpLocatie = function () {
                    if (coordinatesType === 'Point') {
                        map.setView([coordinates.lat, coordinates.lng], 17);
                        return;
                    }
                    const grenzen = L.featureGroup(polygons).getBounds();
                    if (grenzen.isValid()) {
                        map.fitBounds(grenzen, { padding: [150, 150], maxZoom: 17 });
                    }
                };
                centreerOpLocatie();

                // Build a buffered polygon from the actual parcel outline for clipping buildPlanes
                let parcelTurfPolygon = null;
                if (coordinatesType !== 'Point') {
                    try {
                        // coordsArray[0][0] = outer ring of first parcel polygon (works for both Polygon and MultiPolygon)
                        let firstRing = coordsArray[0][0];
                        let lngLatRing = firstRing.map(c => [c.lng, c.lat]);
                        // Ensure ring is closed
                        if (lngLatRing.length > 0) {
                            let f = lngLatRing[0], l = lngLatRing[lngLatRing.length - 1];
                            if (f[0] !== l[0] || f[1] !== l[1]) lngLatRing.push(f);
                        }
                        if (lngLatRing.length >= 4) {
                            let parcelPoly = turf.polygon([lngLatRing]);
                            parcelTurfPolygon = parcelPoly;
                        }
                    } catch (e) {
                        console.warn('Kon perceelpolygoon niet opbouwen voor clipping:', e);
                    }
                }

                var legend = L.control({ position: 'bottomleft' });

                legend.onAdd = function (map) {
                    var div = L.DomUtil.create('div', 'info legend');
                    div.style.backgroundColor = 'white';
                    div.style.padding = '10px';
                    div.style.borderRadius = '5px';

                    div.innerHTML = monument && monument.monument_on_address && monument.applying_types.length > 0 //haalt de monumentnamen op uit "applying types" in de regelteksten json
                        ? `<strong>Monumentaal pand:</strong><br>${monument.applying_types.join('<br>')}`
                        : '<strong>Geen monument</strong>'; //als er geen applying types zijn dan geeft hij "Geen monument" weer in de legenda

                    return div;
                };

                legend.addTo(map);

                if (buildPlanes && Array.isArray(buildPlanes)) {
                    // add header to list
                    let buildPlaneHeader = document.createElement('h3');
                    buildPlaneHeader.classList.add('build-plane-header');
                    buildPlaneHeader.innerText = 'Toon vlakken op de kaart';

                    let buildPlaneList = document.createElement('ul');
                    buildPlaneList.classList.add('build-planes-list');
                    buildPlaneList.style.listStyleType = 'none';
                    buildPlaneList.style.paddingLeft = '0';

                buildPlanes.forEach(function(result, index) {
                    if (result.geometrie && result.geometrie.coordinates) {
                        let bouwvlakCoordinates = result.geometrie.coordinates;

                        if (Array.isArray(bouwvlakCoordinates[0])) {
                            bouwvlakCoordinates = bouwvlakCoordinates[0];
                        }

                        // Default Leaflet coords [lat, lng]
                        let polygonCoordinatesBouwvlak = bouwvlakCoordinates.map(coord => [coord[1], coord[0]]);

                        // Clip to actual parcel polygon + 25m buffer using Turf.js
                        if (parcelTurfPolygon) {
                            try {
                                let lngLatCoords = bouwvlakCoordinates.map(c => [c[0], c[1]]);
                                // Ensure ring is closed
                                if (lngLatCoords.length > 0) {
                                    let first = lngLatCoords[0], last = lngLatCoords[lngLatCoords.length - 1];
                                    if (first[0] !== last[0] || first[1] !== last[1]) {
                                        lngLatCoords.push(lngLatCoords[0]);
                                    }
                                }
                                if (lngLatCoords.length >= 4) {
                                    let vlakTurf = turf.polygon([lngLatCoords]);
                                    let clipped = turf.intersect(turf.featureCollection([vlakTurf, parcelTurfPolygon]));
                                    if (clipped && clipped.geometry) {
                                        let clippedCoords;
                                        if (clipped.geometry.type === 'Polygon') {
                                            clippedCoords = clipped.geometry.coordinates[0];
                                        } else if (clipped.geometry.type === 'MultiPolygon') {
                                            clippedCoords = clipped.geometry.coordinates[0][0];
                                        }
                                        if (clippedCoords && clippedCoords.length > 2) {
                                            polygonCoordinatesBouwvlak = clippedCoords.map(c => [c[1], c[0]]);
                                        }
                                    }
                                }
                            } catch (e) {
                                console.warn('Clipping mislukt voor "' + result.naam + '", origineel wordt gebruikt:', e);
                            }
                        }

                        // Compute color: red (0°) → blue (240°)
                        let totalBouwvlakken = buildPlanes.length;
                        let hueStart = 0; // red
                        let hueEnd = 240; // blue
                        let hueStep = (hueEnd - hueStart) / Math.max(totalBouwvlakken - 1, 1);
                        let currentHue = hueStart + hueStep * index;
                        let bouwvlakColor = `hsl(${currentHue}, 100%, 35%)`; // stroke
                        let bouwvlakFillColor = `hsl(${currentHue}, 100%, 50%)`; // fill

                        let bouwvlakPolygon = L.polygon(polygonCoordinatesBouwvlak, {
                            color: bouwvlakColor,
                            fillColor: bouwvlakFillColor,
                            fillOpacity: 0.3
                        });

                        bouwvlakkenVisibility[index] = false;

                        // Create checkbox + color square + label
                        let listItem = document.createElement('li');
                        // Selectievakje, kleurvlak en tekst op één lijn; bij een lange naam loopt alleen de tekst door.
                        listItem.style.display = 'flex';
                        listItem.style.alignItems = 'flex-start';
                        listItem.style.gap = '0.4rem';
                        listItem.style.margin = '0.2rem 0';

                        let checkbox = document.createElement('input');
                        checkbox.type = 'checkbox';
                        checkbox.id = `bouwvlak-checkbox-${index}`;
                        checkbox.classList.add('build-plane-checkbox');
                        checkbox.style.flexShrink = '0';
                        checkbox.style.margin = '0.15rem 0 0';

                        let label = document.createElement('label');
                        label.htmlFor = checkbox.id;
                        label.style.display = 'flex';
                        label.style.alignItems = 'flex-start';
                        label.style.gap = '0.3rem';
                        label.style.lineHeight = '1.3';

                        let colorSquare = document.createElement('span');
                        colorSquare.style.display = 'inline-block';
                        colorSquare.style.width = '12px';
                        colorSquare.style.height = '12px';
                        colorSquare.style.backgroundColor = bouwvlakFillColor;
                        colorSquare.style.flexShrink = '0';
                        colorSquare.style.marginTop = '0.2rem';
                        colorSquare.style.border = '1px solid #ccc';
                        colorSquare.style.borderRadius = '2px';

                        label.appendChild(colorSquare);
                        label.appendChild(document.createTextNode(result.naam));

                        // Toggle polygon on checkbox change
                        checkbox.addEventListener('change', function (event) {
                            event.stopPropagation();
                            event.preventDefault();

                            if (checkbox.checked) {
                                map.addLayer(bouwvlakPolygon);
                            } else {
                                map.removeLayer(bouwvlakPolygon);
                            }

                            bouwvlakkenVisibility[index] = checkbox.checked;
                        });

                        listItem.appendChild(checkbox);
                        listItem.appendChild(label);
                   
                        buildPlaneList.appendChild(listItem);

                        bouwvlakLayers.push(bouwvlakPolygon);
                    }
                });
                    const legendElement = document.querySelector('.map-legenda > div');
                    if (legendElement) {
                        legendElement.appendChild(buildPlaneHeader);

                        if (buildPlaneList.children.length > 0) {
                            legendElement.appendChild(buildPlaneList);
                        } else {
                            let noItemsMessage = document.createElement('p');
                            noItemsMessage.innerText = 'Geen bouwvlakken gevonden.';
                            noItemsMessage.style.fontStyle = 'italic';
                            noItemsMessage.style.color = '#666';
                            legendElement.appendChild(noItemsMessage);
                        }
                    }
                } else {
                    console.error('Geen bouw_vlakken_results gevonden of de structuur is incorrect.');
                }


            } else {
                console.error('Geen geldige coördinaten beschikbaar.');
            }
</script>
