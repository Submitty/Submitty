import unittest
from io import BytesIO
from pathlib import Path
from subprocess import TimeoutExpired
from tempfile import TemporaryDirectory
from unittest.mock import patch

import pymupdf
from PIL import Image

from submitty_jobs.generate_pdf_images import (
    _write_annotation_pages,
    render_annotation_pages,
    render_page,
)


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

        with patch("submitty_jobs.generate_pdf_images.subprocess.run") as render:
            render_annotation_pages(self.pdf_path, self.output_dir, self.staging_dir)
            render.assert_not_called()

    def test_timeout_discards_partial_pages_and_allows_retry(self):
        def render_then_timeout(args, *, check, timeout):
            self.assertTrue(check)
            self.assertGreater(timeout, 0)
            (Path(args[-1]) / "page-01.jpg").write_bytes(b"Partial output")
            raise TimeoutExpired(args, timeout)

        with patch(
            "submitty_jobs.generate_pdf_images.subprocess.run", side_effect=render_then_timeout
        ):
            with self.assertRaises(TimeoutExpired):
                render_annotation_pages(self.pdf_path, self.output_dir, self.staging_dir)

        self.assertFalse(self.output_dir.exists())
        self.assertEqual(list(self.staging_dir.glob(".pdf-annotation-*")), [])

        render_annotation_pages(self.pdf_path, self.output_dir, self.staging_dir)
        self.assertEqual(len(list(self.output_dir.iterdir())), 12)

    def test_page_limit_is_checked_before_rendering(self):
        with (
            patch("submitty_jobs.generate_pdf_images.MAX_ANNOTATION_PAGES", 2),
            patch("submitty_jobs.generate_pdf_images.render_page") as render,
        ):
            with self.assertRaisesRegex(ValueError, "page limit"):
                _write_annotation_pages(self.pdf_path, self.output_dir)
            render.assert_not_called()

    def test_output_limit_applies_to_the_sum_of_page_sizes(self):
        with pymupdf.open(self.pdf_path) as document:
            with render_page(document[0]) as first_page, BytesIO() as jpeg:
                first_page.save(jpeg, "JPEG", quality=85, optimize=True)
                first_page_size = jpeg.tell()

        self.output_dir.mkdir(parents=True)
        with patch("submitty_jobs.generate_pdf_images.MAX_ANNOTATION_BYTES", first_page_size):
            with self.assertRaisesRegex(ValueError, "size limit"):
                _write_annotation_pages(self.pdf_path, self.output_dir)
        self.assertEqual([path.name for path in self.output_dir.iterdir()], ["page-01.jpg"])
