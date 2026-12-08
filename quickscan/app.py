import gc
import os

from flask import Flask, request

from src.auth import protect_blueprint
from src.controllers.aanvraag_controller import aanvraag_bp
from src.controllers.advies_controller import advies_bp
from src.controllers.config_controller import config_bp
from src.controllers.document_controller import document_bp
from src.controllers.regeltekst_controller import regelteksten_bp
from src.sentry_config import init_sentry

init_sentry()

app = Flask(__name__)

@app.get("/healthz")
def healthz():
    return {
        "status": "ok",
        "service": "quick-scan",
        "release": os.getenv("SENTRY_RELEASE", "local"),
    }


@app.teardown_request
def cleanup_after_request(exception=None):
    gc.collect()

    for f in request.files.values():
        if not f.stream.closed:
            try:
                f.stream.close()
            except Exception as e:
                app.logger.warning(f"Failed to close file stream: {e}")


#Aanvraagcontroller
protect_blueprint(aanvraag_bp)
app.register_blueprint(aanvraag_bp)

#Regeltekstcontroller
protect_blueprint(regelteksten_bp)
app.register_blueprint(regelteksten_bp)

#Adviescontroller
protect_blueprint(advies_bp)
app.register_blueprint(advies_bp)

#Documentcontroller
protect_blueprint(document_bp)
app.register_blueprint(document_bp)

#Config-API (schema en validatie van de instellingen die Laravel meestuurt)
protect_blueprint(config_bp)
app.register_blueprint(config_bp)


if __name__ == "__main__":
    app.run(debug=os.getenv("APP_DEBUG", "false").lower() == "true")
