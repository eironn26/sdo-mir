from ..db import utc_now
from .base import execute, fetch_all, fetch_one, placeholders


def rows_for(report_id):
    return fetch_all("SELECT * FROM report_rows WHERE report_id = ? ORDER BY sort_order", (report_id,))


def find(row_id):
    return fetch_one("SELECT * FROM report_rows WHERE id = ?", (row_id,))


def venues_for(report_id):
    return fetch_all(
        "SELECT v.row_id, s.id AS id, s.name AS name FROM report_row_venues v"
        " JOIN report_rows r ON r.id = v.row_id JOIN schools s ON s.id = v.school_id"
        " WHERE r.report_id = ? ORDER BY v.sort_order",
        (report_id,),
    )


def quantities_for(report_id):
    return fetch_all(
        "SELECT q.row_id, q.quantity_field_id AS field_id, f.label AS label, q.value AS value"
        " FROM report_row_quantities q JOIN report_rows r ON r.id = q.row_id"
        " JOIN activity_quantity_fields f ON f.id = q.quantity_field_id"
        " WHERE r.report_id = ? ORDER BY f.sort_order",
        (report_id,),
    )


def upsert(row, report_id, sort_order):
    now = utc_now()
    cursor = execute(
        "INSERT INTO report_rows (id, report_id, kr_category_id, activity_id, activity_text, activity_date, output_text, sort_order, created_at, updated_at)"
        " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        " ON CONFLICT(id) DO UPDATE SET kr_category_id = excluded.kr_category_id, activity_id = excluded.activity_id,"
        " activity_text = excluded.activity_text, activity_date = excluded.activity_date, output_text = excluded.output_text,"
        " sort_order = excluded.sort_order, updated_at = excluded.updated_at WHERE report_rows.report_id = excluded.report_id",
        (row["id"], report_id, row["kr_category_id"], row["activity_id"], row["activity_text"], row["activity_date"], row["output_text"], sort_order, now, now),
    )
    return cursor.rowcount == 1


def replace_venues(row_id, school_ids):
    execute("DELETE FROM report_row_venues WHERE row_id = ?", (row_id,))
    for position, school_id in enumerate(school_ids):
        execute("INSERT INTO report_row_venues (row_id, school_id, sort_order) VALUES (?, ?, ?)", (row_id, school_id, position))


def replace_quantities(row_id, quantities):
    execute("DELETE FROM report_row_quantities WHERE row_id = ?", (row_id,))
    for field_id, value in quantities.items():
        execute("INSERT INTO report_row_quantities (row_id, quantity_field_id, value) VALUES (?, ?, ?)", (row_id, field_id, value))


def delete_many(row_ids):
    if row_ids:
        execute("DELETE FROM report_rows WHERE id IN (%s)" % placeholders(len(row_ids)), list(row_ids))
