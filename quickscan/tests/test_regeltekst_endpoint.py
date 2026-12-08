import io
import os
import unittest
from contextlib import ExitStack
from unittest.mock import AsyncMock, patch

from flask import Flask
from shapely.geometry import Point
from werkzeug.exceptions import ClientDisconnected

from src.services.request_budget import RequestBudgetExceeded
from tests import INSTELLINGEN_FORM

os.environ.setdefault("DSO_SUB_DOMAIN", "https://dso.example.test")
os.environ.setdefault("RP_SUB_DOMAIN", "https://rp.example.test")

from src.auth import protect_blueprint
from src.controllers.regeltekst_controller import UnsupportedLocationGeometry, location_coordinates, regelteksten_bp
from src.services.gemeente.ruimtelijke_plannen_service import RPUpstreamError


class RegeltekstEndpointTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        os.environ["API_KEY"] = "test-key"
        app = Flask(__name__)
        protect_blueprint(regelteksten_bp)
        app.register_blueprint(regelteksten_bp)
        cls.client = app.test_client()

    def setUp(self):
        optional_geometry = patch(
            "src.controllers.regeltekst_controller.RPService.get_optional_matching_geometries",
            return_value=[[], [], []],
        )
        optional_geometry.start()
        self.addCleanup(optional_geometry.stop)

    def test_returns_partial_result_with_structured_upstream_error(self):
        xml_data = {
            "imam:verzoekXML": {
                "imam:verzoek": {
                    "vx:projectlocaties": {
                        "vx:projectlocatie": {
                            "vx:coordinatenEtrs": {
                                "ic:vlaklocatie": {
                                    "gml:surfaceMember": {
                                        "gml:Polygon": {
                                            "gml:exterior": {
                                                "gml:LinearRing": {
                                                    "gml:posList": "ignored"
                                                }
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        coordinates = [(4.6, 52.4), (4.61, 52.4), (4.61, 52.41), (4.6, 52.4)]

        upstream_error = {
            "service": "rp",
            "phase": "bouwvlakken",
            "code": "upstream_timeout",
        }

        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse",
            return_value=xml_data,
        ), patch(
            "src.controllers.regeltekst_controller.GeocoordinatesConversion.convert_coordinates",
            return_value=coordinates,
        ), patch(
            "src.controllers.regeltekst_controller.GeocoordinatesConversion.get_geo_dict",
            return_value={"geo": {}},
        ), patch(
            "src.controllers.regeltekst_controller.BestemmingsplanGeoService.get_documentidentificaties_for_geometry",
            return_value=[],
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_geodata",
            new=AsyncMock(return_value={"results": [], "documenten": []}),
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_regelingen",
            new=AsyncMock(return_value={"results": []}),
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_all_matching_geometries",
            return_value=[[], [], [], [], [upstream_error]],
        ), patch(
            "src.controllers.regeltekst_controller.MonumentenService.get_monument_indications",
            return_value=[],
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(200, response.status_code)
        self.assertFalse(response.json["monument"]["monument_on_address"])
        self.assertEqual([], response.json["regelteksten_results"])
        self.assertEqual(1, len(response.json["errors"]))
        self.assertEqual(
            {
                "service",
                "phase",
                "code",
                "plan_id",
                "http_status",
                "retryable",
            },
            {
                key
                for key in response.json["errors"][0]
                if key != "error"
            },
        )
        self.assertTrue(response.json["requires_manual_check"])
        self.assertEqual("partial_manual", response.json["result_status"])
        self.assertFalse(response.json["advice_eligible"])
        self.assertEqual(
            ["upstream_data_incomplete"],
            response.json["manual_check_reasons"],
        )

    def test_returns_result_for_point_location(self):
        xml_data = {
            "imam:verzoekXML": {
                "imam:verzoek": {
                    "vx:projectlocaties": {
                        "vx:projectlocatie": {
                            "vx:coordinatenEtrs": {
                                "ic:puntlocatie": {
                                    "gml:pos": {
                                        "@srsDimension": "2",
                                        "#text": "52.4 4.6",
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse",
            return_value=xml_data,
        ), patch(
            "src.controllers.regeltekst_controller.BestemmingsplanGeoService.get_documentidentificaties_for_geometry",
            return_value=[],
        ) as get_documentidentificaties, patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_geodata",
            new=AsyncMock(return_value={"results": [], "documenten": []}),
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_regelingen",
            new=AsyncMock(return_value={"results": []}),
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_all_matching_geometries",
            return_value=[[], [], [], [], []],
        ) as get_matching_geometries, patch(
            "src.controllers.regeltekst_controller.MonumentenService.get_monument_indications",
            return_value=[],
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(200, response.status_code)
        self.assertEqual(
            {"type": "Point", "coordinates": {"lat": 52.4, "lng": 4.6}},
            response.json["map"],
        )
        location_geometry = get_documentidentificaties.call_args.args[0]
        self.assertIsInstance(location_geometry, Point)
        self.assertEqual(location_geometry, get_matching_geometries.call_args.args[1])
        self.assertFalse(response.json["requires_manual_check"])
        self.assertEqual("complete", response.json["result_status"])
        self.assertTrue(response.json["advice_eligible"])
        self.assertEqual([], response.json["manual_check_reasons"])

    def test_document_links_cover_dso_documents_and_plan_rules(self):
        xml_data = {
            "imam:verzoekXML": {
                "imam:verzoek": {
                    "vx:projectlocaties": {
                        "vx:projectlocatie": {
                            "vx:coordinatenEtrs": {
                                "ic:puntlocatie": {
                                    "gml:pos": {"@srsDimension": "2", "#text": "52.4 4.6"}
                                }
                            }
                        }
                    }
                }
            }
        }
        plan = {
            "naam": "Haven - Voorbeeld",
            "heeftOnderdelen": [
                {"type": "toelichting", "externeReferenties": ["https://rp.example/toelichting.html"]},
                {"type": "regels", "externeReferenties": ["https://rp.example/regels.html"]},
            ],
        }

        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse", return_value=xml_data,
        ), patch(
            "src.controllers.regeltekst_controller.BestemmingsplanGeoService.get_documentidentificaties_for_geometry",
            return_value=["NL.IMRO.9999.HAVEN-VG01"],
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_plan_by_id", return_value=plan,
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_plan_brede_artikelen",
            return_value={"begrippen": {}, "wijze_van_meten": {"2.3 dakkapel en goothoogte": "x"}},
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_geodata",
            new=AsyncMock(return_value={"results": ["tekst"], "documenten": ["Omgevingswet"], "documenten_links": {"Omgevingswet": "https://dso.example/ow"}}),
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_regelingen",
            new=AsyncMock(return_value={"results": []}),
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_all_matching_geometries",
            return_value=[[], [], [], [], []],
        ), patch(
            "src.controllers.regeltekst_controller.MonumentenService.get_monument_indications", return_value=[],
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(200, response.status_code, response.json)
        self.assertEqual(["Omgevingswet", "Haven - Voorbeeld"], response.json["regelteksten_documenten"])
        self.assertEqual(
            {"Omgevingswet": "https://dso.example/ow", "Haven - Voorbeeld": "https://rp.example/regels.html"},
            response.json["regelteksten_documenten_links"],
        )
        self.assertEqual(
            {"NL.IMRO.9999.HAVEN-VG01": {"naam": "Haven - Voorbeeld", "begrippen": {}, "wijze_van_meten": {"2.3 dakkapel en goothoogte": "x"}}},
            response.json["plan_artikelen"],
        )

    def test_direct_derived_surface_preserves_precision_and_multiple_polygons(self):
        for wrapped in [False, True]:
            for polygon_count in [1, 2]:
                with self.subTest(wrapped=wrapped, polygon_count=polygon_count):
                    member = '''<gml:surfaceMember><gml:Polygon><gml:exterior><gml:LinearRing>
                    <gml:posList srsName="urn:ogc:def:crs:EPSG::4258">52.400123 4.600123 52.400123 4.610123 52.410123 4.610123 52.400123 4.600123</gml:posList>
                    </gml:LinearRing></gml:exterior></gml:Polygon></gml:surfaceMember>'''
                    members = member if polygon_count == 1 else member+member.replace('4.600123', '4.620123').replace('4.610123', '4.630123')
                    location = '<vx:projectlocatie><vx:coordinatenAfgeleid><ic:vlaklocatie srsName="urn:ogc:def:crs:EPSG::4258">'+members+'</ic:vlaklocatie></vx:coordinatenAfgeleid></vx:projectlocatie>'
                    if wrapped:
                        location = '<vx:projectlocaties>'+location+'</vx:projectlocaties>'
                    xml = '<imam:verzoekXML xmlns:imam="imam" xmlns:vx="vx" xmlns:ic="ic" xmlns:gml="gml"><imam:verzoek>'+location+'</imam:verzoek></imam:verzoekXML>'
                    with ExitStack() as stack:
                        geometry = stack.enter_context(patch('src.controllers.regeltekst_controller.BestemmingsplanGeoService.get_documentidentificaties_for_geometry', return_value=[]))
                        stack.enter_context(patch('src.controllers.regeltekst_controller.DSOGeoService.retrieve_geodata', new=AsyncMock(return_value={"results": [], "documenten": []})))
                        stack.enter_context(patch('src.controllers.regeltekst_controller.DSOGeoService.retrieve_regelingen', new=AsyncMock(return_value={"results": []})))
                        stack.enter_context(patch('src.controllers.regeltekst_controller.RPService.get_all_matching_geometries', return_value=[[], [], [], [], []]))
                        stack.enter_context(patch('src.controllers.regeltekst_controller.MonumentenService.get_monument_indications', return_value=[]))
                        response = self.client.post('/api/get_regelteksten', headers={"x-api-key": "test-key"}, data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(xml.encode()), "request.xml")})
                    self.assertEqual(200, response.status_code, response.json)
                    self.assertEqual('Polygon' if polygon_count == 1 else 'MultiPolygon', response.json['map']['type'])
                    self.assertAlmostEqual(4.600123, geometry.call_args.args[0].bounds[0], places=6)
                    self.assertAlmostEqual(52.400123, geometry.call_args.args[0].bounds[1], places=6)
                    self.assertEqual([], response.json['errors'])

    def test_coordinate_validation_rejects_invalid_or_ambiguous_input(self):
        cases = [
            ('', {}, False),
            ('52.4 4.6 52.5', {}, False),
            ('nan 4.6', {}, False),
            ('91 4.6', {}, False),
            ('52.4 4.6', {}, True),
            ('52.4 4.6', {'@srsName': 'EPSG:28992'}, True),
            ('52.4 4.6', {'@srsName': ['EPSG:4258']}, True),
            ({'#text': '52.4 4.6', '@srsName': 'EPSG:4326'}, {'@srsName': 'EPSG:4258'}, True),
            ('52.4 4.6', {'@srsName': 'EPSG:4258', '@srsDimension': '3'}, True),
        ]
        for value, geometry, require_crs in cases:
            with self.subTest(value=value, geometry=geometry), self.assertRaises(UnsupportedLocationGeometry):
                location_coordinates(value, geometry, require_crs)

    def test_location_representations_fail_closed(self):
        for location in [
            {'vx:projectlocatie': []},
            {'vx:projectlocatie': {}, 'vx:projectlocaties': {}},
            {'vx:projectlocatie': {'vx:coordinatenAfgeleid': {}, 'vx:coordinatenEtrs': {}}},
            {'vx:projectlocatie': {'vx:coordinatenEtrs': {'ic:vlaklocatie': {'gml:surfaceMember': []}}}},
        ]:
            with self.subTest(location=location), patch('src.controllers.regeltekst_controller.xmltodict.parse', return_value={'imam:verzoekXML': {'imam:verzoek': location}}):
                response = self.client.post('/api/get_regelteksten', headers={"x-api-key": "test-key"}, data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b'<xml/>'), "request.xml")})
            self.assertEqual(422, response.status_code)
            self.assertEqual('unsupported_location_geometry', response.json['errors'][0]['code'])

    def test_core_parking_rules_are_collected_before_optional_enrichment(self):
        xml_data = {
            "imam:verzoekXML": {
                "imam:verzoek": {
                    "vx:projectlocaties": {
                        "vx:projectlocatie": {
                            "vx:coordinatenEtrs": {
                                "ic:puntlocatie": {"gml:pos": "52.4 4.6"}
                            }
                        }
                    }
                }
            }
        }
        plan_id = "NL.IMRO.9999.PARAPLU-VG01"
        call_order = []

        def parking_rules(*_args, **_kwargs):
            call_order.append("parking_rules")

            return {"1 Parkeren": "Parkeerregel"}

        def optional_geometry(*_args, **_kwargs):
            call_order.append("optional_geometry")

            return [[], [], [{
                "service": "quickscan",
                "phase": "optional_geometry",
                "code": "request_budget_exhausted",
                "retryable": True,
            }]]

        def monument(*_args, **_kwargs):
            call_order.append("monument")

            return [], True

        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse",
            return_value=xml_data,
        ), patch(
            "src.controllers.regeltekst_controller.GeocoordinatesConversion.convert_coordinates",
            return_value=[(4.6, 52.4)],
        ), patch(
            "src.controllers.regeltekst_controller.BestemmingsplanGeoService.get_documentidentificaties_for_geometry",
            return_value=[plan_id],
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_plan_by_id",
            return_value={"naam": "Paraplubestemmingsplan Parkeernormen"},
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_geodata",
            new=AsyncMock(return_value={"results": [], "documenten": []}),
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_regelingen",
            new=AsyncMock(return_value={"results": [], "errors": []}),
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_all_matching_geometries",
            return_value=[[], [], [], [], []],
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_paraplu_regelgeving",
            side_effect=parking_rules,
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_optional_matching_geometries",
            side_effect=optional_geometry,
        ), patch(
            "src.controllers.regeltekst_controller.MonumentenService.get_monument_indications",
            side_effect=monument,
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(200, response.status_code)
        self.assertEqual(
            ["parking_rules", "optional_geometry", "monument"],
            call_order,
        )
        self.assertEqual("partial_manual", response.json["result_status"])
        self.assertFalse(response.json["advice_eligible"])

    def test_plan_metadata_error_returns_partial_result_with_plan_id_fallback(self):
        xml_data = {
            "imam:verzoekXML": {
                "imam:verzoek": {
                    "vx:projectlocaties": {
                        "vx:projectlocatie": {
                            "vx:coordinatenEtrs": {
                                "ic:puntlocatie": {"gml:pos": "52.4 4.6"}
                            }
                        }
                    }
                }
            }
        }
        plan_id = "NL.IMRO.9999.TEST-VG01"
        metadata_error = RPUpstreamError(
            "404 Client Error",
            plan_id=plan_id,
            http_status=404,
            code="upstream_route_unavailable",
            retryable=True,
        )

        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse",
            return_value=xml_data,
        ), patch(
            "src.controllers.regeltekst_controller.GeocoordinatesConversion.convert_coordinates",
            return_value=[(4.6, 52.4)],
        ), patch(
            "src.controllers.regeltekst_controller.BestemmingsplanGeoService.get_documentidentificaties_for_geometry",
            return_value=[plan_id],
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_plan_by_id",
            side_effect=metadata_error,
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_geodata",
            new=AsyncMock(return_value={
                "results": ["Toepasselijke regel"],
                "documenten": [],
            }),
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_regelingen",
            new=AsyncMock(return_value={"results": [], "errors": []}),
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_all_matching_geometries",
            return_value=[[], [], [], [], []],
        ), patch(
            "src.controllers.regeltekst_controller.MonumentenService.get_monument_indications",
            return_value=[],
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(200, response.status_code)
        self.assertEqual([plan_id], response.json["regelteksten_documenten"])
        self.assertEqual("plan_metadata", response.json["errors"][0]["phase"])
        self.assertEqual(404, response.json["errors"][0]["http_status"])
        self.assertTrue(response.json["errors"][0]["retryable"])
        self.assertTrue(response.json["requires_manual_check"])
        self.assertEqual(
            ["upstream_data_incomplete"],
            response.json["manual_check_reasons"],
        )

    def test_full_rp_outage_returns_partial_result_with_all_rp_errors(self):
        xml_data = {
            "imam:verzoekXML": {
                "imam:verzoek": {
                    "vx:projectlocaties": {
                        "vx:projectlocatie": {
                            "vx:coordinatenEtrs": {
                                "ic:puntlocatie": {"gml:pos": "52.4 4.6"}
                            }
                        }
                    }
                }
            }
        }
        plan_id = "NL.IMRO.9999.TEST-VG01"
        metadata_error = RPUpstreamError(
            "RP metadata unavailable",
            plan_id=plan_id,
            phase="plan_metadata",
            http_status=503,
            code="upstream_error",
            retryable=True,
        )
        geometry_error = {
            "service": "rp",
            "phase": "bestemmingsvlakken",
            "code": "upstream_error",
            "plan_id": plan_id,
            "http_status": 503,
            "retryable": True,
            "error": "RP geometry unavailable",
        }

        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse",
            return_value=xml_data,
        ), patch(
            "src.controllers.regeltekst_controller.GeocoordinatesConversion.convert_coordinates",
            return_value=[(4.6, 52.4)],
        ), patch(
            "src.controllers.regeltekst_controller.BestemmingsplanGeoService.get_documentidentificaties_for_geometry",
            return_value=[plan_id],
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_plan_by_id",
            side_effect=metadata_error,
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_geodata",
            new=AsyncMock(return_value={
                "results": [],
                "documenten": [],
                "errors": [],
            }),
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_regelingen",
            new=AsyncMock(return_value={"results": [], "errors": []}),
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_all_matching_geometries",
            return_value=[[], [], [], [], [geometry_error]],
        ), patch(
            "src.controllers.regeltekst_controller.MonumentenService.get_monument_indications",
            return_value=[],
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(503, response.status_code)
        self.assertEqual("unusable", response.json["result_status"])
        self.assertFalse(response.json["advice_eligible"])
        self.assertEqual([plan_id], response.json["regelteksten_documenten"])
        self.assertEqual(3, len(response.json["errors"]))
        self.assertEqual(
            {"plan_metadata", "bestemmingsvlakken", "core_rules"},
            {error["phase"] for error in response.json["errors"]},
        )
        self.assertTrue(response.json["requires_manual_check"])
        self.assertEqual(
            ["upstream_data_incomplete"],
            response.json["manual_check_reasons"],
        )

    def test_legacy_plan_uses_its_own_manual_check_reason(self):
        xml_data = {
            "imam:verzoekXML": {
                "imam:verzoek": {
                    "vx:projectlocaties": {
                        "vx:projectlocatie": {
                            "vx:coordinatenEtrs": {
                                "ic:puntlocatie": {"gml:pos": "52.4 4.6"}
                            }
                        }
                    }
                }
            }
        }

        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse",
            return_value=xml_data,
        ), patch(
            "src.controllers.regeltekst_controller.GeocoordinatesConversion.convert_coordinates",
            return_value=[(4.6, 52.4)],
        ), patch(
            "src.controllers.regeltekst_controller.BestemmingsplanGeoService.get_documentidentificaties_for_geometry",
            return_value=["NL.IMRO.9999.LEGACY-"],
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_plan_by_id",
        ) as get_plan, patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_geodata",
            new=AsyncMock(return_value={"results": [], "documenten": []}),
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_regelingen",
            new=AsyncMock(return_value={"results": [], "errors": []}),
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_all_matching_geometries",
            return_value=[[], [], [], [], []],
        ), patch(
            "src.controllers.regeltekst_controller.MonumentenService.get_monument_indications",
            return_value=[],
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(200, response.status_code)
        self.assertTrue(response.json["requires_manual_check"])
        self.assertEqual(
            ["legacy_plan_not_digitized"],
            response.json["manual_check_reasons"],
        )
        get_plan.assert_not_called()

    def test_legacy_plan_and_upstream_errors_keep_both_review_reasons(self):
        xml_data = {
            "imam:verzoekXML": {
                "imam:verzoek": {
                    "vx:projectlocaties": {
                        "vx:projectlocatie": {
                            "vx:coordinatenEtrs": {
                                "ic:puntlocatie": {"gml:pos": "52.4 4.6"}
                            }
                        }
                    }
                }
            }
        }

        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse",
            return_value=xml_data,
        ), patch(
            "src.controllers.regeltekst_controller.GeocoordinatesConversion.convert_coordinates",
            return_value=[(4.6, 52.4)],
        ), patch(
            "src.controllers.regeltekst_controller.BestemmingsplanGeoService.get_documentidentificaties_for_geometry",
            return_value=["NL.IMRO.9999.LEGACY-"],
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_geodata",
            new=AsyncMock(return_value={
                "results": [],
                "documenten": [],
                "errors": [{
                    "service": "dso",
                    "phase": "retrieve_geodata",
                    "code": "upstream_error",
                }],
            }),
        ), patch(
            "src.controllers.regeltekst_controller.DSOGeoService.retrieve_regelingen",
            new=AsyncMock(return_value={"results": [], "errors": []}),
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_all_matching_geometries",
            return_value=[[], [], [], [], []],
        ), patch(
            "src.controllers.regeltekst_controller.MonumentenService.get_monument_indications",
            return_value=[],
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(200, response.status_code)
        self.assertEqual(
            ["legacy_plan_not_digitized", "upstream_data_incomplete"],
            response.json["manual_check_reasons"],
        )

    def test_rp_authentication_failure_returns_bad_gateway(self):
        xml_data = {
            "imam:verzoekXML": {
                "imam:verzoek": {
                    "vx:projectlocaties": {
                        "vx:projectlocatie": {
                            "vx:coordinatenEtrs": {
                                "ic:puntlocatie": {"gml:pos": "52.4 4.6"}
                            }
                        }
                    }
                }
            }
        }
        plan_id = "NL.IMRO.9999.TEST-VG01"

        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse",
            return_value=xml_data,
        ), patch(
            "src.controllers.regeltekst_controller.GeocoordinatesConversion.convert_coordinates",
            return_value=[(4.6, 52.4)],
        ), patch(
            "src.controllers.regeltekst_controller.BestemmingsplanGeoService.get_documentidentificaties_for_geometry",
            return_value=[plan_id],
        ), patch(
            "src.controllers.regeltekst_controller.RPService.get_plan_by_id",
            side_effect=RPUpstreamError(
                "401 Client Error",
                plan_id=plan_id,
                http_status=401,
                code="authentication_failed",
                retryable=False,
            ),
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(502, response.status_code)
        self.assertEqual("authentication_failed", response.json["errors"][0]["code"])
        self.assertEqual(401, response.json["errors"][0]["http_status"])

    def test_returns_unprocessable_entity_for_unknown_location_geometry(self):
        xml_data = {
            "imam:verzoekXML": {
                "imam:verzoek": {
                    "vx:projectlocaties": {
                        "vx:projectlocatie": {
                            "vx:coordinatenEtrs": {"ic:lijnlocatie": {}}
                        }
                    }
                }
            }
        }

        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse",
            return_value=xml_data,
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(422, response.status_code)
        self.assertEqual(
            "Only point and surface locations are supported",
            response.json["error"],
        )

    def test_returns_unprocessable_entity_when_project_location_is_missing(self):
        xml_data = {"imam:verzoekXML": {"imam:verzoek": {}}}

        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse",
            return_value=xml_data,
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(422, response.status_code)
        self.assertEqual("missing_project_location", response.json["errors"][0]["code"])
        self.assertFalse(response.json["errors"][0]["retryable"])
        self.assertIn("vx:projectlocaties", response.json["error"])

    def test_missing_or_invalid_settings_give_a_422(self):
        def bestand():
            return {"xml_file": (io.BytesIO(b"<xml />"), "request.xml")}

        zonder = self.client.post("/api/get_regelteksten", headers={"x-api-key": "test-key"}, data=bestand())
        kapot = self.client.post(
            "/api/get_regelteksten", headers={"x-api-key": "test-key"},
            data={**bestand(), "instellingen": '{"gemeente": {"waarde": "geen json", "versie": 1}}'},
        )

        self.assertEqual(422, zonder.status_code)
        self.assertEqual(422, kapot.status_code)
        self.assertEqual("gemeente", kapot.json["key"])

    def test_returns_bad_request_when_client_disconnects_during_upload(self):
        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse",
            side_effect=ClientDisconnected(),
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(400, response.status_code)

    def test_returns_structured_error_before_the_edge_timeout(self):
        with patch(
            "src.controllers.regeltekst_controller.xmltodict.parse",
            side_effect=RequestBudgetExceeded("budget exhausted"),
        ):
            response = self.client.post(
                "/api/get_regelteksten",
                headers={"x-api-key": "test-key"},
                data={**INSTELLINGEN_FORM, "xml_file": (io.BytesIO(b"<xml />"), "request.xml")},
            )

        self.assertEqual(503, response.status_code)
        self.assertEqual(
            "request_budget_exhausted",
            response.json["errors"][0]["code"],
        )


if __name__ == "__main__":
    unittest.main()
