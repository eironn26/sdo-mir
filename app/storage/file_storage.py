import uuid
from pathlib import Path

from flask import current_app

from ..errors import NotFoundError


class FileStorage:
    def __init__(self, root):
        self.root = Path(root).resolve()

    def resolve(self, key):
        path = (self.root / key).resolve()
        if not path.is_relative_to(self.root):
            raise NotFoundError()
        return path

    def save(self, namespace, extension, content):
        key = "%s/%s.%s" % (namespace, uuid.uuid4().hex, extension)
        path = self.resolve(key)
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(content)
        return key

    def read_path(self, key):
        path = self.resolve(key)
        if not path.is_file():
            raise NotFoundError("The file is no longer available.")
        return path

    def delete(self, key):
        self.resolve(key).unlink(missing_ok=True)

    def delete_many(self, keys):
        for key in keys:
            self.delete(key)


def get_storage():
    return FileStorage(current_app.config["STORAGE_ROOT"])
