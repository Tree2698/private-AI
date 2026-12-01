"""Real OOXML regression: locate late text, text boxes and merged/nested tables."""
import hashlib
import json
import os
import shutil
import subprocess
import sys
import uuid
import zipfile
from io import BytesIO
from pathlib import Path

from docx import Document
from docx.oxml import OxmlElement
from PIL import Image
from lxml import etree

project = Path(__file__).resolve().parents[1]
chat = uuid.uuid4().hex
folder = project / 'storage' / 'conversations' / chat / 'uploads'
folder.mkdir(parents=True)
source = folder / (uuid.uuid4().hex + '.docx')
output = project / 'storage' / 'pending-artifacts' / (uuid.uuid4().hex + '.docx')
output.parent.mkdir(exist_ok=True)
document = Document()
p = document.add_paragraph()
p.add_run('重复占位').bold = True
document.add_paragraph('重复占位')
for n in range(700):
    document.add_paragraph(f'长文第{n}段。' + '保持所有原始内容和样式。' * 5)
document.add_paragraph('正文末尾唯一定位：待处理')
image = BytesIO()
Image.new('RGB', (20, 20), 'white').save(image, 'PNG')
image.seek(0)
document.add_picture(image)
header = document.sections[0].header.paragraphs[0]
header.text = '页眉唯一定位：待处理'
box = OxmlElement('w:txbxContent')
bp = OxmlElement('w:p')
br = OxmlElement('w:r')
bt = OxmlElement('w:t')
bt.text = '文本框唯一定位：待处理'
br.append(bt); bp.append(br); box.append(bp)
v = 'urn:schemas-microsoft-com:vml'
shape = etree.Element('{'+v+'}shape', nsmap={'v': v})
shape.set('id', 'FixtureTextBox')
shape.set('style', 'width:240pt;height:35pt')
textbox = etree.SubElement(shape, '{'+v+'}textbox')
textbox.append(box)
pict = OxmlElement('w:pict'); pict.append(shape)
document.add_paragraph().add_run()._r.append(pict)
table = document.add_table(rows=4, cols=3)
table.cell(0, 0).text = '标题'
table.cell(0, 1).merge(table.cell(0, 2))
table.cell(1, 0).merge(table.cell(2, 0))
table.cell(1, 1).text = '嵌套容器'
inner = table.cell(1, 1).add_table(rows=1, cols=2)
inner.cell(0, 0).text = '内部'
document.save(source)
original = source.read_bytes()

def run(**kwargs):
    request = {'source': str(source), **kwargs}
    result = subprocess.run([sys.executable, '-I', '-X', 'utf8', str(project / 'workers/docx_editor.py')],
        input=json.dumps(request, ensure_ascii=False), capture_output=True, text=True, encoding='utf-8', timeout=40)
    parsed = json.loads(result.stdout)
    assert result.returncode == 0 and parsed.get('ok'), parsed
    return parsed

try:
    tail = run(mode='inspect', query='正文末尾唯一定位', offset=0, limit=30)
    assert len(tail['paragraphs']) == 1, tail
    selected = tail['paragraphs'][0]
    assert selected['paragraph'] > 700 and selected['part'] == 'word/document.xml'
    page = run(mode='inspect', offset=0, limit=2)
    assert len(page['paragraphs']) == 2 and page['next_offset'] == 2
    second = run(mode='inspect', offset=page['next_offset'], limit=2)
    assert page['paragraphs'][-1]['paragraph'] < second['paragraphs'][0]['paragraph']
    merged = run(mode='inspect', query='', offset=700, limit=60)
    cells = [p for p in merged['paragraphs'] if p.get('table') == 1]
    assert any(p.get('column') == 2 and p.get('colspan') == 2 for p in cells), cells
    assert any(p.get('merged_into', {}).get('row') == 2 for p in cells), cells
    run(output=str(output), operations=[
        {'action': 'replace', 'find': '重复占位', 'text': '仅第二段改变', 'part': 'word/document.xml', 'paragraph': 2},
        {'action': 'replace', 'find': '待处理', 'text': '完成', 'part': selected['part'], 'paragraph': selected['paragraph']},
        {'action': 'replace', 'find': '页眉唯一定位：待处理', 'text': '页眉唯一定位：完成'},
        {'action': 'replace', 'find': '文本框唯一定位：待处理', 'text': '文本框唯一定位：完成'},
        {'action': 'fill_cell', 'table': 1, 'row': 1, 'column': 3, 'text': '横向合并答案'},
        {'action': 'fill_cell', 'table': 1, 'row': 3, 'column': 1, 'text': '纵向合并答案'},
        {'action': 'fill_cell', 'table': 1, 'row': 4, 'column': 3, 'text': '末列答案'},
        {'action': 'fill_cell', 'table': 2, 'row': 1, 'column': 2, 'text': '嵌套答案'},
    ])
    edited = Document(output)
    assert edited.paragraphs[0].text == '重复占位' and edited.paragraphs[0].runs[0].bold
    assert edited.paragraphs[1].text == '仅第二段改变'
    assert edited.tables[0].cell(0, 1).text == '横向合并答案'
    assert edited.tables[0].cell(1, 0).text == '纵向合并答案'
    assert edited.tables[0].cell(3, 2).text == '末列答案'
    assert edited.tables[0].cell(1, 1).tables[0].cell(0, 1).text == '嵌套答案'
    with zipfile.ZipFile(source) as before, zipfile.ZipFile(output) as after:
        for name in before.namelist():
            if name not in ('word/document.xml', 'word/header1.xml'):
                assert hashlib.sha256(before.read(name)).digest() == hashlib.sha256(after.read(name)).digest(), name
        assert '文本框唯一定位：完成' in after.read('word/document.xml').decode()
    assert source.read_bytes() == original
    if os.environ.get('PRIVATE_AI_DOCX_QA_DIR'):
        qa = Path(os.environ['PRIVATE_AI_DOCX_QA_DIR'])
        qa.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(source, qa / 'complex-original.docx')
        shutil.copyfile(output, qa / 'complex-edited.docx')
    print('PASS complex Word: full document search, pagination, scoped edits, text box, header, merged and nested tables, preserved package')
finally:
    output.unlink(missing_ok=True)
    source.unlink(missing_ok=True)
    folder.rmdir()
    folder.parent.rmdir()
