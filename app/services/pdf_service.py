import io
from datetime import date, datetime
from pathlib import Path
from xml.sax.saxutils import escape

from reportlab.lib import colors
from reportlab.lib.enums import TA_CENTER
from reportlab.lib.pagesizes import A4, landscape
from reportlab.lib.styles import ParagraphStyle
from reportlab.lib.units import mm
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.pdfgen import canvas
from reportlab.platypus import HRFlowable, Image, KeepTogether, Paragraph, SimpleDocTemplate, Spacer, Table, TableStyle

from ..repositories import catalog as catalog_repository
from ..repositories import workflow as workflow_repository
from ..storage.file_storage import get_storage
from ..storage.file_validation import FILE_KINDS
from . import document_service

FONT_DIR = Path(__file__).resolve().parent.parent / "assets" / "fonts"
GREEN = colors.HexColor("#14532d")
LIGHT_GREEN = colors.HexColor("#ecf3ee")
BORDER = colors.HexColor("#8b9490")
MUTED = colors.HexColor("#555f5a")
PAGE = landscape(A4)
MARGIN = 14 * mm
CONTENT_WIDTH = PAGE[0] - 2 * MARGIN
COLUMN_WIDTHS = [CONTENT_WIDTH * share for share in (0.30, 0.20, 0.28, 0.22)]
COLUMN_TITLES = ["Action Taken / Activity Conducted", "Date / Venue", "Output / Immediate Outcome", "Means of Verification (MOV)"]
ROLE_LABELS = {
    "prepared": ("Prepared by:", "Position"),
    "noted": ("Noted by:", "CID Chief / ASDS"),
    "approved": ("Approved:", "Schools Division Superintendent"),
}


def register_fonts():
    if "Report" in pdfmetrics.getRegisteredFontNames():
        return
    for name, file in (("Report", "DejaVuSans.ttf"), ("Report-Bold", "DejaVuSans-Bold.ttf"), ("Report-Italic", "DejaVuSans-Oblique.ttf"), ("Report-BoldItalic", "DejaVuSans-BoldOblique.ttf")):
        pdfmetrics.registerFont(TTFont(name, str(FONT_DIR / file)))
    pdfmetrics.registerFontFamily("Report", normal="Report", bold="Report-Bold", italic="Report-Italic", boldItalic="Report-BoldItalic")


def style(name, **options):
    return ParagraphStyle(name, fontName=options.pop("fontName", "Report"), fontSize=options.pop("fontSize", 8), leading=options.pop("leading", 10.5), **options)


def long_date(value):
    parsed = date.fromisoformat(value)
    return "%s %d, %d" % (parsed.strftime("%B"), parsed.day, parsed.year)


def long_datetime(value):
    parsed = datetime.fromisoformat(value)
    return "%s %d, %d" % (parsed.strftime("%B"), parsed.day, parsed.year)


def file_size(size):
    if size < 1024 * 1024:
        return "%d KB" % max(1, round(size / 1024))
    return "%.1f MB" % (size / (1024 * 1024))


def markup(value):
    return escape(value).replace("\n", "<br/>")


class NumberedCanvas(canvas.Canvas):
    footer_text = ""

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.saved_pages = []

    def showPage(self):
        self.saved_pages.append(dict(self.__dict__))
        self._startPage()

    def save(self):
        total = len(self.saved_pages)
        for state in self.saved_pages:
            self.__dict__.update(state)
            self.setFont("Report", 7)
            self.setFillColor(MUTED)
            self.drawString(MARGIN, 8 * mm, self.footer_text)
            self.drawRightString(PAGE[0] - MARGIN, 8 * mm, "Page %d of %d" % (self._pageNumber, total))
            super().showPage()
        super().save()


