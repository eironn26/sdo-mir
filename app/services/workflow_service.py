from dataclasses import dataclass

from ..db import transaction
from ..errors import ConflictError, ForbiddenError, ValidationError
from ..repositories import reports as reports_repository
from ..repositories import users as users_repository
from ..repositories import workflow as workflow_repository
from ..storage.file_storage import get_storage
from . import access, audit_service, catalog_service, document_service


@dataclass(frozen=True)
class Transition:
    action: str
    from_status: str
    to_status: str
    actor_role: str
    signature_role: str | None
    bumps_version: bool = False


TRANSITIONS = {
    "submit": Transition("report.submitted", "draft", "submitted", "owner", "prepared"),
    "note": Transition("report.noted", "submitted", "noted", "reviewer", "noted"),
    "approve": Transition("report.approved", "noted", "approved", "approver", "approved"),
}

RETURN_ROLE_BY_STATUS = {"submitted": "reviewer", "noted": "approver"}


def submission_errors(document, require_mov):
    report = document["report"]
    errors = {}
    if not document["rows"]:
        errors["rows"] = "Add at least one accomplishment before submitting."
    for row in document["rows"]:
        prefix = "rows.%s." % row["id"]
        if not row["activity_id"]:
            errors[prefix + "activity_id"] = "Select an activity."
        if not row["activity_date"]:
            errors[prefix + "activity_date"] = "Select the date."
        elif not report["period_start"] <= row["activity_date"] <= report["period_end"]:
            errors[prefix + "activity_date"] = "The date must fall within the reporting period."
        if not row["venues"]:
            errors[prefix + "school_ids"] = "Select at least one school or venue."
        if not row["output_text"].strip():
            errors[prefix + "output_text"] = "Describe the output or immediate outcome."
        if require_mov and not row["mov_files"]:
            errors[prefix + "mov_files"] = "Attach at least one means of verification."
    return errors


def copy_signature_image(signer, report_id):
    source_key = users_repository.signature_key(signer["id"])
    if not source_key:
        return None
    storage = get_storage()
    extension = source_key.rsplit(".", 1)[-1]
    return storage.save("report-signatures/%s" % report_id, extension, storage.read_path(source_key).read_bytes())


def authorize(user, report, transition):
    if transition.actor_role == "owner":
        if report["owner_id"] != user["id"]:
            raise ForbiddenError("Only the report owner can submit this report.")
    elif user["role"] != transition.actor_role or report["owner_id"] == user["id"]:
        raise ForbiddenError("You are not allowed to perform this action on this report.")


def apply_transition(user, report_id, name, remarks=None):
    transition = TRANSITIONS[name]
    report = access.load_viewable(user, report_id)
    authorize(user, report, transition)
    if report["status"] != transition.from_status:
        raise ConflictError("This report is no longer %s." % transition.from_status)
    document = document_service.build_document(report)
    if name == "submit":
        errors = submission_errors(document, catalog_service.read_settings()["require_mov_on_submit"])
        if errors:
            raise ValidationError(errors, "The report is incomplete.")
    signature_key = copy_signature_image(user, report_id)
    try:
        with transaction():
            if not reports_repository.transition(report_id, transition.from_status, transition.to_status, False):
                raise ConflictError("This report was changed by someone else. Reload and try again.")
            workflow_repository.insert_signature(
                report_id, report["version"], transition.signature_role, user, signature_key, document_service.content_fingerprint(document)
            )
            workflow_repository.insert_history(report_id, report["version"], transition.from_status, transition.to_status, user["id"], remarks)
            audit_service.log(transition.action, "reports", report_id, {"version": report["version"]})
    except BaseException:
        if signature_key:
            get_storage().delete(signature_key)
        raise


def return_report(user, report_id, remarks):
    report = access.load_viewable(user, report_id)
    required_role = RETURN_ROLE_BY_STATUS.get(report["status"])
    if not required_role or user["role"] != required_role or report["owner_id"] == user["id"]:
        raise ForbiddenError("You cannot return this report.")
    with transaction():
        if not reports_repository.transition(report_id, report["status"], "draft", True):
            raise ConflictError("This report was changed by someone else. Reload and try again.")
        workflow_repository.insert_history(report_id, report["version"], report["status"], "draft", user["id"], remarks)
        audit_service.log("report.returned", "reports", report_id, {"from": report["status"], "remarks": remarks})
