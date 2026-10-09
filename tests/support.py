import io
import tempfile
import unittest
import zipfile
from functools import partial
from pathlib import Path
from unittest.mock import patch

from werkzeug.security import generate_password_hash

from app import create_app, seed
from app.config import Config
from app.repositories import catalog as catalog_repository
from app.repositories.base import fetch_all, fetch_one
from app.security import limiter
from app.services import user_service

PASSWORD = "Sup3rSecret!x"


def minimal_pdf():
    return b"%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF"


def minimal_docx():
    buffer = io.BytesIO()
    with zipfile.ZipFile(buffer, "w") as archive:
        archive.writestr("[Content_Types].xml", "<Types/>")
        archive.writestr("word/document.xml", "<w:document/>")
    return buffer.getvalue()


class ApiClient:
    def __init__(self, app):
        self.client = app.test_client()
        self.csrf = self.client.get("/api/v1/auth/me").get_json()["data"]["csrf_token"]

    def request(self, method, path, payload=None, **kwargs):
        headers = {"X-CSRF-Token": self.csrf}
        if payload is not None:
            kwargs["json"] = payload
        return getattr(self.client, method)("/api/v1" + path, headers=headers, **kwargs)

    def login(self, email, password=PASSWORD):
        response = self.request("post", "/auth/login", {"email": email, "password": password})
        if response.status_code == 200:
            self.csrf = response.get_json()["data"]["csrf_token"]
        return response

    def upload(self, path, name, content):
        return self.request("post", path, data={"file": (io.BytesIO(content), name)}, content_type="multipart/form-data")


class AppTestCase(unittest.TestCase):
    def setUp(self):
        limiter.events.clear()
        fast_hash = patch("app.services.auth_service.generate_password_hash", partial(generate_password_hash, method="pbkdf2:sha256:1000"))
        fast_hash.start()
        self.addCleanup(fast_hash.stop)
        self.directory = tempfile.TemporaryDirectory()
        root = Path(self.directory.name)
        self.app = create_app(Config("test-secret", root / "db.sqlite3", root / "files", root / "dist", False, 8, 30 * 1024 * 1024, "test"))
        self.app.config["TESTING"] = True
        with self.app.app_context():
            seed.seed_reference_data()
            catalog_repository.insert("schools", {"name": "Test School A", "school_code": "900001", "category": "school", "is_active": 1})
            catalog_repository.insert("schools", {"name": "Test School B", "school_code": "900002", "category": "school", "is_active": 1})
            position = {row["name"]: row["id"] for row in fetch_all("SELECT id, name FROM positions")}
            self.positions = position
            for email, name, role, position_name in (
                ("admin@test.ph", "Ada Admin", "admin", None),
                ("eps@test.ph", "Elena EPS", "employee", "EPS"),
                ("psds@test.ph", "Pedro PSDS", "employee", "PSDS"),
                ("chief@test.ph", "Carla Chief", "reviewer", "CID Chief"),
                ("sds@test.ph", "Sergio SDS", "approver", "Schools Division Superintendent"),
            ):
                user_service.create_user({"email": email, "full_name": name, "role": role, "position_id": position.get(position_name), "password": PASSWORD})
            self.schools = [row["id"] for row in fetch_all("SELECT id FROM schools WHERE name LIKE 'Test School%' ORDER BY name")]
            self.activity = fetch_one(
                "SELECT a.id, a.kr_category_id FROM activities a JOIN kr_categories k ON k.id = a.kr_category_id WHERE k.code = 'KR-1' ORDER BY a.sort_order"
            )
            self.fields = [row["id"] for row in fetch_all("SELECT id FROM activity_quantity_fields WHERE activity_id = ? ORDER BY sort_order", (self.activity["id"],))]

    def tearDown(self):
        self.directory.cleanup()

    def session(self, email):
        client = ApiClient(self.app)
        self.assertEqual(client.login(email).status_code, 200)
        return client

    def create_report(self, client, start="2026-09-01", end="2026-09-30"):
        response = client.request("post", "/reports", {"period_start": start, "period_end": end, "position_id": self.positions["EPS"]})
        self.assertEqual(response.status_code, 201, response.get_data(as_text=True))
        return response.get_json()["data"]

    def content_payload(self, document, rows):
        report = document["report"]
        return {
            "lock_version": report["lock_version"],
            "position_id": report["position_id"],
            "division_office": report["division_office"],
            "period_start": report["period_start"],
            "period_end": report["period_end"],
            "rows": rows,
        }

    def sample_row(self, row_id="11111111-1111-4111-8111-111111111111", **overrides):
        row = {
            "id": row_id,
            "kr_category_id": self.activity["kr_category_id"],
            "activity_id": self.activity["id"],
            "activity_date": "2026-09-10",
            "school_ids": [self.schools[0], self.schools[1]],
            "quantities": {self.fields[0]: 12, self.fields[1]: 30},
            "output_text": "Observed 12 schools; coached 30 personnel.",
        }
        row.update(overrides)
        return row
