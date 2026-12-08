import logging
import re
import zipfile

from bs4 import BeautifulSoup
from docx import Document
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Cm, Pt, RGBColor
from lxml import etree

logger = logging.getLogger(__name__)

class DocumentFormattingService:

    def __init__(self):
        pass

    def preprocess_html(self, html_content, styling_dict):
        soup = BeautifulSoup(html_content, 'html.parser')
        self.correct_line_breaks(soup)
        self.remove_empty_space_from_paragraphs(soup)
        self.get_document_styling(soup, styling_dict)

        return str(soup)

    def correct_line_breaks(self, soup):
        for br in soup.find_all('br'):
            if not br.find_parent('p'):
                next_paragraph = br.find_next('p')
                if next_paragraph:
                    br.extract()
                    next_paragraph.insert(0, br)
        return str(soup)

    def remove_empty_space_from_paragraphs(self, soup):
        for p in soup.find_all('p'):
            # Check if the first content is a string and starts with a space
            if p.contents and isinstance(p.contents[0], str):
                if p.contents[0].startswith(" "):
                    # Remove only the first space
                    p.contents[0].replace_with(p.contents[0][1:])
        return str(soup)

    def clean_malformed_runs(self, docx_path, output_path=None):
        if output_path is None:
            output_path = "/tmp/cleaned.docx"

        # Define namespaces
        ns = {"w": "http://schemas.openxmlformats.org/wordprocessingml/2006/main"}

        # Step 1: Extract document.xml from the original DOCX file
        with zipfile.ZipFile(docx_path, 'r') as zin:
            xml_content = zin.read('word/document.xml')

        tree = etree.XML(xml_content)

        # Step 2: Clean malformed <w:t> containing <w:r>
        count_fixed = 0
        for t_elem in tree.xpath('//w:t', namespaces=ns):
            children = list(t_elem)
            for child in children:
                if child.tag == '{{{}}}r'.format(ns['w']):
                    # Move text from nested <w:r><w:t> to parent <w:t>
                    inner_text_elem = child.find('w:t', namespaces=ns)
                    if inner_text_elem is not None and inner_text_elem.text:
                        t_elem.text = (t_elem.text or '') + inner_text_elem.text
                    t_elem.remove(child)
                    count_fixed += 1

        logger.debug("Cleaned %s malformed runs", count_fixed)

        # Step 3: Save the fixed document.xml back into a new .docx
        try:
            with zipfile.ZipFile(docx_path, 'r') as zin:
                with zipfile.ZipFile(output_path, 'w', zipfile.ZIP_DEFLATED) as zout:
                    # Copy all original files except document.xml
                    for item in zin.infolist():
                        content = zin.read(item.filename)
                        if item.filename == "word/document.xml":
                            # Write cleaned XML
                            zout.writestr(item.filename, etree.tostring(
                                tree, xml_declaration=True, encoding='UTF-8',
                                standalone=True
                            ))
                        else:
                            # Write original content with new ZipInfo
                            zout.writestr(item.filename, content)
        except Exception as e:
            logger.error("Error while saving cleaned document: %s", type(e).__name__)
            return None

        return output_path

    def correct_underlined_text(self, doc, underlined_text):
        i = 0
        while i < len(doc.paragraphs):
            para = doc.paragraphs[i]
            text = para.text.strip()

            if text in underlined_text:
                # Underline matching run(s)
                for run in para.runs:
                    if text in run.text:
                        run.underline = True

                # Remove all empty paragraphs following this one, until non-empty found
                j = i + 1
                while j < len(doc.paragraphs) and doc.paragraphs[j].text.strip() == "":
                    p = doc.paragraphs[j]._element
                    p.getparent().remove(p)
                i = j  # Continue from the first non-empty paragraph
            else:
                i += 1  # Move to the next paragraph if no match



    def get_document_styling(self, soup, styling_dict):
        for tag in soup.find_all(True):  # find all tags
            # Get the 'style' attribute of the tag
            style = tag.get('style')

            # If there is a style attribute
            if style:
                style_dict = {}
                # Split the style attribute into individual rules
                for rule in style.split(';'):
                    if ':' in rule:
                        key, value = rule.split(':', 1)
                        style_dict[key.strip()] = value.strip()

                # Get the text content of the tag
                text = tag.get_text(strip=True)

                if text:  # If there is text inside the tag
                    styling_dict.append({
                        'text': text,
                        'styles': style_dict
                    })

            # Handle nested <span> or other tags
            for nested_tag in tag.find_all(True):  # recursive check for nested tags
                nested_style = nested_tag.get('style')
                if nested_style:
                    nested_style_dict = {}
                    for rule in nested_style.split(';'):
                        if ':' in rule:
                            key, value = rule.split(':', 1)
                            nested_style_dict[key.strip()] = value.strip()

                    nested_text = nested_tag.get_text(strip=True)
                    if nested_text:  # If there's nested text
                        styling_dict.append({
                            'text': nested_text,
                            'styles': nested_style_dict
                        })


    def rgb_str_to_rgbcolor(self, rgb_str):
        """Convert 'rgb(R, G, B)' to RGBColor"""
        match = re.match(r'rgb\((\d+),\s*(\d+),\s*(\d+)\)', rgb_str)
        if match:
            r, g, b = map(int, match.groups())
            return RGBColor(r, g, b)
        return None

    def apply_highlight(self, run, color):
        """Apply Word-compatible highlight color (like magenta)"""
        highlight = OxmlElement('w:highlight')
        highlight.set(qn('w:val'), color.lower())
        run._element.get_or_add_rPr().append(highlight)

    def apply_styling_to_docx(self, doc, styling_dict):
        # Iterate over all paragraphs in the document
        for para in doc.paragraphs:
            # Check each item in the styling dictionary
            for style_item in styling_dict:
                # Check if the style_item['text'] exists in the paragraph
                if style_item['text'] in para.text:
                    # Iterate over the 'runs' in the paragraph to find exact matches
                    for run in para.runs:
                        if style_item['text'] in run.text:
                            # Apply background color if it's specified in the styles
                            if 'background-color' in style_item['styles']:
                                # Word only supports certain highlight colors, fallback to magenta
                                self.apply_highlight(run, 'magenta')  # You can modify this line to map colors
                            # Apply text color if it's specified in the styles
                            if 'color' in style_item['styles']:
                                rgb_color = self.rgb_str_to_rgbcolor(style_item['styles']['color'])
                                if rgb_color:
                                    run.font.color.rgb = rgb_color

    def change_layout_vooroverleg(self, docx_path, styling_dict=None):
        styling_dict = styling_dict or []
        # Open the document
        doc = Document(docx_path)

        style = doc.styles['Normal']
        font = style.font
        font.name = 'Arial'
        font.size = Pt(11)

        self.change_table_layout_indicatie(doc)
        self.change_images_size(doc)
        self.change_font_for_specific_text(doc, "Dit document is digitaal aangemaakt en daarom niet ondertekend.", font_size=10)
        self.apply_styling_to_docx(doc, styling_dict)

        doc.save(docx_path)

    def change_font_for_specific_text(self, doc, target_text, font_size=10):
        for paragraph in doc.paragraphs:
            if target_text in paragraph.text:
                for run in paragraph.runs:
                    if target_text in run.text:
                        run.font.size = Pt(font_size)

    def change_images_size(self,doc, width=2.86, height=5.57):
        for shape in doc.inline_shapes:
            if shape.width and shape.height:
                shape.width = Cm(width)
                shape.height = Cm(height)
            else:
                logger.debug("Skipping image without defined width/height")

    def change_table_layout_indicatie(self, doc):
        height_table = Cm(0.5)
        height_first_table = Cm(6)
        width_first_col = Cm(8.18)
        width_second_col = Cm(7.76)
        width_other_second_col_first_table = Cm(8.18)
        width_other_first_col_first_table = Cm(7.76)
        width_other_table_cols = Cm(6)
        width_other_table_cols_last = Cm(3.94)
        count_table = 0
        count_row = 0
        count_col = 0

        # Loop through all tables in the document
        for table in doc.tables:
            count_row = 0
            count_col = 0
            for row in table.rows:
                if count_table == 0 and count_row == 0:
                    row.height = height_first_table
                else:
                    row.height = height_table
                count_row += 1

            for col in table.columns:
                cell_count = 0
                for cell in col.cells:
                    if count_table == 0:
                        if count_col == 0 and cell_count == 0:
                            cell.width = width_first_col
                        elif count_col == 0 and cell_count == 1:
                            cell.width = width_second_col
                        else:
                            if count_col > 0 and cell_count == 0:
                                cell.width = width_other_first_col_first_table
                            else:
                                cell.width = width_other_second_col_first_table
                    else:
                        if (count_col != 2):
                            cell.width = width_other_table_cols
                        else:
                            cell.width = width_other_table_cols_last
                    cell_count += 1
                count_col += 1
            count_table += 1
