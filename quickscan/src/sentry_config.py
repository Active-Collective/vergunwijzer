import logging
import os
import re
from collections.abc import MutableMapping

import sentry_sdk
from sentry_sdk.integrations.flask import FlaskIntegration
from sentry_sdk.integrations.logging import LoggingIntegration

SENSITIVE_KEYS = {
    "authorization",
    "cookie",
    "set-cookie",
    "x-api-key",
    "api-key",
    "apikey",
    "password",
    "token",
    "secret",
}

SECRET_PATTERN = re.compile(
    r"(?i)(authorization|x-api-key|api[_-]?key|token|password|secret)([\"'\s:=]+)([^\"'\s,;]+)"
)


def _redact_text(value):
    if not isinstance(value, str):
        return value

    redacted = SECRET_PATTERN.sub(r"\1\2[Filtered]", value)
    if len(redacted) > 2000:
        return redacted[:2000] + "... [truncated]"
    return redacted


def _scrub_mapping(mapping):
    if not isinstance(mapping, MutableMapping):
        return mapping

    for key in list(mapping.keys()):
        normalized_key = str(key).lower()
        value = mapping[key]

        if normalized_key in SENSITIVE_KEYS or any(part in normalized_key for part in SENSITIVE_KEYS):
            mapping[key] = "[Filtered]"
        elif isinstance(value, MutableMapping):
            _scrub_mapping(value)
        elif isinstance(value, list):
            mapping[key] = [_scrub_mapping(item) if isinstance(item, MutableMapping) else _redact_text(item) for item in value]
        else:
            mapping[key] = _redact_text(value)

    return mapping


def before_send(event, hint):
    request = event.get("request")
    if isinstance(request, MutableMapping):
        _scrub_mapping(request.get("headers", {}))
        _scrub_mapping(request.get("env", {}))
        request.pop("data", None)

    _scrub_mapping(event.get("extra", {}))

    logentry = event.get("logentry")
    if isinstance(logentry, MutableMapping):
        for key in ("message", "formatted"):
            if key in logentry:
                logentry[key] = _redact_text(logentry[key])

    for breadcrumb in event.get("breadcrumbs", {}).get("values", []):
        if isinstance(breadcrumb, MutableMapping):
            breadcrumb["message"] = _redact_text(breadcrumb.get("message"))
            _scrub_mapping(breadcrumb.get("data", {}))

    return event


def init_sentry():
    dsn = os.getenv("SENTRY_DSN")
    if not dsn:
        return

    sentry_sdk.init(
        dsn=dsn,
        integrations=[
            FlaskIntegration(),
            LoggingIntegration(level=logging.INFO, event_level=logging.ERROR),
        ],
        environment=os.getenv("SENTRY_ENVIRONMENT", "production"),
        release=os.getenv("SENTRY_RELEASE"),
        traces_sample_rate=float(os.getenv("SENTRY_TRACES_SAMPLE_RATE", "0") or 0),
        send_default_pii=False,
        before_send=before_send,
    )
