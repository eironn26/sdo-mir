import json

from ..db import new_id, utc_now
from .base import execute, fetch_all, fetch_one


def record(user_id, action, entity_type, entity_id=None, metadata=None, ip_address=None):
    execute(
        "INSERT INTO audit_logs (id, user_id, action, entity_type, entity_id, metadata, ip_address, created_at)"
        " VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
        (new_id(), user_id, action, entity_type, entity_id, json.dumps(metadata) if metadata else None, ip_address, utc_now()),
    )


def recent_exists(user_id, action, entity_id, since):
    return fetch_one(
        "SELECT 1 AS found FROM audit_logs WHERE user_id = ? AND action = ? AND entity_id = ? AND created_at >= ? LIMIT 1",
        (user_id, action, entity_id, since),
    ) is not None


def search(entity_type, action, limit, offset):
    clauses, params = [], []
    if entity_type:
        clauses.append("a.entity_type = ?")
        params.append(entity_type)
    if action:
        clauses.append("a.action LIKE ?")
        params.append(action + "%")
    where = "WHERE " + " AND ".join(clauses) if clauses else ""
    total = fetch_one("SELECT COUNT(*) AS total FROM audit_logs a " + where, params)["total"]
    items = fetch_all(
        "SELECT a.id, a.action, a.entity_type, a.entity_id, a.metadata, a.ip_address, a.created_at, u.full_name AS user_name"
        " FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id " + where + " ORDER BY a.created_at DESC, a.rowid DESC LIMIT ? OFFSET ?",
        params + [limit, offset],
    )
    return items, total
