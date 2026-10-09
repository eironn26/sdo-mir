import re
from pathlib import Path

from openpyxl import load_workbook

from .db import new_id, transaction
from .repositories import catalog as catalog_repository
from .repositories.base import execute, fetch_one

REFERENCE_DIR = Path(__file__).resolve().parent.parent / "reference"
BLANK = "____"

ROLES = (("employee", "Report Owner / Employee"), ("reviewer", "Reviewer"), ("approver", "Approver"), ("admin", "Administrator"))

POSITIONS = (
    ("EPS", True),
    ("PSDS", True),
    ("CID Chief", False),
    ("ASDS", False),
    ("Schools Division Superintendent", False),
)

KR_TITLES = {
    1: "Instructional Supervision / Technical Assistance",
    2: "Curriculum Management / Implementation",
    3: "Learning Outcomes / Assessment and Reporting",
    4: "Professional Development / Coaching / Mentoring",
    5: "To be configured",
}

QUANTITY_LABELS = {
    (1, 1): ["Schools observed", "Personnel coached"],
    (1, 2): ["Participants"],
    (1, 3): ["Schools provided with interventions"],
    (2, 4): ["Schools with approved/updated plans"],
    (4, 1): ["Beneficiaries"],
}

DEFAULT_SETTINGS = {"division_name": "SDO Muntinlupa", "max_upload_mb": "10", "require_mov_on_submit": "true"}

DIVISION_OFFICE = "SDO Muntinlupa Division Office"


def read_reference(path):
    sheet = load_workbook(path, data_only=True).worksheets[0]
    rows = list(sheet.iter_rows(min_row=2, values_only=True))
    return [
        {"description": row[0].strip(), "output_template": (row[2] or "").strip(), "mov_guidance": (row[3] or "").strip()}
        for row in rows
        if row[0] and str(row[0]).strip()
    ]


def seed_lookups():
    for code, name in ROLES:
        if not fetch_one("SELECT 1 AS found FROM roles WHERE code = ?", (code,)):
            execute("INSERT INTO roles (id, code, name) VALUES (?, ?, ?)", (new_id(), code, name))
    for name, reportable in POSITIONS:
        if not fetch_one("SELECT 1 AS found FROM positions WHERE name = ?", (name,)):
            catalog_repository.insert("positions", {"name": name, "is_reportable": int(reportable), "is_active": 1})
    for key, value in DEFAULT_SETTINGS.items():
        if key not in catalog_repository.get_settings():
            catalog_repository.put_setting(key, value)
    if not fetch_one("SELECT 1 AS found FROM schools WHERE name = ?", (DIVISION_OFFICE,)):
        catalog_repository.insert("schools", {"name": DIVISION_OFFICE, "school_code": None, "category": "office", "is_active": 1})


def seed_kr_categories():
    ids = {}
    for number, title in KR_TITLES.items():
        code = "KR-%d" % number
        existing = fetch_one("SELECT id FROM kr_categories WHERE code = ?", (code,))
        if existing:
            ids[number] = existing["id"]
        else:
            ids[number] = catalog_repository.insert("kr_categories", {"code": code, "title": title, "sort_order": number, "is_active": 1})
    return ids


def seed_activities(category_ids):
    imported = 0
    for path in sorted(REFERENCE_DIR.glob("KR-*.xlsx")):
        number = int(re.match(r"KR-(\d+)", path.name).group(1))
        for index, item in enumerate(read_reference(path), start=1):
            if fetch_one("SELECT 1 AS found FROM activities WHERE kr_category_id = ? AND description = ?", (category_ids[number], item["description"])):
                continue
            labels = QUANTITY_LABELS.get((number, index), [])
            if item["output_template"].count(BLANK) != len(labels):
                raise ValueError("Quantity labels do not match blanks for KR-%d row %d" % (number, index))
            activity_id = catalog_repository.insert(
                "activities",
                {"kr_category_id": category_ids[number], "description": item["description"], "output_template": item["output_template"],
                 "mov_guidance": item["mov_guidance"], "sort_order": index, "is_active": 1},
            )
            for position, label in enumerate(labels, start=1):
                catalog_repository.insert_quantity_field(activity_id, label, position)
            imported += 1
    return imported


def seed_reference_data():
    with transaction():
        seed_lookups()
        return seed_activities(seed_kr_categories())


def import_schools(path):
    created = 0
    lines = Path(path).read_text(encoding="utf-8-sig").splitlines()
    with transaction():
        for line in lines:
            name, _, code = (part.strip() for part in line.partition(","))
            if not name or name.lower() == "name":
                continue
            if fetch_one("SELECT 1 AS found FROM schools WHERE name = ?", (name,)):
                continue
            catalog_repository.insert("schools", {"name": name, "school_code": code or None, "category": "school", "is_active": 1})
            created += 1
    return created
