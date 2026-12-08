import hashlib
import logging
import os
import re
import time
from urllib.parse import urldefrag

import pyproj
import requests
from bs4 import BeautifulSoup
from requests.adapters import HTTPAdapter
from shapely.geometry import shape
from shapely.ops import transform
from urllib3.util.retry import Retry

from src.services.request_budget import (
    RequestBudgetExceeded,
    bounded_sleep,
    bounded_timeout,
    increment_request_counter,
    record_phase_duration,
    request_cache,
)

RP_SUB_DOMAIN = os.environ.get('RP_SUB_DOMAIN') or ''
API_KEY = os.environ.get('RP_API_KEY')
BASE_URL = RP_SUB_DOMAIN + '/ruimtelijke-plannen/api'
REQUEST_TIMEOUT = (5, 20)

# Regelteksten van een gepubliceerd plan wijzigen niet meer, dus deze cache heeft
# bewust geen TTL (zelfde aanpak als de bestaande bouw_vlakken/bestemmings_vlakken
# cache in BouwaanduidingService). De cache wordt per artikel-URL geschreven, direct
# na een geslaagde fetch, zodat een request dat later alsnog het budget uitput
# (bijv. door een traag reagerende RP-teksten-endpoint) toch voortgang vasthoudt
# voor de volgende poging.
_TEKST_CACHE_DIR = os.getenv("RP_TEKST_CACHE_DIR") or os.path.join(
    os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))),
    "cache",
    "rp_teksten",
)


def _tekst_cache_path(canonical_url):
    digest = hashlib.sha256(canonical_url.encode("utf-8")).hexdigest()

    return os.path.join(_TEKST_CACHE_DIR, f"{digest}.txt")

RP_HTTP = requests.Session()
RP_HTTP.mount(
    "https://",
    HTTPAdapter(max_retries=Retry(
        total=2,
        connect=2,
        read=2,
        status=2,
        backoff_factor=0.5,
        status_forcelist=(429, 500, 502, 503, 504),
        allowed_methods=frozenset({"GET"}),
        respect_retry_after_header=True,
        raise_on_status=False,
    )),
)


# UTF-8 die als latin-1 gelezen is ("mÂ²" i.p.v. "m²", "Ã©" i.p.v. "é"): alleen een geldige UTF-8-reeks wordt hersteld.
_MOJIBAKE = re.compile("[\u00c2-\u00df][\u0080-\u00bf]|[\u00e0-\u00ef][\u0080-\u00bf]{2}|[\u00f0-\u00f4][\u0080-\u00bf]{3}")


def herstel_mojibake(text):
    def herstel(m):
        try:
            return m.group().encode("latin-1").decode("utf-8")
        except (UnicodeEncodeError, UnicodeDecodeError):
            return m.group()

    return _MOJIBAKE.sub(herstel, text) if isinstance(text, str) else text


def _response_tekst(response):
    """De tekst van een RP-antwoord als UTF-8: requests leest een pagina zonder charset als latin-1."""
    try:
        return herstel_mojibake(response.content.decode("utf-8"))
    except UnicodeDecodeError:
        return herstel_mojibake(response.text)


class RPUpstreamError(ConnectionError):
    def __init__(
        self,
        message,
        *,
        plan_id=None,
        phase=None,
        http_status=None,
        code="upstream_error",
        retryable=False,
    ):
        super().__init__(message)
        self.plan_id = plan_id
        self.phase = phase
        self.http_status = http_status
        self.code = code
        self.retryable = retryable


def is_gateway_route_404(response):
    content_type = response.headers.get("Content-Type", "").lower()

    return (
        response.status_code == 404
        and "json" not in content_type
        and response.text.strip().lower() == "404 page not found"
    )


def response_error(response, plan_id, phase):
    status = response.status_code

    if status in (401, 403):
        code = "authentication_failed"
        retryable = False
    elif status == 404 and is_gateway_route_404(response):
        code = "upstream_route_unavailable"
        retryable = True
    elif status == 404:
        code = "plan_not_found"
        retryable = False
    elif status == 429:
        code = "rate_limited"
        retryable = True
    else:
        code = "upstream_error"
        retryable = status >= 500

    try:
        response.raise_for_status()
    except requests.exceptions.RequestException as error:
        message = str(error)
    else:
        message = f"Unexpected RP response status {status}"

    return RPUpstreamError(
        message,
        plan_id=plan_id,
        phase=phase,
        http_status=status,
        code=code,
        retryable=retryable,
    )


def upstream_error(error, plan_id, phase):
    if isinstance(error, RPUpstreamError):
        code = error.code
        http_status = error.http_status
        retryable = error.retryable
        plan_id = error.plan_id or plan_id
        phase = error.phase or phase
    else:
        message = str(error)
        if "429" in message:
            code = "rate_limited"
            retryable = True
        elif "timed out" in message.lower():
            code = "upstream_timeout"
            retryable = True
        else:
            code = "upstream_error"
            retryable = False
        http_status = None

    return {
        "service": "rp",
        "phase": phase,
        "code": code,
        "plan_id": plan_id,
        "http_status": http_status,
        "retryable": retryable,
        "error": str(error),
    }


