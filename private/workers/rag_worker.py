from __future__ import annotations

import json
import math
import re
import sqlite3
from contextlib import closing
from functools import lru_cache
from pathlib import Path

import numpy as np
import onnxruntime as ort
import sqlite_vec
from langchain_text_splitters import RecursiveCharacterTextSplitter
from tokenizers import Tokenizer

ROOT = Path(__file__).resolve().parents[1]
MODEL = ROOT / 'models' / 'multilingual-e5-small'
VERSION = 'e5-small-761b726-chunk360-v2'
MAX_TEXT = 160_000
MAX_FILES = 24
MAX_BATCH_TEXT = 320_000
ID = re.compile(r'[0-9a-f]{32}')
SPLITTER = RecursiveCharacterTextSplitter(
    chunk_size=360, chunk_overlap=65, add_start_index=True,
    separators=['\n\n', '\n', '。', '！', '？', '；', '，', '. ', ' ', ''],
)


def checked_id(value: str) -> str:
    if not isinstance(value, str) or not ID.fullmatch(value):
        raise ValueError('Invalid document scope')
    return value


class Embedder:
    def __init__(self) -> None:
        self.tokenizer = Tokenizer.from_file(str(MODEL / 'tokenizer.json'))
        self.tokenizer.enable_truncation(max_length=512)
        self.tokenizer.enable_padding(pad_id=1, pad_token='<pad>')
        options = ort.SessionOptions()
        options.intra_op_num_threads = 2
        options.inter_op_num_threads = 1
        self.session = ort.InferenceSession(str(MODEL / 'model.onnx'), options, providers=['CPUExecutionProvider'])

    def encode(self, texts: list[str], prefix: str) -> list[bytes]:
        vectors = []
        for start in range(0, len(texts), 8):
            entries = self.tokenizer.encode_batch([prefix + text for text in texts[start:start + 8]])
            ids = np.asarray([item.ids for item in entries], dtype=np.int64)
            mask = np.asarray([item.attention_mask for item in entries], dtype=np.int64)
            hidden = self.session.run(['last_hidden_state'], {
                'input_ids': ids, 'attention_mask': mask, 'token_type_ids': np.zeros_like(ids),
            })[0]
            pooled = (hidden * mask[:, :, None]).sum(axis=1) / mask.sum(axis=1, keepdims=True)
            norms = np.linalg.norm(pooled, axis=1, keepdims=True)
            if not np.isfinite(pooled).all() or np.any(norms == 0):
                raise ValueError('Invalid embedding')
            vectors.extend(np.asarray(row, dtype='<f4').tobytes() for row in pooled / norms)
        return vectors


@lru_cache(maxsize=1)
def embedder() -> Embedder:
    return Embedder()


def connect(path: Path, readonly: bool = False) -> sqlite3.Connection:
    path = path.resolve(strict=True)
    db = sqlite3.connect(path.as_uri() + ('?mode=ro' if readonly else '?mode=rw'), uri=True, timeout=3)
    try:
        db.row_factory = sqlite3.Row
        db.execute('PRAGMA foreign_keys=ON')
        db.enable_load_extension(True)
        try:
            sqlite_vec.load(db)
        finally:
            db.enable_load_extension(False)
        if readonly:
            db.execute('PRAGMA query_only=ON')
        else:
            db.execute('PRAGMA secure_delete=ON')
        return db
    except BaseException:
        db.close()
        raise


def owner_sources(db: sqlite3.Connection, owner: str, chat: str, ids: list[str] | None) -> dict[str, sqlite3.Row]:
    checked_id(owner)
    checked_id(chat)
    if ids is not None:
        if len(ids) > MAX_FILES:
            raise ValueError('Too many source files')
        for item in ids:
            checked_id(item)
        if not ids:
            return {}
    # Narrow each branch to the owner and chat before selecting any file content.
    where_ids = '' if ids is None else ' WHERE id IN (' + ','.join('?' for _ in ids) + ')'
    return {row['id']: row for row in db.execute('''
        SELECT * FROM (
            SELECT a.id,a.filename,'upload' AS source,a.created_at FROM attachments a
            JOIN chats c ON c.id=a.chat_id
            WHERE c.user_id=? AND c.id=? AND a.message_id IS NOT NULL
            UNION ALL
            SELECT a.id,a.filename,'artifact' AS source,a.created_at FROM artifacts a
            JOIN chats c ON c.id=a.chat_id
            WHERE c.user_id=? AND c.id=?
        )''' + where_ids + ' ORDER BY created_at DESC,id LIMIT ?', (owner, chat, owner, chat, *(ids or []), MAX_FILES))}


def prepare(text: str) -> list[tuple[int, int, str, bytes]]:
    unique: dict[str, tuple[int, int]] = {}
    for ordinal, chunk in enumerate(SPLITTER.create_documents([text]), start=1):
        start = chunk.metadata['start_index']
        if start >= 0:
            unique.setdefault(chunk.page_content, (ordinal, start))
    if not unique:
        return []
    vectors = embedder().encode(list(unique), 'passage: ')
    return [(ordinal, start, text, vector)
            for (text, (ordinal, start)), vector in zip(unique.items(), vectors)]


