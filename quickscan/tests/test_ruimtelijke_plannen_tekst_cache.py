import os
import tempfile
import unittest
from unittest.mock import patch

import requests

os.environ.setdefault("RP_SUB_DOMAIN", "https://rp.example.test")

from src.services.gemeente.ruimtelijke_plannen_service import RPService
from src.services.request_budget import reset_request_budget, start_request_budget


def rp_response(status, body, content_type):
    response = requests.Response()
    response.status_code = status
    response._content = body.encode()
    response.headers["Content-Type"] = content_type
    response.url = "https://rp.example.test/ruimtelijke-plannen/api/opvragen/v4/plannen/NL.IMRO.9999.TEST-VG01"
    response.request = requests.Request("GET", response.url).prepare()

    return response


class RuimtelijkePlannenTekstCacheTest(unittest.TestCase):
    def setUp(self):
        self.tmpdir = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmpdir.cleanup)
        patcher = patch(
            "src.services.gemeente.ruimtelijke_plannen_service._TEKST_CACHE_DIR",
            self.tmpdir.name,
        )
        patcher.start()
        self.addCleanup(patcher.stop)

    def start_fresh_request(self):
        token = start_request_budget(85)
        self.addCleanup(reset_request_budget, token)

    @patch("src.services.gemeente.ruimtelijke_plannen_service.RP_HTTP.get")
    def test_successful_fetch_is_written_to_disk_immediately(self, get):
        self.start_fresh_request()
        get.return_value = rp_response(200, "Artikel 1 tekst", "text/html")

        content = RPService.fetch_web_content(
            "https://rp.example.test/plannen/TEST/teksten/_1_artikel",
        )

        self.assertEqual("Artikel 1 tekst", content)
        self.assertEqual(1, get.call_count)
        cached_files = os.listdir(self.tmpdir.name)
        self.assertEqual(1, len(cached_files))

    @patch("src.services.gemeente.ruimtelijke_plannen_service.RP_HTTP.get")
    def test_a_later_request_reuses_the_disk_cache_without_a_network_call(self, get):
        self.start_fresh_request()
        get.return_value = rp_response(200, "Artikel 1 tekst", "text/html")
        url = "https://rp.example.test/plannen/TEST/teksten/_1_artikel"
        RPService.fetch_web_content(url)

        # Nieuwe request-context, alsof dit een geheel andere (of opnieuw geprobeerde)
        # get_regelteksten-call is die niets weet van de eerdere in-memory cache.
        reset_request_budget(start_request_budget(85))
        get.reset_mock()

        content = RPService.fetch_web_content(url)

        self.assertEqual("Artikel 1 tekst", content)
        self.assertEqual(0, get.call_count)

    @patch("src.services.gemeente.ruimtelijke_plannen_service.RP_HTTP.get")
    def test_articles_fetched_before_a_timeout_stay_cached_for_the_next_attempt(self, get):
        """
        Reproduceert het scenario uit productie: een get_regelteksten-call die
        halverwege het budget uitput nadat een deel van de artikelen al is
        opgehaald. Die eerder opgehaalde artikelen moeten bij de volgende poging
        niet opnieuw over het netwerk hoeven.
        """
        self.start_fresh_request()
        get.return_value = rp_response(200, "Artikel 1 tekst", "text/html")
        RPService.fetch_web_content(
            "https://rp.example.test/plannen/TEST/teksten/_1_artikel",
        )
        # Budget raakt op voordat artikel 2 werd opgehaald (niet in deze test
        # gesimuleerd, want dat gebeurt in get_regelteksten zelf) — artikel 1
        # moet niettemin al op schijf staan.

        reset_request_budget(start_request_budget(85))
        get.reset_mock()
        get.return_value = rp_response(200, "Artikel 2 tekst", "text/html")

        artikel_1 = RPService.fetch_web_content(
            "https://rp.example.test/plannen/TEST/teksten/_1_artikel",
        )
        artikel_2 = RPService.fetch_web_content(
            "https://rp.example.test/plannen/TEST/teksten/_2_artikel",
        )

        self.assertEqual("Artikel 1 tekst", artikel_1)
        self.assertEqual("Artikel 2 tekst", artikel_2)
        # Alleen artikel 2 hoefde over het netwerk; artikel 1 kwam uit de cache.
        self.assertEqual(1, get.call_count)


if __name__ == "__main__":
    unittest.main()
