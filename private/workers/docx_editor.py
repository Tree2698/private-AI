"""Bounded DOCX edits: keep the original package and modify only selected text."""
import json
import re
import sys
import zipfile
from copy import deepcopy
from pathlib import Path, PurePosixPath

from lxml import etree

W = "{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"
XML_SPACE = "{http://www.w3.org/XML/1998/namespace}space"
HEX = r"[a-f0-9]{32}"
MAX_XML = 4 * 1024 * 1024
MAX_EXPANDED = 64 * 1024 * 1024


class ValidationError(ValueError):
    pass


def require(condition, message):
    if not condition:
        raise ValidationError(message)


def value(value, maximum, allow_empty=True):
    require(isinstance(value, str) and len(value) <= maximum, "文字类型无效或内容过长。")
    require(allow_empty or bool(value), "定位文字不能为空。")
    require(not re.search(r"[\x00-\x08\x0b\x0c\x0e-\x1f\ufffe\uffff]", value), "文字包含不支持的控制字符。")
    return value.replace("\r\n", "\n").replace("\r", "\n")


def checked_paths(source, output=None):
    root = (Path(__file__).resolve().parent.parent / "storage").resolve()
    original = Path(source)
    target = Path(output) if output is not None else None
    require(not original.is_symlink() and (target is None or not target.is_symlink()), "文档路径不可用。")
    try:
        src = original.resolve(strict=True)
        rel = src.relative_to(root).as_posix()
        dest = target.resolve() if target is not None else None
    except (OSError, ValueError):
        raise ValidationError("文档路径不属于当前工作区。")
    allowed = (
        rf"conversations/{HEX}/(?:uploads|artifacts)/{HEX}\.docx",
        rf"uploads/{HEX}\.docx",
        rf"artifacts/{HEX}/{HEX}\.docx",
    )
    require(any(re.fullmatch(pattern, rel) for pattern in allowed), "源文件不是有效的会话 Word 文件。")
    if dest is None:
        return src, None
    require(dest.parent == (root / "pending-artifacts").resolve()
            and re.fullmatch(HEX + r"\.docx", dest.name) is not None
            and not dest.exists(), "输出文件路径不可用。")
    return src, dest


def validate_operations(operations):
    require(isinstance(operations, list) and 1 <= len(operations) <= 40, "每次需提供 1 至 40 项编辑。")
    for op in operations:
        require(isinstance(op, dict), "编辑格式无效。")
        action = op.get("action")
        if action in ("replace", "before", "after"):
            require({"action", "find", "text"} <= set(op) <= {"action", "find", "text", "occurrence", "part", "paragraph"}, "文字编辑参数无效。")
            op["find"] = value(op["find"], 2000, False)
            require("\n" not in op["find"], "定位文字须在同一段落内。")
            op["text"] = value(op["text"], 20000)
            if "occurrence" in op:
                require(type(op["occurrence"]) is int and 1 <= op["occurrence"] <= 5000, "重复位置须使用从 1 开始的编号。")
        elif action == "append":
            require(set(op) == {"action", "text"}, "追加参数无效。")
            op["text"] = value(op["text"], 20000, False)
        elif action == "fill_cell":
            require({"action", "table", "row", "column", "text"} <= set(op) <= {"action", "table", "row", "column", "text", "part"}, "表格编辑参数无效。")
            for key in ("table", "row", "column"):
                require(type(op[key]) is int and 1 <= op[key] <= 2000, "表格、行和列须使用从 1 开始的编号。")
            op["text"] = value(op["text"], 20000, False)
        else:
            raise ValidationError("不支持此 Word 编辑方式。")
        if "part" in op:
            require(isinstance(op["part"], str) and re.fullmatch(r"word/(?:document|header[0-9]+|footer[0-9]+|footnotes|endnotes)\.xml", op["part"]), "Word 部件名称无效。")
        if "paragraph" in op:
            require("part" in op and type(op["paragraph"]) is int and 1 <= op["paragraph"] <= 200000, "段落定位需同时指定 part 和从 1 开始的 paragraph。")


