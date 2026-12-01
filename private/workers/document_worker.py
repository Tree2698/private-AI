"""Trusted structured document writer. Model input is data, never executable code."""
import html
import json
import math
import re
import sys
from pathlib import Path


class ValidationError(ValueError):
    pass


def require(ok, message):
    if not ok:
        raise ValidationError(message)


def text(value, maximum=8000):
    require(isinstance(value, str) and len(value) <= maximum, "文字类型无效或超过长度限制。")
    require(not re.search(r"[\x00-\x08\x0b\x0c\x0e-\x1f]", value), "文字含不允许的控制字符。")
    return value


def keys(value, allowed, required=()):
    require(isinstance(value, dict), "文档结构需要 JSON 对象。")
    require(not (value.keys() - set(allowed)) and set(required) <= value.keys(), "文档结构含未知字段或缺少必填字段。")


def cell(value):
    if isinstance(value, str):
        return text(value, 2000)
    require(value is None or isinstance(value, (bool, int, float)), "单元格只能是文字、数字、布尔值或 null。")
    if isinstance(value, (int, float)):
        require(math.isfinite(value) and abs(value) < 1e100, "单元格数值超出范围。")
    return value


def rows(value, max_rows=200, max_cols=20):
    require(isinstance(value, list) and 0 < len(value) <= max_rows, "表格行数为空或超过限制。")
    result = []
    for row in value:
        require(isinstance(row, list) and 0 < len(row) <= max_cols, "表格列数为空或超过限制。")
        result.append([cell(v) for v in row])
    return result


def validate(spec, fmt):
    keys(spec, ["filename", "title", "sections", "table", "sheets", "slides"], ["filename"])
    title = text(spec.get("title", ""), 200)
    if fmt in ("docx", "pdf"):
        require(not (spec.keys() & {"slides", "sheets"}), "文档/PDF 应使用 sections 和 table。")
        sections = spec.get("sections", [])
        require(isinstance(sections, list) and len(sections) <= 60, "文档最多 60 个分节。")
        for section in sections:
            keys(section, ["heading", "text"], ["heading", "text"])
            text(section["heading"], 200)
            text(section["text"], 15000)
            for paragraph in section["text"].splitlines():
                text(paragraph, 1500)
        table = spec.get("table")
        if table is not None:
            keys(table, ["headers", "rows"], ["headers", "rows"])
            require(isinstance(table["headers"], list) and 0 < len(table["headers"]) <= 20, "表格需要 1–20 个表头。")
            for header in table["headers"]:
                text(header, 200)
            table["rows"] = rows(table["rows"])
            require(all(len(row) == len(table["headers"]) for row in table["rows"]), "表格每行列数需要与表头一致。")
        require(bool(title or sections or table), "文档内容不能为空。")
    elif fmt == "xlsx":
        require(not (spec.keys() & {"sections", "table", "slides"}), "XLSX 应使用 sheets。")
        sheets = spec.get("sheets")
        require(isinstance(sheets, list) and 0 < len(sheets) <= 8, "XLSX 需要 1–8 个工作表。")
        names, total = set(), 0
        for sheet in sheets:
            keys(sheet, ["name", "rows"], ["name", "rows"])
            name = text(sheet["name"], 31)
            require(bool(name.strip()) and not re.search(r"[\\/*?:\[\]]", name) and not name.startswith("'") and not name.endswith("'"), "工作表名称无效。")
            require(name.casefold() not in names, "工作表名称不能重复。")
            names.add(name.casefold())
            sheet["rows"] = rows(sheet["rows"], 2000, 30)
            total += sum(len(row) for row in sheet["rows"])
        require(total <= 20000, "XLSX 总计最多 20000 个单元格。")
    elif fmt == "pptx":
        require(not (spec.keys() & {"sections", "table", "sheets"}), "PPTX 应使用 slides。")
        slides = spec.get("slides")
        require(isinstance(slides, list) and 0 < len(slides) <= 30, "PPTX 需要 1–30 张幻灯片。")
        for slide in slides:
            keys(slide, ["title", "bullets"], ["title", "bullets"])
            text(slide["title"], 100)
            require(isinstance(slide["bullets"], list) and len(slide["bullets"]) <= 8, "每张幻灯片最多 8 个要点。")
            for bullet in slide["bullets"]:
                text(bullet, 220)
            require(sum(len(b) for b in slide["bullets"]) <= 800, "单张幻灯片文字过多，请拆分。")
    else:
        raise ValidationError("不支持的文档格式。")
    return title


