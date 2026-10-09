from ..errors import ForbiddenError, NotFoundError
from ..repositories import reports as reports_repository
from ..repositories.reports import VISIBLE_STATUSES


def can_view(user, report):
    return report["owner_id"] == user["id"] or report["status"] in VISIBLE_STATUSES[user["role"]]


def load_viewable(user, report_id):
    report = reports_repository.find(report_id)
    if not report or not can_view(user, report):
        raise NotFoundError("Report not found.")
    return report


def load_editable(user, report_id):
    report = load_viewable(user, report_id)
    if report["owner_id"] != user["id"]:
        raise ForbiddenError("Only the report owner can change this report.")
    if report["status"] != "draft":
        raise ForbiddenError("This report is locked because it is no longer a draft.")
    return report
