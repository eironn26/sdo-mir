from flask import Blueprint, Response, g, request, send_file

from ..errors import NotFoundError
from ..repositories import workflow as workflow_repository
from ..security import login_required
from ..services import access, audit_service, document_service, pdf_service, report_service, workflow_service
from ..storage.file_storage import get_storage
from ..validation import Schema, choice, identifier, iso_date, text
from .http import json_body, pagination, success

blueprint = Blueprint("reports", __name__, url_prefix="/api/v1")

RETURN_SCHEMA = Schema(remarks=text(3, 1000))
FILTER_FIELDS = ("q", "status", "position_id", "period_from", "period_to")
FILTER_SCHEMA = Schema(
    q=text(0, 100, required=False, default=""),
    status=choice(["draft", "submitted", "noted", "approved"], required=False, default=""),
    position_id=identifier(required=False, default=""),
    period_from=iso_date(required=False, default=""),
    period_to=iso_date(required=False, default=""),
)


def read_filters():
    return FILTER_SCHEMA.validate({key: request.args[key] for key in FILTER_FIELDS if request.args.get(key)})


@blueprint.get("/dashboard/stats")
@login_required
def dashboard_stats():
    return success(report_service.dashboard_stats(g.user))


@blueprint.get("/reports")
@login_required
def list_reports():
    page, page_size = pagination()
    items, total = report_service.list_reports(g.user, read_filters(), page, page_size)
    return success(items, meta={"total": total, "page": page, "page_size": page_size})


@blueprint.post("/reports")
@login_required
def create_report():
    data = report_service.CREATE_SCHEMA.validate(json_body())
    report_id = report_service.create_report(g.user, data)
    return success(report_service.get_document(g.user, report_id), 201)


@blueprint.get("/reports/<report_id>")
@login_required
def get_report(report_id):
    return success(report_service.get_document(g.user, report_id))


@blueprint.put("/reports/<report_id>/content")
@login_required
def save_content(report_id):
    data = report_service.CONTENT_SCHEMA.validate(json_body())
    return success(report_service.save_content(g.user, report_id, data))


@blueprint.delete("/reports/<report_id>")
@login_required
def delete_report(report_id):
    report_service.delete_draft(g.user, report_id)
    return success({"deleted": True})


@blueprint.post("/reports/<report_id>/submit")
@login_required
def submit(report_id):
    workflow_service.apply_transition(g.user, report_id, "submit")
    return success(report_service.get_document(g.user, report_id))


@blueprint.post("/reports/<report_id>/note")
@login_required
def note(report_id):
    workflow_service.apply_transition(g.user, report_id, "note")
    return success(report_service.get_document(g.user, report_id))


@blueprint.post("/reports/<report_id>/approve")
@login_required
def approve(report_id):
    workflow_service.apply_transition(g.user, report_id, "approve")
    return success(report_service.get_document(g.user, report_id))


@blueprint.post("/reports/<report_id>/return")
@login_required
def return_report(report_id):
    data = RETURN_SCHEMA.validate(json_body())
    workflow_service.return_report(g.user, report_id, data["remarks"])
    return success({"status": "draft"})


@blueprint.get("/reports/<report_id>/pdf")
@login_required
def export_pdf(report_id):
    report = access.load_viewable(g.user, report_id)
    document = document_service.build_document(report)
    content = pdf_service.render_report(document)
    audit_service.log("report.exported", "reports", report_id)
    disposition = "attachment" if request.args.get("download") == "1" else "inline"
    headers = {"Content-Disposition": '%s; filename="%s"' % (disposition, pdf_service.file_name(document))}
    return Response(content, mimetype="application/pdf", headers=headers)


@blueprint.get("/report-signatures/<signature_id>/image")
@login_required
def signature_image(signature_id):
    signature = workflow_repository.find_signature(signature_id)
    if not signature or not signature["signature_key"]:
        raise NotFoundError("No signature image.")
    access.load_viewable(g.user, signature["report_id"])
    return send_file(get_storage().read_path(signature["signature_key"]), mimetype="image/png", max_age=0)
