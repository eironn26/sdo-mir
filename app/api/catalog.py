from flask import Blueprint, request

from ..repositories import audit as audit_repository
from ..security import login_required, roles_required
from ..services import catalog_service
from ..validation import Schema, array, identifier
from .http import json_body, pagination, success

blueprint = Blueprint("catalog", __name__, url_prefix="/api/v1")

ORDER_SCHEMA = Schema(ids=array(identifier(), max_items=500))


@blueprint.get("/catalog")
@login_required
def catalog():
    return success(catalog_service.build_catalog())


@blueprint.get("/admin/activities")
@roles_required("admin")
def list_activities():
    return success(catalog_service.list_activities())


@blueprint.post("/admin/activities")
@roles_required("admin")
def create_activity():
    data = catalog_service.ACTIVITY_SCHEMA.validate(json_body())
    return success(catalog_service.save_activity(None, data), 201)


@blueprint.put("/admin/activities/<activity_id>")
@roles_required("admin")
def update_activity(activity_id):
    data = catalog_service.ACTIVITY_SCHEMA.validate(json_body())
    return success(catalog_service.save_activity(activity_id, data))


@blueprint.put("/admin/activities-order")
@roles_required("admin")
def reorder_activities():
    data = ORDER_SCHEMA.validate(json_body())
    catalog_service.reorder_activities(data["ids"])
    return success({"ordered": True})


@blueprint.get("/admin/settings")
@roles_required("admin")
def get_settings():
    return success(catalog_service.read_settings())


@blueprint.put("/admin/settings")
@roles_required("admin")
def put_settings():
    data = catalog_service.SETTINGS_SCHEMA.validate(json_body())
    return success(catalog_service.save_settings(data))


@blueprint.get("/admin/audit-logs")
@roles_required("admin")
def audit_logs():
    page, page_size = pagination()
    items, total = audit_repository.search(request.args.get("entity_type"), request.args.get("action"), page_size, (page - 1) * page_size)
    return success(items, meta={"total": total, "page": page, "page_size": page_size})


@blueprint.get("/admin/<resource>")
@roles_required("admin")
def list_resource(resource):
    return success(catalog_service.list_resource(resource))


@blueprint.post("/admin/<resource>")
@roles_required("admin")
def create_resource(resource):
    data = catalog_service.get_resource(resource).schema.validate(json_body())
    return success(catalog_service.create_resource(resource, data), 201)


@blueprint.put("/admin/<resource>/<record_id>")
@roles_required("admin")
def update_resource(resource, record_id):
    data = catalog_service.get_resource(resource).schema.validate(json_body())
    return success(catalog_service.update_resource(resource, record_id, data))


@blueprint.put("/admin/<resource>-order")
@roles_required("admin")
def reorder_resource(resource):
    data = ORDER_SCHEMA.validate(json_body())
    catalog_service.reorder_resource(resource, data["ids"])
    return success({"ordered": True})
