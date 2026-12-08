import os
import unittest
from unittest.mock import AsyncMock, Mock, patch

import requests
from shapely.geometry import Point

os.environ.setdefault("DSO_SUB_DOMAIN", "https://dso.example.test")
os.environ.setdefault("RP_SUB_DOMAIN", "https://rp.example.test")

from src.services.dso.gebiedsregels.dso_geo_service import RETRY_SESSION, DSOGeoService
from src.services.gemeente.ruimtelijke_plannen_service import (
    RP_HTTP,
    RPService,
    RPUpstreamError,
)
from src.services.request_budget import (
    RequestBudgetExceeded,
    get_request_metrics,
    reset_request_budget,
    start_request_budget,
)


def rp_response(status, body, content_type):
    response = requests.Response()
    response.status_code = status
    response._content = body.encode()
    response.headers["Content-Type"] = content_type
    response.url = "https://rp.example.test/ruimtelijke-plannen/api/opvragen/v4/plannen/NL.IMRO.9999.TEST-VG01"
    response.request = requests.Request("GET", response.url).prepare()

    return response


class DSOGeoServiceTest(unittest.IsolatedAsyncioTestCase):
    @patch("src.services.gemeente.ruimtelijke_plannen_service.RP_HTTP.get")
    def test_plan_metadata_returns_json_for_a_healthy_response(self, get):
        get.return_value = rp_response(
            200,
            '{"naam":"Testplan"}',
            "application/hal+json",
        )

        result = RPService.get_plan_by_id("NL.IMRO.9999.TEST-VG01", False)

        self.assertEqual({"naam": "Testplan"}, result)
        self.assertEqual(1, get.call_count)

    @patch("src.services.gemeente.ruimtelijke_plannen_service.RP_HTTP.get")
    def test_malformed_metadata_response_is_a_typed_upstream_error(self, get):
        get.return_value = rp_response(
            200,
            "<html>temporary failure</html>",
            "application/hal+json",
        )

        with self.assertRaises(RPUpstreamError) as raised:
            RPService.get_plan_by_id("NL.IMRO.9999.TEST-VG01", False)

        self.assertEqual("upstream_error", raised.exception.code)
        self.assertEqual("plan_metadata", raised.exception.phase)
        self.assertEqual(200, raised.exception.http_status)
        self.assertTrue(raised.exception.retryable)
        self.assertEqual(1, get.call_count)

    @patch("src.services.gemeente.ruimtelijke_plannen_service.bounded_sleep")
    @patch("src.services.gemeente.ruimtelijke_plannen_service.RP_HTTP.get")
    def test_bare_route_404_is_retried_once(self, get, bounded_sleep):
        get.side_effect = [
            rp_response(404, "404 page not found", "text/plain"),
            rp_response(200, '{"naam":"Testplan"}', "application/hal+json"),
        ]

        result = RPService.get_plan_by_id("NL.IMRO.9999.TEST-VG01", False)

        self.assertEqual({"naam": "Testplan"}, result)
        self.assertEqual(2, get.call_count)
        bounded_sleep.assert_called_once_with(0.5)

    @patch("src.services.gemeente.ruimtelijke_plannen_service.bounded_sleep")
    @patch("src.services.gemeente.ruimtelijke_plannen_service.RP_HTTP.get")
    def test_bare_route_404_stays_typed_after_one_retry(self, get, bounded_sleep):
        get.return_value = rp_response(404, "404 page not found", "text/plain")

        with self.assertRaises(RPUpstreamError) as raised:
            RPService.get_plan_by_id("NL.IMRO.9999.TEST-VG01", False)

        self.assertEqual("upstream_route_unavailable", raised.exception.code)
        self.assertEqual(404, raised.exception.http_status)
        self.assertTrue(raised.exception.retryable)
        self.assertEqual(2, get.call_count)
        bounded_sleep.assert_called_once_with(0.5)

    @patch("src.services.gemeente.ruimtelijke_plannen_service.bounded_sleep")
    @patch("src.services.gemeente.ruimtelijke_plannen_service.RP_HTTP.get")
    def test_json_plan_404_is_not_retried(self, get, bounded_sleep):
        get.return_value = rp_response(
            404,
            '{"detail":"Plan bestaat niet"}',
            "application/problem+json",
        )

        with self.assertRaises(RPUpstreamError) as raised:
            RPService.get_plan_by_id("NL.IMRO.9999.TEST-VG01", False)

        self.assertEqual("plan_not_found", raised.exception.code)
        self.assertFalse(raised.exception.retryable)
        self.assertEqual(1, get.call_count)
        bounded_sleep.assert_not_called()

    @patch("src.services.gemeente.ruimtelijke_plannen_service.RP_HTTP.get")
    def test_authentication_responses_are_typed_hard_failures(self, get):
        for status in (401, 403):
            with self.subTest(status=status):
                get.reset_mock()
                get.return_value = rp_response(
                    status,
                    '{"detail":"Geen toegang"}',
                    "application/problem+json",
                )

                with self.assertRaises(RPUpstreamError) as raised:
                    RPService.get_plan_by_id("NL.IMRO.9999.TEST-VG01", False)

                self.assertEqual("authentication_failed", raised.exception.code)
                self.assertEqual(status, raised.exception.http_status)
                self.assertFalse(raised.exception.retryable)
                self.assertEqual(1, get.call_count)

    def test_upstream_clients_retry_temporary_failures_and_respect_retry_after(self):
        dso_retries = RETRY_SESSION.get_adapter("https://").max_retries
        rp_retries = RP_HTTP.get_adapter("https://").max_retries

        self.assertEqual(2, dso_retries.total)
        self.assertEqual(2, rp_retries.total)
        self.assertTrue(dso_retries.respect_retry_after_header)
        self.assertTrue(rp_retries.respect_retry_after_header)
        self.assertIn(429, dso_retries.status_forcelist)
        self.assertIn(503, rp_retries.status_forcelist)

    @patch("builtins.print")
    def test_regulation_parser_returns_content_without_printing_it(self, print_output):
        result = RPService.extract_regulations(
            "<h2>Regels</h2><h3>1 Bestemming</h3><p>Toegestaan gebruik</p>"
        )

        self.assertEqual({"1 Bestemming": "Toegestaan gebruik"}, result)
        print_output.assert_not_called()

    @patch.object(RPService, "find_intersecting_geometries")
    @patch.object(RPService, "get_bestemmings_vlakken")
    def test_rp_errors_are_returned_once_with_the_geometry_results(self, get_vlakken, find):
        get_vlakken.return_value = [{"_embedded": {"bestemmingsvlakken": []}}]
        error = {
            "service": "rp",
            "phase": "geometry",
            "code": "rate_limited",
        }
        find.side_effect = [
            [[], [], [], [error]],
            [[], [], [], []],
        ]

        result = RPService.get_all_matching_geometries(
            ["NL.IMRO.9999.TEST-VG01"],
            Mock(),
        )

        self.assertEqual([error], result[4])

    @patch.object(RPService, "buffer_polygon_rd", side_effect=lambda polygon, _meters: polygon)
    @patch.object(RPService, "get_gebiedsaanduidingen", return_value=[])
    @patch.object(RPService, "get_bouw_vlakken", return_value=[])
    @patch.object(RPService, "get_bestemmings_vlakken")
    @patch("src.services.gemeente.ruimtelijke_plannen_service.RP_HTTP.get")
    def test_nine_plans_fetch_and_parse_a_referenced_document_once(
        self,
        get,
        get_bestemmings_vlakken,
        _get_bouw_vlakken,
        _get_gebiedsaanduidingen,
        _buffer_polygon,
    ):
        plan_ids = [f"NL.IMRO.9999.TEST-{index}" for index in range(1, 10)]

        def bestemmingsvlakken(plan_id):
            chapter = plan_ids.index(plan_id) + 1

            return [{
                "_embedded": {
                    "bestemmingsvlakken": [{
                        "id": f"vlak-{chapter}",
                        "naam": f"Bestemming {chapter}",
                        "type": "bestemming",
                        "geometrie": {
                            "type": "Point",
                            "coordinates": [4.6, 52.4],
                        },
                        "verwijzingNaarTekst": [
                            f"https://rp.example.test/document?version=1#_{chapter}_regels"
                        ],
                    }],
                },
            }]

        get_bestemmings_vlakken.side_effect = bestemmingsvlakken
        headings = "".join(
            f"<h3>{index} Regels</h3><p>Regel {index}</p>"
            for index in range(1, 10)
        )
        get.return_value = rp_response(200, headings, "text/html")
        budget_token = start_request_budget(85)
        try:
            result = RPService.get_all_matching_geometries(
                plan_ids,
                Point(4.6, 52.4),
            )
            metrics = get_request_metrics()
        finally:
            reset_request_budget(budget_token)

        self.assertEqual(9, len(result[0]))
        self.assertEqual([], result[4])
        self.assertEqual(1, get.call_count)
        requested_url = get.call_args.args[0]
        self.assertEqual(
            "https://rp.example.test/document?version=1",
            requested_url,
        )
        self.assertEqual(1, metrics["counters"]["rp_document_cache_misses"])
        self.assertEqual(1, metrics["counters"]["rp_document_parse_cache_misses"])
        self.assertEqual(8, metrics["counters"]["rp_document_parse_cache_hits"])

    @patch.object(RPService, "get_bestemmings_vlakken")
    def test_plan_timeout_is_returned_without_aborting_other_results(self, get_vlakken):
        get_vlakken.side_effect = ConnectionError("Read timed out")

        result = RPService.get_all_matching_geometries(
            ["NL.IMRO.9999.TEST-VG01"],
            Mock(),
        )

        self.assertEqual([], result[0])
        self.assertEqual("upstream_timeout", result[4][0]["code"])
        self.assertEqual("bestemmingsvlakken", result[4][0]["phase"])

    @patch.object(RPService, "get_bestemmings_vlakken")
    def test_geometry_authentication_failure_is_not_softened(self, get_vlakken):
        get_vlakken.side_effect = RPUpstreamError(
            "401 Client Error",
            plan_id="NL.IMRO.9999.TEST-VG01",
            phase="bestemmingsvlakken",
            http_status=401,
            code="authentication_failed",
            retryable=False,
        )

        with self.assertRaises(RPUpstreamError) as raised:
            RPService.get_all_matching_geometries(
                ["NL.IMRO.9999.TEST-VG01"],
                Mock(),
            )

        self.assertEqual("authentication_failed", raised.exception.code)
        self.assertEqual("bestemmingsvlakken", raised.exception.phase)

    @patch.object(RPService, "get_bestemmings_vlakken")
    def test_geometry_request_budget_is_not_softened(self, get_vlakken):
        budget_error = RequestBudgetExceeded("budget exhausted")
        get_vlakken.side_effect = budget_error

        with self.assertRaises(RequestBudgetExceeded) as raised:
            RPService.get_all_matching_geometries(
                ["NL.IMRO.9999.TEST-VG01"],
                Mock(),
            )

        self.assertIs(budget_error, raised.exception)

    @patch.object(RPService, "find_intersecting_geometries")
    @patch.object(RPService, "get_bestemmings_vlakken")
    def test_optional_geometry_budget_exhaustion_keeps_complete_core_data(
        self,
        get_vlakken,
        find,
    ):
        get_vlakken.return_value = [{"_embedded": {"bestemmingsvlakken": []}}]
        core_result = {"id": "core-result", "teksten": [{"1 Regel": "tekst"}]}
        find.side_effect = [
            [[core_result], [], [], []],
            RequestBudgetExceeded("budget exhausted"),
        ]

        result = RPService.get_all_matching_geometries(
            ["NL.IMRO.9999.TEST-VG01"],
            Mock(),
        )

        self.assertEqual([core_result], result[0])
        self.assertEqual("optional_geometry", result[4][0]["phase"])
        self.assertEqual("request_budget_exhausted", result[4][0]["code"])

    @patch.object(RPService, "buffer_polygon_rd", side_effect=lambda polygon, _meters: polygon)
    @patch.object(RPService, "get_gebiedsaanduidingen", return_value=[])
    @patch.object(RPService, "get_bouw_vlakken")
    def test_bouwvlakken_timeout_returns_partial_geometry_result(
        self,
        get_bouw_vlakken,
        _get_gebiedsaanduidingen,
        _buffer_polygon,
    ):
        get_bouw_vlakken.side_effect = ConnectionError("Read timed out")

        result = RPService.find_intersecting_geometries(
            Mock(),
            [],
            "NL.IMRO.9999.TEST-VG01",
        )

        self.assertEqual([], result[0])
        self.assertEqual([], result[1])
        self.assertEqual([], result[2])
        self.assertEqual("upstream_timeout", result[3][0]["code"])
        self.assertEqual("bouwvlakken", result[3][0]["phase"])

    @patch("src.services.dso.gebiedsregels.dso_geo_service.RETRY_SESSION.post")
    def test_searches_regulations_through_presenteren_v8(self, post):
        post.return_value = Mock(status_code=200)
        post.return_value.json.return_value = {"_embedded": {"regelingen": []}}

        result = DSOGeoService.search_regelingen_by_geometry({
            "geometrie": {"type": "Point", "coordinates": [105000, 500000]},
        })

        self.assertEqual({"_embedded": {"regelingen": []}}, result)
        request_url = post.call_args.args[0]
        request_headers = post.call_args.kwargs["headers"]
        self.assertTrue(request_url.endswith("/presenteren/v8/regelingen/_zoek"))
        self.assertEqual(
            "http://www.opengis.net/def/crs/EPSG/0/28992",
            request_headers["Content-Crs"],
        )

    @patch.object(DSOGeoService, "request_regeling_generation", new_callable=AsyncMock)
    async def test_legacy_imro_ids_are_not_sent_to_download_api(self, request_generation):
        result = await DSOGeoService.retrieve_regelingen([
            "NL.IMRO.9999.DORP-VG01",
        ])

        self.assertEqual({"results": [], "errors": []}, result)
        request_generation.assert_not_awaited()

    @patch.object(DSOGeoService, "retrieve_regelingen", new_callable=AsyncMock)
    @patch.object(DSOGeoService, "get_regulation_text_by_geometry")
    @patch.object(DSOGeoService, "search_regelingen_by_geometry")
    @patch(
        "src.services.dso.gebiedsregels.dso_geo_service."
        "GeocoordinatesConversion.convert_geojson_to_epsg28992"
    )
    async def test_retrieve_geodata_uses_v8_location_text_and_titles(
        self,
        convert,
        search,
        get_regulation_text,
        retrieve_regelingen,
    ):
        convert.return_value = {
            "geo": {"geometrie": {"type": "Point", "coordinates": [105000, 500000]}},
        }
        search.return_value = {
            "_embedded": {
                "regelingen": [
                    {
                        "identificatie": "/akn/nl/act/gm9999/2024/omgevingsplan",
                        "citeerTitel": "Omgevingsplan gemeente Voorbeeld",
                    }
                ]
            }
        }
        get_regulation_text.return_value = "tekst"

        result = await DSOGeoService.retrieve_geodata({"geo": {"geometrie": {}}})

        retrieve_regelingen.assert_not_awaited()
        self.assertEqual(["tekst"], result["results"])
        self.assertEqual(["Omgevingsplan gemeente Voorbeeld"], result["documenten"])
        self.assertEqual(
            {
                "Omgevingsplan gemeente Voorbeeld": "https://omgevingswet.overheid.nl/regels-op-de-kaart/documenten/_akn_nl_act_gm9999_2024_omgevingsplan"
            },
            result["documenten_links"],
        )

    @patch.object(DSOGeoService, "search_regelingen_by_geometry")
    @patch(
        "src.services.dso.gebiedsregels.dso_geo_service."
        "GeocoordinatesConversion.convert_geojson_to_epsg28992"
    )
    async def test_retrieve_geodata_returns_structured_upstream_error(self, convert, search):
        convert.return_value = {
            "geo": {"geometrie": {"type": "Point", "coordinates": [105000, 500000]}},
        }
        search.side_effect = Exception("Failed to retrieve DSO regulations: status=503")

        result = await DSOGeoService.retrieve_geodata({"geo": {"geometrie": {}}})

        self.assertEqual([], result["results"])
        self.assertEqual([], result["documenten"])
        self.assertEqual("dso", result["errors"][0]["service"])
        self.assertEqual("retrieve_geodata", result["errors"][0]["phase"])

    @patch("src.services.dso.gebiedsregels.dso_geo_service.RETRY_SESSION.get")
    @patch("src.services.dso.gebiedsregels.dso_geo_service.RETRY_SESSION.post")
    def test_extracts_only_location_matched_v8_document_components(self, post, get):
        post.return_value = Mock(status_code=200)
        post.return_value.json.return_value = {
            "regelteksten": [{"wId": "gm9999_article_1"}],
        }
        get.return_value = Mock(status_code=200)
        get.return_value.json.return_value = {
            "_embedded": {
                "documentComponenten": [
                    {
                        "identificatie": "gm9999_article_1",
                        "kop": "<Kop><Nummer>1</Nummer></Kop>",
                        "inhoud": "<Inhoud><Al>Relevant text</Al></Inhoud>",
                    },
                    {
                        "identificatie": "gm9999_article_2",
                        "inhoud": "<Inhoud><Al>Unrelated text</Al></Inhoud>",
                    },
                ]
            }
        }
        regulation = {
            "identificatie": "/akn/nl/act/gm9999/2024/omgevingsplan",
            "_links": {"annotaties": {"href": "https://dso/regeltekstannotaties"}},
        }

        result = DSOGeoService.get_regulation_text_by_geometry(
            regulation,
            {"type": "Point", "coordinates": [105000, 500000]},
        )

        self.assertEqual("1\nRelevant text", result)
        self.assertNotIn("Unrelated", result)

    def test_overlap_share_prefers_the_vlak_the_location_is_on(self):
        location = Point(0, 0).buffer(1)
        own_vlak = Point(0, 0).buffer(5)
        neighbour = Point(0, 1.9).buffer(1)

        self.assertEqual(1.0, RPService.overlap_share(location, own_vlak))
        self.assertLess(RPService.overlap_share(location, neighbour), 0.1)
        self.assertIsNone(RPService.overlap_share(Point(0, 0), own_vlak))


if __name__ == "__main__":
    unittest.main()
