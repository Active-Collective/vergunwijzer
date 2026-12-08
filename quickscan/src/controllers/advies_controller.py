import contextlib
import json
import logging
import os
import re
import threading
import time
import uuid

from flask import Blueprint, jsonify, request

from src import app_config
from src.controllers.config_controller import ongeldig
from src.services.llm_service import AdviceCancelled, LlmService, standaard_model
from src.services.mq_service import LlmWorkerError

_JOB_TIMEOUT_SECONDS = 950  # iets meer dan MqService timeout van 900s

advies_bp = Blueprint('advies', __name__, url_prefix='/api')

# File-based job store: each job is a JSON file in _JOBS_DIR.
# Shared across all Gunicorn worker processes via the filesystem.
_JOBS_DIR = os.environ.get('ADVICE_JOBS_DIR', '/tmp/advice_jobs')
os.makedirs(_JOBS_DIR, exist_ok=True)

_SAFE_JOB_ID = re.compile(r'^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$')


def _job_path(job_id: str) -> str:
    return os.path.join(_JOBS_DIR, f"{job_id}.json")


def _write_job(job_id: str, payload: dict):
    path = _job_path(job_id)
    tmp_path = path + ".tmp"
    with open(tmp_path, 'w', encoding='utf-8') as f:
        json.dump(payload, f, ensure_ascii=False)
    os.replace(tmp_path, path)  # atomic on POSIX


def _read_job(job_id: str) -> dict | None:
    try:
        with open(_job_path(job_id), encoding='utf-8') as f:
            return json.load(f)
    except FileNotFoundError:
        return None


def _delete_job(job_id: str):
    with contextlib.suppress(FileNotFoundError):
        os.remove(_job_path(job_id))


def _job_is_verlopen(job_id: str) -> bool:
    """Verwijderd (de status-aanvraag gaf al een time-out of de job is opgeruimd) of ouder dan de time-out."""
    job = _read_job(job_id)
    return job is None or time.time() - job.get("created_at", time.time()) > _JOB_TIMEOUT_SECONDS


def _meta(model, versies) -> dict:
    """Wat er voor dit antwoord is gebruikt: het model en de versie van elke prompt/instelling die is gelezen."""
    return {"model": model, "prompt_versies": dict(versies)}


def _run_advice_job(job_id: str, data: dict):
    llm_service = None
    try:
        llm_service = LlmService()
        # De thread erft de instellingen van het verzoek niet; ze komen uit de data van de opdracht.
        with app_config.gebruik(data.get('instellingen')), app_config.versies_bijhouden() as versies:
            advice = llm_service.generate_advice(
                data['relevant_rules'],
                data['application_details'],
                data['original_application_details'],
                data['model'],
                data.get('extra_information', ""),
                data.get('construction_designation', ""),
                data.get('measurements'),
                plan_artikelen=data.get('plan_artikelen'),
                vergunningvrij=data.get('vergunningvrij'),
                afbreken=lambda: _job_is_verlopen(job_id),
            )
        if _read_job(job_id) is None:
            return  # verlopen of ingetrokken terwijl we bezig waren; niemand haalt dit nog op
        _write_job(job_id, {"status": "done", "advice": advice, "meta": _meta(data['model'], versies)})
    except AdviceCancelled as e:
        logging.warning("Advice job %s afgebroken: %s", job_id, e)
    except Exception as e:
        logging.exception("Async advice job %s failed", job_id)
        # Timeout- en workerfouten hebben een veilige, gebruikersgerichte melding; de rest niet.
        message = str(e) if isinstance(e, (TimeoutError, LlmWorkerError, app_config.ConfigOngeldig)) else "Advies genereren mislukt"
        _write_job(job_id, {"status": "error", "error": message})
    finally:
        if llm_service is not None:
            llm_service.mq_service.close_connection()


@advies_bp.route('/generate_advice', methods=['POST'])
def generate_advice():
    try:
        data = request.json

        if not data:
            return jsonify({"error": "Missing required fields: regelteksten, details, address and template"}), 400

        required_fields = ['relevant_rules', 'application_details', 'original_application_details', 'model']

        for field in required_fields:
            if field not in data:
                return jsonify({"error": f"Missing required field: {field}"}), 400

        try:
            app_config.lees_instellingen(data.get('instellingen'))
        except app_config.ConfigOngeldig as fout:
            return ongeldig(fout)

        job_id = str(uuid.uuid4())
        _write_job(job_id, {"status": "pending", "created_at": time.time()})

        thread = threading.Thread(target=_run_advice_job, args=(job_id, data), daemon=True)
        thread.start()

        return jsonify({"job_id": job_id, "status": "pending"}), 202

    except Exception:
        logging.exception("Error starting advice job")
        return jsonify({"error": "Advice job could not be started"}), 500


@advies_bp.route('/advice_status/<job_id>', methods=['GET'])
def advice_status(job_id: str):
    if not _SAFE_JOB_ID.match(job_id):
        return jsonify({"error": "Invalid job_id"}), 400

    job = _read_job(job_id)

    if job is None:
        return jsonify({"error": "Job not found"}), 404

    if job["status"] == "pending":
        age = time.time() - job.get("created_at", time.time())
        if age > _JOB_TIMEOUT_SECONDS:
            _delete_job(job_id)
            return jsonify({"status": "error", "error": "Advies genereren duurde te lang (timeout). Probeer het opnieuw."}), 504
        return jsonify({"status": "pending"}), 202

    if job["status"] == "error":
        _delete_job(job_id)
        return jsonify({"status": "error", "error": job["error"]}), 500

    # done
    _delete_job(job_id)
    return jsonify({"status": "done", "advice": job["advice"], "meta": job.get("meta")}), 200

@advies_bp.route('/propose_articles', methods=['POST'])
def propose_articles():
    """Synchroon: één LLM-call met alleen artikeltitels en -begin, dus binnen enkele seconden."""
    data = request.get_json(silent=True) or {}
    artikelen = data.get('artikelen')
    if not isinstance(artikelen, list) or not artikelen or not all(
        isinstance(a, dict) and a.get('sleutel') and a.get('titel') for a in artikelen
    ):
        return jsonify({"error": "artikelen (met sleutel en titel) is required"}), 400

    llm_service = LlmService()
    try:
        model = data.get('model') or standaard_model()
        with app_config.gebruik(data.get('instellingen')), app_config.versies_bijhouden() as versies:
            voorstel = llm_service.propose_articles(
                artikelen,
                data.get('application_details', ''),
                data.get('original_application_details', ''),
                data.get('extra_information', ''),
                model,
                data.get('standaard') or [],
            )
        return jsonify({"voorstel": voorstel, "meta": _meta(model, versies)})
    except app_config.ConfigOngeldig as fout:
        return ongeldig(fout)
    except TimeoutError as e:
        logging.warning("LLM timeout while proposing articles: %s", e)
        return jsonify({"error": "LLM timeout"}), 504
    except LlmWorkerError as e:
        logging.warning("LLM worker error while proposing articles: %s", e.code)
        return jsonify({"error": str(e), "code": e.code}), 502
    except Exception:
        logging.exception("Error proposing articles")
        return jsonify({"error": "Article proposal failed"}), 500
    finally:
        llm_service.mq_service.close_connection()

