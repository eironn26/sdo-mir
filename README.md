# Monthly Individual Accomplishment Report System — SDO Muntinlupa

Flask + SQLite backend, React + TypeScript frontend (bundled with esbuild), PDF output with ReportLab.

## Run

    pip install -r requirements.txt
    cd frontend && npm install && npm run build && cd ..
    export SECRET_KEY="$(python -c 'import secrets;print(secrets.token_hex(32))')"
    python manage.py init
    python manage.py create-user --email you@deped.gov.ph --name "Full Name" --role admin
    python manage.py import-schools --file schools.csv
    gunicorn wsgi:application

`init` imports the 16 official activities from `reference/*.xlsx` word for word, creates KR-5 as an empty,
admin-configurable table, and seeds roles, positions (EPS and PSDS are the only report-header positions),
and settings. Set `APP_ENV=production` behind HTTPS.

`schools.csv` has one `name,school_id` per line. The official school list was not part of the supplied
files, so none is bundled; only “SDO Muntinlupa Division Office” is seeded as a venue. Schools can also be added in
Administration → Schools & venues.

## Tests

    python -m unittest discover -s tests -t .

API tests cover authentication, CSRF, rate limiting, RBAC, validation, upload security, the full
Draft → Submitted → Noted → Approved workflow, returns, signatures, audit trail, filters, PDF and the administration monitoring endpoints.

## Administration monitoring

Administration → Overview, Users, Reports and Activity log let an administrator monitor users and their work:

- **Overview**: totals for users, reports by status (drafts included), school visits, uploaded files, weekly sign-ins and a 14-day activity chart.
- **Users**: search, filter by role/status, sort by any column; each row shows report counts and last sign-in/activity. **Profile** opens one user's reports, school visits, files and activity.
- **Reports**: every user's reports with status, number of activities/files and submission time; search, filter and sort. The content of a draft stays private to its owner.
- **Activity log**: the audit trail with search, type, date range and sort. Entries are append-only (database triggers reject UPDATE and DELETE on `audit_logs`).

All of this reads existing tables (`users`, `reports`, `visits`, `mov_files`, `audit_logs`); nothing is stored twice. Every endpoint is
`@roles_required("admin")` on the server: `GET /admin/summary`, `/admin/reports-overview`, `/admin/audit-logs`, `/admin/users/<id>/profile`, `/users`.

## Structure

    app/api            HTTP blueprints (thin)
    app/services       business rules and transactions
    app/repositories   SQL access
    app/storage        file storage and upload inspection
    app/validation.py  request schemas
    frontend/src       components, hooks, pages, lib (pure report logic)

## Behaviour notes

- Rows are saved through `PUT /reports/{id}/content` (whole-document save with optimistic `lock_version`);
  MOV files use their own endpoints. Autosave runs 1.5 s after the last change.
- Submission requires, per row: activity, date inside the period, at least one venue, output text, and at
  least one MOV file (the MOV rule can be turned off in Settings).
- Reviewers see submitted, noted and approved reports (not drafts); approvers see noted and approved.
  Nobody can note, approve or return their own report. A returned report becomes a draft with a new version;
  signatures are stored per version with a content hash and a snapshot of the signature image.
- Quantity fields belong to each activity (for example “Schools observed”, “Personnel coached”, “Beneficiaries”)
  and are derived from the `____` blanks in the source Excel files. Activities without blanks have none;
  administrators can add them.
- Print Report and Export PDF both use the server-generated A4 landscape PDF.

## Known limits

- SQLite is the default store; the SQL is plain and portable, but moving to PostgreSQL needs a driver change in `app/db.py`.
- The login/upload rate limiter is in-process; use a shared store if running several workers.
- No antivirus scanning is included; uploads are limited by extension, magic bytes, size, and served with `nosniff`.
- `npm run typecheck` is configured but was not run in the build environment (no network for `@types/react`).
