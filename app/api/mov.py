from flask import Blueprint, g, request, send_file

from ..security import login_required
from ..services import mov_service
from .http import success

blueprint = Blueprint("mov", __name__, url_prefix="/api/v1")

INLINE_EXTENSIONS = {"pdf", "png", "jpg", "jpeg"}


@blueprint.post("/reports/<report_id>/rows/<row_id>/mov")
@login_required
def upload_mov(report_id, row_id):
    return success(mov_service.upload(g.user, report_id, row_id, request.files.get("file")), 201)


@blueprint.get("/mov/<mov_id>/file")
@login_required
def download_mov(mov_id):
    mov, path = mov_service.open_file(g.user, mov_id)
    inline = request.args.get("download") != "1" and mov["extension"] in INLINE_EXTENSIONS
    return send_file(path, mimetype=mov["mime_type"], as_attachment=not inline, download_name=mov["original_name"], max_age=0)


@blueprint.delete("/mov/<mov_id>")
@login_required
def delete_mov(mov_id):
    mov_service.delete(g.user, mov_id)
    return success({"deleted": True})
