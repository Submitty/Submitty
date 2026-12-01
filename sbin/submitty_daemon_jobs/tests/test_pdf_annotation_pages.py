import unittest
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest.mock import patch

import pymupdf
from PIL import Image

from submitty_jobs.generate_pdf_images import render_annotation_pages, render_page


class TestPdfAnnotationPages(unittest.TestCase):
    def setUp(self):
        temporary_directory = TemporaryDirectory()
        self.addCleanup(temporary_directory.cleanup)
        self.staging_dir = Path(temporary_directory.name)
        self.pdf_path = self.staging_dir / "submission.pdf"
        self.output_dir = self.staging_dir / "processed" / "submission"

        with pymupdf.open() as document:
            for page_number in range(12):
                document.new_page(width=100 + page_number, height=120)
            document.save(self.pdf_path)

    def test_pages_are_ordered_and_reused(self):
        render_annotation_pages(self.pdf_path, self.output_dir, self.staging_dir)

        pages = sorted(self.output_dir.iterdir())
        self.assertEqual([page.name for page in pages], [f"page-{n:02}.jpg" for n in range(1, 13)])
        for page_number, path in enumerate(pages):
            with Image.open(path) as image:
                self.assertEqual(image.size, ((100 + page_number) * 2, 240))

        with patch("submitty_jobs.generate_pdf_images.render_page") as render:
            render_annotation_pages(self.pdf_path, self.output_dir, self.staging_dir)
            render.assert_not_called()

    def test_failure_discards_partial_pages_and_allows_retry(self):
        def render_then_fail(page, scale):
            if page.number == 1:
                raise RuntimeError("Page could not render")
            return render_page(page, scale)

        with patch("submitty_jobs.generate_pdf_images.render_page", side_effect=render_then_fail):
            with self.assertRaisesRegex(RuntimeError, "Page could not render"):
                render_annotation_pages(self.pdf_path, self.output_dir, self.staging_dir)

        self.assertFalse(self.output_dir.exists())
        self.assertEqual(list(self.staging_dir.glob(".pdf-annotation-*")), [])

        render_annotation_pages(self.pdf_path, self.output_dir, self.staging_dir)
        self.assertEqual(len(list(self.output_dir.iterdir())), 12)
