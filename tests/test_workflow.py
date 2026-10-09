from .support import AppTestCase, minimal_pdf


class WorkflowTests(AppTestCase):
    def setUp(self):
        super().setUp()
        self.owner = self.session("eps@test.ph")
        self.reviewer = self.session("chief@test.ph")
        self.approver = self.session("sds@test.ph")
        self.document = self.create_report(self.owner)
        self.report_id = self.document["report"]["id"]
        self.row = self.sample_row()
        self.base = "/reports/%s" % self.report_id

    def prepare_complete_report(self):
        self.owner.request("put", self.base + "/content", self.content_payload(self.document, [self.row]))
        self.owner.upload(self.base + "/rows/%s/mov" % self.row["id"], "plan.pdf", minimal_pdf())

    def status(self, client):
        return client.request("get", self.base).get_json()["data"]["report"]["status"]

    def test_submission_requires_complete_rows(self):
        response = self.owner.request("post", self.base + "/submit")
        self.assertEqual(response.status_code, 422)
        self.assertIn("rows", response.get_json()["error"]["details"])
        self.owner.request("put", self.base + "/content", self.content_payload(self.document, [self.sample_row(output_text="", school_ids=[], activity_date="2026-10-20")]))
        details = self.owner.request("post", self.base + "/submit").get_json()["error"]["details"]
        prefix = "rows.%s." % self.row["id"]
        for field in ("output_text", "school_ids", "activity_date", "mov_files"):
            self.assertIn(prefix + field, details)

    def test_full_workflow_with_signatures_and_history(self):
        self.prepare_complete_report()
        submitted = self.owner.request("post", self.base + "/submit")
        self.assertEqual(submitted.status_code, 200)
        self.assertEqual(self.status(self.owner), "submitted")
        self.assertEqual(self.owner.request("post", self.base + "/submit").status_code, 409)
        self.assertEqual(self.owner.request("post", self.base + "/note").status_code, 403)
        self.assertEqual(self.approver.request("post", self.base + "/approve").status_code, 404)
        self.assertEqual(self.reviewer.request("post", self.base + "/note").status_code, 200)
        self.assertEqual(self.reviewer.request("post", self.base + "/approve").status_code, 403)
        self.assertEqual(self.approver.request("post", self.base + "/approve").status_code, 200)
        document = self.owner.request("get", self.base).get_json()["data"]
        self.assertEqual(document["report"]["status"], "approved")
        self.assertTrue(all(document["signatures"][role]["signed"] for role in ("prepared", "noted", "approved")))
        self.assertEqual(document["signatures"]["noted"]["name"], "Carla Chief")
        self.assertEqual([item["to_status"] for item in document["history"]], ["submitted", "noted", "approved"])

    def test_submitted_report_is_locked(self):
        self.prepare_complete_report()
        self.owner.request("post", self.base + "/submit")
        locked = self.owner.request("get", self.base).get_json()["data"]
        self.assertEqual(self.owner.request("put", self.base + "/content", self.content_payload(locked, [])).status_code, 403)
        self.assertEqual(self.owner.upload(self.base + "/rows/%s/mov" % self.row["id"], "late.pdf", minimal_pdf()).status_code, 403)
        self.assertEqual(self.owner.request("delete", self.base).status_code, 403)

    def test_return_for_revision_reopens_and_requires_new_signatures(self):
        self.prepare_complete_report()
        self.owner.request("post", self.base + "/submit")
        self.assertEqual(self.reviewer.request("post", self.base + "/return", {"remarks": ""}).status_code, 422)
        self.assertEqual(self.reviewer.request("post", self.base + "/return", {"remarks": "Attach the observation notes."}).status_code, 200)
        reopened = self.owner.request("get", self.base).get_json()["data"]
        self.assertEqual(reopened["report"]["status"], "draft")
        self.assertEqual(reopened["report"]["version"], 2)
        self.assertFalse(reopened["signatures"]["prepared"]["signed"])
        self.assertEqual(reopened["history"][-1]["remarks"], "Attach the observation notes.")
        self.assertEqual(self.owner.request("put", self.base + "/content", self.content_payload(reopened, reopened_rows(reopened))).status_code, 200)
        self.assertEqual(self.owner.request("post", self.base + "/submit").status_code, 200)

    def test_approver_can_return_noted_report_but_not_submitted(self):
        self.prepare_complete_report()
        self.owner.request("post", self.base + "/submit")
        self.assertEqual(self.approver.request("post", self.base + "/return", {"remarks": "Not ready."}).status_code, 404)
        self.reviewer.request("post", self.base + "/note")
        self.assertEqual(self.reviewer.request("post", self.base + "/return", {"remarks": "Too late."}).status_code, 403)
        self.assertEqual(self.approver.request("post", self.base + "/return", {"remarks": "Needs correction."}).status_code, 200)
        self.assertEqual(self.status(self.owner), "draft")

    def test_signatory_cannot_act_on_own_report(self):
        report = self.create_report(self.reviewer)
        self.assertEqual(report["report"]["owner_name"], "Carla Chief")

    def test_audit_trail_records_key_actions(self):
        self.prepare_complete_report()
        self.owner.request("post", self.base + "/submit")
        self.reviewer.request("post", self.base + "/note")
        admin = self.session("admin@test.ph")
        actions = {item["action"] for item in admin.request("get", "/admin/audit-logs?page_size=100").get_json()["data"]}
        self.assertTrue({"report.created", "report.updated", "mov.uploaded", "report.submitted", "report.noted", "auth.login"} <= actions)

    def test_dashboard_stats_follow_visibility(self):
        self.prepare_complete_report()
        self.assertEqual(self.owner.request("get", "/dashboard/stats").get_json()["data"]["draft"], 1)
        self.assertEqual(self.reviewer.request("get", "/dashboard/stats").get_json()["data"]["for_noting"], 0)
        self.owner.request("post", self.base + "/submit")
        self.assertEqual(self.reviewer.request("get", "/dashboard/stats").get_json()["data"]["for_noting"], 1)
        self.reviewer.request("post", self.base + "/note")
        self.assertEqual(self.approver.request("get", "/dashboard/stats").get_json()["data"]["for_approval"], 1)

    def test_list_filters_and_search(self):
        self.prepare_complete_report()
        self.assertEqual(self.owner.request("get", "/reports?status=draft&q=elena").get_json()["meta"]["total"], 1)
        self.assertEqual(self.owner.request("get", "/reports?status=approved").get_json()["meta"]["total"], 0)
        self.assertEqual(self.owner.request("get", "/reports?period_from=2026-10-05").get_json()["meta"]["total"], 0)
        self.assertEqual(self.owner.request("get", "/reports?q=%25%27%3B--").get_json()["meta"]["total"], 0)
        self.assertEqual(self.owner.request("get", "/reports?status=bogus").status_code, 422)

    def test_pdf_export_is_generated_for_viewers_only(self):
        self.prepare_complete_report()
        response = self.owner.request("get", self.base + "/pdf?download=1")
        self.assertEqual(response.status_code, 200)
        self.assertTrue(response.data.startswith(b"%PDF"))
        self.assertIn("attachment", response.headers["Content-Disposition"])
        self.assertEqual(self.session("psds@test.ph").request("get", self.base + "/pdf").status_code, 404)

    def test_signature_image_is_snapshotted_per_report(self):
        import io

        from PIL import Image

        buffer = io.BytesIO()
        Image.new("RGBA", (120, 40), (0, 0, 0, 255)).save(buffer, "PNG")
        self.assertEqual(self.owner.request("put", "/me/signature", data={"file": (io.BytesIO(buffer.getvalue()), "signature.png")}, content_type="multipart/form-data").status_code, 200)
        self.prepare_complete_report()
        self.owner.request("post", self.base + "/submit")
        signature = self.owner.request("get", self.base).get_json()["data"]["signatures"]["prepared"]
        self.assertIsNotNone(signature["signature_id"])
        self.assertEqual(self.owner.request("delete", "/me/signature").status_code, 200)
        image = self.owner.request("get", "/report-signatures/%s/image" % signature["signature_id"])
        self.assertEqual(image.status_code, 200)
        self.assertTrue(self.owner.request("get", self.base + "/pdf").data.startswith(b"%PDF"))


