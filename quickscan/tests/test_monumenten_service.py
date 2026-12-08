import sys
import types
import unittest
from unittest.mock import mock_open, patch

sys.modules.setdefault(
    "src.services.llm_service",
    types.SimpleNamespace(LlmService=object),
)

from src.services.monumenten_service import MonumentenService


class MonumentenServiceTest(unittest.TestCase):
    def test_exact_match_does_not_require_llm(self):
        monuments = [{"address": "Example Street 10"}]

        with patch.object(
            MonumentenService,
            "get_monumenten",
            return_value=monuments,
        ), patch.object(
            MonumentenService,
            "check_if_address_is_monument_with_llm",
        ) as llm_check:
            result = MonumentenService.get_monument_indications("Example Street", "10")

        self.assertEqual(
            ["Gemeentelijk monument", "Provinciaal monument", "Rijksmonument"],
            result,
        )
        llm_check.assert_not_called()

    def test_llm_timeout_does_not_fail_quickscan(self):
        with patch.object(
            MonumentenService,
            "get_monumenten",
            return_value=[{"address": "Other Street 99"}],
        ), patch.object(
            MonumentenService,
            "check_if_address_is_monument_with_llm",
            side_effect=TimeoutError("worker unavailable"),
        ) as llm_check:
            result = MonumentenService.get_monument_indications("Example Street", "10")

        self.assertEqual([], result)
        self.assertEqual(1, llm_check.call_count)

    def test_skipped_llm_enrichment_is_reported_as_incomplete(self):
        with patch.object(
            MonumentenService,
            "get_monumenten",
            return_value=[{"address": "Other Street 99"}],
        ), patch.object(
            MonumentenService,
            "check_if_address_is_monument_with_llm",
        ) as llm_check:
            result, complete = MonumentenService.get_monument_indications(
                "Example Street",
                "10",
                allow_llm=False,
                return_completeness=True,
            )

        self.assertEqual([], result)
        self.assertFalse(complete)
        llm_check.assert_not_called()



class OntbrekendeMonumentenlijstTest(unittest.TestCase):
    def test_without_a_list_there_are_no_monuments_and_no_model_call(self):
        with patch("builtins.open", side_effect=FileNotFoundError), patch.object(
            MonumentenService, "check_if_address_is_monument_with_llm"
        ) as llm_check:
            self.assertEqual([], MonumentenService.get_monumenten())
            self.assertEqual([], MonumentenService.get_monument_indications("Voorbeeldstraat", "1"))
            _, volledig = MonumentenService.get_monument_indications("Voorbeeldstraat", "1", allow_llm=False, return_completeness=True)

        llm_check.assert_not_called()
        self.assertTrue(volledig)

    def test_a_list_without_one_category_counts_as_empty_for_that_category(self):
        inhoud = '{"Rijksmonumentenlijst": [{"address": "Voorbeeldstraat 1"}]}'
        with patch("builtins.open", mock_open(read_data=inhoud)):
            self.assertEqual([], MonumentenService.get_monumenten("Provincialemonumentenlijst"))
            self.assertEqual([{"address": "Voorbeeldstraat 1"}], MonumentenService.get_monumenten("Rijksmonumentenlijst"))

if __name__ == "__main__":
    unittest.main()
