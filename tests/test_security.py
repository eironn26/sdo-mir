from .support import PASSWORD, ApiClient, AppTestCase, minimal_pdf


class AuthenticationTests(AppTestCase):
    def test_login_rejects_wrong_password_with_generic_message(self):
        client = ApiClient(self.app)
        response = client.login("eps@test.ph", "wrong-password")
        self.assertEqual(response.status_code, 401)
        self.assertEqual(response.get_json()["error"]["message"], "Incorrect email or password.")

    def test_unknown_email_is_indistinguishable(self):
        response = ApiClient(self.app).login("nobody@test.ph", PASSWORD)
        self.assertEqual(response.status_code, 401)

    def test_login_is_rate_limited(self):
        client = ApiClient(self.app)
        statuses = [client.login("eps@test.ph", "bad-%d" % index).status_code for index in range(10)]
        self.assertEqual(statuses[-1], 429)

    def test_protected_routes_require_login(self):
        client = ApiClient(self.app)
        self.assertEqual(client.request("get", "/reports").status_code, 401)
        self.assertEqual(client.request("get", "/catalog").status_code, 401)

    def test_csrf_token_is_required_for_unsafe_methods(self):
        client = self.session("eps@test.ph")
        client.csrf = "forged"
        response = client.request("post", "/reports", {"period_start": "2026-09-01", "period_end": "2026-09-30", "position_id": self.positions["EPS"]})
        self.assertEqual(response.status_code, 403)

    def test_password_hash_is_never_returned(self):
        client = self.session("eps@test.ph")
        body = client.request("get", "/auth/me").get_data(as_text=True)
        self.assertNotIn("password_hash", body)
        self.assertNotIn("pbkdf2", body)

    def test_error_responses_hide_internals(self):
        client = self.session("eps@test.ph")
        response = client.request("get", "/reports/not-a-real-id")
        self.assertEqual(response.status_code, 404)
        self.assertNotIn("Traceback", response.get_data(as_text=True))


class AuthorizationTests(AppTestCase):
    def test_only_admin_can_manage_users_and_catalog(self):
        employee = self.session("eps@test.ph")
        self.assertEqual(employee.request("get", "/users").status_code, 403)
        self.assertEqual(employee.request("post", "/admin/schools", {"name": "Rogue School", "category": "school"}).status_code, 403)
        admin = self.session("admin@test.ph")
        self.assertEqual(admin.request("get", "/users").status_code, 200)
        created = admin.request("post", "/admin/schools", {"name": "Added School", "category": "school"})
        self.assertEqual(created.status_code, 201)

    def test_employee_cannot_see_another_employees_report(self):
        owner = self.session("eps@test.ph")
        document = self.create_report(owner)
        other = self.session("psds@test.ph")
        self.assertEqual(other.request("get", "/reports/%s" % document["report"]["id"]).status_code, 404)
        self.assertEqual(other.request("get", "/reports").get_json()["meta"]["total"], 0)

    def test_reviewer_cannot_see_drafts(self):
        owner = self.session("eps@test.ph")
        document = self.create_report(owner)
        reviewer = self.session("chief@test.ph")
        self.assertEqual(reviewer.request("get", "/reports/%s" % document["report"]["id"]).status_code, 404)

    def test_admin_cannot_modify_someone_elses_draft(self):
        owner = self.session("eps@test.ph")
        document = self.create_report(owner)
        admin = self.session("admin@test.ph")
        self.assertEqual(admin.request("put", "/reports/%s/content" % document["report"]["id"], self.content_payload(document, [])).status_code, 404)

    def test_admin_cannot_remove_own_admin_role(self):
        admin = self.session("admin@test.ph")
        me = admin.request("get", "/auth/me").get_json()["data"]["user"]
        payload = {"email": me["email"], "full_name": me["full_name"], "role": "employee", "position_id": None, "is_active": True}
        self.assertEqual(admin.request("put", "/users/%s" % me["id"], payload).status_code, 403)

    def test_deactivated_user_loses_access(self):
        admin = self.session("admin@test.ph")
        employee = self.session("psds@test.ph")
        target = next(user for user in admin.request("get", "/users").get_json()["data"] if user["email"] == "psds@test.ph")
        payload = {"email": target["email"], "full_name": target["full_name"], "role": "employee", "position_id": target["position_id"], "is_active": False}
        self.assertEqual(admin.request("put", "/users/%s" % target["id"], payload).status_code, 200)
        self.assertEqual(employee.request("get", "/reports").status_code, 401)

    def test_media_requires_authentication(self):
        owner = self.session("eps@test.ph")
        document = self.create_report(owner)
        report_id = document["report"]["id"]
        owner.request("put", "/reports/%s/content" % report_id, self.content_payload(document, [self.sample_row()]))
        mov = owner.upload("/reports/%s/rows/%s/mov" % (report_id, self.sample_row()["id"]), "plan.pdf", minimal_pdf()).get_json()["data"]
        self.assertEqual(ApiClient(self.app).request("get", "/mov/%s/file" % mov["id"]).status_code, 401)
        self.assertEqual(self.session("psds@test.ph").request("get", "/mov/%s/file" % mov["id"]).status_code, 404)