def synchronize(db: sqlite3.Connection, owner: str, chat: str, ids: list[str], updates: list[dict]) -> int:
    if len(updates) > MAX_FILES or any(not isinstance(item.get('text'), str) or len(item['text']) > MAX_TEXT for item in updates):
        raise ValueError('Invalid indexing batch')
    if sum(len(item['text']) for item in updates) > MAX_BATCH_TEXT:
        raise ValueError('Indexing batch too large')
    sources = owner_sources(db, owner, chat, ids)
    count = 0
    for item in updates:
        file_id = checked_id(item['file_id'])
        if file_id not in sources:
            continue
        stamp = item['stamp']
        if not isinstance(stamp, str) or not re.fullmatch(r'[0-9]+:[0-9]+', stamp):
            raise ValueError('Invalid source version')
        existing = db.execute('SELECT stamp,index_version FROM rag_documents WHERE file_id=?', (file_id,)).fetchone()
        if existing and (existing['stamp'], existing['index_version']) == (stamp, VERSION):
            continue
        chunks = prepare(item['text'])
        # Inference runs without a write lock. Recheck ownership/availability before publishing.
        db.execute('BEGIN IMMEDIATE')
        with db:
            row = owner_sources(db, owner, chat, [file_id]).get(file_id)
            if row is None:
                continue
            db.execute('DELETE FROM rag_documents WHERE file_id=?', (file_id,))
            db.execute('''INSERT INTO rag_documents(file_id,chat_id,upload_id,artifact_id,stamp,index_version,partial)
                VALUES(?,?,?,?,?,?,?)''', (file_id, chat, file_id if row['source'] == 'upload' else None,
                                         file_id if row['source'] == 'artifact' else None, stamp, VERSION, int(bool(item['partial']))))
            db.executemany('INSERT INTO rag_chunks(file_id,ordinal,start_char,text,embedding) VALUES(?,?,?,?,?)',
                           [(file_id, *chunk) for chunk in chunks])
            count += 1
    return count


def search(db: sqlite3.Connection, owner: str, chat: str, query: str, ids: list[str] | None, top_k: int,
           stamps: dict[str, str] | None = None) -> dict:
    if not isinstance(query, str) or not query.strip() or len(query) > 800 or type(top_k) is not int or not 1 <= top_k <= 8:
        raise ValueError('Invalid retrieval request')
    sources = owner_sources(db, owner, chat, ids)
    if not sources:
        return {'hits': [], 'indexed_files': 0, 'partial_files': 0, 'covered_ids': [], 'searchable_files': 0}
    placeholders = ','.join('?' for _ in sources)
    docs = [row for row in db.execute('''SELECT file_id,stamp,partial FROM rag_documents
        WHERE chat_id=? AND index_version=? AND file_id IN (''' + placeholders + ')', (chat, VERSION, *sources))
            if stamps is None or row['stamp'] == stamps.get(row['file_id'])]
    if not docs:
        return {'hits': [], 'indexed_files': 0, 'partial_files': 0, 'covered_ids': [], 'searchable_files': 0}
    covered = [row['file_id'] for row in docs]
    placeholders = ','.join('?' for _ in covered)
    embedding = embedder().encode([query.strip()], 'query: ')[0]
    rows = db.execute('''SELECT k.file_id,k.ordinal,k.start_char,k.text,vec_distance_cosine(k.embedding,?) AS distance
        FROM rag_chunks k JOIN rag_documents d ON d.file_id=k.file_id JOIN chats c ON c.id=d.chat_id
        LEFT JOIN attachments a ON a.id=d.upload_id AND a.chat_id=c.id
        LEFT JOIN artifacts g ON g.id=d.artifact_id AND g.chat_id=c.id
        WHERE c.id=? AND c.user_id=? AND d.index_version=? AND (a.message_id IS NOT NULL OR g.id IS NOT NULL)
        AND k.file_id IN (''' + placeholders + ') ORDER BY distance,k.file_id,k.ordinal LIMIT ?',
        (embedding, chat, owner, VERSION, *covered, top_k))
    hits = []
    for row in rows:
        similarity = 1.0 - row['distance']
        start = row['start_char']
        if not math.isfinite(similarity):
            continue
        src = sources[row['file_id']]
        hits.append({'cite': f'资料{len(hits)+1}', 'file_id': row['file_id'], 'filename': src['filename'],
                     'source': src['source'], 'chunk': row['ordinal'], 'start_char': start,
                     'end_char': start + len(row['text']), 'similarity': round(similarity, 5), 'text': row['text']})
    return {'hits': hits, 'indexed_files': len(docs), 'partial_files': sum(row['partial'] for row in docs),
            'covered_ids': covered,
            'searchable_files': db.execute('SELECT COUNT(DISTINCT file_id) FROM rag_chunks WHERE file_id IN ('
                                           + placeholders + ')', covered).fetchone()[0]}


def main() -> None:
    import sys

    try:
        request = json.loads(sys.stdin.buffer.read(2_200_001))
        with closing(connect(Path(request['database']))) as db:
            indexed = synchronize(db, request['owner'], request['chat'], request['ids'], request['updates'])
            result = search(db, request['owner'], request['chat'], request['query'], request['ids'],
                            request['top_k'], request['stamps'])
        print(json.dumps({'ok': True, 'newly_indexed': indexed, **result}, ensure_ascii=False))
    except Exception as exc:
        print(f'RAG worker: {type(exc).__name__}', file=sys.stderr)
        raise SystemExit(1) from None


if __name__ == '__main__':
    main()