def rp_get(url, headers, plan_id, phase):
    try:
        increment_request_counter(f"rp_http_calls.{phase}")
        response = RP_HTTP.get(
            url,
            headers=headers,
            timeout=bounded_timeout(REQUEST_TIMEOUT),
        )

        if is_gateway_route_404(response):
            bounded_sleep(0.5)
            increment_request_counter(f"rp_http_calls.{phase}")
            response = RP_HTTP.get(
                url,
                headers=headers,
                timeout=bounded_timeout(REQUEST_TIMEOUT),
            )

        if 200 <= response.status_code < 300:
            return response

        raise response_error(response, plan_id, phase)
    except RequestBudgetExceeded:
        raise
    except RPUpstreamError:
        raise
    except requests.exceptions.Timeout as error:
        raise RPUpstreamError(
            str(error),
            plan_id=plan_id,
            phase=phase,
            code="upstream_timeout",
            retryable=True,
        ) from error
    except requests.exceptions.RequestException as error:
        raise RPUpstreamError(
            str(error),
            plan_id=plan_id,
            phase=phase,
            code="upstream_error",
            retryable=True,
        ) from error


def rp_json(response, plan_id, phase):
    try:
        return response.json()
    except (requests.exceptions.InvalidJSONError, ValueError) as error:
        raise RPUpstreamError(
            str(error),
            plan_id=plan_id,
            phase=phase,
            http_status=response.status_code,
            code="upstream_error",
            retryable=True,
        ) from error


