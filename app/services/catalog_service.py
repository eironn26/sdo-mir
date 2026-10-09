import sqlite3
from dataclasses import dataclass

from ..db import transaction
from ..errors import ConflictError, NotFoundError, ValidationError
from ..presenters import flag_columns
from ..repositories import catalog as repository
from ..storage.file_validation import allowed_extensions
from ..validation import Schema, array, boolean, choice, identifier, integer, iso_date, nested, text
from . import audit_service

FLAGS = {"is_active", "is_reportable"}


@dataclass(frozen=True)
class Resource:
    table: str
    schema: Schema
    order: str
    audit_name: str
    sortable: bool = False


RESOURCES = {
    "positions": Resource(
        "positions",
        Schema(name=text(2, 80), is_reportable=boolean(), is_active=boolean(default=True)),
        "name COLLATE NOCASE",
        "position",
    ),
    "schools": Resource(
        "schools",
        Schema(
            name=text(2, 200),
            school_code=text(0, 20, required=False, nullable=True),
            category=choice(["school", "office", "venue"]),
            is_active=boolean(default=True),
        ),
        "name COLLATE NOCASE",
        "school",
    ),
    "kr-categories": Resource(
        "kr_categories",
        Schema(code=text(2, 20), title=text(2, 200), is_active=boolean(default=True)),
        "sort_order, created_at",
        "kr_category",
        sortable=True,
    ),
    "reporting-periods": Resource(
        "reporting_periods",
        Schema(label=text(2, 80), start_date=iso_date(), end_date=iso_date(), is_active=boolean(default=True)),
        "start_date DESC",
        "reporting_period",
    ),
}

ACTIVITY_SCHEMA = Schema(
    kr_category_id=identifier(),
    description=text(5, 600),
    output_template=text(0, 600, required=False, default=""),
    mov_guidance=text(0, 600, required=False, default=""),
    is_active=boolean(default=True),
    quantity_fields=array(
        nested(Schema(id=identifier(required=False, nullable=True), label=text(2, 80))),
        max_items=6,
        required=False,
        default=[],
    ),
)

SETTINGS_SCHEMA = Schema(
    division_name=text(2, 120),
    max_upload_mb=integer(1, 25),
    require_mov_on_submit=boolean(),
)


def get_resource(name):
    resource = RESOURCES.get(name)
    if resource is None:
        raise NotFoundError()
    return resource


def present(record):
    return flag_columns(record, FLAGS)


def normalize(resource, data):
    if resource.table == "reporting_periods" and data["end_date"] < data["start_date"]:
        raise ValidationError({"end_date": "The end date cannot be earlier than the start date."})
    return data


def list_resource(name):
    resource = get_resource(name)
    return [present(record) for record in repository.list_table(resource.table, resource.order)]


def create_resource(name, data):
    resource = get_resource(name)
    values = normalize(resource, data)
    if resource.sortable:
        values["sort_order"] = repository.next_sort_order(resource.table)
    try:
        with transaction():
            record_id = repository.insert(resource.table, values)
            audit_service.log("%s.created" % resource.audit_name, resource.table, record_id, values)
    except sqlite3.IntegrityError:
        raise ConflictError("A record with the same name or code already exists.")
    return present(repository.find(resource.table, record_id))


def update_resource(name, record_id, data):
    resource = get_resource(name)
    if not repository.find(resource.table, record_id):
        raise NotFoundError()
    values = normalize(resource, data)
    try:
        with transaction():
            repository.update(resource.table, record_id, values)
            audit_service.log("%s.updated" % resource.audit_name, resource.table, record_id, values)
    except sqlite3.IntegrityError:
        raise ConflictError("A record with the same name or code already exists.")
    return present(repository.find(resource.table, record_id))


def reorder(table, ordered_ids, audit_name):
    if len(set(ordered_ids)) != len(ordered_ids) or repository.existing_ids(table, ordered_ids) != set(ordered_ids):
        raise ValidationError({"ids": "The order contains unknown or duplicate records."})
    with transaction():
        repository.apply_order(table, ordered_ids)
        audit_service.log("%s.reordered" % audit_name, table, None, {"ids": ordered_ids})


