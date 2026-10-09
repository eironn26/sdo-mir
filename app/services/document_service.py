import hashlib
import json
from collections import defaultdict

from ..repositories import mov as mov_repository
from ..repositories import report_rows as rows_repository
from ..repositories import users as users_repository
from ..repositories import workflow as workflow_repository
from ..storage.file_validation import is_previewable

REPORT_FIELDS = (
    "id", "owner_id", "owner_name", "position_id", "position_name", "division_office",
    "period_start", "period_end", "status", "version", "lock_version", "created_at", "updated_at",
)
SIGNATURE_ROLES = ("prepared", "noted", "approved")
DESIGNATED_ROLE = {"noted": "reviewer", "approved": "approver"}


def present_mov(item):
    return {
        "id": item["id"],
        "original_name": item["original_name"],
        "extension": item["extension"],
        "mime_type": item["mime_type"],
        "size_bytes": item["size_bytes"],
        "created_at": item["created_at"],
        "previewable": is_previewable(item["extension"]),
    }


def group_by_row(items):
    grouped = defaultdict(list)
    for item in items:
        grouped[item["row_id"]].append(item)
    return grouped


def present_rows(report_id):
    venues = group_by_row(rows_repository.venues_for(report_id))
    quantities = group_by_row(rows_repository.quantities_for(report_id))
    files = group_by_row(mov_repository.for_report(report_id))
    return [
        {
            "id": row["id"],
            "kr_category_id": row["kr_category_id"],
            "activity_id": row["activity_id"],
            "activity_text": row["activity_text"],
            "activity_date": row["activity_date"],
            "output_text": row["output_text"],
            "venues": [{"id": item["id"], "name": item["name"]} for item in venues[row["id"]]],
            "quantities": [{"field_id": item["field_id"], "label": item["label"], "value": item["value"]} for item in quantities[row["id"]]],
            "mov_files": [present_mov(item) for item in files[row["id"]]],
        }
        for row in rows_repository.rows_for(report_id)
    ]


def designated_signatory(role):
    candidates = users_repository.active_by_role(DESIGNATED_ROLE[role])
    return candidates[0] if len(candidates) == 1 else None


def present_signatures(report):
    signed = {item["role"]: item for item in workflow_repository.signatures_for(report["id"], report["version"])}
    section = {}
    for role in SIGNATURE_ROLES:
        if role in signed:
            item = signed[role]
            section[role] = {
                "signed": True,
                "name": item["signer_name"],
                "position": item["signer_position"] or None,
                "signed_at": item["signed_at"],
                "signature_id": item["id"] if item["signature_key"] else None,
            }
            continue
        person = None
        if role == "prepared":
            person = {"full_name": report["owner_name"], "position_name": report["position_name"]}
        elif designated_signatory(role):
            person = designated_signatory(role)
        section[role] = {
            "signed": False,
            "name": person["full_name"] if person else None,
            "position": person["position_name"] if person else None,
            "signed_at": None,
            "signature_id": None,
        }
    return section


def build_document(report):
    return {
        "report": {field: report[field] for field in REPORT_FIELDS},
        "rows": present_rows(report["id"]),
        "signatures": present_signatures(report),
        "history": workflow_repository.history_for(report["id"]),
    }


def content_fingerprint(document):
    report = document["report"]
    payload = {
        "owner_id": report["owner_id"],
        "position": report["position_name"],
        "division_office": report["division_office"],
        "period": [report["period_start"], report["period_end"]],
        "version": report["version"],
        "rows": [
            {
                "id": row["id"],
                "kr": row["kr_category_id"],
                "activity": row["activity_text"],
                "date": row["activity_date"],
                "venues": [venue["id"] for venue in row["venues"]],
                "quantities": {item["field_id"]: item["value"] for item in row["quantities"]},
                "output": row["output_text"],
                "files": sorted(item["id"] for item in row["mov_files"]),
            }
            for row in document["rows"]
        ],
    }
    return hashlib.sha256(json.dumps(payload, sort_keys=True, separators=(",", ":")).encode("utf-8")).hexdigest()
