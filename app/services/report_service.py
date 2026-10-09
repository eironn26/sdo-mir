import sqlite3

from ..db import transaction
from ..errors import ConflictError, ValidationError
from ..repositories import catalog as catalog_repository
from ..repositories import mov as mov_repository
from ..repositories import report_rows as rows_repository
from ..repositories import reports as reports_repository
from ..storage.file_storage import get_storage
from ..validation import Schema, array, identifier, integer, iso_date, nested, quantity_map, text
from . import access, audit_service, catalog_service, document_service

ROW_SCHEMA = Schema(
    id=identifier(),
    kr_category_id=identifier(),
    activity_id=identifier(required=False, nullable=True, default=None),
    activity_date=iso_date(required=False, nullable=True, default=None),
    school_ids=array(identifier(), max_items=100, required=False, default=[]),
    quantities=quantity_map(required=False, default={}),
    output_text=text(0, 3000, required=False, default=""),
)

CONTENT_SCHEMA = Schema(
    lock_version=integer(1),
    position_id=identifier(),
    division_office=text(2, 120),
    period_start=iso_date(),
    period_end=iso_date(),
    rows=array(nested(ROW_SCHEMA), max_items=300),
)

CREATE_SCHEMA = Schema(
    period_start=iso_date(),
    period_end=iso_date(),
    position_id=identifier(),
)


def validate_header(owner_id, position_id, period_start, period_end, exclude_id=None):
    position = catalog_repository.find("positions", position_id)
    if not position or not position["is_reportable"]:
        raise ValidationError({"position_id": "Select EPS or PSDS."})
    if period_end < period_start:
        raise ValidationError({"period_end": "The end date cannot be earlier than the start date."})
    if reports_repository.overlapping(owner_id, period_start, period_end, exclude_id):
        raise ConflictError(
            "You already have a report covering this period.",
            {"period_start": "This period overlaps another report you created."},
        )


def create_report(user, data):
    validate_header(user["id"], data["position_id"], data["period_start"], data["period_end"])
    division = catalog_service.read_settings()["division_name"]
    try:
        with transaction():
            report_id = reports_repository.insert(user["id"], data["position_id"], division, data["period_start"], data["period_end"])
            audit_service.log("report.created", "reports", report_id, {"period": [data["period_start"], data["period_end"]]})
    except sqlite3.IntegrityError:
        raise ConflictError("A report for this exact period already exists.")
    return report_id


def get_document(user, report_id):
    report = access.load_viewable(user, report_id)
    return document_service.build_document(report)


def list_reports(user, filters, page, page_size):
    items, total = reports_repository.search(user, filters, page_size, (page - 1) * page_size)
    return [
        {key: item[key] for key in ("id", "owner_name", "position_name", "period_start", "period_end", "status", "updated_at")}
        for item in items
    ], total


def dashboard_stats(user):
    counts = reports_repository.stats(user)
    return {
        "draft": counts.get("draft", 0),
        "submitted": counts.get("submitted", 0) + counts.get("noted", 0) + counts.get("approved", 0),
        "for_noting": counts.get("submitted", 0),
        "for_approval": counts.get("noted", 0),
        "approved": counts.get("approved", 0),
    }


def check_rows(rows):
    errors = {}
    row_ids = [row["id"] for row in rows]
    if len(set(row_ids)) != len(row_ids):
        raise ValidationError({"rows": "Duplicate row identifiers were submitted."})
    categories = catalog_repository.existing_ids("kr_categories", {row["kr_category_id"] for row in rows})
    schools = catalog_repository.existing_ids("schools", {school for row in rows for school in row["school_ids"]})
    activities = {}
    for row in rows:
        prefix = "rows.%s." % row["id"]
        if row["kr_category_id"] not in categories:
            errors[prefix + "kr_category_id"] = "Unknown KR table."
        if len(set(row["school_ids"])) != len(row["school_ids"]) or not set(row["school_ids"]) <= schools:
            errors[prefix + "school_ids"] = "Select valid venues."
        if row["activity_id"]:
            activity = activities.setdefault(row["activity_id"], catalog_repository.find("activities", row["activity_id"]))
            if not activity or activity["kr_category_id"] != row["kr_category_id"]:
                errors[prefix + "activity_id"] = "Select an activity that belongs to this KR table."
                continue
            allowed_fields = {field["id"] for field in catalog_repository.quantity_fields_for(activity["id"])}
            if not set(row["quantities"]) <= allowed_fields:
                errors[prefix + "quantities"] = "Quantities do not match the selected activity."
        elif row["quantities"]:
            errors[prefix + "quantities"] = "Select an activity before entering quantities."
    if errors:
        raise ValidationError(errors)
    return activities


def save_content(user, report_id, data):
    report = access.load_editable(user, report_id)
    if report["lock_version"] != data["lock_version"]:
        raise ConflictError("This report was changed in another window. Reload to continue.")
    validate_header(user["id"], data["position_id"], data["period_start"], data["period_end"], report_id)
    removed_keys = []
    with transaction():
        activities = check_rows(data["rows"])
        existing = {row["id"]: row for row in rows_repository.rows_for(report_id)}
        incoming = {row["id"] for row in data["rows"]}
        removed = set(existing) - incoming
        removed_keys = mov_repository.keys_for_rows(removed)
        rows_repository.delete_many(removed)
        for index, row in enumerate(data["rows"]):
            previous = existing.get(row["id"])
            if not row["activity_id"]:
                activity_text = ""
            elif previous and previous["activity_id"] == row["activity_id"]:
                activity_text = previous["activity_text"]
            else:
                activity_text = activities[row["activity_id"]]["description"]
            stored = {**row, "activity_text": activity_text}
            if not rows_repository.upsert(stored, report_id, index):
                raise ConflictError("A row belongs to a different report.")
            rows_repository.replace_venues(row["id"], row["school_ids"])
            rows_repository.replace_quantities(row["id"], row["quantities"])
        saved = reports_repository.update_header(
            report_id, data["position_id"], data["division_office"], data["period_start"], data["period_end"]
        )
        audit_service.log_throttled("report.updated", "reports", report_id)
    get_storage().delete_many(removed_keys)
    return saved


def delete_draft(user, report_id):
    access.load_editable(user, report_id)
    keys = mov_repository.keys_for_report(report_id)
    with transaction():
        reports_repository.delete(report_id)
        audit_service.log("report.deleted", "reports", report_id)
    get_storage().delete_many(keys)