def xml_root(raw):
    require(len(raw) <= MAX_XML, "Word 内部 XML 超过限制。")
    require(not re.search(br"<!\s*(?:DOCTYPE|ENTITY)\b", raw.replace(b"\x00", b""), re.I), "Word XML 不允许 DTD 或实体声明。")
    parser = etree.XMLParser(resolve_entities=False, no_network=True, load_dtd=False, huge_tree=False, recover=False, remove_blank_text=False)
    try:
        return etree.fromstring(raw, parser)
    except (etree.XMLSyntaxError, ValueError):
        raise ValidationError("Word 内部 XML 无法解析。")


def segments(paragraph):
    barriers = {W + name for name in ("p", "drawing", "pict", "object", "tab", "br", "cr", "fldChar", "instrText")}
    group = []

    def walk(element):
        if element is not paragraph and element.tag in barriers:
            yield None
            return
        if element.tag == W + "t":
            yield element
            return
        for child in element:
            yield from walk(child)

    for item in walk(paragraph):
        if item is None:
            if group:
                yield group
                group = []
        else:
            group.append(item)
    if group:
        yield group


def locate(roots, needle, occurrence=None, part=None, paragraph_index=None):
    matches = []
    for name, root in roots.items():
        if part is not None and name != part:
            continue
        for index, paragraph in enumerate(root.iter(W + "p"), 1):
            if paragraph_index is not None and paragraph_index != index:
                continue
            for group in segments(paragraph):
                text = "".join(node.text or "" for node in group)
                start = 0
                while True:
                    index = text.find(needle, start)
                    if index < 0:
                        break
                    matches.append((name, group, index, index + len(needle)))
                    if occurrence is not None and len(matches) == occurrence:
                        return matches[-1]
                    if occurrence is None and len(matches) > 1:
                        raise ValidationError("定位文字出现多次，请提供更具体的上下文。")
                    start = index + 1
    require(occurrence is None and len(matches) == 1, "未找到指定位置，或文字跨越了图片、换行或不同段落。")
    return matches[0]


def set_node_text(node, text):
    lines = text.split("\n")
    node.text = lines[0]
    node.set(XML_SPACE, "preserve")
    if len(lines) == 1:
        return
    parent = node.getparent()
    index = parent.index(node) + 1
    for line in lines[1:]:
        parent.insert(index, etree.Element(W + "br"))
        index += 1
        new = etree.Element(W + "t")
        new.set(XML_SPACE, "preserve")
        new.text = line
        parent.insert(index, new)
        index += 1


def edit_text(group, start, end, replacement, prefer_previous=False):
    offsets = []
    cursor = 0
    for node in group:
        length = len(node.text or "")
        offsets.append((cursor, cursor + length))
        cursor += length
    if start == end:
        if prefer_previous:
            target = next((i for i, (a, b) in enumerate(offsets) if a < start <= b), len(group) - 1)
        else:
            target = next((i for i, (a, b) in enumerate(offsets) if a <= start < b), len(group) - 1)
        local = start - offsets[target][0]
        current = group[target].text or ""
        set_node_text(group[target], current[:local] + replacement + current[local:])
        return
    inserted = False
    for node, (a, b) in zip(group, offsets):
        if b <= start or a >= end:
            continue
        current = node.text or ""
        left = max(0, start - a)
        right = min(len(current), end - a)
        set_node_text(node, current[:left] + (replacement if not inserted else "") + current[right:])
        inserted = True
    require(inserted, "文字定位失败。")


def add_text(parent, text):
    template = parent.find('.//' + W + 'rPr')
    run = etree.SubElement(parent, W + "r")
    if template is not None:
        run.append(deepcopy(template))
    node = etree.SubElement(run, W + "t")
    set_node_text(node, text)


def row_cells(row):
    """Return physical cells with logical Word grid columns, including gridBefore."""
    before = row.find(W + 'trPr/' + W + 'gridBefore')
    column = int(before.get(W + 'val', '0')) + 1 if before is not None else 1
    for cell in row.findall(W + 'tc'):
        span = cell.find(W + 'tcPr/' + W + 'gridSpan')
        width = int(span.get(W + 'val', '1')) if span is not None else 1
        require(1 <= width <= 2000, '表格合并结构无效。')
        yield cell, column, width
        column += width