def header_block(document, styles):
    report = document["report"]

    def centered(text, **options):
        return Paragraph(text, style("centered", alignment=TA_CENTER, **options))

    story = [
        centered("Republic of the Philippines", fontSize=8),
        centered("Department of Education", fontSize=9, fontName="Report-Bold"),
        centered("National Capital Region", fontSize=8),
        centered("SCHOOLS DIVISION OFFICE OF MUNTINLUPA", fontSize=9, fontName="Report-Bold", leading=13),
        Spacer(1, 4 * mm),
        centered("MONTHLY INDIVIDUAL ACCOMPLISHMENT REPORT", fontSize=14, fontName="Report-Bold", leading=18, textColor=GREEN),
        Spacer(1, 4 * mm),
    ]
    label, value = styles["label"], styles["value"]
    period = "From: %s     To: %s" % (long_date(report["period_start"]), long_date(report["period_end"]))
    fields = Table(
        [
            [Paragraph("Name:", label), Paragraph(markup(report["owner_name"]), value), Paragraph("Division/Office:", label), Paragraph(markup(report["division_office"]), value)],
            [Paragraph("Position:", label), Paragraph(markup(report["position_name"]), value), Paragraph("Reporting Period:", label), Paragraph(markup(period), value)],
        ],
        colWidths=[26 * mm, CONTENT_WIDTH / 2 - 26 * mm, 36 * mm, CONTENT_WIDTH / 2 - 36 * mm],
    )
    fields.setStyle(TableStyle([("LINEBELOW", (1, 0), (1, -1), 0.5, BORDER), ("LINEBELOW", (3, 0), (3, -1), 0.5, BORDER), ("VALIGN", (0, 0), (-1, -1), "BOTTOM"), ("BOTTOMPADDING", (0, 0), (-1, -1), 3), ("TOPPADDING", (0, 0), (-1, -1), 4)]))
    return story + [fields, Spacer(1, 5 * mm)]


def row_cells(row, styles):
    body = styles["body"]
    venue_lines = [long_date(row["activity_date"])] if row["activity_date"] else ["—"]
    venue_cell = [Paragraph("<b>%s</b>" % markup(venue_lines[0]), body)] + [Paragraph(markup(venue["name"]), body) for venue in row["venues"]]
    output_cell = [Paragraph(markup(row["output_text"] or "—"), body)]
    if row["quantities"]:
        summary = "; ".join("%s: %s" % (item["label"], item["value"]) for item in row["quantities"])
        output_cell.append(Paragraph(markup(summary), styles["small"]))
    if row["mov_files"]:
        mov_cell = [Paragraph("• %s <font color='#555f5a'>(%s, %s)</font>" % (markup(item["original_name"]), FILE_KINDS[item["extension"]].label, file_size(item["size_bytes"])), body) for item in row["mov_files"]]
    else:
        mov_cell = [Paragraph("—", body)]
    return [[Paragraph(markup(row["activity_text"] or "—"), body)], venue_cell, output_cell, mov_cell]


def kr_table(category, rows, styles):
    title = "%s — %s" % (category["code"], category["title"])
    data = [[Paragraph(markup(title), styles["kr_title"]), "", "", ""], [Paragraph(markup(text), styles["column"]) for text in COLUMN_TITLES]]
    if rows:
        data.extend(row_cells(row, styles) for row in rows)
    else:
        data.append([Paragraph("No accomplishment recorded for this period.", styles["small"]), "", "", ""])
    table = Table(data, colWidths=COLUMN_WIDTHS, repeatRows=2)
    commands = [
        ("SPAN", (0, 0), (-1, 0)),
        ("BACKGROUND", (0, 0), (-1, 0), GREEN),
        ("BACKGROUND", (0, 1), (-1, 1), LIGHT_GREEN),
        ("GRID", (0, 1), (-1, -1), 0.5, BORDER),
        ("BOX", (0, 0), (-1, -1), 0.8, BORDER),
        ("VALIGN", (0, 0), (-1, -1), "TOP"),
        ("TOPPADDING", (0, 0), (-1, -1), 4),
        ("BOTTOMPADDING", (0, 0), (-1, -1), 4),
        ("LEFTPADDING", (0, 0), (-1, -1), 5),
        ("RIGHTPADDING", (0, 0), (-1, -1), 5),
    ]
    if not rows:
        commands.append(("SPAN", (0, 2), (-1, 2)))
    table.setStyle(TableStyle(commands))
    return table


