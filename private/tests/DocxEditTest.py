from io import BytesIO
from pathlib import Path
import hashlib
import json
import subprocess
import zipfile

from docx import Document
from docx.shared import Inches, Pt
from PIL import Image

project = Path(__file__).resolve().parents[1]
storage = project / "storage"
chat = "a" * 32
upload_dir = storage / "conversations" / chat / "uploads"
upload_dir.mkdir(parents=True, exist_ok=True)
source = upload_dir / ("b" * 32 + ".docx")
output = storage / "pending-artifacts" / ("c" * 32 + ".docx")
image = BytesIO()
Image.new("RGB", (64, 48), (20, 90, 180)).save(image, "PNG")
image.seek(0)
document = Document()
p = document.add_paragraph()
p.add_run("需要").bold = True
p.add_run("填写")
p.add_run("：原文").italic = True
p.add_run().add_picture(image, width=Inches(1.0))
p.add_run("图片之后")
document.add_paragraph("图片说明")
document.add_paragraph("内容引用")
table = document.add_table(rows=2, cols=2)
table.cell(0, 0).text = "项目"
table.cell(0, 1).text = "内容"
table.cell(1, 0).text = "答案"
header = document.sections[0].header.paragraphs[0]
header.text = "页眉保留"
document.styles["Normal"].font.size = Pt(11)
document.save(source)
original = source.read_bytes()
worker = project / "workers" / "docx_editor.py"

def run(operations):
    return subprocess.run(
        ["python", "-X", "utf8", str(worker)],
        input=json.dumps({"source": str(source), "output": str(output), "operations": operations}, ensure_ascii=False),
        text=True, encoding="utf-8", capture_output=True, timeout=30,
    )

try:
    result = run([
        {"action": "replace", "find": "需要填写", "text": "已完成"},
        {"action": "after", "find": "图片说明", "text": "（补充信息）\n第二行"},
        {"action": "fill_cell", "table": 1, "row": 2, "column": 2, "text": "表格答案"},
        {"action": "append", "text": "结尾新段落"},
    ])
    assert result.returncode == 0, result.stdout + result.stderr
    assert source.read_bytes() == original, "Original upload must never be changed"
    edited = Document(output)
    assert edited.paragraphs[0].text == "已完成：原文图片之后"
    assert edited.paragraphs[0].runs[0].bold is True
    assert len(edited.inline_shapes) == 1, "Drawing must remain in the edited document"
    assert "图片说明（补充信息）\n第二行" in [p.text for p in edited.paragraphs]
    assert edited.tables[0].cell(1, 1).text == "表格答案"
    assert edited.paragraphs[-1].text == "结尾新段落"
    assert edited.sections[0].header.paragraphs[0].text == "页眉保留"
    with zipfile.ZipFile(BytesIO(original)) as before, zipfile.ZipFile(output) as after:
        assert set(before.namelist()) == set(after.namelist())
        assert any(n.startswith("word/media/") for n in before.namelist())
        for name in before.namelist():
            if name != "word/document.xml":
                assert hashlib.sha256(before.read(name)).digest() == hashlib.sha256(after.read(name)).digest(), name
    output.unlink()
    ambiguous = run([{"action": "replace", "find": "容", "text": "X"}])
    assert ambiguous.returncode != 0 and not output.exists(), "A missing or ambiguous match must not create an output"
    selected = run([{"action": "replace", "find": "容", "text": "X", "occurrence": 2}])
    assert selected.returncode == 0, selected.stdout + selected.stderr
    assert Document(output).tables[0].cell(0, 1).text == "内X", "An explicit occurrence can select one repeated placeholder"
    output.unlink()
    bad_cell = run([{"action": "fill_cell", "table": 1, "row": 1, "column": 1, "text": "覆盖"}])
    assert bad_cell.returncode != 0 and not output.exists(), "A nonempty table cell must not be overwritten"
    across_image = run([{"action": "replace", "find": "原文图片之后", "text": "不应执行"}])
    assert across_image.returncode != 0 and not output.exists(), "A match must not cross an embedded drawing"
    assert source.read_bytes() == original, "Failed edits must leave the original file untouched"
    with zipfile.ZipFile(source, "a") as unsafe:
        unsafe.writestr("../unsafe.txt", "fixture")
    malicious = source.read_bytes()
    rejected = run([{"action": "append", "text": "新内容"}])
    assert rejected.returncode != 0 and not output.exists() and source.read_bytes() == malicious, "Unsafe package members must be rejected without modifying the input"
    source.write_bytes(original)
    with zipfile.ZipFile(source, "a") as signed:
        signed.writestr("_xmlsignatures/signature1.xml", "fixture")
    rejected = run([{"action": "append", "text": "新内容"}])
    assert rejected.returncode != 0 and not output.exists(), "Signed documents must not be silently invalidated"
    print("PASS original Word images, other package parts, styles, text edits and safe failures")
finally:
    output.unlink(missing_ok=True)
    source.unlink(missing_ok=True)
    upload_dir.rmdir()
    upload_dir.parent.rmdir()
