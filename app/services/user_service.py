import secrets
import sqlite3

from ..db import transaction
from ..errors import ConflictError, ForbiddenError, NotFoundError, ValidationError
from ..repositories import catalog as catalog_repository
from ..repositories import users as users_repository
from ..storage.file_storage import get_storage
from ..storage.file_validation import inspect_upload
from . import audit_service
from .auth_service import hash_password


def generate_temporary_password():
    return "Temp-" + secrets.token_urlsafe(9) + "7"


def require_position(position_id):
    if position_id and not catalog_repository.find("positions", position_id):
        raise ValidationError({"position_id": "Select a valid position."})


def require_role(role):
    role_id = users_repository.role_id_by_code(role)
    if not role_id:
        raise ValidationError({"role": "Select a valid role."})
    return role_id


def require_user(user_id):
    user = users_repository.find_by_id(user_id)
    if not user:
        raise NotFoundError("User not found.")
    return user


def create_user(data):
    require_position(data.get("position_id"))
    role_id = require_role(data["role"])
    password = data.get("password") or generate_temporary_password()
    try:
        with transaction():
            user_id = users_repository.insert(data["email"], data["full_name"], hash_password(password), role_id, data.get("position_id"))
            audit_service.log("user.created", "user", user_id, {"email": data["email"], "role": data["role"]})
    except sqlite3.IntegrityError:
        raise ConflictError("A user with this email already exists.")
    return users_repository.find_by_id(user_id), password


def update_user(actor, user_id, data):
    target = require_user(user_id)
    require_position(data.get("position_id"))
    role_id = require_role(data["role"])
    if target["id"] == actor["id"] and (data["role"] != "admin" or not data["is_active"]):
        raise ForbiddenError("You cannot remove your own administrator access.")
    try:
        with transaction():
            users_repository.update(user_id, data["email"], data["full_name"], role_id, data.get("position_id"), data["is_active"])
            audit_service.log("user.updated", "user", user_id, {"role": data["role"], "is_active": data["is_active"]})
    except sqlite3.IntegrityError:
        raise ConflictError("A user with this email already exists.")
    return users_repository.find_by_id(user_id)


def reset_password(user_id):
    require_user(user_id)
    password = generate_temporary_password()
    with transaction():
        users_repository.set_password(user_id, hash_password(password), True)
        audit_service.log("user.password_reset", "user", user_id)
    return password


def replace_signature(user, content):
    inspected = inspect_upload("signature.png", content, 1024 * 1024)
    storage = get_storage()
    new_key = storage.save("signatures/%s" % user["id"], inspected.extension, content)
    previous_key = users_repository.signature_key(user["id"])
    with transaction():
        users_repository.save_signature(user["id"], new_key)
        audit_service.log("user.signature_saved", "user", user["id"])
    if previous_key:
        storage.delete(previous_key)


def remove_signature(user):
    key = users_repository.signature_key(user["id"])
    with transaction():
        users_repository.remove_signature(user["id"])
        audit_service.log("user.signature_removed", "user", user["id"])
    if key:
        get_storage().delete(key)


def signature_path(user_id):
    key = users_repository.signature_key(user_id)
    if not key:
        raise NotFoundError("No signature on file.")
    return get_storage().read_path(key)
