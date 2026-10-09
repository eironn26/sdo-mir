import hashlib

from ..db import transaction
from ..errors import NotFoundError, ValidationError
from ..repositories import mov as mov_repository
from ..repositories import report_rows as rows_repository
from ..security import limiter
from ..storage.file_storage import get_storage
from ..storage.file_validation import inspect_upload
from . import access, audit_service, catalog_service, document_service

MAX_FILES_PER_ROW = 10


def upload(user, report_id, row_id, uploaded):
    access.load_editable(user, report_id)
    row = rows_repository.find(row_id)
    if not row or row["report_id"] != report_id:
        raise NotFoundError("Save the accomplishment row before attaching files.")
    limiter.hit("upload:%s" % user["id"], limit=60, window_seconds=60)
    if mov_repository.count_for_row(row_id) >= MAX_FILES_PER_ROW:
        raise ValidationError({"file": "Each accomplishment can have at most %d files." % MAX_FILES_PER_ROW})
    max_bytes = catalog_service.read_settings()["max_upload_mb"] * 1024 * 1024
    if uploaded is None:
        raise ValidationError({"file": "Select a file to upload."})
    content = uploaded.stream.read(max_bytes + 1)
    inspected = inspect_upload(uploaded.filename, content, max_bytes)
    storage = get_storage()
    key = storage.save(report_id, inspected.extension, content)
    try:
        with transaction():
            mov_id = mov_repository.insert(row_id, inspected, len(content), hashlib.sha256(content).hexdigest(), key, user["id"])
            audit_service.log("mov.uploaded", "mov_files", mov_id, {"report_id": report_id, "name": inspected.display_name})
    except BaseException:
        storage.delete(key)
        raise
    return document_service.present_mov(mov_repository.find(mov_id))


def delete(user, mov_id):
    mov = mov_repository.find(mov_id)
    if not mov:
        raise NotFoundError("File not found.")
    access.load_editable(user, mov["report_id"])
    with transaction():
        mov_repository.delete(mov_id)
        audit_service.log("mov.deleted", "mov_files", mov_id, {"report_id": mov["report_id"], "name": mov["original_name"]})
    get_storage().delete(mov["storage_key"])


def open_file(user, mov_id):
    mov = mov_repository.find(mov_id)
    if not mov:
        raise NotFoundError("File not found.")
    access.load_viewable(user, mov["report_id"])
    return mov, get_storage().read_path(mov["storage_key"])
