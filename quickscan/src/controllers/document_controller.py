import logging
import os

from flask import Blueprint, after_this_request, jsonify, request, send_file

from src import app_config
from src.controllers.config_controller import ongeldig
from src.services.document_service import DocumentService
from src.services.llm_service import LlmService
from src.services.uitslag_service import UitslagService

document_service = DocumentService()
llm_service = LlmService()

document_bp = Blueprint('document', __name__, url_prefix='/api/document')


def _remove_after_response(path):
    @after_this_request
    def remove(response):
        try:
            os.remove(path)
        except OSError:
            logging.warning("Kon tijdelijk document niet verwijderen")
        return response


@document_bp.route('/generate-vooroverleg-document', methods=['POST'])
def generate_advice():
    try:
        data = request.get_json()
        if data is None:
            return jsonify({"error": "Invalid JSON"}), 400
        if not data.get("advice"):
            return jsonify({"error": "No advice provided"}), 400

        with app_config.gebruik(data.get("instellingen")):
            feasible_prompt = UitslagService.get_feasible_prompt(data.get("advice"))
            feasible_text = llm_service.generate(feasible_prompt, think=False)
            advice = {"feasible": feasible_text}

            document_path = document_service.generate_vooroverleg_uitslag(advice, data)
        _remove_after_response(document_path)
        return send_file(document_path, as_attachment=True)
    except app_config.ConfigOngeldig as fout:
        return ongeldig(fout)
    except TimeoutError:
        logging.warning("LLM timeout while generating document")
        return jsonify({"error": "LLM timeout"}), 408
    except Exception:
        logging.exception("Error generating document")
        return jsonify({"error": "Document generation failed"}), 500


@document_bp.route('/html_to_doc', methods=['POST'])
def convert_html_to_doc():
    try:
        data = request.get_json()
        if not data or not data.get("html_content"):
            return jsonify({"error": "No html content provided"}), 400

        document_path = document_service.html_to_docx_with_pandoc(data.get("html_content"))
        _remove_after_response(document_path)
        return send_file(document_path, as_attachment=True)
    except Exception:
        logging.exception("Error converting html to docx")
        return jsonify({"error": "Document conversion failed"}), 500
