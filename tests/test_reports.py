from app.repositories.base import fetch_all

from .support import AppTestCase, minimal_docx, minimal_pdf


class ReportContentTests(AppTestCase):
    def setUp(self):
        super().setUp()
        self.owner = self.session("eps@test.ph")
        self.document = self.create_report(self.owner)
        self.report_id = self.document["report"]["id"]
        self.row = self.sample_row()

    def save(self, rows, document=None):
        document = document or self.owner.request("get", "/reports/%s" % self.report_id).get_json()["data"]
        return self.owner.request("put", "/reports/%s/content" % self.report_id, self.content_payload(document, rows))

    def test_catalog_contains_exact_reference_activities(self):
        catalog = self.owner.request("get", "/catalog").get_json()["data"]
        self.assertEqual([category["code"] for category in catalog["kr_categories"]], ["KR-1", "KR-2", "KR-3", "KR-4", "KR-5"])
        self.assertEqual([len(category["activities"]) for category in catalog["kr_categories"]], [4, 4, 4, 4, 0])
        first = catalog["kr_categories"][0]["activities"][0]
        self.assertEqual(
            first["description"],
            "Conducted pre-conference, classroom observation, and post-conference coaching to school heads and teachers on instructional leadership and delivery",
        )
        self.assertEqual([field["label"] for field in first["quantity_fields"]], ["Schools observed", "Personnel coached"])

    def test_report_header_defaults(self):
        report = self.document["report"]
        self.assertEqual(report["owner_name"], "Elena EPS")
        self.assertEqual(report["position_name"], "EPS")
        self.assertEqual(report["division_office"], "SDO Muntinlupa")
        self.assertEqual(report["status"], "draft")

    def test_position_must_be_eps_or_psds(self):
        response = self.owner.request("post", "/reports", {"period_start": "2026-10-01", "period_end": "2026-10-31", "position_id": self.positions["ASDS"]})
        self.assertEqual(response.status_code, 422)

    def test_end_date_before_start_date_is_rejected(self):
        response = self.owner.request("post", "/reports", {"period_start": "2026-10-31", "period_end": "2026-10-01", "position_id": self.positions["EPS"]})
        self.assertEqual(response.status_code, 422)
        self.assertIn("period_end", response.get_json()["error"]["details"])

    def test_overlapping_periods_are_rejected(self):
        response = self.owner.request("post", "/reports", {"period_start": "2026-09-15", "period_end": "2026-10-15", "position_id": self.positions["EPS"]})
        self.assertEqual(response.status_code, 409)

    def test_save_roundtrip_preserves_rows_venues_quantities(self):
        self.assertEqual(self.save([self.row]).status_code, 200)
        stored = self.owner.request("get", "/reports/%s" % self.report_id).get_json()["data"]["rows"][0]
        self.assertEqual(stored["activity_text"][:9], "Conducted")
        self.assertEqual([venue["name"] for venue in stored["venues"]], ["Test School A", "Test School B"])
        self.assertEqual(sorted(item["value"] for item in stored["quantities"]), [12, 30])

    def test_stale_lock_version_is_rejected(self):
        stale = self.owner.request("get", "/reports/%s" % self.report_id).get_json()["data"]
        self.assertEqual(self.save([self.row], stale).status_code, 200)
        self.assertEqual(self.save([self.row], stale).status_code, 409)

    def test_invalid_references_are_rejected(self):
        unknown = "99999999-9999-4999-8999-999999999999"
        for overrides in ({"activity_id": unknown}, {"school_ids": [unknown]}, {"kr_category_id": unknown}, {"quantities": {unknown: 3}}):
            self.assertEqual(self.save([{**self.row, **overrides}]).status_code, 422, overrides)

    def test_activity_must_belong_to_row_category(self):
        other = fetch_category_other_than(self, self.row["kr_category_id"])
        self.assertEqual(self.save([{**self.row, "kr_category_id": other}]).status_code, 422)

    def test_negative_and_non_integer_quantities_are_rejected(self):
        for value in (-1, 1.5, "7"):
            self.assertEqual(self.save([{**self.row, "quantities": {self.fields[0]: value}}]).status_code, 422)

    def test_removed_rows_delete_their_files(self):
        self.save([self.row])
        mov = self.owner.upload("/reports/%s/rows/%s/mov" % (self.report_id, self.row["id"]), "plan.pdf", minimal_pdf()).get_json()["data"]
        stored = list(self.app.config["STORAGE_ROOT"] and __import__("pathlib").Path(self.app.config["STORAGE_ROOT"]).rglob("*.pdf"))
        self.assertEqual(len(stored), 1)
        self.assertEqual(self.save([]).status_code, 200)
        self.assertEqual(list(__import__("pathlib").Path(self.app.config["STORAGE_ROOT"]).rglob("*.pdf")), [])
        self.assertEqual(self.owner.request("get", "/mov/%s/file" % mov["id"]).status_code, 404)


