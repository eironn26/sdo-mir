from ..db import new_id, utc_now
from .base import execute, fetch_all, fetch_one


def insert_history(report_id, version, from_status, to_status, actor_id, remarks):
    execute(
        "INSERT INTO report_status_history (id, report_id, report_version, from_status, to_status, actor_id, remarks, created_at)"
        " VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
        (new_id(), report_id, version, from_status, to_status, actor_id, remarks, utc_now()),
    )


def history_for(report_id):
    return fetch_all(
        "SELECT h.id, h.report_version, h.from_status, h.to_status, h.remarks, h.created_at, u.full_name AS actor_name"
        " FROM report_status_history h JOIN users u ON u.id = h.actor_id"
        " WHERE h.report_id = ? ORDER BY h.created_at, h.rowid",
        (report_id,),
    )


def insert_signature(report_id, version, role, signer, signature_key, content_hash):
    signature_id = new_id()
    execute(
        "INSERT INTO report_signatures (id, report_id, report_version, role, signer_id, signer_name, signer_position, signature_key, content_hash, signed_at)"
        " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
        (signature_id, report_id, version, role, signer["id"], signer["full_name"], signer["position_name"] or "", signature_key, content_hash, utc_now()),
    )
    return signature_id


def signatures_for(report_id, version):
    return fetch_all(
        "SELECT id, role, signer_id, signer_name, signer_position, signature_key, content_hash, signed_at"
        " FROM report_signatures WHERE report_id = ? AND report_version = ?",
        (report_id, version),
    )


def find_signature(signature_id):
    return fetch_one("SELECT * FROM report_signatures WHERE id = ?", (signature_id,))
