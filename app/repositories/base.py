from ..db import get_db


def fetch_one(sql, params=()):
    row = get_db().execute(sql, params).fetchone()
    return dict(row) if row else None


def fetch_all(sql, params=()):
    return [dict(row) for row in get_db().execute(sql, params).fetchall()]


def execute(sql, params=()):
    return get_db().execute(sql, params)


def placeholders(count):
    return ",".join("?" * count)
