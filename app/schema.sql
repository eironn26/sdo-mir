CREATE TABLE IF NOT EXISTS roles (
    id TEXT PRIMARY KEY,
    code TEXT NOT NULL UNIQUE CHECK (code IN ('employee', 'reviewer', 'approver', 'admin')),
    name TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS positions (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL UNIQUE COLLATE NOCASE,
    is_reportable INTEGER NOT NULL DEFAULT 0 CHECK (is_reportable IN (0, 1)),
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS users (
    id TEXT PRIMARY KEY,
    email TEXT NOT NULL UNIQUE COLLATE NOCASE,
    full_name TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    role_id TEXT NOT NULL REFERENCES roles (id),
    position_id TEXT REFERENCES positions (id),
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    must_change_password INTEGER NOT NULL DEFAULT 0 CHECK (must_change_password IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_users_role ON users (role_id);

CREATE TABLE IF NOT EXISTS user_signatures (
    user_id TEXT PRIMARY KEY REFERENCES users (id) ON DELETE CASCADE,
    storage_key TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS schools (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL UNIQUE COLLATE NOCASE,
    school_code TEXT UNIQUE,
    category TEXT NOT NULL DEFAULT 'school' CHECK (category IN ('school', 'office', 'venue')),
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS kr_categories (
    id TEXT PRIMARY KEY,
    code TEXT NOT NULL UNIQUE COLLATE NOCASE,
    title TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS activities (
    id TEXT PRIMARY KEY,
    kr_category_id TEXT NOT NULL REFERENCES kr_categories (id),
    description TEXT NOT NULL,
    output_template TEXT NOT NULL DEFAULT '',
    mov_guidance TEXT NOT NULL DEFAULT '',
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (kr_category_id, description)
);
CREATE INDEX IF NOT EXISTS idx_activities_kr ON activities (kr_category_id, sort_order);

CREATE TABLE IF NOT EXISTS activity_quantity_fields (
    id TEXT PRIMARY KEY,
    activity_id TEXT NOT NULL REFERENCES activities (id) ON DELETE CASCADE,
    label TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1))
);
CREATE INDEX IF NOT EXISTS idx_quantity_fields_activity ON activity_quantity_fields (activity_id, sort_order);

CREATE TABLE IF NOT EXISTS reporting_periods (
    id TEXT PRIMARY KEY,
    label TEXT NOT NULL,
    start_date TEXT NOT NULL,
    end_date TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    CHECK (end_date >= start_date),
    UNIQUE (start_date, end_date)
);

CREATE TABLE IF NOT EXISTS settings (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS reports (
    id TEXT PRIMARY KEY,
    owner_id TEXT NOT NULL REFERENCES users (id),
    position_id TEXT NOT NULL REFERENCES positions (id),
    division_office TEXT NOT NULL,
    period_start TEXT NOT NULL,
    period_end TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'submitted', 'noted', 'approved')),
    version INTEGER NOT NULL DEFAULT 1,
    lock_version INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    CHECK (period_end >= period_start),
    UNIQUE (owner_id, period_start, period_end)
);
CREATE INDEX IF NOT EXISTS idx_reports_owner ON reports (owner_id, updated_at);
CREATE INDEX IF NOT EXISTS idx_reports_status ON reports (status, updated_at);

CREATE TABLE IF NOT EXISTS report_rows (
    id TEXT PRIMARY KEY,
    report_id TEXT NOT NULL REFERENCES reports (id) ON DELETE CASCADE,
    kr_category_id TEXT NOT NULL REFERENCES kr_categories (id),
    activity_id TEXT REFERENCES activities (id),
    activity_text TEXT NOT NULL DEFAULT '',
    activity_date TEXT,
    output_text TEXT NOT NULL DEFAULT '',
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_report_rows_report ON report_rows (report_id, sort_order);

CREATE TABLE IF NOT EXISTS report_row_venues (
    row_id TEXT NOT NULL REFERENCES report_rows (id) ON DELETE CASCADE,
    school_id TEXT NOT NULL REFERENCES schools (id),
    sort_order INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (row_id, school_id)
);

CREATE TABLE IF NOT EXISTS report_row_quantities (
    row_id TEXT NOT NULL REFERENCES report_rows (id) ON DELETE CASCADE,
    quantity_field_id TEXT NOT NULL REFERENCES activity_quantity_fields (id),
    value INTEGER NOT NULL CHECK (value >= 0),
    PRIMARY KEY (row_id, quantity_field_id)
);

CREATE TABLE IF NOT EXISTS mov_files (
    id TEXT PRIMARY KEY,
    row_id TEXT NOT NULL REFERENCES report_rows (id) ON DELETE CASCADE,
    original_name TEXT NOT NULL,
    extension TEXT NOT NULL,
    mime_type TEXT NOT NULL,
    size_bytes INTEGER NOT NULL CHECK (size_bytes > 0),
    sha256 TEXT NOT NULL,
    storage_key TEXT NOT NULL UNIQUE,
    uploaded_by TEXT NOT NULL REFERENCES users (id),
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_mov_files_row ON mov_files (row_id);

CREATE TABLE IF NOT EXISTS report_signatures (
    id TEXT PRIMARY KEY,
    report_id TEXT NOT NULL REFERENCES reports (id) ON DELETE CASCADE,
    report_version INTEGER NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('prepared', 'noted', 'approved')),
    signer_id TEXT NOT NULL REFERENCES users (id),
    signer_name TEXT NOT NULL,
    signer_position TEXT NOT NULL,
    signature_key TEXT,
    content_hash TEXT NOT NULL,
    signed_at TEXT NOT NULL,
    UNIQUE (report_id, report_version, role)
);

CREATE TABLE IF NOT EXISTS report_status_history (
    id TEXT PRIMARY KEY,
    report_id TEXT NOT NULL REFERENCES reports (id) ON DELETE CASCADE,
    report_version INTEGER NOT NULL,
    from_status TEXT,
    to_status TEXT NOT NULL,
    actor_id TEXT NOT NULL REFERENCES users (id),
    remarks TEXT,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_status_history_report ON report_status_history (report_id, created_at);

CREATE TABLE IF NOT EXISTS audit_logs (
    id TEXT PRIMARY KEY,
    user_id TEXT REFERENCES users (id),
    action TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id TEXT,
    metadata TEXT,
    ip_address TEXT,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_audit_entity ON audit_logs (entity_type, entity_id, created_at);
CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_logs (created_at);
