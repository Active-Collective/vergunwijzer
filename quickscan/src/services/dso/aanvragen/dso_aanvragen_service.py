import contextlib
import logging
import os
import tempfile
from datetime import UTC, datetime

import requests
from cryptography.hazmat.primitives.serialization import Encoding, NoEncryption, PrivateFormat
from cryptography.hazmat.primitives.serialization.pkcs12 import load_key_and_certificates
from requests.adapters import HTTPAdapter


class DSOAanvraagError(RuntimeError):
    def __init__(self, message, *, status_code=None, code="upstream_error", retryable=False):
        super().__init__(message)
        self.status_code = status_code
        self.code = code
        self.retryable = retryable


class DSOAanvraagService:

    _pfx_path = os.environ.get("PKIO_PFX_PATH")
    _pfx_password = os.environ.get('PKIO_PASSWORD')
    _rest_base_url = os.environ.get('PKIO_DSO_SUB_DOMAIN')

    @classmethod
    def certificaat_info(cls):
        """Alleen lezen: of het PKIoverheid-certificaat er is en tot wanneer het geldig is. Geeft nooit de sleutel of het wachtwoord prijs."""
        try:
            with open(cls._pfx_path, 'rb') as pfx_file:
                _, certificaat, _ = load_key_and_certificates(pfx_file.read(), (cls._pfx_password or '').encode() or None)
        except Exception:
            return {"aanwezig": False}
        geldig_tot = certificaat.not_valid_after_utc
        return {
            "aanwezig": True,
            "geldig_tot": geldig_tot.isoformat(),
            "dagen": (geldig_tot - datetime.now(UTC)).days,
            "onderwerp": certificaat.subject.rfc4514_string(),
        }

    @classmethod
    def get_aanvraag(cls, verzoek_id, method='GET', headers=None):
        """
        Perform an HTTP request to an endpoint using a PFX certificate for client authentication.

        Args:
            endpoint (str): The URL of the HTTP endpoint.
            pfx_path (str): Path to the PFX file on the filesystem.
            pfx_password (str): Password for the PFX file.
            method (str): HTTP method to use (e.g., 'GET', 'POST'). Defaults to 'GET'.
            data (dict): Data to send in the body of the request (for POST/PUT). Defaults to None.
            headers (dict): Additional headers to include in the request. Defaults to None.

        Returns:
            requests.Response: The response from the HTTP request.
        """
        rest_base_url = cls._rest_base_url
        url = f"{rest_base_url}/overheid/verzoeken/api/afhandelen/v3/verzoeken/{verzoek_id}"
        try:
            # Load the PFX file
            logging.debug("Loading PFX file")
            with open(cls._pfx_path, 'rb') as pfx_file:
                pfx_data = pfx_file.read()
                logging.debug("PFX file loaded")
            # Load the PFX file (PKCS#12 format)
            logging.debug("Parsing PFX file")
            private_key, certificate, additional_certs = load_key_and_certificates(
                pfx_data,
                cls._pfx_password.encode('utf-8') if cls._pfx_password else None,
            )
            logging.debug("PFX file parsed")
            logging.debug("Extracting private key and certificate")
            # Extract private key in PEM format
            private_key_pem = private_key.private_bytes(
                encoding=Encoding.PEM,
                format=PrivateFormat.PKCS8,
                encryption_algorithm=NoEncryption()
            )
            logging.debug("Private key extracted")
            logging.debug("Extracting certificate")
            # Extract certificate in PEM format (leaf + chain)
            certificate_pem = certificate.public_bytes(Encoding.PEM)
            if additional_certs:
                for ca_cert in additional_certs:
                    certificate_pem += ca_cert.public_bytes(Encoding.PEM)
            # Write the key and certificate to temporary files
            with tempfile.NamedTemporaryFile(delete=False) as key_file, \
                 tempfile.NamedTemporaryFile(delete=False) as cert_file:
                key_file.write(private_key_pem)
                key_file_path = key_file.name
                cert_file.write(certificate_pem)
                cert_file_path = cert_file.name

            session = requests.Session()
            adapter = HTTPAdapter(pool_connections=20, pool_maxsize=20)
            session.mount('https://', adapter)

            logging.info("Sending DSO aanvraag request")
            response = session.request(
                method,
                url,
                headers=headers,
                cert=(cert_file_path, key_file_path),
                verify=True,
                timeout=30
            )
            if response.status_code == 200:
                response_data = response.json()
                logging.info(f"DSO aanvraag response keys: {list(response_data.keys())}")

                links = response_data.get("_links")
                if not links:
                    raise DSOAanvraagError(
                        "DSO response bevat geen '_links'",
                        status_code=502,
                        code="invalid_upstream_response",
                        retryable=True,
                    )

                verzoek_xml = links.get("verzoekXml")
                if not verzoek_xml:
                    raise DSOAanvraagError(
                        "DSO response bevat geen 'verzoekXml' link",
                        status_code=502,
                        code="invalid_upstream_response",
                        retryable=True,
                    )

                xml_link = verzoek_xml.get("href")
                if not xml_link:
                    raise DSOAanvraagError(
                        "verzoekXml bevat geen 'href'",
                        status_code=502,
                        code="invalid_upstream_response",
                        retryable=True,
                    )

                logging.info("XML link gevonden in DSO response")
                response = session.request(
                    method,
                    xml_link,
                    headers=headers,
                    cert=(cert_file_path, key_file_path),
                    verify=True,
                    timeout=30
                )
                logging.info(f"XML response status: {response.status_code}, content-length: {len(response.content)} bytes")
                if response.status_code == 200:
                    if not response.text:
                        raise DSOAanvraagError(
                            "DSO retourneerde lege XML content",
                            status_code=502,
                            code="empty_upstream_response",
                            retryable=True,
                        )
                    logging.info("XML succesvol opgehaald")
                    return response.text
                else:
                    raise DSOAanvraagError(
                        f"Error retrieving XML with status: {response.status_code}",
                        status_code=response.status_code,
                        code=(
                            "source_not_found"
                            if response.status_code == 404
                            else "upstream_error"
                        ),
                        retryable=response.status_code >= 500,
                    )
            else:
                raise DSOAanvraagError(
                    f"Error retrieving aanvraag with status: {response.status_code}",
                    status_code=response.status_code,
                    code=(
                        "source_not_found"
                        if response.status_code == 404
                        else "upstream_error"
                    ),
                    retryable=response.status_code >= 500,
                )

        except DSOAanvraagError:
            raise
        except Exception as e:
            raise DSOAanvraagError(
                f"Error during request with PFX: {e}",
                code="upstream_error",
                retryable=True,
            ) from e

        finally:
            # Clean up temporary files
            for file_path in [locals().get('key_file_path'), locals().get('cert_file_path')]:
                if file_path:
                    with contextlib.suppress(Exception):
                        os.remove(file_path)
