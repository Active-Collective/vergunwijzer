import asyncio
import json
import logging
import math
import re
import time

import xmltodict
from flask import Blueprint, jsonify, request
from pyproj import Transformer
from shapely.geometry import MultiPolygon, Point, Polygon
from werkzeug.exceptions import ClientDisconnected

from src import app_config
from src.controllers.config_controller import ongeldig
from src.services.dso.gebiedsregels.dso_geo_service import DSOGeoService
from src.services.dso.gebiedsregels.geocoordinates_conversion import GeocoordinatesConversion
from src.services.gemeente.bestemmingsplan_geo_service import BestemmingsplanGeoService
from src.services.gemeente.bouwaanduiding_service import BouwaanduidingService
from src.services.gemeente.ruimtelijke_plannen_service import (
    RPService,
    RPUpstreamError,
    upstream_error,
)
from src.services.monumenten_service import MonumentenService
from src.services.request_budget import (
    RequestBudgetExceeded,
    get_request_metrics,
    record_phase_duration,
    request_budget_available,
    reset_request_budget,
    start_request_budget,
)

regelteksten_bp = Blueprint('regelteksten', __name__, url_prefix='/api')


class UnsupportedLocationGeometry(ValueError):
    pass


class MissingProjectLocation(ValueError):
    pass


def plan_regels_url(plan):
    """Pagina met de regels van een plan op ruimtelijkeplannen.nl, of None."""
    for onderdeel in plan.get("heeftOnderdelen") or []:
        if isinstance(onderdeel, dict) and onderdeel.get("type") == "regels":
            return next(iter(onderdeel.get("externeReferenties") or []), None)
    return None


def xml_text(value):
    if isinstance(value, dict):
        return value.get("#text", "")
    return value


def location_coordinates(value, geometry, require_crs=False):
    value_attributes = value if isinstance(value, dict) else {}
    sources = [geometry, value_attributes]
    supported = {
        "EPSG:4258": "EPSG:4258",
        "urn:ogc:def:crs:EPSG::4258": "EPSG:4258",
        "EPSG:4326": "EPSG:4326",
        "urn:ogc:def:crs:EPSG::4326": "EPSG:4326",
    }
    declarations = [source["@srsName"] for source in sources if source.get("@srsName")]
    if any(not isinstance(crs, str) or crs not in supported for crs in declarations):
        raise UnsupportedLocationGeometry("Unsupported coordinate reference system")
    declared_crs = {supported[crs] for crs in declarations}
    if len(declared_crs) > 1:
        raise UnsupportedLocationGeometry("Conflicting coordinate reference systems")
    if require_crs and not declared_crs:
        raise UnsupportedLocationGeometry("Derived coordinates require an explicit CRS")
    crs = next(iter(declared_crs), "EPSG:4326")
    if any(str(source.get("@srsDimension", "2")) != "2" for source in sources):
        raise UnsupportedLocationGeometry("Only two-dimensional EPSG:4258/4326 coordinates are supported")
    try:
        coordinates = GeocoordinatesConversion.convert_coordinates(xml_text(value))
    except (ValueError, IndexError, AttributeError, TypeError) as error:
        raise UnsupportedLocationGeometry("Invalid location coordinates") from error
    if not coordinates or any(
        len(pair) != 2 or not all(math.isfinite(number) for number in pair)
        or not (-180 <= pair[0] <= 180 and -90 <= pair[1] <= 90)
        for pair in coordinates
    ):
        raise UnsupportedLocationGeometry("Invalid location coordinates")
    if crs == "EPSG:4258":
        transformer = Transformer.from_crs("EPSG:4258", "EPSG:4326", always_xy=True)
        coordinates = [list(transformer.transform(*pair, errcheck=True)) for pair in coordinates]
    return coordinates


