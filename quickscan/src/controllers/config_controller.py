import json
import logging

from flask import Blueprint, jsonify, request

from src import app_config
from src.services import mq_service
from src.services.dso.aanvragen.dso_aanvragen_service import DSOAanvraagService

config_bp = Blueprint('config', __name__, url_prefix='/api/config')


def ongeldig(fout):
    """422-antwoord voor instellingen die niet kloppen; ook gebruikt door de controllers die instellingen ontvangen."""
    return jsonify({
        "error": str(fout), "key": fout.sleutel, "ontbrekend": fout.ontbrekend, "onbekend": fout.onbekend,
    }), 422


@config_bp.errorhandler(Exception)
def onverwacht(fout):
    logging.exception("Fout in config-API")
    return jsonify({"error": "Instellingen konden niet worden verwerkt"}), 500


@config_bp.route('/schema', methods=['GET'])
def schema():
    """Welke instellingen de quickscan verwacht en aan welke regels ze moeten voldoen (geen waarden)."""
    return jsonify({"items": app_config.schema()})


@config_bp.route('/validate', methods=['POST'])
def valideer():
    """Controleert één waarde zonder iets op te slaan; de waarden zelf staan bij de aanroeper."""
    data = request.get_json(silent=True) or {}
    key, value = data.get("key"), data.get("value")
    if key not in app_config.sleutels():
        return jsonify({"error": "Sleutel niet gevonden"}), 404
    if not isinstance(value, str):
        return jsonify({"error": "value (tekst) is verplicht"}), 400
    try:
        app_config.valideer(key, value)
    except app_config.ConfigOngeldig as fout:
        return ongeldig(fout)
    return jsonify({"geldig": True})


@config_bp.route('/certificaat', methods=['GET'])
def certificaat():
    """Vervaldatum van het PKIoverheid-certificaat voor DSO, zodat het beheerscherm kan waarschuwen (alleen lezen)."""
    return jsonify(DSOAanvraagService.certificaat_info())


@config_bp.route('/mq/status', methods=['POST'])
def mq_status():
    """Is de broker bereikbaar en heeft de queue een consumer? Met de verbindingsinstellingen uit de body, anders die uit de .env.

    Gebruikersnaam, wachtwoord en CA-bestand komen altijd uit de .env van de quickscan; het antwoord bevat geen geheimen.
    """
    data = request.get_json(silent=True) or {}
    instellingen = None
    if data:
        try:
            app_config.valideer("mq", json.dumps(data))
        except app_config.ConfigOngeldig as fout:
            return ongeldig(fout)
        instellingen = {"host": data["host"], "poort": data["poort"], "tls": data["tls"], "queue": data["queue"],
                        "heartbeat": data["heartbeat"]}
    return jsonify(mq_service.verbindingsstatus(instellingen))
