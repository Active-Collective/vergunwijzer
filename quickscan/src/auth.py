import hmac
import os

from flask import jsonify, request


def has_valid_api_key():
    expected_api_key = os.getenv('API_KEY')
    provided_api_key = request.headers.get('x-api-key')

    if not expected_api_key or not provided_api_key:
        return False

    return hmac.compare_digest(provided_api_key, expected_api_key)

def protect_blueprint(bp):
    @bp.before_request
    def before_request():
        if not has_valid_api_key():
            return jsonify({"message": "Forbidden"}), 403