def structured_upstream_errors(errors):
    structured = []

    for error in errors:
        payload = dict(error) if isinstance(error, dict) else {"error": str(error)}
        message = str(payload.get("error", ""))
        http_status = payload.get("http_status")
        if http_status is None:
            status_match = re.search(r"\b([45]\d{2})\b", message)
            http_status = int(status_match.group(1)) if status_match else None

        code = payload.get("code")
        if not code:
            if "timed out" in message.lower() or "timeout" in message.lower():
                code = "upstream_timeout"
            elif http_status == 429:
                code = "rate_limited"
            else:
                code = "upstream_error"

        retryable = payload.get("retryable")
        if not isinstance(retryable, bool):
            retryable = (
                code in {
                    "rate_limited",
                    "upstream_route_unavailable",
                    "upstream_timeout",
                }
                or (isinstance(http_status, int) and http_status >= 500)
            )

        payload.update({
            "service": payload.get("service", "dso"),
            "phase": payload.get(
                "phase",
                "retrieve_regeling" if payload.get("regeling_id") else "retrieve_geodata",
            ),
            "code": code,
            "plan_id": payload.get("plan_id"),
            "http_status": http_status,
            "retryable": retryable,
        })
        structured.append(payload)

    return structured


def optional_error(phase, code, error=None, retryable=True):
    payload = {
        "service": "quickscan",
        "phase": phase,
        "code": code,
        "plan_id": None,
        "http_status": None,
        "retryable": retryable,
    }
    if error:
        payload["error"] = str(error)

    return payload


def has_text_payload(value):
    if isinstance(value, str):
        return bool(value.strip())
    if isinstance(value, dict):
        return any(has_text_payload(item) for item in value.values())
    if isinstance(value, list):
        return any(has_text_payload(item) for item in value)

    return False


def has_usable_rule_data(
    plan_ids,
    dso_results,
    municipality_results,
    bestemmingsvlakken,
    besluitvlakken,
):
    if not plan_ids:
        return True
    if has_text_payload(dso_results) or has_text_payload(municipality_results):
        return True

    for result in bestemmingsvlakken + besluitvlakken:
        for key in ("teksten", "functieaanduidingen", "besluitsubvlakken"):
            if has_text_payload(result.get(key, [])):
                return True

    return False


@regelteksten_bp.route('/get_regelteksten', methods=['POST'])
def get_regelteksten():
    # Multipart: de instellingen van Laravel zitten als JSON in het formulierveld `instellingen`.
    try:
        instellingen = json.loads(request.form.get('instellingen') or 'null')
    except ClientDisconnected as error:
        logging.warning("Client disconnected while uploading request: %s", error)
        return jsonify({"error": "Client disconnected while uploading request"}), 400
    except ValueError:
        instellingen = None
    try:
        with app_config.gebruik(instellingen):
            return _get_regelteksten()
    except app_config.ConfigOngeldig as fout:
        return ongeldig(fout)


