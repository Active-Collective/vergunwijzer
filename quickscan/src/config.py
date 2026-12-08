"""Eén plek voor de omgeving: .env laden, logging instellen en gedeelde instellingen.

Wordt geladen via src/__init__.py, dus vóór elke andere module uit src.
"""
import logging
import os

from dotenv import load_dotenv

load_dotenv(os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), ".env"))

APP_DEBUG = os.getenv("APP_DEBUG", "false").lower() == "true"
LLM_MODEL = os.getenv("LLM_MODEL", "gemma4:e4b")

logging.basicConfig(level=logging.DEBUG if APP_DEBUG else logging.WARNING)