def cell_anchor(table, row_number, column):
    rows = table.findall(W + 'tr')
    require(1 <= row_number <= len(rows), '找不到指定表格行。')
    match = next(((cell, col, span) for cell, col, span in row_cells(rows[row_number - 1]) if col <= column < col + span), None)
    require(match is not None, '找不到指定表格列。')
    cell, col, span = match
    merge = cell.find(W + 'tcPr/' + W + 'vMerge')
    if merge is not None and merge.get(W + 'val', 'continue') != 'restart':
        for previous in range(row_number - 1, 0, -1):
            anchor = next(((c, start, width) for c, start, width in row_cells(rows[previous - 1]) if start == col and width == span), None)
            require(anchor is not None, '纵向合并单元格结构无效。')
            vm = anchor[0].find(W + 'tcPr/' + W + 'vMerge')
            require(vm is not None, '纵向合并单元格缺少起点。')
            if vm.get(W + 'val', 'continue') == 'restart':
                return anchor[0], previous, col
        raise ValidationError('纵向合并单元格缺少起点。')
    return cell, row_number, col


def edit_cell(root, op):
    tables = list(root.iter(W + "tbl"))
    require(op["table"] <= len(tables), "找不到指定表格。")
    cell, _, _ = cell_anchor(tables[op['table'] - 1], op['row'], op['column'])
    require(not any((node.text or "").strip() for node in cell.iter(W + "t")), "目标单元格已有文字，请使用文字定位编辑。")
    paragraphs = cell.findall(W + "p")
    p = paragraphs[-1] if paragraphs else etree.SubElement(cell, W + "p")
    add_text(p, op["text"])


def apply(roots, operations):
    dirty = set()
    for op in operations:
        action = op["action"]
        if action in ("replace", "before", "after"):
            name, group, start, end = locate(roots, op["find"], op.get("occurrence"), op.get('part'), op.get('paragraph'))
            if action == "before":
                end = start
            elif action == "after":
                start = end
            edit_text(group, start, end, op["text"], action == "after")
            dirty.add(name)
        elif action == "fill_cell":
            name = op.get('part', 'word/document.xml')
            require(name in roots, '找不到指定 Word 部件。')
            edit_cell(roots[name], op)
            dirty.add(name)
        else:
            body = roots["word/document.xml"].find(W + "body")
            require(body is not None, "Word 正文不可用。")
            paragraph = etree.Element(W + "p")
            add_text(paragraph, op["text"])
            section = body.find(W + "sectPr")
            body.insert(body.index(section) if section is not None else len(body), paragraph)
            dirty.add("word/document.xml")
    return dirty


def inspect_document(roots, request):
    offset, limit = request.get('offset', 0), request.get('limit', 30)
    query, part = request.get('query', ''), request.get('part')
    require(type(offset) is int and 0 <= offset <= 200000 and type(limit) is int and 1 <= limit <= 60, '文档分页范围无效。')
    query = value(query, 200)
    require(part is None or part in roots, '找不到指定 Word 部件。')
    records, parts = [], []
    for name, root in roots.items():
        paragraphs = list(root.iter(W + 'p'))
        tables = list(root.iter(W + 'tbl'))
        parts.append({'part': name, 'paragraphs': len(paragraphs), 'tables': len(tables)})
        if part is not None and name != part:
            continue
        # Cache cell locations once; nested tables use their own one-based index.
        locations = {}
        for table_index, table in enumerate(tables, 1):
            for row_index, row in enumerate(table.findall(W + 'tr'), 1):
                for cell, column, span in row_cells(row):
                    location = {'table': table_index, 'row': row_index, 'column': column, 'colspan': span}
                    merge = cell.find(W + 'tcPr/' + W + 'vMerge')
                    if merge is not None and merge.get(W + 'val', 'continue') != 'restart':
                        _, anchor_row, anchor_col = cell_anchor(table, row_index, column)
                        location['merged_into'] = {'row': anchor_row, 'column': anchor_col}
                    locations[cell] = location
        for index, paragraph in enumerate(paragraphs, 1):
            text = '\n'.join(''.join(node.text or '' for node in group) for group in segments(paragraph))
            if query and query.casefold() not in text.casefold():
                continue
            record = {'part': name, 'paragraph': index, 'text': text[:2000], 'text_chars': len(text)}
            if len(text) > 2000:
                record['truncated'] = True
                if query:
                    pos = text.casefold().find(query.casefold())
                    record['match_context'] = text[max(0, pos - 100):pos + len(query) + 100]
            cell = next((a for a in paragraph.iterancestors() if a.tag == W + 'tc'), None)
            if cell in locations:
                record.update(locations[cell])
            records.append(record)
    page, used = [], 0
    for record in records[offset:offset + limit]:
        size = len(json.dumps(record, ensure_ascii=False).encode('utf-8'))
        if page and used + size > 24000:
            break
        page.append(record)
        used += size
    next_offset = offset + len(page)
    return {'ok': True, 'parts': parts, 'paragraphs': page, 'total_matches': len(records),
            'next_offset': next_offset if next_offset < len(records) else None,
            'note': 'paragraph 是所选 part 内所有段落的编号，含表格和文本框；table 含嵌套表格，列号按逻辑网格计数。编辑按每次操作后的现有结构定位。'}