class RPService:
    @staticmethod
    def get_plan_by_id(plan_id: str, texts=True) -> dict:
        """
        Fetches a specific plan by its ID from the Ruimtelijke Plannen API.

        Parameters:
            api_key (str): The API key for authentication.
            plan_id (str): The ID of the plan to retrieve.

        Returns:
            dict: The response containing the plan details.
        """
        url = BASE_URL + "/opvragen/v4/plannen"
        headers = {
            "x-api-key": API_KEY,
            "Accept": "application/hal+json",
        }

        if texts:
            url = f"{url}/{plan_id}/teksten?" + "&niveau=2&expand=children.children"
        else:
            url = f"{url}/{plan_id}?"

        response = rp_get(url, headers, plan_id, "plan_metadata")

        return rp_json(response, plan_id, "plan_metadata")

    @classmethod
    def get_paraplu_regelgeving(cls, verzoek_identificatie):
        try:
            regelgeving = cls.get_plan_by_id(verzoek_identificatie)
            extract_url = cls.extract_ids(regelgeving)
            paraplu_regelgeving = {}
            for url in extract_url:
                if(BASE_URL in url):
                    cls.extract_text_from_url(
                        url,
                        paraplu_regelgeving,
                        verzoek_identificatie,
                    )
                else:
                    logging.debug("RP link outside configured base skipped")
            return paraplu_regelgeving
        except (RequestBudgetExceeded, RPUpstreamError):
            raise
        except Exception as e:
            logging.warning("RP paraplu regulation skipped: %s", e)
            return None

    def extract_ids(data):
        ids = []

        def recursive_extract(obj):
            if isinstance(obj, dict):
                if 'href' in obj:
                    ids.append(obj['href'])
                for value in obj.values():
                    recursive_extract(value)
            elif isinstance(obj, list):
                for item in obj:
                    recursive_extract(item)

        recursive_extract(data)
        return ids

    def extract_text_from_url(url, paraplu_regelgeving, plan_id=None):
        headers = {
            "x-api-key": API_KEY,
            "Accept": "application/hal+json",
        }
        try:
            response = rp_get(url, headers, plan_id, "plan_text")
            response_json = rp_json(response, plan_id, "plan_text")
            inhoud = response_json.get('inhoud', '')
            if inhoud:
                inhoud = RPService.clean_text(inhoud)
            titel = response_json.get('titel', '')
            paraplu_regelgeving[titel] = inhoud
            return paraplu_regelgeving
        except (RequestBudgetExceeded, RPUpstreamError):
            raise
        except Exception as e:
            logging.warning("RP plan text skipped plan_id=%s error=%s", plan_id, e)
            return ""

    def clean_text(text):
        soup = BeautifulSoup(text, "html.parser")
        return soup.get_text(separator="\n")

    @classmethod
    def get_all_matching_geometries(
        cls,
        bestemmings_plan_identificaties,
        location_polygon,
        include_optional=True,
    ):
        bestemmings_vlakken_results = []
        bouw_vlakken_results = []
        gebiedsaanduidingen_results = []
        besluit_vlakken_results = []
        errors = []
        regular_plan_ids = []
        core_started_at = time.monotonic()

        for plan_id in bestemmings_plan_identificaties:
            beheersverordening_pattern = r"^NL\.IMRO\.\d{4}\.BV"

            if re.match(beheersverordening_pattern, plan_id):
                try:
                    besluit_vlakken_list = cls.get_besluit_vlakken(plan_id) or []
                except RequestBudgetExceeded:
                    raise
                except RPUpstreamError as error:
                    if error.code == "authentication_failed":
                        raise
                    errors.append(upstream_error(error, plan_id, "besluitvlakken"))
                    continue
                except ConnectionError as error:
                    errors.append(upstream_error(error, plan_id, "besluitvlakken"))
                    continue

                besluit_vlakken = []

                for item in besluit_vlakken_list:
                    if "besluitvlakken" in item["_embedded"]:
                        for besluitvlak in item["_embedded"]["besluitvlakken"]:
                            besluit_vlakken.append(besluitvlak)

                bestemmingsplan = False

                filtered_besluit_vlakken = cls.find_intersecting_geometries(
                    location_polygon, besluit_vlakken, plan_id, bestemmingsplan)

                besluit_vlakken_results.extend(filtered_besluit_vlakken[0])
                errors.extend(filtered_besluit_vlakken[1])
            else:
                try:
                    bestemmings_vlakken_list = cls.get_bestemmings_vlakken(plan_id)
                except RequestBudgetExceeded:
                    raise
                except RPUpstreamError as error:
                    if error.code == "authentication_failed":
                        raise
                    errors.append(upstream_error(error, plan_id, "bestemmingsvlakken"))
                    continue
                except ConnectionError as error:
                    errors.append(upstream_error(error, plan_id, "bestemmingsvlakken"))
                    continue
                bestemmings_vlakken = []

                for item in bestemmings_vlakken_list:
                    if "bestemmingsvlakken" in item["_embedded"]:
                        for bestemmingsvlak in item["_embedded"]["bestemmingsvlakken"]:
                            bestemmings_vlakken.append(bestemmingsvlak)

                filtered_bestemmings_vlakken, filtered_bouw_vlakken, filtered_gebiedsaanduidingen, plan_errors = cls.find_intersecting_geometries(
                    location_polygon,
                    bestemmings_vlakken,
                    plan_id,
                    include_optional=False,
                )
                bestemmings_vlakken_results.extend(filtered_bestemmings_vlakken)
                bouw_vlakken_results.extend(filtered_bouw_vlakken)
                gebiedsaanduidingen_results.extend(filtered_gebiedsaanduidingen)
                errors.extend(plan_errors)
                regular_plan_ids.append(plan_id)

        record_phase_duration("rp_core", time.monotonic() - core_started_at)

        if not include_optional:
            return [
                bestemmings_vlakken_results,
                bouw_vlakken_results,
                gebiedsaanduidingen_results,
                besluit_vlakken_results,
                errors,
            ]

        optional_results = cls.get_optional_matching_geometries(
            regular_plan_ids,
            location_polygon,
        )
        bouw_vlakken_results.extend(optional_results[0])
        gebiedsaanduidingen_results.extend(optional_results[1])
        errors.extend(optional_results[2])

        return [bestemmings_vlakken_results, bouw_vlakken_results, gebiedsaanduidingen_results, besluit_vlakken_results, errors]

    @classmethod
    def get_optional_matching_geometries(cls, plan_ids, location_polygon):
        bouw_vlakken_results = []
        gebiedsaanduidingen_results = []
        errors = []
        optional_started_at = time.monotonic()

        for plan_id in plan_ids:
            if re.match(r"^NL\.IMRO\.\d{4}\.BV", plan_id):
                continue

            try:
                _, plan_bouw_vlakken, plan_gebiedsaanduidingen, plan_errors = cls.find_intersecting_geometries(
                    location_polygon,
                    [],
                    plan_id,
                )
                bouw_vlakken_results.extend(plan_bouw_vlakken)
                gebiedsaanduidingen_results.extend(plan_gebiedsaanduidingen)
                errors.extend(plan_errors)
            except RequestBudgetExceeded as error:
                errors.append({
                    "service": "quickscan",
                    "phase": "optional_geometry",
                    "code": "request_budget_exhausted",
                    "plan_id": plan_id,
                    "http_status": None,
                    "retryable": True,
                    "error": str(error),
                })
                break

        record_phase_duration("rp_optional", time.monotonic() - optional_started_at)

        return [bouw_vlakken_results, gebiedsaanduidingen_results, errors]

    @staticmethod
    def normalize_text(text):
        """Normalize strings by fixing encoding issues and removing non-breaking spaces."""
        if not isinstance(text, str):
            return text
        # Dubbel gecodeerde tekens herstellen (bijv. Ã© -> é, mÂ² -> m²), ook in een tekst die deels goed is.
        text = herstel_mojibake(text)
        # Replace stray characters and non-breaking spaces with regular spaces
        return text.replace("Â", " ").replace("\u00a0", " ")

    @classmethod
    def extract_regulations(cls, html, chapter_number=None):
        return cls.select_regulations(
            cls.parse_regulations(html),
            chapter_number,
        )

    @classmethod
    def parse_regulations(cls, html):
        soup = BeautifulSoup(html, 'html.parser')
        chapter_tags = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6']
        content_tags = chapter_tags + ['p', 'li']

        regulations = {}
        current_heading = None
        temp_content = []

        for element in soup.find_all(content_tags):
            text = cls.normalize_text(element.get_text(strip=True))
            if element.name in chapter_tags:
                if current_heading and temp_content:
                    regulations[current_heading] = temp_content

                heading_text = text
                if heading_text.lower() == "regels":
                    current_heading = None
                    temp_content = []
                    continue

                current_heading = heading_text
                temp_content = []
            elif element.name in ['p', 'li'] and current_heading:
                temp_content.append(text)

        if current_heading and temp_content:
            regulations[current_heading] = temp_content

        concatenated_regulations = {
            key.replace("\t", ""): cls.normalize_text(" ".join(texts))
            for key, texts in regulations.items()
        }
        empty_content_count = sum(
            not content for content in concatenated_regulations.values()
        )
        if empty_content_count:
            logging.warning(
                "RP regulations contain empty content headings=%d",
                empty_content_count,
            )
        logging.debug(
            "RP regulations extracted headings=%d",
            len(concatenated_regulations),
        )
        return concatenated_regulations

    @staticmethod
    def select_regulations(regulations, chapter_number=None):
        if chapter_number is None:
            return regulations

        return {
            key: regulation
            for key, regulation in regulations.items()
            if (re.findall(r'\d+', key) or [None])[0] == chapter_number
        }

    @classmethod
    def get_regulations_from_url(cls, url, plan_id=None, chapter_number=None):
        canonical_url = urldefrag(url).url
        parsed_cache = request_cache("rp_parsed_documents")

        if canonical_url in parsed_cache:
            increment_request_counter("rp_document_parse_cache_hits")
            regulations = parsed_cache[canonical_url]
        else:
            increment_request_counter("rp_document_parse_cache_misses")
            regulations = cls.parse_regulations(
                cls.fetch_web_content(canonical_url, plan_id)
            )
            parsed_cache[canonical_url] = regulations

        return cls.select_regulations(regulations, chapter_number)

    @classmethod
    def get_plan_brede_artikelen(cls, plan_id, regels_url):
        """Artikel 1 (Begrippen) en artikel 2 (Wijze van meten) van een plan; die gelden voor alle bestemmingen.

        Een plan staat als één pagina (r_<id>.html) of als losse pagina's per hoofdstuk (r_<id>_index.html met
        r_<id>_1.1.html en _1.2.html). Geeft {"begrippen": {term: tekst}, "wijze_van_meten": {kop: tekst}}.
        """
        if regels_url.endswith("_index.html"):
            basis = regels_url[: -len("_index.html")]
            regulations = {}
            for pagina in ("_1.1.html", "_1.2.html"):
                regulations.update(cls.get_regulations_from_url(basis + pagina, plan_id))
        else:
            regulations = cls.get_regulations_from_url(regels_url, plan_id)
        return cls.splits_inleidende_regels(regulations)

    @staticmethod
    def splits_inleidende_regels(regulations):
        """Leden van artikel 1 ("1.12 dakkapel:") en artikel 2 ("2.3 dakkapel en goothoogte:") op nummer.

        De koppen "Artikel 1/2" zijn niet in elk plan een echte kop; de nummering wel. Drie niveaus ("2.2.1")
        horen bij de bestemmingsregels en blijven buiten beeld.
        """
        resultaat = {"begrippen": {}, "wijze_van_meten": {}}
        for kop, tekst in regulations.items():
            m = re.match(r"^(1|2)\.\d+\s+(.+?):?\s*$", kop)
            if not m or not tekst:
                continue
            if m.group(1) == "1":
                resultaat["begrippen"][m.group(2)] = tekst
            else:
                resultaat["wijze_van_meten"][kop.rstrip(": ")] = tekst
        return resultaat

    @staticmethod
    def fetch_web_content(url, plan_id=None):
        """
        Fetches the web content of the given URL.

        Parameters:
            url (str): The URL to fetch content from.

        Returns:
            str: The web content as a string.
        """

        canonical_url = urldefrag(url).url
        document_cache = request_cache("rp_documents")
        if canonical_url in document_cache:
            increment_request_counter("rp_document_cache_hits")
            return document_cache[canonical_url]

        cache_path = _tekst_cache_path(canonical_url)
        if os.path.exists(cache_path):
            increment_request_counter("rp_document_disk_cache_hits")
            with open(cache_path, encoding="utf-8") as f:
                content = herstel_mojibake(f.read())  # ook oude cachebestanden met verhaspelde tekens
            document_cache[canonical_url] = content

            return content

        increment_request_counter("rp_document_cache_misses")
        headers = {
            "x-api-key": API_KEY,
            "Accept": "application/hal+json",
        }

        content = _response_tekst(rp_get(canonical_url, headers, plan_id, "plan_text"))
        document_cache[canonical_url] = content

        try:
            os.makedirs(_TEKST_CACHE_DIR, exist_ok=True)
            with open(cache_path, "w", encoding="utf-8") as f:
                f.write(content)
        except OSError as error:
            logging.warning(
                "Kon regeltekst niet persistent cachen voor %s: %s",
                canonical_url,
                error,
            )

        return content


    @classmethod
    def get_bestemmings_vlakken(cls, plan_id, next=None, result_list=None):

        """
        Return the bestemmingsplannen for a plan_id.

        Parameters:
            plan_id (str): The plan_id for the bestemmingsplan.

        Returns:
            str: The web content as a string.
        """

        if result_list is None:
            result_list = []

        url = BASE_URL + "/opvragen/v4/plannen"
        headers = {
            "x-api-key": API_KEY,
            "Accept": "application/hal+json",
        }

        url = f"{url}/{plan_id}/bestemmingsvlakken?" + "expand=geometrie&expand=functieaanduidingen&pageSize=100"

        if next:
            url = next

        result = rp_json(
            rp_get(url, headers, plan_id, "bestemmingsvlakken"),
            plan_id,
            "bestemmingsvlakken",
        )
        result_list.append(result)

        next_link = result.get("_links", {}).get("next", {}).get("href")

        if next_link:
            cls.get_bestemmings_vlakken(plan_id, next_link, result_list)

        return result_list


    @classmethod
    def get_besluit_vlakken(cls, plan_id, next=None, result_list=None):

        """
        Return the bestemmingsplannen for a plan_id.

        Parameters:
            plan_id (str): The plan_id for the bestemmingsplan.

        Returns:
            str: The web content as a string.
        """

        if result_list is None:
            result_list = []

        url = BASE_URL + "/opvragen/v4/plannen"
        headers = {
            "x-api-key": API_KEY,
            "Accept": "application/hal+json",
        }

        url = f"{url}/{plan_id}/besluitvlakken?" + "expand=geometrie&expand=besluitsubvlakken&pageSize=100"

        if next:
            url = next

        result = rp_json(
            rp_get(url, headers, plan_id, "besluitvlakken"),
            plan_id,
            "besluitvlakken",
        )
        result_list.append(result)

        next_link = result.get("_links", {}).get("next", {}).get("href")

        if next_link:
            cls.get_besluit_vlakken(plan_id, next_link, result_list)

        return result_list


    @staticmethod
    def get_child_link(url, geometrie=None, plan_id=None):
        """
        Fetches the web content of the given URL.

        Parameters:
            url (str): The URL to fetch content from.

        Returns:
            str: The web content as a string.
        """

        headers = {
            "x-api-key": API_KEY,
            "Accept": "application/hal+json",
        }

        if geometrie:
            request_url = f"{url}?expand=teksten&expand=geometrie"
        else:
            request_url = f"{url}?expand=teksten"

        response = rp_get(
            request_url,
            headers,
            plan_id,
            "geometry",
        )

        return rp_json(response, plan_id, "geometry")


    @classmethod
    def get_bouw_vlakken(cls, plan_id, next=None, result_list=None):

        """
        Return the bouw vlakken for a plan_id.

        Parameters:
            plan_id (str): The plan_id for the bestemmingsplan.

        Returns:
            str: The web content as a string.
        """

        if result_list is None:
            result_list = []

        url = BASE_URL + "/opvragen/v4/plannen"
        headers = {
            "x-api-key": API_KEY,
            "Accept": "application/hal+json",
        }

        url = f"{url}/{plan_id}/bouwvlakken?" + "expand=geometrie&expand=bouwaanduidingen&pageSize=100"
        if next:
            url = next

        result = rp_json(
            rp_get(url, headers, plan_id, "bouwvlakken"),
            plan_id,
            "bouwvlakken",
        )
        result_list.append(result)

        next_link = result.get("_links", {}).get("next", {}).get("href")
        if next_link:
            cls.get_bouw_vlakken(plan_id, next_link, result_list)

        return result_list


    @classmethod
    def get_gebiedsaanduidingen(cls, plan_id, next=None, result_list=None):

        """
        Return the gebiedsaanduidingen for a plan_id.

        Parameters:
            plan_id (str): The plan_id for the bestemmingsplan.

        Returns:
            str: The web content as a string.
        """

        if result_list is None:
            result_list = []

        url = BASE_URL + "/opvragen/v4/plannen"
        headers = {
            "x-api-key": API_KEY,
            "Accept": "application/hal+json",
        }

        url = f"{url}/{plan_id}/gebiedsaanduidingen?" + "expand=geometrie&expand=teksten&pageSize=100"

        if next:
            url = next

        result = rp_json(
            rp_get(url, headers, plan_id, "gebiedsaanduidingen"),
            plan_id,
            "gebiedsaanduidingen",
        )
        result_list.append(result)

        next_link = result.get("_links", {}).get("next", {}).get("href")

        if next_link:
            cls.get_gebiedsaanduidingen(plan_id, next_link, result_list)

        return result_list


    @staticmethod
    def buffer_polygon_rd(polygon, buffer_meters):
        # Define the coordinate reference systems (CRS)
        wgs84 = pyproj.CRS("EPSG:4326")   # GPS (WGS84)
        rd_new = pyproj.CRS("EPSG:28992") # Amersfoort RD New

        # Define projection transformers
        project_to_rd = pyproj.Transformer.from_crs(wgs84, rd_new, always_xy=True).transform
        project_to_wgs84 = pyproj.Transformer.from_crs(rd_new, wgs84, always_xy=True).transform

        # Convert polygon to RD, buffer, then convert back
        polygon_rd = transform(project_to_rd, polygon)
        buffered_polygon_rd = polygon_rd.buffer(buffer_meters)
        buffered_polygon_wgs84 = transform(project_to_wgs84, buffered_polygon_rd)

        return buffered_polygon_wgs84

    @staticmethod
    def overlap_share(location, vlak):
        """Share (0..1) of the location area that lies in the vlak, so the frontend can
        preselect the bestemming the project is actually on instead of a neighbour that
        only touches the buffered edge. None when it cannot be computed."""
        # ponytail: area ratio in WGS84 degrees; fine for comparing vlakken at one location
        try:
            if location.area == 0:
                return None
            return round(location.intersection(vlak).area / location.area, 4)
        except Exception:
            return None


    @classmethod
    def find_intersecting_geometries(
        cls,
        input_polygon,
        bestemmingsvlakken,
        plan_id=None,
        bestemmingsplan=True,
        include_optional=True,
    ):
        """
        Find geometries in the JSON data that intersect with the input geometry.

        Args:
        - input_polygon (Polygon): A Shapely Polygon object representing the input geometry.
        - bestemmingsvlakken (dict): The bestemmingsvlakken parsed into a Python dictionary.

        Returns:
        - List[dict]: A list of dictionaries with properties of intersecting geometries.
        """

        errors = {}

        def record_error(error, phase="geometry"):
            payload = upstream_error(error, plan_id, phase)
            errors.setdefault(f"{phase}:{payload['code']}", payload)

        if bestemmingsplan:
            intersecting_bestemmings_vlakken = []
            intersecting_bouw_vlakken = []
            intersecting_gebiedsaanduidingen = []

            input_polygon = cls.buffer_polygon_rd(input_polygon, 1.5)

            for vlak in bestemmingsvlakken:
                if "geometrie" in vlak:
                    if type(vlak["geometrie"]) is list:
                        geom = vlak["geometrie"][0]
                    else:
                        geom = vlak["geometrie"]

                    try:
                        geom_shape = shape(geom)  # Convert GeoJSON to Shapely geometry)

                        if input_polygon.intersects(geom_shape):

                            functieaanduidingen = []

                            if "_links" in vlak:
                                if "functieaanduidingen" in vlak["_links"]:
                                    for url in vlak["_links"]["functieaanduidingen"]:
                                        if "href" in url:
                                            functieaanduiding_data = cls.get_child_link(
                                                url["href"],
                                                plan_id=plan_id,
                                            )
                                            functieaanduiding_teksten = functieaanduiding_data.get("teksten")

                                            functieaanduiding_id = functieaanduiding_data.get("id")
                                            functieaanduiding_ids = [d['id'] for d in functieaanduidingen]
                                            teksten = []

                                            if functieaanduiding_teksten and len(functieaanduiding_teksten) > 0:

                                                if functieaanduiding_id not in functieaanduiding_ids:

                                                    for url_j in functieaanduiding_teksten:
                                                        if "href" in url_j:
                                                            tekst = cls.fetch_web_content(
                                                                url_j["href"],
                                                                plan_id,
                                                            )
                                                            teksten.append(tekst)

                                                    functieaanduiding = {
                                                        "naam": functieaanduiding_data.get("naam"),
                                                        "id": functieaanduiding_data.get("id"),
                                                        "teksten": teksten,
                                                    }
                                                    functieaanduidingen.append(functieaanduiding)

                            bestemmings_vlak_ids = [d['id'] for d in intersecting_bestemmings_vlakken]

                            if vlak.get("id") not in bestemmings_vlak_ids:
                                chapter = vlak.get("verwijzingNaarTekst")[0]
                                if chapter and "#" in chapter:
                                    chapter = chapter.split("#", 1)[1]
                                    if chapter.startswith("_"):
                                        chapter = chapter[1:]
                                    chapter = chapter.replace("_", " ").replace("-", " - ")
                                    numbers_found = re.findall(r'\d+', chapter)
                                    chapter_number = numbers_found[0] if numbers_found else None
                                    tekst_parsed = [
                                        cls.get_regulations_from_url(
                                            url,
                                            plan_id,
                                            chapter_number,
                                        )
                                        for url in vlak.get("verwijzingNaarTekst", [])
                                    ]
                                else:
                                    chapter_number = None
                                    tekst_parsed = [
                                        cls.get_regulations_from_url(
                                            url,
                                            plan_id,
                                            chapter_number,
                                        )
                                        for url in vlak.get("verwijzingNaarTekst", [])
                                    ]
                                bestemming_data = {
                                    "naam": vlak.get("naam") + " (" + vlak.get("type") + ")",
                                    "id": vlak.get("id"),
                                    "type": vlak.get("type"),
                                    "tekst_urls": vlak.get("verwijzingNaarTekst"),
                                    "geometrie": geom,
                                    "teksten": tekst_parsed,
                                    "functieaanduidingen": functieaanduidingen,
                                    "overlap_share": cls.overlap_share(input_polygon, geom_shape),
                                }

                                intersecting_bestemmings_vlakken.append(bestemming_data)
                    except RequestBudgetExceeded:
                        raise
                    except RPUpstreamError as e:
                        if e.code == "authentication_failed":
                            raise
                        logging.warning("RP geometry skipped: %s", e)
                        record_error(e)
                    except Exception as e:
                        logging.warning(f"RP geometry skipped: {e}")
                        record_error(e)

            if not include_optional:
                return [
                    intersecting_bestemmings_vlakken,
                    intersecting_bouw_vlakken,
                    intersecting_gebiedsaanduidingen,
                    list(errors.values()),
                ]

            try:
                bouwvlakken_list = cls.get_bouw_vlakken(plan_id)
            except RequestBudgetExceeded:
                raise
            except RPUpstreamError as error:
                if error.code == "authentication_failed":
                    raise
                record_error(error, "bouwvlakken")
                bouwvlakken_list = []
            except ConnectionError as error:
                record_error(error, "bouwvlakken")
                bouwvlakken_list = []
            bouwvlakken = []

            for item in bouwvlakken_list:
                if "bouwvlakken" in item["_embedded"]:
                    for bouwvlak in item["_embedded"]["bouwvlakken"]:
                        bouwvlakken.append(bouwvlak)

            for vlak in bouwvlakken:
                if "geometrie" in vlak:
                    if type(vlak["geometrie"]) is list:
                        geom = vlak["geometrie"][0]
                    else:
                        geom = vlak["geometrie"]

                    try:
                        geom_shape = shape(geom)  # Convert GeoJSON to Shapely geometry
                        if input_polygon.intersects(geom_shape):

                            bouw_data = {
                                "id": vlak.get("id"),
                                "naam": vlak.get("naam"),
                                "geometrie": geom,
                            }

                            bouwaanduidingen = []

                            if "_links" in vlak:
                                if "bouwaanduidingen" in vlak["_links"]:
                                    for url in vlak["_links"]["bouwaanduidingen"]:
                                        if "href" in url:
                                            bouwaanduiding_data = cls.get_child_link(
                                                url["href"],
                                                plan_id=plan_id,
                                            )
                                            bouwaanduiding_teksten = bouwaanduiding_data.get("teksten")

                                            bouwaanduiding_id = bouwaanduiding_data.get("id")
                                            bouwaanduiding_ids = [d["id"] for d in bouwaanduidingen]

                                            teksten = []

                                            if bouwaanduiding_teksten and len(bouwaanduiding_teksten) > 0:

                                                if bouwaanduiding_id not in bouwaanduiding_ids:

                                                    for url_j in bouwaanduiding_teksten:
                                                        if "href" in url_j:
                                                            tekst = cls.fetch_web_content(
                                                                url_j["href"],
                                                                plan_id,
                                                            )
                                                            teksten.append(tekst)

                                                    bouwaanduiding = {
                                                        "naam": bouwaanduiding_data.get("naam"),
                                                        "id": bouwaanduiding_data.get("id"),
                                                        "teksten": teksten
                                                    }

                                                    bouwaanduidingen.append(bouwaanduiding)

                            bouw_data["bouwaanduidingen"] = bouwaanduidingen

                            intersecting_bouw_vlakken.append(bouw_data)

                    except RequestBudgetExceeded:
                        raise
                    except RPUpstreamError as e:
                        if e.code == "authentication_failed":
                            raise
                        logging.warning("RP geometry skipped: %s", e)
                        record_error(e)
                    except Exception as e:
                        logging.warning(f"RP geometry skipped: {e}")
                        record_error(e)

            try:
                gebiedsaanduidingen_list = cls.get_gebiedsaanduidingen(plan_id)
            except RequestBudgetExceeded:
                raise
            except RPUpstreamError as error:
                if error.code == "authentication_failed":
                    raise
                record_error(error, "gebiedsaanduidingen")
                gebiedsaanduidingen_list = []
            except ConnectionError as error:
                record_error(error, "gebiedsaanduidingen")
                gebiedsaanduidingen_list = []
            gebiedsaanduidingen = []

            for item in gebiedsaanduidingen_list:
                if "gebiedsaanduidingen" in item["_embedded"]:
                    for gebiedsaanduiding in item["_embedded"]["gebiedsaanduidingen"]:
                        gebiedsaanduidingen.append(gebiedsaanduiding)

            for gebiedsaanduiding in gebiedsaanduidingen:
                if "geometrie" in gebiedsaanduiding:
                    if type(gebiedsaanduiding["geometrie"]) is list:
                        geom = gebiedsaanduiding["geometrie"][0]
                    else:
                        geom = gebiedsaanduiding["geometrie"]

                    try:
                        geom_shape = shape(geom)  # Convert GeoJSON to Shapely geometry
                        if input_polygon.intersects(geom_shape):

                            gebiedsaanduiding_id = gebiedsaanduiding.get("id")

                            gebiedsaanduiding_ids = [d["id"] for d in intersecting_gebiedsaanduidingen]

                            if gebiedsaanduiding_id not in gebiedsaanduiding_ids:

                                gebiedsaanduiding_data = {
                                    "id": gebiedsaanduiding_id,
                                    "naam": gebiedsaanduiding.get("naam"),
                                    "geometrie": geom,
                                }

                                teksten = []

                                if "_embedded" in gebiedsaanduiding:
                                    if "teksten" in gebiedsaanduiding["_embedded"]:
                                        for tekst in gebiedsaanduiding["_embedded"]["teksten"]:
                                            if "inhoud" in tekst and tekst["inhoud"] is not None:
                                                teksten.append(tekst["inhoud"])

                                tekst_parsed = [cls.extract_regulations(tekst) for tekst in teksten]
                                gebiedsaanduiding_data["teksten"] = tekst_parsed

                                intersecting_gebiedsaanduidingen.append(gebiedsaanduiding_data)

                    except RequestBudgetExceeded:
                        raise
                    except RPUpstreamError as e:
                        if e.code == "authentication_failed":
                            raise
                        logging.warning("RP geometry skipped: %s", e)
                        record_error(e)
                    except Exception as e:
                        logging.warning(f"RP geometry skipped: {e}")
                        record_error(e)

            return [intersecting_bestemmings_vlakken, intersecting_bouw_vlakken, intersecting_gebiedsaanduidingen, list(errors.values())]

        else:
            intersecting_besluit_vlakken = []

            input_polygon = cls.buffer_polygon_rd(input_polygon, 1.5)

            for vlak in bestemmingsvlakken:
                if "geometrie" in vlak:
                    if type(vlak["geometrie"]) is list:
                        geom = vlak["geometrie"][0]
                    else:
                        geom = vlak["geometrie"]

                    try:
                        geom_shape = shape(geom)  # Convert GeoJSON to Shapely geometry)

                        if input_polygon.intersects(geom_shape):

                            tekst_parsed = [
                                cls.get_regulations_from_url(url, plan_id)
                                for url in vlak.get("verwijzingNaarTekst", [])
                            ]

                            besluitsubvlakken = []

                            if "_links" in vlak:
                                if "besluitsubvlakken" in vlak["_links"]:
                                    for url in vlak["_links"]["besluitsubvlakken"]:
                                        if "href" in url:

                                            besluitsubvlak_data = cls.get_child_link(
                                                url["href"],
                                                True,
                                                plan_id,
                                            )

                                            if "_embedded" in besluitsubvlak_data:
                                                besluitsubvlak_teksten = besluitsubvlak_data["_embedded"].get("teksten")

                                                besluitsubvlak_id = besluitsubvlak_data.get("id")
                                                besluitsubvlak_ids = [d['id'] for d in besluitsubvlakken]

                                                teksten = []

                                                if besluitsubvlak_teksten and len(besluitsubvlak_teksten) > 0:

                                                    if besluitsubvlak_id not in besluitsubvlak_ids:

                                                        for url_j in besluitsubvlak_teksten:
                                                            if "href" in url_j:
                                                                tekst = cls.fetch_web_content(
                                                                    url_j["href"],
                                                                    plan_id,
                                                                )
                                                                teksten.append(tekst)

                                                if besluitsubvlak_id not in besluitsubvlak_ids:

                                                    if type(besluitsubvlak_data["geometrie"]) is list:
                                                        besluitsubvlak_geom = besluitsubvlak_data["geometrie"][0]
                                                    else:
                                                        besluitsubvlak_geom = besluitsubvlak_data["geometrie"]

                                                    besluitsubvlak_geom_shape = shape(besluitsubvlak_geom)
                                                    if input_polygon.intersects(besluitsubvlak_geom_shape):

                                                        besluitsubvlak = {
                                                            "naam": besluitsubvlak_data.get("naam"),
                                                            "id": besluitsubvlak_id,
                                                            "teksten": teksten,
                                                            "geometrie": besluitsubvlak_geom
                                                        }

                                                        besluitsubvlakken.append(besluitsubvlak)

                            besluit_vlak_ids = [d['id'] for d in intersecting_besluit_vlakken]

                            if vlak.get("id") not in besluit_vlak_ids:
                                beheersverordening_data = {
                                    "naam": vlak.get("naam"),
                                    "id": vlak.get("id"),
                                    "type": vlak.get("type"),
                                    "tekst_urls": vlak.get("verwijzingNaarTekst"),
                                    "geometrie": geom,
                                    "teksten": tekst_parsed,
                                    "besluitsubvlakken": besluitsubvlakken
                                }

                                intersecting_besluit_vlakken.append(beheersverordening_data)
                    except RequestBudgetExceeded:
                        raise
                    except RPUpstreamError as e:
                        if e.code == "authentication_failed":
                            raise
                        logging.warning("RP geometry skipped: %s", e)
                        record_error(e)
                    except Exception as e:
                        logging.warning(f"RP geometry skipped: {e}")
                        record_error(e)

            return [intersecting_besluit_vlakken, list(errors.values())]
