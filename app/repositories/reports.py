from ..db import new_id, utc_now
from .base import execute, fetch_all, fetch_one

FROM_REPORT = """
    FROM reports r
    JOIN users u ON u.id = r.owner_id
    JOIN positions p ON p.id = r.position_id
"""

SELECT_REPORT = """
    SELECT r.id, r.owner_id, r.position_id, r.division_office, r.period_start, r.period_end, r.status,
           r.version, r.lock_version, r.created_at, r.updated_at,
           u.full_name AS owner_name, p.name AS position_name
""" + FROM_REPORT

VISIBLE_STATUSES = {
    "employee": (),
    "reviewer": ("submitted", "noted", "approved"),
    "approver": ("noted", "approved"),
    "admin": ("submitted", "noted", "approved"),
}


def find(report_id):
    return fetch_one(SELECT_REPORT + " WHERE r.id = ?", (report_id,))


def visibility(user):
    statuses = VISIBLE_STATUSES[user["role"]]
    if not statuses:
        return "r.owner_id = ?", [user["id"]]
    marks = ",".join("?" * len(statuses))
    return "(r.owner_id = ? OR r.status IN (%s))" % marks, [user["id"], *statuses]


def escape_like(value):
    return value.replace("\\", "\\\\").replace("%", "\\%").replace("_", "\\_")


def search(user, filters, limit, offset):
    clause, params = visibility(user)
    where = [clause]
    if filters.get("status"):
        where.append("r.status = ?")
        params.append(filters["status"])
    if filters.get("position_id"):
        where.append("r.position_id = ?")
        params.append(filters["position_id"])
    if filters.get("period_from"):
        where.append("r.period_end >= ?")
        params.append(filters["period_from"])
    if filters.get("period_to"):
        where.append("r.period_start <= ?")
        params.append(filters["period_to"])
    if filters.get("q"):
        where.append("(u.full_name LIKE ? ESCAPE '\\' OR p.name LIKE ? ESCAPE '\\')")
        pattern = "%" + escape_like(filters["q"]) + "%"
        params.extend([pattern, pattern])
    condition = " WHERE " + " AND ".join(where)
    total = fetch_one("SELECT COUNT(*) AS total " + FROM_REPORT + condition, params)["total"]
    items = fetch_all(SELECT_REPORT + condition + " ORDER BY r.updated_at DESC, r.rowid DESC LIMIT ? OFFSET ?", [*params, limit, offset])
    return items, total


def stats(user):
    clause, params = visibility(user)
    rows = fetch_all("SELECT r.status AS status, COUNT(*) AS total FROM reports r WHERE " + clause + " GROUP BY r.status", params)
    return {row["status"]: row["total"] for row in rows}


def insert(owner_id, position_id, division_office, period_start, period_end):
    report_id = new_id()
    now = utc_now()
    execute(
        "INSERT INTO reports (id, owner_id, position_id, division_office, period_start, period_end, created_at, updated_at)"
        " VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
        (report_id, owner_id, position_id, division_office, period_start, period_end, now, now),
    )
    return report_id


def update_header(report_id, position_id, division_office, period_start, period_end):
    now = utc_now()
    execute(
        "UPDATE reports SET position_id = ?, division_office = ?, period_start = ?, period_end = ?,"
        " lock_version = lock_version + 1, updated_at = ? WHERE id = ?",
        (position_id, division_office, period_start, period_end, now, report_id),
    )
    return fetch_one("SELECT lock_version, updated_at FROM reports WHERE id = ?", (report_id,))


def overlapping(owner_id, period_start, period_end, exclude_id=None):
    return fetch_one(
        "SELECT id FROM reports WHERE owner_id = ? AND period_start <= ? AND period_end >= ? AND id != ? LIMIT 1",
        (owner_id, period_end, period_start, exclude_id or ""),
    )


def transition(report_id, from_status, to_status, bump_version):
    increment = ", version = version + 1" if bump_version else ""
    cursor = execute(
        "UPDATE reports SET status = ?, lock_version = lock_version + 1, updated_at = ?%s WHERE id = ? AND status = ?" % increment,
        (to_status, utc_now(), report_id, from_status),
    )
    return cursor.rowcount == 1


def delete(report_id):
    execute("DELETE FROM reports WHERE id = ?", (report_id,))
