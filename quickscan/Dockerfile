FROM python:3.12-slim@sha256:02108f5d322dd89f1c9e552442c25acb0543dfdbc455693a5599624f20d9155d

WORKDIR /app

# Install current security updates and required tools.
RUN apt-get update \
    && apt-get upgrade -y \
    && apt-get install -y --no-install-recommends pandoc \
    && rm -rf /var/lib/apt/lists/*

COPY requirements.txt /app/requirements.txt
# Install Python dependencies
RUN pip install --no-cache-dir --upgrade pip==26.2.0 \
    && pip install --no-cache-dir --default-timeout=120 --retries=5 -r /app/requirements.txt \
    && python -m pip uninstall --yes pip

COPY app.py /app/app.py
COPY src /app/src
COPY tests /app/tests

ENV FLASK_APP=app.py
ENV PYTHONPATH=/app
EXPOSE 5003

CMD ["gunicorn", "app:app", "-c", "/app/src/gunicorn_config.py"]