def write_docx(spec, output, title):
    from docx import Document
    from docx.oxml import OxmlElement
    from docx.oxml.ns import qn
    from docx.shared import Pt, RGBColor
    doc = Document()
    for name in ("Normal", "Title", "Heading 1", "Heading 2"):
        style = doc.styles[name]
        style.font.name = "Microsoft YaHei"
        style.font.color.rgb = RGBColor(25, 25, 25)
        style.element.get_or_add_rPr().rFonts.set(qn("w:eastAsia"), "Microsoft YaHei")
    doc.styles["Normal"].font.size = Pt(10.5)
    if title:
        doc.add_heading(title, 0)
    for section in spec.get("sections", []):
        if section["heading"]:
            doc.add_heading(section["heading"], 1)
        for paragraph in section["text"].splitlines():
            doc.add_paragraph(paragraph)
    if spec.get("table"):
        data = spec["table"]
        table = doc.add_table(rows=1, cols=len(data["headers"]))
        table.style = "Table Grid"
        for i, value in enumerate(data["headers"]):
            table.rows[0].cells[i].text = value
            shade = OxmlElement("w:shd")
            shade.set(qn("w:fill"), "EEEEEE")
            table.rows[0].cells[i]._tc.get_or_add_tcPr().append(shade)
        for row in data["rows"]:
            for target, value in zip(table.add_row().cells, row):
                target.text = "" if value is None else str(value)
    doc.save(output)


def write_xlsx(spec, output, _title):
    from openpyxl import Workbook
    from openpyxl.styles import Alignment, Font, PatternFill
    from openpyxl.utils import get_column_letter
    book = Workbook()
    book.remove(book.active)
    for sheet in spec["sheets"]:
        ws = book.create_sheet(sheet["name"])
        widths = {}
        for row_index, row in enumerate(sheet["rows"], 1):
            for col_index, value in enumerate(row, 1):
                target = ws.cell(row_index, col_index, value)
                if isinstance(value, str):
                    target.data_type = "s"  # never infer formulas, DDE or external links
                target.font = Font(name="Microsoft YaHei", size=11, color="222222", bold=row_index == 1)
                target.alignment = Alignment(vertical="top", wrap_text=True)
                if row_index == 1:
                    target.fill = PatternFill("solid", fgColor="EEEEEE")
                if isinstance(value, (int, float)) and not isinstance(value, bool):
                    target.number_format = '#,##0.00;[Red](#,##0.00);–'
                widths[col_index] = max(widths.get(col_index, 10), min(48, len(str(value or "")) * 1.5 + 2))
        for col_index, width in widths.items():
            ws.column_dimensions[get_column_letter(col_index)].width = width
        ws.auto_filter.ref = ws.dimensions
    book.save(output)


def write_pptx(spec, output, _title):
    from pptx import Presentation
    from pptx.dml.color import RGBColor
    from pptx.util import Inches, Pt
    presentation = Presentation()
    presentation.slide_width = Inches(13.333)
    presentation.slide_height = Inches(7.5)
    for index, data in enumerate(spec["slides"], 1):
        slide = presentation.slides.add_slide(presentation.slide_layouts[6])
        slide.background.fill.solid()
        slide.background.fill.fore_color.rgb = RGBColor(255, 255, 255)
        title = slide.shapes.add_textbox(Inches(.7), Inches(.6), Inches(11.9), Inches(1.0)).text_frame
        title.word_wrap = True
        p = title.paragraphs[0]
        p.text = data["title"]
        p.font.name, p.font.size, p.font.bold = "Microsoft YaHei", Pt(30), True
        p.font.color.rgb = RGBColor(20, 20, 20)
        frame = slide.shapes.add_textbox(Inches(.8), Inches(1.85), Inches(11.7), Inches(4.8)).text_frame
        frame.word_wrap = True
        chars = sum(len(b) for b in data["bullets"])
        for i, bullet in enumerate(data["bullets"]):
            p = frame.paragraphs[0] if i == 0 else frame.add_paragraph()
            p.text = "•  " + bullet
            p.font.name = "Microsoft YaHei"
            p.font.size = Pt(18 if chars > 450 else 22)
            p.font.color.rgb = RGBColor(45, 45, 45)
            p.space_after = Pt(8)
        footer = slide.shapes.add_textbox(Inches(12), Inches(7), Inches(.6), Inches(.3)).text_frame
        footer.paragraphs[0].text = str(index)
        footer.paragraphs[0].font.size = Pt(10)
        footer.paragraphs[0].font.color.rgb = RGBColor(110, 110, 110)
    presentation.save(output)


