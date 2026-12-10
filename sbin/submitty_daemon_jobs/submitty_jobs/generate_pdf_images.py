import os
import traceback
import hashlib
import io
import time
import json
import subprocess
import sys
from pathlib import Path
from tempfile import TemporaryDirectory
from typing import List, Sequence, Dict

import fitz  # PyMuPDF
from PIL import ImageDraw, Image

MAX_ANNOTATION_PAGES = 100
MAX_ANNOTATION_BYTES = 128 * 1024 * 1024
ANNOTATION_TIMEOUT_SECONDS = 45


class Redaction:
    def __init__(self, page_number: int, coordinates: Sequence[float]):
        self.page_number = page_number
        self.coordinates = coordinates


def create_redaction_pattern(width: int, height: int, square_size: int = 25) -> Image.Image:
    """Create a reusable checkered pattern for redactions."""
    pattern = Image.new("RGB", (width, height), "white")
    draw = ImageDraw.Draw(pattern)

    for y in range(0, height, square_size):
        for x in range(0, width, square_size):
            fill_color = "black" if ((x // square_size + y // square_size) % 2 == 0) else "grey"
            draw.rectangle(
                [x, y, min(x + square_size, width), min(y + square_size, height)], fill=fill_color
            )
    return pattern


def apply_redaction_optimized(
    img: Image.Image, redaction: "Redaction", pattern_cache: Dict[tuple, Image.Image]
) -> None:
    """Apply redaction using pre-computed pattern for better performance."""
    # Convert coordinates from relative to absolute pixel values
    x0 = int(redaction.coordinates[0] * img.size[0])
    y0 = int(redaction.coordinates[1] * img.size[1])
    x1 = int(redaction.coordinates[2] * img.size[0])
    y1 = int(redaction.coordinates[3] * img.size[1])

    # Normalize coordinates to ensure top-left and bottom-right ordering
    left = min(x0, x1)
    right = max(x0, x1)
    top = min(y0, y1)
    bottom = max(y0, y1)
    width = right - left
    height = bottom - top

    # Skip malformed or degenerate redaction rectangles
    if width <= 0 or height <= 0:
        return

    # Use cached pattern or create new one
    pattern_key = (width, height)
    if pattern_key not in pattern_cache:
        pattern_cache[pattern_key] = create_redaction_pattern(width, height)

    # Paste the pattern onto the image
    img.paste(pattern_cache[pattern_key], (left, top))


def get_file_hash(pdf_file_path: str, redactions: List["Redaction"]) -> str:
    """Get deterministic hash of PDF file and redactions for caching purposes."""
    hasher = hashlib.md5()

    # Version tag: bump when rendering parameters change
    hasher.update(b"v1_")

    # Hash the PDF file in chunks to avoid memory spikes
    with open(pdf_file_path, "rb") as f:
        for chunk in iter(lambda: f.read(4096), b""):
            hasher.update(chunk)

    # Hash redactions deterministically
    sorted_redactions = sorted(
        [{"page": r.page_number, "coords": list(r.coordinates)} for r in redactions],
        key=lambda x: (x["page"], x["coords"]),
    )
    redactions_json = json.dumps(sorted_redactions, sort_keys=True, separators=(",", ":"))
    hasher.update(redactions_json.encode("utf-8"))

    return hasher.hexdigest()


def render_page(page: fitz.Page, scale: float = 2.0) -> Image.Image:
    """Render a PDF page at the given scale for annotation."""
    pixmap = page.get_pixmap(matrix=fitz.Matrix(scale, scale))
    return Image.open(io.BytesIO(pixmap.tobytes("ppm")))


def _write_annotation_pages(pdf_path: Path, pages_dir: Path) -> None:
    total_bytes = 0
    with fitz.open(pdf_path) as document:
        if not document.is_pdf or document.needs_pass or not document.page_count:
            raise ValueError("Expected a non-empty PDF that can be opened without a password")
        if document.page_count > MAX_ANNOTATION_PAGES:
            raise ValueError("PDF exceeds the annotation page limit")

        page_number_width = len(str(document.page_count))
        for page in document:
            # Cap the dimensions of unusually large pages to limit memory use.
            scale = min(2.0, 4096 / max(page.rect.width, page.rect.height, 1))
            filename = f"page-{page.number + 1:0{page_number_width}d}.jpg"
            with render_page(page, scale) as image, io.BytesIO() as jpeg:
                image.save(jpeg, "JPEG", quality=85, optimize=True)
                total_bytes += jpeg.tell()
                if total_bytes > MAX_ANNOTATION_BYTES:
                    raise ValueError("PDF exceeds the annotation image size limit")
                (pages_dir / filename).write_bytes(jpeg.getvalue())


def render_annotation_pages(pdf_path: Path, output_dir: Path, staging_dir: Path) -> None:
    """Publish one submitted PDF's page images together once conversion is complete."""
    if output_dir.is_dir():
        return

    output_dir.parent.mkdir(parents=True, exist_ok=True)
    with TemporaryDirectory(prefix=".pdf-annotation-", dir=staging_dir) as temp_dir:
        pages_dir = Path(temp_dir, "pages")
        pages_dir.mkdir(mode=0o750)
        # A subprocess lets the worker stop a render even while it is inside MuPDF.
        subprocess.run(
            [sys.executable, str(Path(__file__).resolve()), str(pdf_path), str(pages_dir)],
            check=True,
            timeout=ANNOTATION_TIMEOUT_SECONDS,
        )

        # Another job may have published the same complete set while this job rendered it.
        try:
            pages_dir.rename(output_dir)
        except OSError:
            if not output_dir.is_dir():
                raise


def main(pdf_file_path: str, output_dir: str, redactions: List[Redaction]):
    start_time = time.time()

    # Ensure the output directory exists
    if not os.path.exists(output_dir):
        os.makedirs(output_dir)

    # Group redactions by page for efficient processing
    redactions_by_page = {}
    for redaction in redactions:
        if redaction.page_number not in redactions_by_page:
            redactions_by_page[redaction.page_number] = []
        redactions_by_page[redaction.page_number].append(redaction)

    # Cache for redaction patterns
    pattern_cache = {}

    try:
        # Check if we need to regenerate (optional optimization)
        cache_file = os.path.join(output_dir, ".cache_info")
        current_hash = get_file_hash(pdf_file_path, redactions)

        # Only proceed if cache doesn't exist or hash changed
        if os.path.exists(cache_file):
            with open(cache_file, "r") as f:
                cached_hash = f.read().strip()
            if cached_hash == current_hash:
                print(f"Skipping {pdf_file_path} - unchanged (cached)")
                return

        # Open PDF with PyMuPDF
        pdf_document = fitz.open(pdf_file_path)

        # Process all pages (both with and without redactions)
        for page_number in range(len(pdf_document)):
            image_filename = os.path.join(
                output_dir,
                "."
                + os.path.basename(pdf_file_path[:-4])
                + "_page_"
                + str(page_number + 1).zfill(2)
                + ".jpg",
            )

            img = render_page(pdf_document[page_number])

            # Apply redactions only if this page has them
            if (page_number + 1) in redactions_by_page:
                for redaction in redactions_by_page[page_number + 1]:
                    apply_redaction_optimized(img, redaction, pattern_cache)

            print(f"Saving image {image_filename}")
            img.save(image_filename, "JPEG", quality=20, optimize=True)

        pdf_document.close()

        # Update cache
        with open(cache_file, "w") as f:
            f.write(current_hash)

        elapsed = time.time() - start_time
        print(f"Processed {pdf_file_path} in {elapsed:.2f} seconds")

    except Exception:
        msg = "Failed when splitting pdf " + pdf_file_path
        print(msg)
        traceback.print_exc()
        pass


if __name__ == "__main__":
    _write_annotation_pages(Path(sys.argv[1]), Path(sys.argv[2]))
