from datetime import datetime, timedelta, timezone

from flask import g, has_request_context

from ..repositories import audit as audit_repository
from ..security import client_address


def log(action, entity_type, entity_id=None, metadata=None, user_id=None):
    actor = user_id
    address = None
    if has_request_context():
        address = client_address()
        if actor is None and g.get("user"):
            actor = g.user["id"]
    audit_repository.record(actor, action, entity_type, entity_id, metadata, address)


def log_throttled(action, entity_type, entity_id, minutes=15):
    actor = g.user["id"]
    since = (datetime.now(timezone.utc) - timedelta(minutes=minutes)).isoformat(timespec="seconds")
    if not audit_repository.recent_exists(actor, action, entity_id, since):
        log(action, entity_type, entity_id)