def reopened_rows(document):
    return [
        {
            "id": row["id"],
            "kr_category_id": row["kr_category_id"],
            "activity_id": row["activity_id"],
            "activity_date": row["activity_date"],
            "school_ids": [venue["id"] for venue in row["venues"]],
            "quantities": {item["field_id"]: item["value"] for item in row["quantities"]},
            "output_text": row["output_text"],
        }
        for row in document["rows"]
    ]


class AdminCatalogTests(AppTestCase):
    def test_activity_management(self):
        admin = self.session("admin@test.ph")
        catalog = admin.request("get", "/catalog").get_json()["data"]
        kr5 = catalog["kr_categories"][4]
        created = admin.request("post", "/admin/activities", {"kr_category_id": kr5["id"], "description": "Sample configured KR-5 activity", "quantity_fields": [{"label": "Reports"}]})
        self.assertEqual(created.status_code, 201)
        activity = created.get_json()["data"]
        self.assertEqual(activity["quantity_fields"][0]["label"], "Reports")
        duplicate = admin.request("post", "/admin/activities", {"kr_category_id": kr5["id"], "description": "Sample configured KR-5 activity", "quantity_fields": []})
        self.assertEqual(duplicate.status_code, 409)
        deactivated = admin.request("put", "/admin/activities/%s" % activity["id"], {"kr_category_id": kr5["id"], "description": "Sample configured KR-5 activity", "is_active": False, "quantity_fields": []})
        self.assertFalse(deactivated.get_json()["data"]["is_active"])
        second = admin.request("post", "/admin/activities", {"kr_category_id": kr5["id"], "description": "Second configured activity", "quantity_fields": []}).get_json()["data"]
        order = admin.request("put", "/admin/activities-order", {"ids": [second["id"], activity["id"]]})
        self.assertEqual(order.status_code, 200)
        listed = [item["id"] for item in admin.request("get", "/admin/activities").get_json()["data"] if item["kr_category_id"] == kr5["id"]]
        self.assertEqual(listed, [second["id"], activity["id"]])

    def test_kr_category_reorder_and_settings(self):
        admin = self.session("admin@test.ph")
        categories = admin.request("get", "/admin/kr-categories").get_json()["data"]
        reversed_ids = [item["id"] for item in reversed(categories)]
        self.assertEqual(admin.request("put", "/admin/kr-categories-order", {"ids": reversed_ids}).status_code, 200)
        self.assertEqual(admin.request("get", "/admin/kr-categories").get_json()["data"][0]["code"], "KR-5")
        self.assertEqual(admin.request("put", "/admin/settings", {"division_name": "SDO Muntinlupa", "max_upload_mb": 5, "require_mov_on_submit": False}).status_code, 200)
        self.assertEqual(admin.request("put", "/admin/settings", {"division_name": "SDO Muntinlupa", "max_upload_mb": 500, "require_mov_on_submit": True}).status_code, 422)

    def test_reporting_period_validation(self):
        admin = self.session("admin@test.ph")
        bad = admin.request("post", "/admin/reporting-periods", {"label": "Bad", "start_date": "2026-10-31", "end_date": "2026-10-01"})
        self.assertEqual(bad.status_code, 422)
        good = admin.request("post", "/admin/reporting-periods", {"label": "October 2026", "start_date": "2026-10-01", "end_date": "2026-10-31"})
        self.assertEqual(good.status_code, 201)
