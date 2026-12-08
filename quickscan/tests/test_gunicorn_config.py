import importlib.util
import os
import unittest
from pathlib import Path
from unittest.mock import patch


class GunicornConfigTest(unittest.TestCase):
    def load_config(self, environment=None):
        config_path = Path(__file__).parents[1] / 'src' / 'gunicorn_config.py'
        spec = importlib.util.spec_from_file_location('test_gunicorn_config_module', config_path)
        module = importlib.util.module_from_spec(spec)

        with patch.dict(os.environ, environment or {}, clear=True):
            spec.loader.exec_module(module)

        return module

    def test_origin_keepalive_outlasts_cloudflared_pool_by_default(self):
        config = self.load_config()

        self.assertEqual(95, config.keepalive)
        self.assertEqual(1000, config.max_requests)
        self.assertEqual(50, config.max_requests_jitter)

    def test_origin_keepalive_can_be_overridden(self):
        config = self.load_config({'GUNICORN_KEEPALIVE': '120'})

        self.assertEqual(120, config.keepalive)


if __name__ == '__main__':
    unittest.main()
