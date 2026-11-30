"""Build the final-project screenshot PDF from actual browser captures.

Requires reportlab and Pillow. Run from the project root after capture.mjs.
The report stays below the assignment's 7 MB PDF upload limit.
"""
from __future__ import annotations

import json
from pathlib import Path
from xml.sax.saxutils import escape

from PIL import Image
from reportlab.lib import colors
from reportlab.lib.enums import TA_LEFT
from reportlab.lib.styles import ParagraphStyle
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.pdfgen import canvas
from reportlab.platypus import Paragraph

ROOT = Path(__file__).resolve().parents[2]
DOCS = ROOT / "docs/final-submission"
OUT = DOCS / "BarangGabay_System_Screenshots.pdf"
WIDTH, HEIGHT = 841.89, 595.28  # A4 landscape: readable desktop captures.
INK = colors.HexColor("#142B24")
GREEN = colors.HexColor("#245A42")
MUTED = colors.HexColor("#52645D")
PAPER = colors.HexColor("#F5F8F6")

for name, filename in [("Body", "segoeui.ttf"), ("Bold", "segoeuib.ttf")]:
    font = Path("C:/Windows/Fonts") / filename
    if font.exists():
        pdfmetrics.registerFont(TTFont(name, str(font)))
    else:
        # PDF generation is portable when Segoe UI is unavailable.
        pdfmetrics.registerFont(pdfmetrics.Font(name, "Helvetica-Bold" if name == "Bold" else "Helvetica", "WinAnsiEncoding"))

data = json.loads((DOCS / "capture-manifest.json").read_text(encoding="utf-8"))
captures = data["screenshots"]
if not captures:
    raise SystemExit("No browser captures available.")
pdf = canvas.Canvas(str(OUT), pagesize=(WIDTH, HEIGHT), pageCompression=1)
pdf.setTitle("BarangGabay | Final Project System Screenshots")
pdf.setAuthor("BarangGabay Project")
pdf.setSubject("Actual application screenshots using isolated fictional demonstration records")

def paragraph(text: str, x: float, top: float, width: float, size: float = 11, color=MUTED, bold=False):
    style = ParagraphStyle("p", fontName="Bold" if bold else "Body", fontSize=size, leading=size * 1.4, textColor=color, alignment=TA_LEFT)
    content = Paragraph(text, style)
    _, height = content.wrap(width, HEIGHT)
    content.drawOn(pdf, x, top - height)
    return top - height

def footer(page: int):
    pdf.setStrokeColor(colors.HexColor("#D8E2DC"))
    pdf.line(32, 30, WIDTH - 32, 30)
    pdf.setFont("Body", 8)
    pdf.setFillColor(MUTED)
    pdf.drawString(32, 17, "BarangGabay  |  Final Project  |  30 November 2026  |  Fictional demonstration data")
    pdf.drawRightString(WIDTH - 32, 17, f"{page} / {len(captures) + 2}")

pdf.setFillColor(PAPER)
pdf.rect(0, 0, WIDTH, HEIGHT, fill=1, stroke=0)
pdf.setFillColor(GREEN)
pdf.rect(0, 0, 18, HEIGHT, fill=1, stroke=0)
paragraph("FINAL PROJECT / SYSTEM DOCUMENTATION", 52, 540, 720, 11, GREEN, True)
paragraph("BarangGabay", 50, 478, 735, 44, INK, True)
paragraph("Connecting Residents. Simplifying Governance.", 52, 413, 735, 19, GREEN)
paragraph("A web application for barangay announcements, events, simplified policy communication, and resident services.", 52, 363, 650, 15)
paragraph("Barangay Bayogo, Madrid, Surigao del Sur", 52, 302, 700, 12, INK, True)
paragraph(f"This document contains {len(captures)} real browser screenshots of the existing PHP application. All displayed accounts and transaction records were created in an isolated local demonstration database. Captures are unaltered; captions explain the visible function.", 52, 250, 720, 12)
paragraph('Source repository: <link href="https://github.com/Pethprado/BarangGabay" color="#245A42">github.com/Pethprado/BarangGabay</link>', 52, 151, 720, 12)
paragraph("Prepared for the final-project submission due 30 November 2026 at 3:53 PM (Asia/Manila).", 52, 105, 720, 10)
footer(1)
pdf.showPage()

paragraph("System coverage and evidence", 32, 558, 770, 23, INK, True)
paragraph("The screenshots cover public access, verified residents, staff administration, and system administration. They document the interface and the demonstrated local state; they are not a claim that external providers or every possible workflow have been verified.", 32, 514, 770, 11)
groups = {}
for index, capture in enumerate(captures):
    groups.setdefault(capture["role"], []).append((index + 3, capture))
labels = {"public": "Public access", "resident": "Verified resident", "admin": "Barangay administration", "staff": "Barangay staff", "superadmin": "System administration"}
y = 446
for role, entries in groups.items():
    y = paragraph(labels.get(role, role), 32, y, 770, 12, GREEN, True) - 5
    content = "; ".join(f"{escape(item['title'])} (p. {number})" for number, item in entries)
    y = paragraph(content, 32, y, 770, 10) - 14
paragraph("Verification scope", 32, min(y, 167), 770, 12, GREEN, True)
paragraph("See VERIFICATION.md in the accompanying project files for test results and reproducible checks. AI services, SMS, email, live payments, and linguistic accuracy need their own configured services or human review. No real payment or message was sent for this report.", 32, min(y, 167) - 24, 770, 10)
footer(2)
pdf.showPage()

for number, capture in enumerate(captures, start=3):
    paragraph(escape(capture["title"]), 32, 566, 770, 19, INK, True)
    paragraph(escape(f"{labels.get(capture['role'], capture['role'])}  |  {capture['route']}"), 32, 537, 770, 9, GREEN)
    image_path = DOCS / capture["file"]
    with Image.open(image_path) as im:
        image_width, image_height = im.size
    box_width, box_height = 777, 436
    scale = min(box_width / image_width, box_height / image_height)
    width, height = image_width * scale, image_height * scale
    x, y = (WIDTH - width) / 2, 84 + (box_height - height) / 2
    pdf.setStrokeColor(colors.HexColor("#D8E2DC"))
    pdf.roundRect(x - 1, y - 1, width + 2, height + 2, 2, stroke=1, fill=0)
    pdf.drawImage(str(image_path), x, y, width, height)
    paragraph(escape(capture["description"]), 32, 72, 777, 9)
    footer(number)
    pdf.showPage()

pdf.save()
size = OUT.stat().st_size
if size >= 7_000_000:
    raise SystemExit(f"PDF too large for submission: {size:,} bytes (must be below 7 MB)")
print(f"Created {OUT.name}: {len(captures) + 2} pages, {size:,} bytes ({size / 1_000_000:.2f} MB)")
