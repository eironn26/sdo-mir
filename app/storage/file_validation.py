import io
import os
import re
import zipfile
from dataclasses import dataclass

from ..errors import ValidationError

OLE_SIGNATURE = b"\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1"
PNG_SIGNATURE = b"\x89PNG\r\n\x1a\n"
JPEG_SIGNATURE = b"\xff\xd8\xff"
MAX_UNCOMPRESSED_BYTES = 300 * 1024 * 1024
CONTROL_CHARACTERS = re.compile(r"[\x00-\x1f\x7f<>:\"|?*]")


def _is_pdf(data):
    return b"%PDF-" in data[:1024]


def _is_ole(data):
    return data.startswith(OLE_SIGNATURE)


def _is_png(data):
    return data.startswith(PNG_SIGNATURE)


def _is_jpeg(data):
    return data.startswith(JPEG_SIGNATURE)


def _ooxml(folder):
    def check(data):
        try:
            with zipfile.ZipFile(io.BytesIO(data)) as archive:
                names = archive.namelist()
                total = sum(item.file_size for item in archive.infolist())
        except zipfile.BadZipFile:
            return False
        return total <= MAX_UNCOMPRESSED_BYTES and "[Content_Types].xml" in names and any(name.startswith(folder) for name in names)

    return check


@dataclass(frozen=True)
class FileKind:
    mime_type: str
    label: str
    previewable: bool
    matches: callable


FILE_KINDS = {
    "pdf": FileKind("application/pdf", "PDF", True, _is_pdf),
    "doc": FileKind("application/msword", "DOC", False, _is_ole),
    "docx": FileKind("application/vnd.openxmlformats-officedocument.wordprocessingml.document", "DOCX", False, _ooxml("word/")),
    "xls": FileKind("application/vnd.ms-excel", "XLS", False, _is_ole),
    "xlsx": FileKind("application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", "XLSX", False, _ooxml("xl/")),
    "ppt": FileKind("application/vnd.ms-powerpoint", "PPT", False, _is_ole),
    "pptx": FileKind("application/vnd.openxmlformats-officedocument.presentationml.presentation", "PPTX", False, _ooxml("ppt/")),
    "jpg": FileKind("image/jpeg", "JPG", True, _is_jpeg),
    "jpeg": FileKind("image/jpeg", "JPEG", True, _is_jpeg),
    "png": FileKind("image/png", "PNG", True, _is_png),
}


@dataclass(frozen=True)
class InspectedFile:
    display_name: str
    extension: str
    mime_type: str


def sanitize_filename(filename):
    base = os.path.basename((filename or "").replace("\\", "/"))
    cleaned = CONTROL_CHARACTERS.sub("", base).strip(" .")
    return cleaned[-150:] if cleaned else "file"


def inspect_upload(filename, content, max_bytes):
    display_name = sanitize_filename(filename)
    extension = display_name.rsplit(".", 1)[-1].lower() if "." in display_name else ""
    kind = FILE_KINDS.get(extension)
    if kind is None:
        raise ValidationError({"file": "This file type is not allowed. Upload PDF, Word, Excel, PowerPoint, JPG or PNG files."})
    if not content:
        raise ValidationError({"file": "The file is empty."})
    if len(content) > max_bytes:
        raise ValidationError({"file": "The file is larger than %d MB." % (max_bytes // (1024 * 1024))})
    if not kind.matches(content):
        raise ValidationError({"file": "The file content does not match its extension."})
    return InspectedFile(display_name, extension, kind.mime_type)


def is_previewable(extension):
    kind = FILE_KINDS.get(extension)
    return bool(kind and kind.previewable)


def allowed_extensions():
    return sorted(FILE_KINDS)
