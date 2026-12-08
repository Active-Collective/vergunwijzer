import io
import os
import subprocess
import tempfile
import zipfile
from datetime import date

import markdown2
from bs4 import BeautifulSoup
from docx import Document
from docxtpl import DocxTemplate, RichText
from lxml import etree

from src.services.document_formatting_service import DocumentFormattingService


class DocumentService:
    def __init__(self):
        self.base_path = os.path.join(
            os.path.dirname(__file__), '..', 'templates')
        self.storage_path = os.path.join(
            os.path.dirname(__file__), '..', 'storage')
        self.defaults_path = os.path.join(
            os.path.dirname(__file__), '..', 'document_defaults')
        self.formatting_service = DocumentFormattingService()

    @staticmethod
    def _bestand(eigen, standaard):
        """Het eigen bestand van de organisatie als het er is, anders het neutrale voorbeeld uit de repository."""
        return eigen if os.path.exists(eigen) else standaard

    # pandoc --print-default-data-file reference.docx > styles.docx verder naar kijken
    # https://pandoc.org/MANUAL.html#option--reference-doc
    # https://stackoverflow.com/questions/70513062/how-do-i-add-custom-formatting-to-docx-files-generated-in-pandoc
    def html_to_docx_with_pandoc(self, html_content):
        """Zet HTML om naar docx; de aanroeper verwijdert het teruggegeven bestand."""
        reference_path = self._bestand(
            f"{self.storage_path}/example/example.docx",
            os.path.join(self.defaults_path, 'voorbeeld-referentie.docx'))
        styling_dict = []
        html_content = self.formatting_service.preprocess_html(html_content, styling_dict)

        with tempfile.TemporaryDirectory() as tmp_dir:
            html_path = os.path.join(tmp_dir, "document.html")
            with open(html_path, "w", encoding="utf-8") as temp_html_file:
                temp_html_file.write(html_content)
            fd, docx_path = tempfile.mkstemp(suffix=".docx")
            os.close(fd)
            subprocess.run(
                ["pandoc", html_path, f"--reference-doc={reference_path}", "--wrap=preserve", "-o", docx_path],
                check=True,
            )
        self.formatting_service.change_layout_vooroverleg(docx_path, styling_dict)
        return docx_path

    def generate_vooroverleg_uitslag(self, advice, data):
        """Maakt de brief in een eigen tijdelijk bestand; de aanroeper verwijdert het."""
        if(data.get('company_name')):
            file_name, voorbeeld = "template_indicatieverzoek_company.docx", "voorbeeld-brief-bedrijf.docx"
        else:
            file_name, voorbeeld = "template_indicatieverzoek.docx", "voorbeeld-brief.docx"

        doc = DocxTemplate(self._bestand(
            os.path.join(self.base_path, file_name),
            os.path.join(self.defaults_path, voorbeeld)))
        feasible_richtext_blocks = self.convert_md_to_richtext(advice.get("feasible"))
        data.get('greeting').replace("Geachte ", "").strip() if data.get('greeting') else None

        context = {
            'VOORLETTER': data.get('initial'),
            'ACHTERNAAM': data.get('surname'),
            'ZAAKNUMMER_WAVE': data.get('wave_case_number'),
            'POST_STRAAT': data.get('mail_street'),
            'POST_POSTCODE': data.get('mail_postal_code'),
            'POST_PLAATS': data.get('mail_city'),
            'STRAAT': data.get('street'),
            'POSTCODE': data.get('postal_code'),
            'PLAATS': data.get('city'),
            'TEAM': 'VUL IN',
            'DATUM': date.today().strftime("%d-%m-%Y"),
            'DATUM_ONTVANGST': data.get('application_date'),
            'DOCUMENT_NUMMER': 'VUL IN',
            'ZAAKNUMMER_JOIN': data.get('internal_case_number'),
            'KENMERK': 'VUL IN',
            'INITIATIVE': data.get('initiative'),
            "BRIEFAANHEF": data.get('greeting'),
            'HAALBAARHEID': feasible_richtext_blocks,
            # 'ADVIES' : advice_richtext,
            'BEHANDELAAR': data.get('case_officer'),
            'BRIEFAANHEF_MOD' : data.get('name_in_address'),
        }

        if (data.get('company_name')):
            context['BEDRIJFSNAAM'] = data.get('company_name')

        doc.render(context)
        self.formatting_service.change_font_for_specific_text(doc, "Dit document is digitaal aangemaakt en daarom niet ondertekend.", font_size=10)
        fd, saved_path = tempfile.mkstemp(suffix=".docx")
        os.close(fd)
        with tempfile.TemporaryDirectory() as tmp_dir:
            temp_saved_path = os.path.join(tmp_dir, "rendered.docx")
            doc.save(temp_saved_path)
            underlined_text = self.print_underlined_text(doc)
            self.formatting_service.clean_malformed_runs(temp_saved_path, saved_path)

        doc = Document(saved_path)
        self.formatting_service.correct_underlined_text(doc, underlined_text)
        doc.save(saved_path)

        return saved_path


    def print_underlined_text(self, doc_tpl):
        # Gerenderd document in het geheugen openen en document.xml lezen
        buffer = io.BytesIO()
        doc_tpl.save(buffer)
        with zipfile.ZipFile(buffer, 'r') as docx:
            xml_content = docx.read('word/document.xml')

        # Parse the XML using lxml
        tree = etree.XML(xml_content)

        # Search for all runs (<w:r>) that have <w:u> tag (underline) in the <w:rPr> (run properties)
        underlined_texts = []

        # Find all runs with underline (w:u) inside <w:rPr>
        for run in tree.xpath('//w:r[w:rPr/w:u]', namespaces={"w": "http://schemas.openxmlformats.org/wordprocessingml/2006/main"}):
            # Extract text from the run (check for both <w:t> inside <w:r>)
            text_elem = run.find('.//w:t', namespaces={"w": "http://schemas.openxmlformats.org/wordprocessingml/2006/main"})
            if text_elem is not None and text_elem.text.strip() != "":
                underlined_texts.append(text_elem.text)

        return underlined_texts

    def html_to_richtext_blocks(self, html_content):
        soup = BeautifulSoup(html_content, 'html.parser')
        blocks = []

        for element in soup:
            if not hasattr(element, 'name'):
                continue  # Skip NavigableStrings

            text = element.get_text(strip=True)
            if not text:
                continue

            if element.name == 'p' and element.find('strong'):
                # Find the strong text and split the remaining text
                strong_text = element.find('strong').get_text(strip=True)
                remaining = text.replace(strong_text, "")

                # Create a RichText block for the strong text
                rt_strong = RichText()
                rt_strong.add(strong_text, underline=True, font="Arial", size=22)
                blocks.append(rt_strong)  # Add strong text as a separate block

                # Create a RichText block for the remaining text (non-bold)
                rt_remaining = RichText()
                rt_remaining.add(remaining, font="Arial", size=22)
                blocks.append(rt_remaining)  # Add remaining text as a separate block

                continue  # Skip to the next element after processing this paragraph


            # Now process the other elements that don’t require special handling
            rt = RichText()

            if element.name == 'br':
                blocks.append(rt)
            elif element.name == 'p':
                rt.add(text, font="Arial", size=22)
                blocks.append(rt)
            elif element.name == 'h1':
                rt.add(text, bold=True, size=24, font="Arial")
                blocks.append(rt)
            elif element.name == 'h2':
                rt.add(text, bold=True, size=20, font="Arial")
                blocks.append(rt)
            elif element.name == 'h3':
                rt.add(text, bold=True, size=16, font="Arial")
                blocks.append(rt)
            elif element.name == 'em':
                rt.add(text, italic=True, font="Arial")
                blocks.append(rt)
            elif element.name == 'code':
                rt.add(text, font="Courier New")
                blocks.append(rt)
            elif element.name == 'ul':
                for li in element.find_all('li'):
                    li_rt = RichText()
                    li_rt.add(f"• {li.get_text(strip=True)}", font="Arial")
                    blocks.append(li_rt)
            elif element.name == 'ol':
                for i, li in enumerate(element.find_all('li'), 1):
                    li_rt = RichText()
                    li_rt.add(f"{i}. {li.get_text(strip=True)}", font="Arial")
                    blocks.append(li_rt)
            elif element.name == 'strong':
                rt.add(text, bold=True, font="Arial")
                blocks.append(rt)
        return blocks



    def convert_md_to_richtext(self, md_content):
        html_content = markdown2.markdown(
            md_content, extras={"break-on-newline": True, "fenced-code-blocks": True})
        return self.html_to_richtext_blocks(html_content)