def write_pdf(spec, output, title):
    from reportlab.lib import colors
    from reportlab.lib.enums import TA_LEFT
    from reportlab.lib.pagesizes import A4, landscape
    from reportlab.lib.styles import ParagraphStyle
    from reportlab.pdfbase import pdfmetrics
    from reportlab.pdfbase.cidfonts import UnicodeCIDFont
    from reportlab.platypus import SimpleDocTemplate, Paragraph, Spacer, Table, TableStyle
    pdfmetrics.registerFont(UnicodeCIDFont("STSong-Light"))
    body = ParagraphStyle("body", fontName="STSong-Light", fontSize=10.5, leading=17, spaceAfter=7, wordWrap="CJK", alignment=TA_LEFT)
    heading = ParagraphStyle("heading", parent=body, fontSize=15, leading=21, spaceBefore=14, spaceAfter=9)
    title_style = ParagraphStyle("title", parent=body, fontSize=23, leading=30, spaceAfter=20)
    def para(value, style=body):
        return Paragraph(html.escape(str(value)).replace("\n", "<br/>"), style)
    content = []
    if title:
        content.append(para(title, title_style))
    for section in spec.get("sections", []):
        if section["heading"]:
            content.append(para(section["heading"], heading))
        for paragraph in section["text"].splitlines():
            content.append(para(paragraph) if paragraph else Spacer(1, 8))
    page = landscape(A4) if len(spec.get("table", {}).get("headers", [])) > 6 else A4
    if spec.get("table"):
        data = spec["table"]
        matrix = [[para(v) for v in data["headers"]]]
        matrix.extend([[para("" if v is None else v) for v in row] for row in data["rows"]])
        table = Table(matrix, colWidths=[(page[0]-88)/len(data["headers"])]*len(data["headers"]), repeatRows=1, hAlign="LEFT")
        table.setStyle(TableStyle([("BACKGROUND",(0,0),(-1,0),colors.HexColor("#eeeeee")),("GRID",(0,0),(-1,-1),.4,colors.HexColor("#bbbbbb")),("VALIGN",(0,0),(-1,-1),"TOP"),("LEFTPADDING",(0,0),(-1,-1),6),("RIGHTPADDING",(0,0),(-1,-1),6),("TOPPADDING",(0,0),(-1,-1),6),("BOTTOMPADDING",(0,0),(-1,-1),6)]))
        content.append(table)
    SimpleDocTemplate(str(output),pagesize=page,rightMargin=44,leftMargin=44,topMargin=42,bottomMargin=42,title=title,author="").build(content)


def main():
    raw = sys.stdin.buffer.read(270337)
    require(len(raw) <= 270336, "文档请求过大。")
    request = json.loads(raw)
    keys(request, ["format", "spec", "output"], ["format", "spec", "output"])
    fmt = request["format"]
    require(fmt in ("docx", "xlsx", "pptx", "pdf"), "不支持的文档格式。")
    output = Path(request["output"])
    storage = Path(__file__).resolve().parent.parent / "storage"
    resolved = output.resolve()
    current = resolved.parent.name == "artifacts" and resolved.parent.parent.parent == (storage / "conversations").resolve() and re.fullmatch(r"[a-f0-9]{32}", resolved.parent.parent.name) is not None
    legacy = resolved.parent.parent == (storage / "artifacts").resolve() and re.fullmatch(r"[a-f0-9]{32}", resolved.parent.name) is not None
    pending = resolved.parent == (storage / "pending-artifacts").resolve()
    require(current or legacy or pending, "输出目录无效。")
    require(re.fullmatch(r"[a-f0-9]{32}\." + fmt, resolved.name) is not None and not output.exists(), "输出文件无效或已存在。")
    title = validate(request["spec"], fmt)
    {"docx":write_docx,"xlsx":write_xlsx,"pptx":write_pptx,"pdf":write_pdf}[fmt](request["spec"], output, title)
    print(json.dumps({"ok":True}))


if __name__ == "__main__":
    try:
        main()
    except ValidationError as exc:
        print(json.dumps({"ok":False,"validation_error":str(exc)}, ensure_ascii=False))
        sys.exit(2)
    except Exception:
        import traceback
        traceback.print_exc(file=sys.stderr)
        print(json.dumps({"ok":False}))
        sys.exit(1)
