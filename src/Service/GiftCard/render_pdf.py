"""Render a single A4 gift card. JSON arrives through stdin, PDF leaves through stdout."""

from decimal import Decimal
from html import escape
from pathlib import Path
import json
import os
import sys

from reportlab.lib.colors import HexColor
from reportlab.lib.enums import TA_CENTER
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.pdfgen import canvas
from reportlab.platypus import Paragraph


FONT_DIR = Path(__file__).resolve().parents[3] / "assets" / "fonts" / "gift-card"
LOGO = Path(__file__).with_name("logo-sandrine.png")
SIGNATURE_ILLUSTRATION = Path(__file__).with_name("shiatsu-signature.png")
INK = HexColor("#2d2926")
IVORY = HexColor("#fdfbf7")
SAND = HexColor("#f7f1e8")
OLIVE = HexColor("#8a9a5b")
SECONDARY_INK = HexColor("#655c54")
CENTER = A4[0] / 2


def centered_text(pdf, value, y, font, size, color=INK, spacing=0):
    width = pdfmetrics.stringWidth(value, font, size) + spacing * (len(value) - 1)
    pdf.saveState()
    text = pdf.beginText(CENTER - width / 2, y)
    text.setFont(font, size)
    text.setCharSpace(spacing)
    text.setFillColor(color)
    text.textOut(value)
    pdf.drawText(text)
    pdf.restoreState()


def paragraph(pdf, value, font, size, width, max_height, top):
    lines = [" ".join(line.split()) for line in value.splitlines()]
    text = "<br/>".join(escape(line) for line in lines if line)
    while True:
        style = ParagraphStyle(
            "GiftCard", fontName=font, fontSize=size,
            leading=size * 1.24, alignment=TA_CENTER, textColor=INK,
        )
        block = Paragraph(text, style)
        _, height = block.wrap(width, max_height)
        if height <= max_height:
            block.drawOn(pdf, CENTER - width / 2, top - height)
            return height
        if size <= 10 and len(lines) > 1:
            # Densely broken messages still fit at a readable size.
            text = escape(" ".join(lines))
            lines = [text]
        else:
            size -= 0.5


def draw_signature(pdf, data, brand, amount):
    paper = HexColor("#fcf9f7")
    sand = HexColor("#f5f0ec")
    rule = HexColor("#dfd4c9")
    pdf.setFillColor(paper)
    pdf.rect(0, 0, *A4, stroke=0, fill=1)

    pdf.setStrokeColor(rule)
    pdf.setLineWidth(0.65)
    pdf.line(83, 801, A4[0] - 83, 801)
    pdf.line(83, 111, A4[0] - 83, 111)

    pdf.drawImage(str(LOGO), CENTER - 60, 679, 120, 110, mask="auto",
                  preserveAspectRatio=True, anchor="c")
    centered_text(pdf, brand, 652, "CormorantItalic", 23, spacing=1.3)
    centered_text(pdf, "Bon cadeau — séance de shiatsu", 590, "CormorantItalic", 34)
    pdf.setStrokeColor(OLIVE)
    pdf.setLineWidth(0.85)
    pdf.line(CENTER - 17, 560, CENTER + 17, 560)

    centered_text(pdf, "POUR", 523, "Garamond", 10, SECONDARY_INK, spacing=1.9)
    name_height = paragraph(pdf, data["recipient"], "Garamond", 31, 420, 63, 506)

    if data["message"]:
        message_top = min(450, 496 - name_height)
        paragraph(pdf, data["message"], "GaramondItalic", 18, 420, message_top - 383, message_top)

    pdf.drawImage(str(SIGNATURE_ILLUSTRATION), CENTER - 121, 232, 242, 152,
                  mask="auto")
    centered_text(pdf, f"{amount} €", 208, "Garamond", 27)

    pdf.setFillColor(sand)
    pdf.rect(CENTER - 159, 131, 318, 56, stroke=0, fill=1)
    centered_text(pdf, "Valable jusqu’au " + data["expires"], 166, "Garamond", 14)
    centered_text(pdf, "N° " + data["code"], 146, "Garamond", 11, SECONDARY_INK, spacing=0.75)
    centered_text(pdf, "Sandrine Tribhou", 70, "GaramondItalic", 28)
    centered_text(pdf, "sandrinetribhou-shiatsu.fr", 41, "Garamond", 17, SECONDARY_INK)


def draw_simple(pdf, data, brand, amount):
    pdf.setFillColor(IVORY)
    pdf.rect(0, 0, *A4, stroke=0, fill=1)

    # Fine rules and a small tint keep the page understated for home printing.
    pdf.setStrokeColor(SAND)
    pdf.setLineWidth(0.9)
    pdf.line(84, 721, A4[0] - 84, 721)
    pdf.line(84, 118, A4[0] - 84, 118)

    pdf.drawImage(str(LOGO), CENTER - 22, 658, 44, 44, mask="auto",
                  preserveAspectRatio=True, anchor="c")
    centered_text(pdf, brand, 634, "CormorantItalic", 20, spacing=1.4)
    centered_text(pdf, "Bon cadeau — séance de shiatsu", 572, "CormorantItalic", 34)
    pdf.setStrokeColor(OLIVE)
    pdf.setLineWidth(0.75)
    pdf.line(CENTER - 17, 541, CENTER + 17, 541)

    centered_text(pdf, "POUR", 500, "Garamond", 10, SECONDARY_INK, spacing=2)
    name_height = paragraph(pdf, data["recipient"], "Garamond", 31, 380, 78, 482)

    if data["message"]:
        paragraph(
            pdf, data["message"], "GaramondItalic", 18, 380, 110,
            min(417, 463 - name_height),
        )

    centered_text(pdf, f"{amount} €", 229, "Garamond", 26)

    pdf.setFillColor(SAND)
    pdf.rect(CENTER - 155, 153, 310, 51, stroke=0, fill=1)
    centered_text(pdf, "Valable jusqu’au " + data["expires"], 183, "Garamond", 12, INK)
    centered_text(pdf, "N° " + data["code"], 165, "Garamond", 10.5, SECONDARY_INK, spacing=0.65)
    centered_text(pdf, "Sandrine Tribhou — Shiatsu Tse-Ki", 92, "GaramondItalic", 13)
    centered_text(pdf, "sandrinetribhou-shiatsu.fr", 74, "Garamond", 10, SECONDARY_INK)

def render(data, output):
    for name, filename in (
        ("CormorantItalic", "CormorantGaramond-MediumItalic.ttf"),
        ("Garamond", "EBGaramond-Regular.ttf"),
        ("GaramondItalic", "EBGaramond-Italic.ttf"),
    ):
        pdfmetrics.registerFont(TTFont(name, str(FONT_DIR / filename)))

    pdf = canvas.Canvas(output, pagesize=A4, pageCompression=1, initialFontName="Garamond")
    brand = os.environ.get("GIFT_CARD_BRAND_TITLE", "").strip() or "L’Empreinte Shiatsu"
    pdf.setTitle(f"Bon cadeau — séance de shiatsu | {brand}")
    pdf.setAuthor("Sandrine Tribhou — Shiatsu Tse-Ki")

    amount = f"{Decimal(data['amount']):,.2f}".replace(",", "\u00a0").replace(".", ",")

    if data.get("watermark", False):
        draw_signature(pdf, data, brand, amount)
    else:
        draw_simple(pdf, data, brand, amount)

    pdf.showPage()
    pdf.save()


if __name__ == "__main__":
    render(json.load(sys.stdin), sys.stdout.buffer)
