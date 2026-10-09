from ..db import new_id, utc_now
from .base import execute, fetch_all, fetch_one

SELECT_USER = """
    SELECT u.id, u.email, u.full_name, u.password_hash, u.is_active, u.must_change_password,
           u.position_id, u.role_id, u.created_at, u.updated_at, r.code AS role, p.name AS position_name,
           EXISTS (SELECT 1 FROM user_signatures s WHERE s.user_id = u.id) AS has_signature
    FROM users u
    JOIN roles r ON r.id = u.role_id
    LEFT JOIN positions p ON p.id = u.position_id
"""


def find_by_id(user_id):
    return fetch_one(SELECT_USER + " WHERE u.id = ?", (user_id,))


def find_by_email(email):
    return fetch_one(SELECT_USER + " WHERE u.email = ?", (email,))


def list_all():
    return fetch_all(SELECT_USER + " ORDER BY u.full_name COLLATE NOCASE")


def active_by_role(role):
    return fetch_all(SELECT_USER + " WHERE r.code = ? AND u.is_active = 1 ORDER BY u.full_name COLLATE NOCASE", (role,))


def role_id_by_code(code):
    row = fetch_one("SELECT id FROM roles WHERE code = ?", (code,))
    return row["id"] if row else None


def insert(email, full_name, password_hash, role_id, position_id, must_change_password=True):
    user_id = new_id()
    now = utc_now()
    execute(
        "INSERT INTO users (id, email, full_name, password_hash, role_id, position_id, must_change_password, created_at, updated_at)"
        " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
        (user_id, email, full_name, password_hash, role_id, position_id, int(must_change_password), now, now),
    )
    return user_id


def update(user_id, email, full_name, role_id, position_id, is_active):
    execute(
        "UPDATE users SET email = ?, full_name = ?, role_id = ?, position_id = ?, is_active = ?, updated_at = ? WHERE id = ?",
        (email, full_name, role_id, position_id, int(is_active), utc_now(), user_id),
    )


def set_password(user_id, password_hash, must_change):
    execute(
        "UPDATE users SET password_hash = ?, must_change_password = ?, updated_at = ? WHERE id = ?",
        (password_hash, int(must_change), utc_now(), user_id),
    )


def signature_key(user_id):
    row = fetch_one("SELECT storage_key FROM user_signatures WHERE user_id = ?", (user_id,))
    return row["storage_key"] if row else None


def save_signature(user_id, storage_key):
    execute(
        "INSERT INTO user_signatures (user_id, storage_key, updated_at) VALUES (?, ?, ?)"
        " ON CONFLICT(user_id) DO UPDATE SET storage_key = excluded.storage_key, updated_at = excluded.updated_at",
        (user_id, storage_key, utc_now()),
    )


def remove_signature(user_id):
    execute("DELETE FROM user_signatures WHERE user_id = ?", (user_id,))
