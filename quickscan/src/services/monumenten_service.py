import json
import logging
import os

from src import app_config
from src.services.llm_service import LlmService
from src.services.request_budget import bounded_duration


class MonumentenService:

    @staticmethod
    def get_monumenten(category="Gemeentelijkemonumentenlijst"):
        storage_path = os.path.join(os.path.dirname(__file__), '../data/monumenten/')
        monumenten_path = os.path.join(storage_path, 'monumentenlijst.json')
        try:
            with open(monumenten_path) as file:
                monumenten = json.load(file)
        except FileNotFoundError:
            # De monumentenlijst is gemeentedata en zit niet in de bronkopie: zonder bestand geldt "geen monumenten".
            logging.warning("Geen monumentenlijst gevonden (%s): geen monumentcontrole.", monumenten_path)
            return []
        return monumenten.get(category, [])


    @classmethod
    def check_if_address_is_monument(cls, street, house_number, monumenten):
        monument_addresses = {monument["address"].lower() for monument in monumenten}
        house_numbers = cls.split_housenumbers(house_number)

        for house_number in house_numbers:
            address = f"{street} {house_number}".lower()
            if address in monument_addresses:
                return True
        return False


    @staticmethod
    def check_if_address_is_monument_with_llm(
        street,
        house_number,
        monumenten,
        timeout=10,
    ):

        monument_addresses = {monument["address"].lower() for monument in monumenten}
        content = app_config.prompt(
            "monument", street=street, house_number=house_number, monument_addresses=monument_addresses
        )

        llm_service = LlmService()
        output = llm_service.generate(content, think=False, timeout=timeout)

        if output.startswith("True"):
            return True
        elif output.startswith("False"):
            return False
        else:
            return output


    @staticmethod
    def split_housenumbers(house_number):
        if "-" in house_number:
            return house_number.split("-")
        return [house_number]

    @classmethod
    def get_monument_indications(
        cls,
        street,
        house_number,
        allow_llm=True,
        return_completeness=False,
    ):
        monument_indicaties = []
        complete = True

        categories = [
            ("Gemeentelijkemonumentenlijst", "Gemeentelijk monument"),
            ("Provincialemonumentenlijst", "Provinciaal monument"),
            ("Rijksmonumentenlijst", "Rijksmonument"),
        ]

        unmatched_categories = []
        for category, label in categories:
            monuments = cls.get_monumenten(category)
            is_monument = cls.check_if_address_is_monument(street, house_number, monuments)

            if is_monument:
                monument_indicaties.append(label)
            elif monuments:
                unmatched_categories.append((monuments, label))

        if allow_llm and street and house_number:
            for monuments, label in unmatched_categories:
                try:
                    is_monument = cls.check_if_address_is_monument_with_llm(
                        street,
                        house_number,
                        monuments,
                        timeout=bounded_duration(10, reserve_seconds=2),
                    )
                    if is_monument:
                        monument_indicaties.append(label)
                except Exception as error:
                    complete = False
                    logging.warning(
                        "Optional monument LLM check unavailable; using exact matches: %s",
                        type(error).__name__,
                    )
                    break
        elif street and house_number and unmatched_categories:
            complete = False

        if return_completeness:
            return monument_indicaties, complete

        return monument_indicaties