def main():
    raw = sys.stdin.buffer.read(270337)
    require(len(raw) <= 270336, "编辑请求过大。")
    request = json.loads(raw)
    require(isinstance(request, dict), '文档请求格式无效。')
    inspecting = request.get('mode') == 'inspect'
    if inspecting:
        require({'source', 'mode'} <= set(request) <= {'source', 'mode', 'offset', 'limit', 'query', 'part'}, '文档读取参数无效。')
    else:
        require(set(request) == {"source", "output", "operations"}, "编辑请求格式无效。")
        validate_operations(request['operations'])
    source, output = checked_paths(request['source'], request.get('output'))
    try:
        with zipfile.ZipFile(source) as archive:
            infos = archive.infolist()
            require(len(infos) <= 2048 and sum(info.file_size for info in infos) <= MAX_EXPANDED, "Word 解压后超过限制。")
            names = [info.filename for info in infos]
            require(len(names) == len(set(names)) and "word/document.xml" in names, "Word 内部结构无效。")
            require(inspecting or not any(name.startswith("_xmlsignatures/") for name in names), "带数字签名的文档不能直接编辑，请先保存无签名副本。")
            for info in infos:
                parts = PurePosixPath(info.filename).parts
                mode = (info.external_attr >> 16) & 0o170000
                require(not (info.flag_bits & 1) and not info.filename.startswith("/") and "\\" not in info.filename
                        and ":" not in info.filename and ".." not in parts and mode in (0, 0o100000, 0o040000), "Word 包含不支持的条目。")
            selected = [name for name in names if re.fullmatch(r"word/(?:document|header[0-9]+|footer[0-9]+|footnotes|endnotes)\.xml", name)]
            def order(name):
                part = name.split("/")[-1]
                return (0 if part == "document.xml" else 1 if part.startswith("header") else 2 if part.startswith("footer") else 3, part)
            selected.sort(key=order)
            require(all(archive.getinfo(name).file_size <= MAX_XML for name in selected), "Word 内部 XML 超过限制。")
            roots = {name: xml_root(archive.read(name)) for name in selected}
            if inspecting:
                print(json.dumps(inspect_document(roots, request), ensure_ascii=False))
                return
            dirty = apply(roots, request['operations'])
            changed = {name: etree.tostring(roots[name], encoding="UTF-8", xml_declaration=True, standalone=True) for name in dirty}
            try:
                with zipfile.ZipFile(output, "x") as result:
                    for info in infos:
                        if info.filename in changed:
                            result.writestr(info, changed[info.filename])
                        else:
                            # Stream large media/embedded parts rather than holding a whole file in memory.
                            with archive.open(info) as src, result.open(info, 'w') as dest:
                                while chunk := src.read(1024 * 1024):
                                    dest.write(chunk)
            except BaseException:
                output.unlink(missing_ok=True)
                raise
        print(json.dumps({"ok": True}, ensure_ascii=False))
    except (zipfile.BadZipFile, OSError, RuntimeError):
        raise ValidationError("Word 文件读取或保存失败。")


if __name__ == "__main__":
    try:
        main()
    except ValidationError as error:
        print(json.dumps({"ok": False, "validation_error": str(error)}, ensure_ascii=False))
        sys.exit(1)
    except Exception:
        print(json.dumps({"ok": False, "validation_error": "Word 编辑失败，原文件未更改。"}, ensure_ascii=False))
        sys.exit(1)
