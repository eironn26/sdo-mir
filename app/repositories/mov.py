from ..db import new_id, utc_now
from .base import execute, fetch_all, fetch_one, placeholders

SELECT_MOV = """
    SELECT m.id, m.row_id, m.original_name, m.extension, m.mime_type, m.size_bytes, m.sha256,
           m.storage_key, m.uploaded_by, m.created_at, r.report_id
    FROM mov_files m JOIN report_rows r ON r.id = m.row_id
"""


def for_report(report_id):
    return fetch_all(SELECT_MOV + " WHERE r.report_id = ? ORDER BY m.created_at", (report_id,))


def find(mov_id):
    return fetch_one(SELECT_MOV + " WHERE m.id = ?", (mov_id,))


def count_for_row(row_id):
    return fetch_one("SELECT COUNT(*) AS total FROM mov_files WHERE row_id = ?", (row_id,))["total"]


def keys_for_rows(row_ids):
    if not row_ids:
        return []
    rows = fetch_all("SELECT storage_key FROM mov_files WHERE row_id IN (%s)" % placeholders(len(row_ids)), list(row_ids))
    return [row["storage_key"] for row in rows]


def keys_for_report(report_id):
    return [item["storage_key"] for item in for_report(report_id)]


def insert(row_id, inspected, size_bytes, sha256, storage_key, uploaded_by):
    mov_id = new_id()
    execute(
        "INSERT INTO mov_files (id, row_id, original_name, extension, mime_type, size_bytes, sha256, storage_key, uploaded_by, created_at)"
        " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
        (mov_id, row_id, inspected.display_name, inspected.extension, inspected.mime_type, size_bytes, sha256, storage_key, uploaded_by, utc_now()),
    )
    return mov_id


def delete(mov_id):
    execute("DELETE FROM mov_files WHERE id = ?", (mov_id,))
