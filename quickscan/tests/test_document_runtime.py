import importlib.util
import shutil
import tempfile
import unittest
from pathlib import Path

import pypandoc
from docx import Document

from src.services.document_service import DocumentService


class DocumentRuntimeTest(unittest.TestCase):
    def test_unused_ocr_and_desktop_viewer_are_absent(self):
        self.assertIsNone(shutil.which('mupdf'))
        self.assertIsNone(shutil.which('tesseract'))
        self.assertIsNone(importlib.util.find_spec('pytesseract'))

    def test_actual_html_to_word_service_preserves_text_and_table(self):
        service = DocumentService()
        with tempfile.TemporaryDirectory() as directory:
            service.storage_path = directory
            example = Path(directory) / 'example'
            example.mkdir()
            Document().save(example / 'example.docx')
            output = service.html_to_docx_with_pandoc(
                '<h1>Quickscan advies</h1><p>Vergunning controle</p>'
                '<table><tr><td>Onderdeel</td><td>Akkoord</td></tr></table>'
            )
            document = Document(output)
            self.assertIn('Vergunning controle', '\n'.join(p.text for p in document.paragraphs))
            self.assertEqual('Akkoord', document.tables[0].cell(0, 1).text)
            self.assertIn('Vergunning controle', pypandoc.convert_file(output, 'html'))
            self.assertFalse(list(Path(directory).glob('*.html')))

    def test_documents_fall_back_to_the_bundled_examples(self):
        service = DocumentService()
        service.base_path = service.storage_path = '/bestaat-niet'
        for extra, in_text in (({}, False), ({'company_name': 'Acme'}, True)):
            output = service.generate_vooroverleg_uitslag(
                {'feasible': '**Kop** tekst'}, {'greeting': 'Geachte heer Jansen', 'case_officer': 'Piet', **extra})
            text = '\n'.join(p.text for p in Document(output).paragraphs)
            Path(output).unlink()
            self.assertIn('Kop', text)
            self.assertNotIn('{{', text)
            self.assertEqual(in_text, 'Acme' in text)
        output = service.html_to_docx_with_pandoc('<p>Tekst</p>')
        self.assertIn('Tekst', '\n'.join(p.text for p in Document(output).paragraphs))
        Path(output).unlink()


if __name__ == '__main__':
    unittest.main()