def _get_regelteksten():
    started_at = time.monotonic()
    budget_token = start_request_budget(85)
    current_phase = "input_validation"
    try:
        logging.info(
            "get_regelteksten called: content_type=%s content_length=%s files=%s form_keys=%s args_keys=%s",
            request.content_type,
            request.content_length,
            list(request.files.keys()),
            list(request.form.keys()),
            list(request.args.keys()),
        )
        file = request.files.get('xml_file')
        if not file:
            logging.warning("No xml_file in request.files")
            return jsonify({
                "error": "XML file is required",
                "errors": [{
                    "service": "quickscan",
                    "phase": current_phase,
                    "code": "xml_required",
                    "retryable": False,
                }],
                "result_status": "unusable",
                "advice_eligible": False,
            }), 400

        logging.info(
            "XML file received: filename=%s content_type=%s mimetype=%s",
            file.filename,
            file.content_type,
            file.mimetype,
        )
        file_content = file.read()
        logging.info("XML file content length: %s bytes", len(file_content))
        if not file_content:
            logging.warning(f"File content is empty (0 bytes). filename='{file.filename}', mimetype='{file.mimetype}'")
            return jsonify({
                "error": "XML file is empty",
                "errors": [{
                    "service": "quickscan",
                    "phase": current_phase,
                    "code": "empty_xml",
                    "retryable": False,
                }],
                "result_status": "unusable",
                "advice_eligible": False,
            }), 400

        try:
            xml_dict = xmltodict.parse(file_content)
        except (ClientDisconnected, ConnectionResetError, RequestBudgetExceeded):
            raise
        except Exception as xml_error:
            logging.warning(
                "Failed to parse XML: %s; filename=%s content_length=%s",
                str(xml_error),
                file.filename,
                len(file_content),
            )
            return jsonify({
                "error": f"Invalid XML: {str(xml_error)}",
                "errors": [{
                    "service": "quickscan",
                    "phase": current_phase,
                    "code": "invalid_xml",
                    "retryable": False,
                }],
                "result_status": "unusable",
                "advice_eligible": False,
            }), 400
        try:
            verzoek_data = xml_dict['imam:verzoekXML']['imam:verzoek']
            if "vx:projectlocatie" in verzoek_data:
                if "vx:projectlocaties" in verzoek_data:
                    raise UnsupportedLocationGeometry("Multiple project location representations are ambiguous")
                projectlocaties_data = verzoek_data["vx:projectlocatie"]
            else:
                projectlocaties_data = verzoek_data["vx:projectlocaties"]["vx:projectlocatie"]
        except (KeyError, TypeError) as missing:
            raise MissingProjectLocation(
                f"Aanvraag bevat geen projectlocatie (ontbrekend element: {missing})"
            ) from missing

        if not isinstance(projectlocaties_data, dict):
            raise UnsupportedLocationGeometry("Exactly one project location is required")

        if "vx:adresaanduiding" in projectlocaties_data:
            adres = projectlocaties_data["vx:adresaanduiding"]
            opgegeven_adres_huisnummer = adres.get("vx:opgegevenAdresHuisnummer", "")
            opgegeven_adres_postcode = adres.get("vx:opgegevenAdresPostcode", "")
            opgegeven_adres_straatnaam = adres.get("vx:opgegevenAdresStraatnaam", "")
            opgegeven_adres_woonplaatsnaam = adres.get("vx:opgegevenAdresWoonplaatsNaam", "")
        else:
            opgegeven_adres_huisnummer=""
            opgegeven_adres_postcode=""
            opgegeven_adres_straatnaam=""
            opgegeven_adres_woonplaatsnaam=""

        derived_coordinates = "vx:coordinatenAfgeleid" in projectlocaties_data
        if derived_coordinates and "vx:coordinatenEtrs" in projectlocaties_data:
            raise UnsupportedLocationGeometry("Multiple coordinate representations are ambiguous")
        coordinates_data = projectlocaties_data.get(
            "vx:coordinatenAfgeleid" if derived_coordinates else "vx:coordinatenEtrs", {}
        )
        if not isinstance(coordinates_data, dict):
            raise UnsupportedLocationGeometry("Invalid location geometry")
        if "ic:puntlocatie" in coordinates_data and "ic:vlaklocatie" in coordinates_data:
            raise UnsupportedLocationGeometry("Multiple location geometries are ambiguous")
        if "ic:puntlocatie" in coordinates_data:
            point = coordinates_data["ic:puntlocatie"]
            if not isinstance(point, dict):
                raise UnsupportedLocationGeometry("Invalid point location")
            converted_coordinates = location_coordinates(point.get("gml:pos", ""), point, derived_coordinates)
            if len(converted_coordinates) != 1:
                raise UnsupportedLocationGeometry("Point location must contain one coordinate")

            longitude, latitude = converted_coordinates[0]
            location_geometry = Point(longitude, latitude)
            geo_dict = {
                "geo": {
                    "geometrie": {
                        "type": "Point",
                        "coordinates": [longitude, latitude],
                    },
                    "spatialOperator": "intersects",
                }
            }
            location = [(longitude, latitude)]
            map_data = {
                "type": "Point",
                "coordinates": {"lat": latitude, "lng": longitude},
            }
        elif "ic:vlaklocatie" in coordinates_data:
            surface = coordinates_data["ic:vlaklocatie"]
            if not isinstance(surface, dict) or "gml:surfaceMember" not in surface:
                raise UnsupportedLocationGeometry("Invalid surface location")
            surface_members = surface["gml:surfaceMember"]
            if not isinstance(surface_members, list):
                surface_members = [surface_members]
            if not surface_members:
                raise UnsupportedLocationGeometry("Surface location requires coordinates")

            all_coordinates = []
            for member in surface_members:
                try:
                    pos_list = member["gml:Polygon"]["gml:exterior"]["gml:LinearRing"]["gml:posList"]
                except (KeyError, TypeError) as error:
                    raise UnsupportedLocationGeometry("Invalid surface coordinates") from error
                converted_coordinates = location_coordinates(pos_list, surface, derived_coordinates)
                if len(converted_coordinates) < 3:
                    raise UnsupportedLocationGeometry("Surface location requires at least three coordinates")
                all_coordinates.append([converted_coordinates])

            geo_dict = GeocoordinatesConversion.get_geo_dict(all_coordinates)
            if len(all_coordinates) == 1:
                location = [(long, lat) for long, lat in converted_coordinates]
                location_geometry = Polygon(location)
                map_data = {
                    "type": "Polygon",
                    "coordinates": [[
                        {"lat": lat, "lng": lng}
                        for lng, lat in converted_coordinates
                    ]],
                }
            else:
                location = [
                    [(long, lat) for long, lat in polygon[0]]
                    for polygon in all_coordinates
                ]
                polygons = [Polygon(ring) for ring in location]
                location_geometry = MultiPolygon(polygons)
                map_data = {
                    "type": "MultiPolygon",
                    "coordinates": [
                        [[{"lat": lat, "lng": lng} for lng, lat in polygon[0]]]
                        for polygon in all_coordinates
                    ],
                }
        else:
            raise UnsupportedLocationGeometry(
                "Only point and surface locations are supported"
            )

        record_phase_duration("input_validation", time.monotonic() - started_at)
        current_phase = "plan_inventory"
        phase_started_at = time.monotonic()
        bestemmings_plan_identificaties = (
            BestemmingsplanGeoService.get_documentidentificaties_for_geometry(
                location_geometry
            )
        )
        bestemmings_plan_namen = []
        bestemmings_plan_links = {}
        bestemmings_plan_regels = {}
        errors = []
        manual_check_reasons = []
        overgeslagen_plan_ids = app_config.gemeente("overgeslagen_plan_ids")

        for bestemmings_plan_identificatie in bestemmings_plan_identificaties:
            if bestemmings_plan_identificatie in overgeslagen_plan_ids:
                continue

            try:
                bestemmings_plan = RPService.get_plan_by_id(
                    bestemmings_plan_identificatie,
                    False,
                )
                bestemmings_plan_naam = (
                    bestemmings_plan.get("naam")
                    if isinstance(bestemmings_plan, dict)
                    else None
                )
                if not isinstance(bestemmings_plan_naam, str) or not bestemmings_plan_naam:
                    raise RPUpstreamError(
                        "RP plan metadata does not contain a name",
                        plan_id=bestemmings_plan_identificatie,
                        phase="plan_metadata",
                        http_status=200,
                        code="upstream_error",
                        retryable=True,
                    )
                bestemmings_plan_namen.append(bestemmings_plan_naam)
                regels_url = plan_regels_url(bestemmings_plan)
                if regels_url:
                    bestemmings_plan_links[bestemmings_plan_naam] = regels_url
                    bestemmings_plan_regels[bestemmings_plan_identificatie] = (bestemmings_plan_naam, regels_url)
            except RequestBudgetExceeded:
                raise
            except RPUpstreamError as error:
                if error.code == "authentication_failed":
                    raise

                logging.warning(
                    "RP plan metadata incomplete plan_id=%s code=%s status=%s",
                    bestemmings_plan_identificatie,
                    error.code,
                    error.http_status,
                )
                bestemmings_plan_namen.append(bestemmings_plan_identificatie)
                errors.append(
                    upstream_error(
                        error,
                        bestemmings_plan_identificatie,
                        "plan_metadata",
                    )
                )

        # Plannen zonder gedigitaliseerde regels: handmatig controleren
        niet_gedigitaliseerd = [p for p in bestemmings_plan_identificaties if p in overgeslagen_plan_ids]
        if niet_gedigitaliseerd:
            manual_check_reasons.append("legacy_plan_not_digitized")
            bestemmings_plan_identificaties = [p for p in bestemmings_plan_identificaties if p not in overgeslagen_plan_ids]

        record_phase_duration("plan_inventory", time.monotonic() - phase_started_at)
        current_phase = "dso_rules"
        phase_started_at = time.monotonic()
        loop = asyncio.new_event_loop()
        asyncio.set_event_loop(loop)
        try:
            regelteksten = loop.run_until_complete(
                DSOGeoService.retrieve_geodata(geo_dict)
            )
            regelteksten_results = (
                regelteksten['results']
                if regelteksten and "results" in regelteksten
                else []
            )
            regelteksten_documenten = (
                regelteksten['documenten']
                if regelteksten and "documenten" in regelteksten
                else []
            )
            regelteksten_documenten.extend(bestemmings_plan_namen)
            regelteksten_documenten_links = {
                **((regelteksten or {}).get("documenten_links") or {}),
                **bestemmings_plan_links,
            }

            regelteksten_gemeente = loop.run_until_complete(
                DSOGeoService.retrieve_regelingen(
                    bestemmings_plan_identificaties
                )
            )
            regelteksten_gemeente_results = regelteksten_gemeente['results']
            errors.extend(regelteksten_gemeente.get("errors", []))
        finally:
            loop.close()

        if regelteksten is not None:
            string_results = [item for item in regelteksten_results if isinstance(item, str)]
            errors.extend(regelteksten.get("errors", []))
        else:
            string_results = []
            errors.append({"error": "DSO API not reachable"})

        string_gemeente_results = [item for item in regelteksten_gemeente_results if isinstance(item, str)]

        record_phase_duration("dso_rules", time.monotonic() - phase_started_at)
        current_phase = "rp_rules"
        phase_started_at = time.monotonic()
        matching_geometries = RPService.get_all_matching_geometries(
            bestemmings_plan_identificaties,
            location_geometry,
            include_optional=False,
        )

        bestemmings_vlakken_results = matching_geometries[0]
        bouw_vlakken_results = matching_geometries[1]
        gebiedsaanduidingen_results = matching_geometries[2]
        besluitvlakken_results = matching_geometries[3]
        errors.extend(matching_geometries[4])

        paraplu_identificatie = app_config.gemeente("paraplu_plan_id")
        if paraplu_identificatie in bestemmings_plan_identificaties:
            try:
                paraplu_regelgeving = RPService.get_paraplu_regelgeving(
                    paraplu_identificatie
                )
                if paraplu_regelgeving is not None:
                    string_gemeente_results.append(paraplu_regelgeving)
            except RequestBudgetExceeded:
                raise
            except RPUpstreamError as error:
                if error.code == "authentication_failed":
                    raise
                logging.warning(
                    "RP plan text incomplete plan_id=%s code=%s status=%s",
                    paraplu_identificatie,
                    error.code,
                    error.http_status,
                )
                errors.append(
                    upstream_error(error, paraplu_identificatie, "plan_text")
                )

        # Begrippen en wijze van meten gelden voor het hele plan; ze horen bij elke toets (bv. dakkapel en goothoogte).
        plan_artikelen = {}
        for plan_id, (plan_naam, regels_url) in bestemmings_plan_regels.items():
            try:
                plan_artikelen[plan_id] = {
                    "naam": plan_naam,
                    **RPService.get_plan_brede_artikelen(plan_id, regels_url),
                }
            except RequestBudgetExceeded:
                raise
            except RPUpstreamError as error:
                if error.code == "authentication_failed":
                    raise
                if error.http_status == 404:
                    # Plan met een andere opbouw: geen begrippen/wijze van meten beschikbaar, geen reden voor een handmatige toets.
                    logging.info("RP plan artikelen niet gevonden plan_id=%s", plan_id)
                    continue
                errors.append(upstream_error(error, plan_id, "plan_artikelen"))

        optional_geometry = RPService.get_optional_matching_geometries(
            bestemmings_plan_identificaties,
            location_geometry,
        )
        bouw_vlakken_results.extend(optional_geometry[0])
        gebiedsaanduidingen_results.extend(optional_geometry[1])
        errors.extend(optional_geometry[2])

        record_phase_duration("rp_rules", time.monotonic() - phase_started_at)
        current_phase = "optional_enrichment"
        phase_started_at = time.monotonic()

        monument_result = MonumentenService.get_monument_indications(
            opgegeven_adres_straatnaam,
            opgegeven_adres_huisnummer,
            allow_llm=request_budget_available(5),
            return_completeness=True,
        )
        if isinstance(monument_result, tuple):
            monument_indicaties, monument_complete = monument_result
        else:
            monument_indicaties = monument_result
            monument_complete = True

        if not monument_complete:
            errors.append(optional_error(
                "monument",
                "optional_enrichment_incomplete",
            ))
        monument_on_address = bool(monument_indicaties)

        # Haal bouwaanduidingen op voor het adres
        bouwaanduidingen_info = {}
        try:
            if opgegeven_adres_straatnaam and opgegeven_adres_huisnummer:
                if not request_budget_available(3):
                    raise RequestBudgetExceeded(
                        "Insufficient request budget for bouwaanduidingen"
                    )

                full_address = f"{opgegeven_adres_straatnaam} {opgegeven_adres_huisnummer}"
                if opgegeven_adres_woonplaatsnaam:
                    full_address += f", {opgegeven_adres_woonplaatsnaam}"

                bouwaanduiding_service = BouwaanduidingService()
                bouwaanduiding_result = bouwaanduiding_service.get_bouwaanduiding_for_address(full_address)

                if bouwaanduiding_result.get("success"):
                    final_result = bouwaanduiding_result.get("final_result", {})
                    bouwaanduidingen_info = {
                        "success": True,
                        "bouwvlakken_count": final_result.get("bouwvlakken_count", 0),
                        "bouwaanduidingen": final_result.get("bouwaanduidingen", []),
                        "bouwaanduiding_types": final_result.get("bouwaanduiding_types", []),
                        "labels": final_result.get("labels", []),
                        "coordinates": final_result.get("coordinates", {})
                    }
                else:
                    bouwaanduidingen_info = {
                        "success": False,
                        "error": bouwaanduiding_result.get("error", "Geen bouwaanduidingen gevonden"),
                        "bouwvlakken_count": 0,
                        "bouwaanduidingen": [],
                        "bouwaanduiding_types": [],
                        "labels": []
                    }
        except RequestBudgetExceeded as error:
            errors.append(optional_error(
                "bouwaanduidingen",
                "request_budget_exhausted",
                error,
            ))
            bouwaanduidingen_info = {
                "success": False,
                "error": "Optional enrichment skipped because the request budget was exhausted",
                "bouwvlakken_count": 0,
                "bouwaanduidingen": [],
                "bouwaanduiding_types": [],
                "labels": [],
            }
        except Exception as e:
            logging.warning(
                "Optional bouwaanduidingen enrichment unavailable: %s",
                type(e).__name__,
            )
            errors.append(optional_error(
                "bouwaanduidingen",
                "optional_enrichment_unavailable",
                e,
            ))
            bouwaanduidingen_info = {
                "success": False,
                "error": "Fout bij ophalen bouwaanduidingen",
                "bouwvlakken_count": 0,
                "bouwaanduidingen": [],
                "bouwaanduiding_types": [],
                "labels": []
            }

        record_phase_duration(
            "optional_enrichment",
            time.monotonic() - phase_started_at,
        )
        errors = structured_upstream_errors(errors)

        if errors:
            manual_check_reasons.append("upstream_data_incomplete")

        manual_check_reasons = list(dict.fromkeys(manual_check_reasons))
        requires_manual_check = bool(manual_check_reasons)

        usable_rule_data = has_usable_rule_data(
            bestemmings_plan_identificaties,
            string_results,
            string_gemeente_results,
            bestemmings_vlakken_results,
            besluitvlakken_results,
        )
        if not usable_rule_data:
            errors.append({
                "service": "quickscan",
                "phase": "core_rules",
                "code": "core_rule_data_unavailable",
                "plan_id": None,
                "http_status": None,
                "retryable": any(
                    error.get("retryable") is True
                    for error in errors
                    if isinstance(error, dict)
                ),
            })
            if "upstream_data_incomplete" not in manual_check_reasons:
                manual_check_reasons.append("upstream_data_incomplete")
            requires_manual_check = True

        result_status = (
            "unusable"
            if not usable_rule_data
            else "partial_manual"
            if requires_manual_check
            else "complete"
        )
        optional_phases = {
            "optional_geometry",
            "plan_artikelen",
            "monument",
            "bouwaanduidingen",
        }
        core_errors = [
            error
            for error in errors
            if error.get("phase") not in optional_phases
        ]
        optional_errors = [
            error
            for error in errors
            if error.get("phase") in optional_phases
        ]

        response = {
            "result_status": result_status,
            "advice_eligible": result_status == "complete",
            "completeness": {
                "plan_inventory": {
                    "status": "complete",
                    "plan_count": len(bestemmings_plan_identificaties),
                },
                "core_rules": {
                    "status": (
                        "unusable"
                        if not usable_rule_data
                        else "partial"
                        if core_errors
                        else "complete"
                    ),
                },
                "optional_enrichment": {
                    "status": "partial" if optional_errors else "complete",
                },
            },
            "location": location,
            "regelteksten_identificaties": bestemmings_plan_identificaties,
            "regelteksten_gemeente_results": string_gemeente_results,
            "bestemmings_vlakken_results": bestemmings_vlakken_results,
            "bouw_vlakken_results": bouw_vlakken_results,
            "gebieds_aanduidingen_results": gebiedsaanduidingen_results,
            "besluitvlakken_results": besluitvlakken_results,
            "regelteksten_results": string_results,
            "regelteksten_documenten": regelteksten_documenten,
            "regelteksten_documenten_links": regelteksten_documenten_links,
            "plan_artikelen": plan_artikelen,
            "requires_manual_check": requires_manual_check,
            "manual_check_reasons": manual_check_reasons,
            "map": map_data,
            "address": {
                "street": opgegeven_adres_straatnaam,
                "house_number": opgegeven_adres_huisnummer,
                "postal_code": opgegeven_adres_postcode,
                "city": opgegeven_adres_woonplaatsnaam
            },
            "monument": {
                "monument_on_address": monument_on_address,
                "applying_types": monument_indicaties
            },
            "bouwaanduidingen": bouwaanduidingen_info,
            "errors": errors
        }
        if result_status == "unusable":
            response["error"] = "No usable rule data could be collected"

            return jsonify(response), 503

        return jsonify(response)

    except (ClientDisconnected, ConnectionResetError) as error:
        logging.warning("Client disconnected while uploading request: %s", error)
        return jsonify({"error": "Client disconnected while uploading request"}), 400
    except MissingProjectLocation as error:
        logging.warning("Request has no project location: %s", error)
        return jsonify({
            "error": str(error),
            "errors": [{
                "service": "quickscan",
                "phase": current_phase,
                "code": "missing_project_location",
                "retryable": False,
            }],
            "result_status": "unusable",
            "advice_eligible": False,
        }), 422
    except UnsupportedLocationGeometry as error:
        logging.warning("Unsupported request location geometry: %s", error)
        return jsonify({
            "error": str(error),
            "errors": [{
                "service": "quickscan",
                "phase": current_phase,
                "code": "unsupported_location_geometry",
                "retryable": False,
            }],
            "result_status": "unusable",
            "advice_eligible": False,
        }), 422
    except RequestBudgetExceeded as error:
        logging.warning("QuickScan request budget exhausted: %s", error)
        return jsonify({
            "error": "Upstream processing exceeded the request budget",
            "errors": [{
                "service": "quickscan",
                "phase": current_phase,
                "code": "request_budget_exhausted",
                "retryable": True,
            }],
            "result_status": "unusable",
            "advice_eligible": False,
        }), 503
    except RPUpstreamError as error:
        phase = error.phase or "rp_request"
        payload = upstream_error(error, error.plan_id, phase)
        logging.error(
            "RP authentication failed phase=%s plan_id=%s status=%s",
            phase,
            error.plan_id,
            error.http_status,
        )
        return jsonify({
            "error": "Ruimtelijke Plannen authentication failed",
            "errors": [payload],
            "result_status": "unusable",
            "advice_eligible": False,
        }), 502
    except Exception:
        logging.exception("Error retrieving regelteksten")
        return jsonify({"error": "Retrieving rule texts failed"}), 500
    finally:
        request_metrics = get_request_metrics()
        reset_request_budget(budget_token)
        elapsed_seconds = time.monotonic() - started_at
        log = logging.warning if elapsed_seconds >= 30 else logging.info
        log(
            "get_regelteksten completed in %.2f seconds",
            elapsed_seconds,
        )
        logging.info(
            "get_regelteksten metrics=%s",
            json.dumps(request_metrics, sort_keys=True),
        )