def reorder_resource(name, ordered_ids):
    resource = get_resource(name)
    if not resource.sortable:
        raise NotFoundError()
    reorder(resource.table, ordered_ids, resource.audit_name)


def present_activity(activity):
    record = present(activity)
    record["quantity_fields"] = [present(field) for field in repository.quantity_fields_for(activity["id"]) if field["is_active"]]
    return record


def list_activities():
    fields = {}
    for field in repository.list_quantity_fields():
        if field["is_active"]:
            fields.setdefault(field["activity_id"], []).append(present(field))
    result = []
    for activity in repository.list_activities():
        record = present(activity)
        record["quantity_fields"] = fields.get(activity["id"], [])
        result.append(record)
    return result


def sync_quantity_fields(activity_id, submitted):
    existing = {field["id"]: field for field in repository.quantity_fields_for(activity_id)}
    kept = set()
    for position, item in enumerate(submitted, start=1):
        field_id = item.get("id")
        if field_id and field_id in existing:
            repository.update_quantity_field(field_id, item["label"], position, True)
            kept.add(field_id)
        elif field_id:
            raise ValidationError({"quantity_fields": "Unknown quantity field."})
        else:
            repository.insert_quantity_field(activity_id, item["label"], position)
    for field_id in set(existing) - kept:
        if repository.quantity_field_in_use(field_id):
            repository.update_quantity_field(field_id, existing[field_id]["label"], existing[field_id]["sort_order"], False)
        else:
            repository.delete_quantity_field(field_id)


def save_activity(activity_id, data):
    if not repository.find("kr_categories", data["kr_category_id"]):
        raise ValidationError({"kr_category_id": "Select a valid KR category."})
    values = {key: value for key, value in data.items() if key != "quantity_fields"}
    try:
        with transaction():
            if activity_id:
                if not repository.find("activities", activity_id):
                    raise NotFoundError()
                repository.update("activities", activity_id, values)
                action = "activity.updated"
            else:
                values["sort_order"] = repository.next_sort_order("activities", "kr_category_id", data["kr_category_id"])
                activity_id = repository.insert("activities", values)
                action = "activity.created"
            sync_quantity_fields(activity_id, data["quantity_fields"])
            audit_service.log(action, "activities", activity_id, values)
    except sqlite3.IntegrityError:
        raise ConflictError("This activity already exists under the selected KR.")
    return present_activity(repository.find("activities", activity_id))


def reorder_activities(ordered_ids):
    reorder("activities", ordered_ids, "activity")


def read_settings():
    stored = repository.get_settings()
    return {
        "division_name": stored.get("division_name", "SDO Muntinlupa"),
        "max_upload_mb": int(stored.get("max_upload_mb", "10")),
        "require_mov_on_submit": stored.get("require_mov_on_submit", "true") == "true",
    }


def save_settings(data):
    with transaction():
        for key, value in data.items():
            repository.put_setting(key, str(value).lower() if isinstance(value, bool) else str(value))
        audit_service.log("settings.updated", "settings", None, data)
    return read_settings()


def build_catalog():
    categories = []
    activities = list_activities()
    for category in repository.list_table("kr_categories", "sort_order, created_at"):
        record = present(category)
        record["activities"] = [item for item in activities if item["kr_category_id"] == category["id"]]
        categories.append(record)
    settings = read_settings()
    return {
        "positions": [present(item) for item in repository.list_table("positions", "name COLLATE NOCASE")],
        "schools": [present(item) for item in repository.list_table("schools", "name COLLATE NOCASE")],
        "kr_categories": categories,
        "reporting_periods": [present(item) for item in repository.list_table("reporting_periods", "start_date DESC") if item["is_active"]],
        "settings": {**settings, "allowed_extensions": allowed_extensions()},
    }
