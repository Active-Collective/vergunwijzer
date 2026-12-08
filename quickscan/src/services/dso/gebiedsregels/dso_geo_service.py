import asyncio
import logging
import os
import re
import shutil
import time
import uuid
import xml.etree.ElementTree as ET
import zipfile
from asyncio import Semaphore
from pathlib import Path

import aiohttp
import requests
from requests.adapters import HTTPAdapter
from urllib3.util.retry import Retry

from src import app_config
from src.services.request_budget import bounded_timeout

from .geocoordinates_conversion import GeocoordinatesConversion

DSO_SUB_DOMAIN = os.environ.get('DSO_SUB_DOMAIN') or ''
API_KEY = os.environ.get('DSO_API_KEY')
BASE_URL = DSO_SUB_DOMAIN + '/publiek/omgevingsdocumenten/api'

RETRY_SESSION = requests.Session()
RETRY_SESSION.mount(
    "https://",
    HTTPAdapter(max_retries=Retry(
        total=2,
        connect=2,
        read=2,
        status=2,
        backoff_factor=0.5,
        status_forcelist=(429, 500, 502, 503, 504),
        allowed_methods=frozenset({"GET", "POST"}),
        respect_retry_after_header=True,
        raise_on_status=False,
    )),
)

class DSOGeoService:
    REQUEST_TIMEOUT = (5, 20)
    ASYNC_TIMEOUT = aiohttp.ClientTimeout(total=20)

    _semaphore = Semaphore(5)  # Limit concurrent DSO API requests to 5 (adjust as needed)
    _download_dir = os.path.join(os.path.dirname(__file__), "../../../data/downloads/")

    @staticmethod
    async def on_request_start(session, context, params):
        logging.getLogger('aiohttp.client').debug("Starting DSO request")


    @staticmethod
    def search_regelingen_by_geometry(query_params):
        """
        Retrieve current DSO regulations intersecting the supplied geometry.
        """
        url = f"{BASE_URL}/presenteren/v8/regelingen/_zoek"
        headers = {
            "Content-Type": "application/json",
            "Accept": "application/hal+json",
            "Content-Crs": "http://www.opengis.net/def/crs/EPSG/0/28992",
            "Accept-Crs": "http://www.opengis.net/def/crs/EPSG/0/28992",
            "x-api-key": API_KEY,
        }

        response = RETRY_SESSION.post(
            url,
            json=query_params,
            headers=headers,
            params={"size": 200},
            timeout=bounded_timeout(DSOGeoService.REQUEST_TIMEOUT),
        )

        if response.status_code == 200:
            return response.json()

        raise Exception(f"Failed to retrieve DSO regulations: status={response.status_code}")

    @staticmethod
    def extract_xml_text(xml_content):
        try:
            return " ".join(ET.fromstring(xml_content).itertext())
        except ET.ParseError:
            return xml_content

    @classmethod
    def get_regulation_text_by_geometry(cls, regulation, geometry):
        regulation_id = regulation["identificatie"]
        uri_identificatie = re.sub(r"[^\w]+", "_", regulation_id)
        annotation_href = regulation.get("_links", {}).get("annotaties", {}).get("href", "")
        annotation_type = (
            "divisieannotaties"
            if "divisieannotaties" in annotation_href
            else "regeltekstannotaties"
        )
        annotation_key = (
            "divisieteksten"
            if annotation_type == "divisieannotaties"
            else "regelteksten"
        )
        headers = {
            "Content-Type": "application/json",
            "Accept": "application/hal+json",
            "Content-Crs": "http://www.opengis.net/def/crs/EPSG/0/28992",
            "x-api-key": API_KEY,
        }
        annotation_url = (
            f"{BASE_URL}/presenteren/v8/regelingen/{uri_identificatie}/"
            f"{annotation_type}/_zoek"
        )
        annotation_response = RETRY_SESSION.post(
            annotation_url,
            json={"geometrie": geometry},
            headers=headers,
            timeout=bounded_timeout(cls.REQUEST_TIMEOUT),
        )
        if annotation_response.status_code != 200:
            raise Exception(
                f"Failed to retrieve DSO annotations: status={annotation_response.status_code}"
            )

        component_ids = {
            annotation.get("wId")
            for annotation in annotation_response.json().get(annotation_key, [])
            if annotation.get("wId")
        }
        if not component_ids:
            return None

        document_url = (
            f"{BASE_URL}/presenteren/v8/regelingen/{uri_identificatie}/documentstructuur"
        )
        document_response = RETRY_SESSION.get(
            document_url,
            headers={"Accept": "application/hal+json", "x-api-key": API_KEY},
            timeout=bounded_timeout(cls.REQUEST_TIMEOUT),
        )
        if document_response.status_code != 200:
            raise Exception(
                f"Failed to retrieve DSO document structure: status={document_response.status_code}"
            )

        texts = []
        stack = [document_response.json()]
        while stack:
            value = stack.pop()
            if isinstance(value, dict):
                if value.get("identificatie") in component_ids:
                    texts.extend(
                        cls.extract_xml_text(value[field])
                        for field in ("kop", "inhoud", "conditieArtikel")
                        if isinstance(value.get(field), str)
                    )
                stack.extend(value.values())
            elif isinstance(value, list):
                stack.extend(value)

        return "\n".join(dict.fromkeys(texts)) or None


    @classmethod
    async def request_regeling_generation(cls, regeling_id):
        """
        Request the generation of a regeling archive based on a single id.
        """
        url = f"{BASE_URL}/downloaden/v1/aanvraag"
        headers = {
            "Content-Type": "application/json",
            "Accept": "application/json",
            "x-api-key": API_KEY
        }

        data = {"regelingId": regeling_id}  # Single ID


        trace_config = aiohttp.TraceConfig()
        trace_config.on_request_start.append(cls.on_request_start)

        async with aiohttp.ClientSession(
            trace_configs=[trace_config],
            timeout=cls.ASYNC_TIMEOUT,
        ) as session:

            async with session.post(url, json=data, headers=headers) as response:
                if response.status == 202:
                    return (await response.json()).get("verzoekIdentificatie")
                elif response.status == 429:  # Too Many Requests
                    retry_after = int(response.headers.get("Retry-After", 2))  # Default to 2 second
                    logging.warning(f"Rate limit hit. Retrying after {retry_after} seconds...")
                    await asyncio.sleep(retry_after)
                    return await cls.request_regeling_generation(regeling_id)  # Retry
                else:
                    # Log detailed error information
                    status_code = response.status
                    logging.error(
                    f"Failed to request regeling {regeling_id}"
                    f"generation: HTTP {status_code}"
                    )

                    raise Exception(
                    f"Failed to request regeling {regeling_id}"
                    f"generation: HTTP {status_code}"
                    )


    @classmethod
    async def check_regeling_status(cls, verzoek_identificatie):
        """
        Check the status of the regeling archive generation.
        Retries up to 5 times over 30 seconds in case of transient errors.
        """
        url = f"{BASE_URL}/downloaden/v1/status/{verzoek_identificatie}"
        headers = {
            "Accept": "application/json",
            "x-api-key": API_KEY
        }
        max_attempts = 5
        retry_interval = 6  # 6 seconds between retries
        timeout = 30  # Maximum total retry time in seconds


        trace_config = aiohttp.TraceConfig()
        trace_config.on_request_start.append(cls.on_request_start)

        start_time = time.time()
        attempt = 0

        async with cls._semaphore:
            async with aiohttp.ClientSession(
                trace_configs=[trace_config],
                timeout=cls.ASYNC_TIMEOUT,
            ) as session:
                while attempt < max_attempts and (time.time() - start_time) < timeout:
                    attempt += 1
                    try:
                        async with session.get(url, headers=headers) as response:
                            if response.status == 200:
                                status_data = await response.json()
                                status = status_data.get("status")
                                if status == "BESCHIKBAAR":
                                    return True
                                elif status == "Mislukt":
                                    logging.error(f"Regeling archive generation failed: {status_data}")
                                    raise Exception(f"Regeling archive generation failed: {status_data}")
                                else:
                                    logging.info(f"Regeling status: {status}. Waiting for completion...")
                            elif response.status == 429:  # Too Many Requests
                                retry_after = int(response.headers.get("Retry-After", 2))  # Default to 2 seconds
                                logging.warning(f"Rate limit hit. Retrying after {retry_after} seconds...")
                                await asyncio.sleep(retry_after)
                                continue  # Retry immediately
                            else:
                                logging.error(
                                f"Unexpected response while checking regeling status: {response.status}"
                                )
                                response.raise_for_status()
                    except aiohttp.ClientError as e:
                        logging.error(f"Network error: {e}")
                    except TimeoutError:
                        logging.error("Request timed out.")
                    except Exception as e:
                        logging.error(f"Unexpected error: {e}")

                    if attempt < max_attempts:
                        await asyncio.sleep(retry_interval)  # Wait before retrying

                logging.error(
                f"Maximum retry attempts reached or timeout exceeded."
                f"Regeling status check failed for: {verzoek_identificatie}."
                )

                raise Exception(
                f"Maximum retry attempts reached or timeout exceeded."
                f"Regeling status check failed for: {verzoek_identificatie}."
                )


    @classmethod
    async def get_regeling_url(cls, verzoek_identificatie):
        """
        Get the URL for the regeling archive.
        """
        url = f"{BASE_URL}/downloaden/v1/teruglevering/{verzoek_identificatie}"
        headers = {
            "Accept": "application/json",
            "x-api-key": API_KEY
        }


        trace_config = aiohttp.TraceConfig()
        trace_config.on_request_start.append(cls.on_request_start)

        async with aiohttp.ClientSession(
            trace_configs=[trace_config],
            timeout=cls.ASYNC_TIMEOUT,
        ) as session:
            async with session.get(url, headers=headers) as response:
                if response.status == 200:
                    return (await response.json()).get("url")
                elif response.status == 429:  # Too Many Requests
                    retry_after = int(response.headers.get("Retry-After", 2))  # Default to 2 seconds
                    logging.warning(f"Rate limit hit. Retrying after {retry_after} seconds...")
                    await asyncio.sleep(retry_after)
                    return await cls.get_regeling_url(verzoek_identificatie)
                else:
                    logging.error("Failed to retrieve regeling URL: status=%s", response.status)
                    raise Exception(f"Failed to retrieve regeling URL: status={response.status}")


    @classmethod
    async def download_regeling_archive(cls, regeling_archive_url):
        """
        Asynchronously download the regeling archive from the provided URL.
        """
        headers = {
            "Accept": "application/json",
            "x-api-key": API_KEY
        }

        # Ensure the download directory exists
        os.makedirs(cls._download_dir, exist_ok=True)

        # Generate a unique file name
        file_name = f"regeling_{uuid.uuid4().hex[:8]}_{int(time.time())}.zip"
        file_path = os.path.join(cls._download_dir, file_name)


        trace_config = aiohttp.TraceConfig()
        trace_config.on_request_start.append(cls.on_request_start)

        async with aiohttp.ClientSession(
            trace_configs=[trace_config],
            timeout=cls.ASYNC_TIMEOUT,
        ) as session:
            async with session.get(regeling_archive_url, headers=headers) as response:
                if response.status == 200:
                    # Write the content to the file asynchronously
                    with open(file_path, "wb") as f:
                        async for chunk in response.content.iter_chunked(1024):
                            f.write(chunk)
                    logging.debug("Regeling archive downloaded successfully")
                    return file_path
                elif response.status == 429:  # Too Many Requests
                    retry_after = int(response.headers.get("Retry-After", 2))  # Default to 2 second
                    logging.warning(f"Rate limit hit. Retrying after {retry_after} seconds...")
                    await asyncio.sleep(retry_after)
                    return await cls.download_regeling_archive(regeling_archive_url)  # Retry
                else:
                    logging.error(
                    f"Failed to download regeling archive: status={response.status}"
                    )

                    raise Exception(
                    f"Failed to download regeling archive: status={response.status}"
                    )


    @classmethod
    async def retrieve_regelingen(cls, regeling_ids):
        """
        Complete flow for requesting, checking, and downloading the regeling archive
        for a list of IDs.
        Continues processing other IDs even if one fails.
        """
        regeling_ids = [
            regeling_id
            for regeling_id in regeling_ids
            if isinstance(regeling_id, str) and regeling_id.startswith("/akn/")
        ]

        async def process_regeling(regeling_id):
            try:
                verzoek_identificatie = await cls.request_regeling_generation(regeling_id)
                regeling_archive_ready = await cls.check_regeling_status(verzoek_identificatie)
                if regeling_archive_ready:
                    regeling_archive_url = await cls.get_regeling_url(verzoek_identificatie)
                    regeling_path = await cls.download_regeling_archive(regeling_archive_url)
                    return await cls.extract_regeling_text_from_archive(regeling_path)
            except Exception as e:
                logging.error(f"Failed to process regeling ID {regeling_id}: {e}")
                return {"regeling_id": regeling_id, "error": str(e)}  # Return error details for this ID

        # Use asyncio.gather to process all regeling_ids concurrently
        tasks = [process_regeling(regeling_id) for regeling_id in regeling_ids]
        results = await asyncio.gather(*tasks, return_exceptions=True)

        # Handle results: exceptions are part of the results if return_exceptions=True
        #successful_results = [res for res in results if not isinstance(res, Exception)]

        successful_results = []
        seen = set()
        for res in results:
            if not isinstance(res, Exception):
                # Convert the result to a hashable representation (e.g., a string or tuple)
                res_tuple = (
                tuple(sorted(res.items())) if isinstance(res, dict)
                else tuple(res) if isinstance(res, (list, tuple))
                else res
                )
                if res_tuple not in seen:
                    seen.add(res_tuple)
                    successful_results.append(res)

        errors = [
        res for res in results if isinstance(res, dict) and "error" in res
        ]

        logging.info("Regelingen retrieved: successful_count=%s error_count=%s", len(successful_results), len(errors))

        return {"results": successful_results, "errors": errors}


    @classmethod
    async def extract_regeling_text_from_archive(cls, archive_path):
        """
        Extracts the exact content from the Tekst.xml file in the Regeling folder
        of a given archive.
        """
        temp_dir = Path("temp_extracted") / Path(archive_path).stem
        temp_dir.mkdir(parents=True, exist_ok=True)

        try:
            # Extract the archive
            with zipfile.ZipFile(archive_path, 'r') as zip_ref:
                zip_ref.extractall(temp_dir)

            # Locate the Tekst.xml file in the Regeling folder
            tekst_file_path = temp_dir / "Regeling" / "Tekst.xml"
            if tekst_file_path.exists():
                # Parse and extract all text content
                tree = ET.parse(tekst_file_path)
                root = tree.getroot()

                # Concatenate all text nodes in order
                extracted_text = "\n".join(
                    element.text.strip()
                    for element in root.iter()
                    if element.text and element.text.strip()
                )

            else:
                logging.error(f"Tekst.xml not found in the Regeling folder: {archive_path}.")
                extracted_text = "Tekst.xml not found in the Regeling folder."
        except Exception as e:
            logging.error(f"Error processing archive: {e}")
            extracted_text = f"Error processing archive: {e}"
        finally:
            # Cleanup the extracted files
            shutil.rmtree(temp_dir, ignore_errors=True)

        return extracted_text

    @classmethod
    async def retrieve_geodata(cls, geo_dict):
        try:
            transformed = GeocoordinatesConversion.convert_geojson_to_epsg28992(geo_dict)
            geometry = transformed["geo"]["geometrie"]
            response = cls.search_regelingen_by_geometry({
                "geometrie": geometry,
            })
            regelingen = [
                regeling
                for regeling in response.get("_embedded", {}).get("regelingen", [])
                if regeling.get("identificatie") not in app_config.gemeente("ignore_omgevingsplannen")
            ]
            texts = []
            errors = []
            for regeling in regelingen:
                try:
                    text = cls.get_regulation_text_by_geometry(regeling, geometry)
                    if text:
                        texts.append(text)
                except Exception as e:
                    logging.warning(
                        "DSO regulation incomplete regulation_id=%s error=%s",
                        regeling.get("identificatie"),
                        e,
                    )
                    errors.append({
                        "regeling_id": regeling.get("identificatie"),
                        "error": str(e),
                    })

            return {
                "results": list(dict.fromkeys(texts)),
                "errors": errors,
                "documenten": list(dict.fromkeys(
                    regeling.get("citeerTitel")
                    for regeling in regelingen
                    if regeling.get("citeerTitel")
                )),
                # Titel -> pagina in "Regels op de kaart" (omgevingswet.overheid.nl).
                "documenten_links": {
                    regeling["citeerTitel"]: (
                        "https://omgevingswet.overheid.nl/regels-op-de-kaart/documenten/"
                        + re.sub(r"[^\w]+", "_", regeling["identificatie"])
                    )
                    for regeling in regelingen
                    if regeling.get("citeerTitel") and regeling.get("identificatie")
                },
            }
        except Exception as e:
            logging.warning("DSO geodata incomplete phase=retrieve_geodata error=%s", e)
            return {
                "results": [],
                "errors": [{
                    "service": "dso",
                    "phase": "retrieve_geodata",
                    "error": str(e),
                }],
                "documenten": [],
                "documenten_links": {},
            }


# Complete Process
