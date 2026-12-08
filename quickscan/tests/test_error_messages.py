import unittest
from unittest.mock import patch

from src.controllers import advies_controller as AdviesController
from tests import INSTELLINGEN


class ErrorMessagesTest(unittest.TestCase):
    def run_job(self, error):
        with patch.object(AdviesController, "LlmService") as llm, \
                patch.object(AdviesController, "_write_job") as write_job:
            llm.return_value.generate_advice.side_effect = error
            AdviesController._run_advice_job("job", {
                "relevant_rules": {}, "application_details": "", "original_application_details": "", "model": "m",
                "instellingen": INSTELLINGEN,
            })
        return write_job.call_args.args[1]["error"]

    def test_internal_errors_are_not_returned_to_the_client(self):
        self.assertEqual("Advies genereren mislukt", self.run_job(RuntimeError("/geheim/pad wachtwoord=x")))

    def test_timeouts_keep_their_user_facing_message(self):
        self.assertEqual("De LLM-server reageerde te traag.", self.run_job(TimeoutError("De LLM-server reageerde te traag.")))


if __name__ == "__main__":
    unittest.main()
