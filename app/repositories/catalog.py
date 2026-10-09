from ..db import new_id, utc_now
from .base import execute, fetch_all, fetch_one, placeholders


def list_table(table, order):
    return fetch_all("SELECT * FROM %s ORDER BY %s" % (table, order))


def find(table, record_id):
    return fetch_one("SELECT * FROM %s WHERE id = ?" % table, (record_id,))


def insert(table, values):
    record_id = new_id()
    now = utc_now()
    columns = ["id", *values.keys(), "created_at", "updated_at"]
    params = [record_id, *values.values(), now, now]
    execute("INSERT INTO %s (%s) VALUES (%s)" % (table, ", ".join(columns), placeholders(len(columns))), params)
    return record_id


def update(table, record_id, values):
    assignments = ", ".join("%s = ?" % column for column in values) + ", updated_at = ?"
    execute("UPDATE %s SET %s WHERE id = ?" % (table, assignments), [*values.values(), utc_now(), record_id])


def next_sort_order(table, scope_column=None, scope_value=None):
    if scope_column:
        row = fetch_one("SELECT COALESCE(MAX(sort_order), 0) + 1 AS next FROM %s WHERE %s = ?" % (table, scope_column), (scope_value,))
    else:
        row = fetch_one("SELECT COALESCE(MAX(sort_order), 0) + 1 AS next FROM %s" % table)
    return row["next"]


def apply_order(table, ordered_ids):
    for position, record_id in enumerate(ordered_ids, start=1):
        execute("UPDATE %s SET sort_order = ?, updated_at = ? WHERE id = ?" % table, (position, utc_now(), record_id))


def existing_ids(table, ids):
    if not ids:
        return set()
    rows = fetch_all("SELECT id FROM %s WHERE id IN (%s)" % (table, placeholders(len(ids))), list(ids))
    return {row["id"] for row in rows}


def list_activities(include_inactive=True):
    where = "" if include_inactive else "WHERE is_active = 1"
    return fetch_all("SELECT * FROM activities %s ORDER BY sort_order, created_at" % where)


def list_quantity_fields():
    return fetch_all("SELECT * FROM activity_quantity_fields ORDER BY sort_order")


def quantity_fields_for(activity_id):
    return fetch_all("SELECT * FROM activity_quantity_fields WHERE activity_id = ? ORDER BY sort_order", (activity_id,))


def insert_quantity_field(activity_id, label, sort_order):
    execute(
        "INSERT INTO activity_quantity_fields (id, activity_id, label, sort_order) VALUES (?, ?, ?, ?)",
        (new_id(), activity_id, label, sort_order),
    )


def update_quantity_field(field_id, label, sort_order, is_active):
    execute(
        "UPDATE activity_quantity_fields SET label = ?, sort_order = ?, is_active = ? WHERE id = ?",
        (label, sort_order, int(is_active), field_id),
    )


def quantity_field_in_use(field_id):
    return fetch_one("SELECT 1 AS used FROM report_row_quantities WHERE quantity_field_id = ? LIMIT 1", (field_id,)) is not None


def delete_quantity_field(field_id):
    execute("DELETE FROM activity_quantity_fields WHERE id = ?", (field_id,))


def get_settings():
    return {row["key"]: row["value"] for row in fetch_all("SELECT key, value FROM settings")}


def put_setting(key, value):
    execute(
        "INSERT INTO settings (key, value, updated_at) VALUES (?, ?, ?)"
        " ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at",
        (key, value, utc_now()),
    )