def signature_cell(role, entry, styles):
    heading, fallback_position = ROLE_LABELS[role]
    image = Spacer(1, 16 * mm)
    if entry["signature_id"]:
        signature = workflow_repository.find_signature(entry["signature_id"])
        path = get_storage().read_path(signature["signature_key"])
        image = Image(str(path), width=40 * mm, height=16 * mm, kind="proportional")
    name = markup(entry["name"].upper()) if entry["name"] else "&nbsp;"
    stamp = "Electronically signed %s" % long_datetime(entry["signed_at"]) if entry["signed"] else "&nbsp;"
    return [
        Paragraph(heading, styles["sign_heading"]),
        image,
        HRFlowable(width="88%", thickness=0.7, color=colors.black, hAlign="LEFT", spaceBefore=1, spaceAfter=2),
        Paragraph("<b>%s</b>" % name, styles["sign_name"]),
        Paragraph("Name &amp; Signature", styles["small"]),
        Spacer(1, 2 * mm),
        Paragraph(markup(entry["position"] or fallback_position), styles["body"]),
        Paragraph(stamp, styles["small"]),
    ]


def signature_block(signatures, styles):
    cells = [signature_cell(role, signatures[role], styles) for role in ("prepared", "noted", "approved")]
    width = CONTENT_WIDTH / 3
    table = Table([cells], colWidths=[width] * 3)
    table.setStyle(TableStyle([("VALIGN", (0, 0), (-1, -1), "TOP"), ("LINEBELOW", (0, 0), (-1, 0), 0, colors.white), ("LEFTPADDING", (0, 0), (-1, -1), 6), ("RIGHTPADDING", (0, 0), (-1, -1), 18)]))
    return KeepTogether([Spacer(1, 8 * mm), table])


def build_styles():
    return {
        "label": style("label", fontName="Report-Bold", fontSize=9),
        "value": style("value", fontSize=9.5),
        "body": style("body"),
        "small": style("small", fontSize=7, leading=9, textColor=MUTED),
        "column": style("column", fontName="Report-Bold", fontSize=8),
        "kr_title": style("kr_title", fontName="Report-Bold", fontSize=9.5, leading=12, textColor=colors.white),
        "sign_heading": style("sign_heading", fontName="Report-Bold", fontSize=9, spaceAfter=2),
        "sign_name": style("sign_name", fontSize=9, borderWidth=0, spaceBefore=2),
    }


def render_report(document):
    register_fonts()
    styles = build_styles()
    report = document["report"]
    categories = [category for category in catalog_repository.list_table("kr_categories", "sort_order, created_at")]
    rows_by_category = {category["id"]: [row for row in document["rows"] if row["kr_category_id"] == category["id"]] for category in categories}
    story = header_block(document, styles)
    for category in categories:
        rows = rows_by_category[category["id"]]
        if category["is_active"] or rows:
            story.extend([kr_table(category, rows, styles), Spacer(1, 6 * mm)])
    story.append(signature_block(document["signatures"], styles))
    buffer = io.BytesIO()
    NumberedCanvas.footer_text = "Monthly Individual Accomplishment Report — %s — %s to %s" % (report["owner_name"], long_date(report["period_start"]), long_date(report["period_end"]))
    template = SimpleDocTemplate(
        buffer, pagesize=PAGE, leftMargin=MARGIN, rightMargin=MARGIN, topMargin=12 * mm, bottomMargin=16 * mm,
        title="Monthly Individual Accomplishment Report", author=report["owner_name"],
    )
    template.build(story, canvasmaker=NumberedCanvas)
    return buffer.getvalue()


def file_name(document):
    report = document["report"]
    owner = "".join(ch if ch.isalnum() else "-" for ch in report["owner_name"]).strip("-")
    return "MIR-%s-%s-to-%s.pdf" % (owner, report["period_start"], report["period_end"])