def fetch_category_other_than(case, category_id):
    with case.app.app_context():
        return next(row["id"] for row in fetch_all("SELECT id FROM kr_categories") if row["id"] != category_id)


class MovUploadTests(AppTestCase):
    def setUp(self):
        super().setUp()
        self.owner = self.session("eps@test.ph")
        self.document = self.create_report(self.owner)
        self.report_id = self.document["report"]["id"]
        self.row = self.sample_row()
        self.owner.request("put", "/reports/%s/content" % self.report_id, self.content_payload(self.document, [self.row]))
        self.path = "/reports/%s/rows/%s/mov" % (self.report_id, self.row["id"])

    def test_valid_files_upload_download_and_delete(self):
        pdf = self.owner.upload(self.path, "Supervisory Plan.pdf", minimal_pdf())
        docx = self.owner.upload(self.path, "report.docx", minimal_docx())
        self.assertEqual((pdf.status_code, docx.status_code), (201, 201))
        mov = pdf.get_json()["data"]
        self.assertTrue(mov["previewable"])
        download = self.owner.request("get", "/mov/%s/file?download=1" % mov["id"])
        self.assertEqual(download.data, minimal_pdf())
        self.assertIn("attachment", download.headers["Content-Disposition"])
        self.assertEqual(download.headers["X-Content-Type-Options"], "nosniff")
        self.assertEqual(self.owner.request("delete", "/mov/%s" % mov["id"]).status_code, 200)
        self.assertEqual(self.owner.request("get", "/mov/%s/file" % mov["id"]).status_code, 404)

    def test_executables_and_mismatched_content_are_rejected(self):
        for name, content in (("malware.exe", b"MZ\x90\x00"), ("page.html", b"<script>alert(1)</script>"), ("fake.pdf", b"MZ\x90\x00 not a pdf"), ("fake.png", b"%PDF-1.4"), ("shell.php.pdf", b"<?php echo 1;")):
            response = self.owner.upload(self.path, name, content)
            self.assertEqual(response.status_code, 422, name)

    def test_oversized_file_is_rejected(self):
        response = self.owner.upload(self.path, "big.pdf", minimal_pdf() + b"0" * (11 * 1024 * 1024))
        self.assertEqual(response.status_code, 422)

    def test_path_traversal_in_filename_is_neutralised(self):
        mov = self.owner.upload(self.path, "../../etc/passwd.pdf", minimal_pdf()).get_json()["data"]
        self.assertEqual(mov["original_name"], "passwd.pdf")

    def test_only_owner_can_upload(self):
        other = self.session("psds@test.ph")
        self.assertEqual(other.upload(self.path, "x.pdf", minimal_pdf()).status_code, 404)

    def test_upload_to_unknown_row_is_rejected(self):
        response = self.owner.upload("/reports/%s/rows/%s/mov" % (self.report_id, "22222222-2222-4222-8222-222222222222"), "x.pdf", minimal_pdf())
        self.assertEqual(response.status_code, 404)
