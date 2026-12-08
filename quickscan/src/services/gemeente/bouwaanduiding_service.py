import json
import logging
import os

import requests
from pyproj import Transformer
from shapely.geometry import Point, shape

from src import app_config
from src.services.request_budget import RequestBudgetExceeded, bounded_timeout

from .ruimtelijke_plannen_service import RPService


class BouwaanduidingService:
    """
    Service voor het ophalen van bouwaanduidingen op basis van adressen.
    """

    def __init__(self):
        # Transformer voor WGS84 naar RD coordinaten
        self.transformer = Transformer.from_crs("EPSG:4326", "EPSG:28992", always_xy=True)

        # Pad naar de JSON bestanden met bouwvlakken
        base_path = os.path.dirname(os.path.abspath(__file__))
        # Ga drie levels omhoog: gemeente -> services -> src -> root
        project_root = os.path.dirname(os.path.dirname(os.path.dirname(base_path)))

        # Cache directory voor JSON bestanden
        self.cache_dir = os.path.join(project_root, "cache")
        if not os.path.exists(self.cache_dir):
            os.makedirs(self.cache_dir)

    def _get_known_plan_ids(self) -> list[str]:
        """
        Return bekende plan IDs die we willen cachen.
        """
        return app_config.gemeente("bouwvlak_plan_ids")

    def _ensure_bouwvlakken_cached(self):
        """
        Zorg ervoor dat alle bouwvlakken JSON bestanden in de cache staan.
        Download ze via API als ze nog niet bestaan.
        """
        plan_ids = self._get_known_plan_ids()

        for plan_id in plan_ids:
            file_name = f"{plan_id}_bouw_vlakken.json"
            file_path = os.path.join(self.cache_dir, file_name)

            if not os.path.exists(file_path):


                try:
                    # Haal bouwvlakken op via RPService
                    bouwvlakken_data = RPService.get_bouw_vlakken(plan_id)

                    # Sla op in cache
                    with open(file_path, 'w', encoding='utf-8') as f:
                        json.dump(bouwvlakken_data, f, indent=2, ensure_ascii=False)



                except RequestBudgetExceeded:
                    raise
                except Exception as e:
                    logging.warning("Failed to download bouwvlakken for %s: %s", plan_id, type(e).__name__)

    def _get_all_bouwvlakken_files(self) -> list[str]:
        """
        Haal alle bouwvlakken JSON bestanden op uit de cache directory.
        Download ze eerst als ze nog niet bestaan.

        Returns:
            List van absolute paden naar alle *bouw_vlakken.json bestanden
        """
        # Zorg eerst dat alle bekende bestanden in cache staan
        self._ensure_bouwvlakken_cached()

        bouwvlakken_files = []

        if os.path.exists(self.cache_dir):
            for filename in os.listdir(self.cache_dir):
                if filename.endswith("_bouw_vlakken.json"):
                    file_path = os.path.join(self.cache_dir, filename)
                    bouwvlakken_files.append(file_path)

        return sorted(bouwvlakken_files)  # Sorteer voor consistentie

    def geocode_address(self, address: str) -> dict | None:
        """
        Converteer een adres naar WGS84 coordinaten via de PDOK Locatieserver.

        Args:
            address: Het adres om te geocoden

        Returns:
            Dict met lat, lon en andere informatie, of None als niet gevonden
        """
        try:
            # PDOK Locatieserver API
            url = "https://api.pdok.nl/bzk/locatieserver/search/v3_1/suggest"
            params = {
                "q": address,
                "rows": 1,
                "fl": "*"
            }

            response = requests.get(
                url,
                params=params,
                timeout=bounded_timeout((5, 10)),
            )
            response.raise_for_status()

            data = response.json()

            if data.get("response", {}).get("docs"):
                doc = data["response"]["docs"][0]

                # Extract coordinaten
                centroide = doc.get("centroide_ll", "")
                if centroide:
                    # Formaat: "POINT(4.123456 52.123456)"
                    coords_str = centroide.replace("POINT(", "").replace(")", "")
                    lon, lat = map(float, coords_str.split())

                    result = {
                        "lat": lat,
                        "lon": lon,
                        "display_name": doc.get("weergavenaam", ""),
                        "type": doc.get("type", ""),
                        "score": doc.get("score", 0),
                        "gemeente": doc.get("gemeentenaam", ""),
                        "provincie": doc.get("provincienaam", "")
                    }

                    return result

            return None

        except RequestBudgetExceeded:
            raise
        except Exception:
            return None

    def find_bouwvlak(
        self,
        address: str,
        geocode_result: dict | None = None,
    ) -> dict | None:
        """
        Zoek het bouwvlak waarin een adres valt.
        """
        # Geocodeer het adres
        geocode_result = geocode_result or self.geocode_address(address)
        if not geocode_result:
            return None

        # Maak een punt van de coördinaten
        address_point = Point(geocode_result["lon"], geocode_result["lat"])

        # Haal alle beschikbare bouwvlakken bestanden op
        bouwvlakken_files = self._get_all_bouwvlakken_files()

        # Doorzoek alle bouwvlakken bestanden
        for file_path in bouwvlakken_files:
            result = self._search_bouwvlakken_in_file(file_path, address_point, address)
            if result:
                return result

        return None

    def _search_bouwvlakken_in_file(self, file_path: str, address_point: Point, address: str) -> dict | None:
        """
        Zoek door een specifiek bouwvlakken bestand voor intersectie met het adres punt.

        Args:
            file_path: Pad naar het JSON bestand
            address_point: Shapely Point object met de adres coördinaten
            address: Origineel adres (voor debug info)

        Returns:
            Dict met bouwvlak informatie als gevonden, anders None
        """
        try:
            with open(file_path, encoding='utf-8') as f:
                data = json.load(f)

            bouwvlak_count = 0
            geometrie_count = 0

            # Doorzoek alle items in de data
            for item in data:
                if "_embedded" in item and "bouwvlakken" in item["_embedded"]:
                    bouwvlakken_in_item = item["_embedded"]["bouwvlakken"]
                    bouwvlak_count += len(bouwvlakken_in_item)

                    for bouwvlak in bouwvlakken_in_item:
                        # Controleer of dit bouwvlak geometrie heeft (direct op bouwvlak level)
                        if "geometrie" in bouwvlak:
                            geometrie_count += 1
                            geom_data = bouwvlak["geometrie"]

                            # Maak een shapely geometrie object
                            polygon = shape(geom_data)

                            # Controleer of het punt binnen de polygon valt
                            if polygon.contains(address_point):
                                # Zoek bouwaanduidingen in dit bouwvlak
                                bouwaanduidingen = []
                                if "_embedded" in bouwvlak and "bouwaanduidingen" in bouwvlak["_embedded"]:
                                    bouwaanduidingen = bouwvlak["_embedded"]["bouwaanduidingen"]


                                return {
                                    "bouwvlak_id": bouwvlak.get("identificatie", ""),
                                    "bouwvlak_naam": bouwvlak.get("naam", ""),
                                    "bouwaanduidingen": bouwaanduidingen,
                                    "source_file": os.path.basename(file_path),
                                    "address_searched": address
                                }

            return None

        except Exception as e:
            logging.warning("Error reading %s: %s", file_path, type(e).__name__)
            return None

    def get_bouwaanduiding_for_address(self, address: str) -> dict:
        """
        Hoofdfunctie: haal bouwaanduidingen op voor een adres.

        Args:
            address: Het adres om op te zoeken

        Returns:
            Dict met alle informatie en debug data
        """
        result = {
            "input_address": address,
            "steps": [],
            "success": False
        }

        try:
            # Step 1: Geocoding
            geocode_result = self.geocode_address(address)
            step1 = {
                "step": "geocoding",
                "success": geocode_result is not None,
                "data": geocode_result
            }
            result["steps"].append(step1)

            if not geocode_result:
                result["error"] = "Address not found"
                return result

            # Step 2: Find bouwvlak
            bouwvlak_result = self.find_bouwvlak(address, geocode_result)
            bouwvlakken = [bouwvlak_result] if bouwvlak_result else []

            step2 = {
                "step": "bouwvlak_search",
                "success": len(bouwvlakken) > 0,
                "found_count": len(bouwvlakken),
                "data": bouwvlakken
            }
            result["steps"].append(step2)

            # Step 3: Extracteer bouwaanduidingen
            all_bouwaanduidingen = []
            for bouwvlak in bouwvlakken:
                all_bouwaanduidingen.extend(bouwvlak.get("bouwaanduidingen", []))

            step3 = {
                "step": "extract_bouwaanduidingen",
                "success": len(all_bouwaanduidingen) > 0,
                "count": len(all_bouwaanduidingen),
                "data": all_bouwaanduidingen
            }
            result["steps"].append(step3)

            # Final result
            result["final_result"] = {
                "address": geocode_result["display_name"],
                "coordinates": {
                    "lat": geocode_result["lat"],
                    "lon": geocode_result["lon"]
                },
                "bouwvlakken_count": len(bouwvlakken),
                "bouwaanduidingen": all_bouwaanduidingen,
                "bouwaanduiding_types": list({
                    b.get("naam", "") for b in all_bouwaanduidingen
                }),
                "labels": list({
                    b.get("labelInfo", "") for b in all_bouwaanduidingen
                })
            }

            result["success"] = len(all_bouwaanduidingen) > 0

            return result

        except RequestBudgetExceeded:
            raise
        except Exception as e:
            result["error"] = str(e)
            return result
