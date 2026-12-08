import logging

from flask import Blueprint, jsonify

from src.services.dso.aanvragen.dso_aanvragen_service import (
    DSOAanvraagError,
    DSOAanvraagService,
)

aanvraag_bp = Blueprint('aanvraag', __name__, url_prefix='/api/aanvraag')

@aanvraag_bp.route('/<verzoek_id>', methods=['GET'])
def get_aanvraag(verzoek_id):

    try:

        if not verzoek_id.isnumeric():
            return jsonify({"error": "Verzoek_id must be an integer"}), 400

        dso_response = DSOAanvraagService.get_aanvraag(verzoek_id)

        response = {
            "verzoek_id": verzoek_id,
            "xml_content": dso_response
        }

        return jsonify(response)

    except DSOAanvraagError as error:
        status_code = 404 if error.status_code == 404 else 502
        log = logging.warning if status_code == 404 else logging.error
        log(
            "DSO aanvraag unavailable status=%s code=%s",
            error.status_code,
            error.code,
        )
        return jsonify({
            "error": str(error),
            "errors": [{
                "service": "dso",
                "phase": "application_details",
                "code": error.code,
                "http_status": error.status_code,
                "retryable": error.retryable,
            }],
            "verzoek_id": verzoek_id,
        }), status_code
    except Exception:
        logging.exception("Error retrieving aanvraag")
        return jsonify({
            "error": "Retrieving application failed",
            "verzoek_id": verzoek_id,
        }), 500
