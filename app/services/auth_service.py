from flask import session
from werkzeug.security import check_password_hash, generate_password_hash

from ..db import transaction
from ..errors import UnauthorizedError, ValidationError
from ..repositories import users as users_repository
from ..security import issue_csrf_token, limiter
from . import audit_service

DUMMY_HASH = generate_password_hash("not-a-real-password")
MIN_PASSWORD_LENGTH = 10


def hash_password(password):
    return generate_password_hash(password)


def ensure_password_strength(password):
    if len(password) < MIN_PASSWORD_LENGTH:
        raise ValidationError({"new_password": "Use at least %d characters." % MIN_PASSWORD_LENGTH})
    if password.lower() == password or password.upper() == password or not any(ch.isdigit() for ch in password):
        raise ValidationError({"new_password": "Use upper and lower case letters and at least one number."})


def login(email, password, address):
    key = "login:%s:%s" % (address, email)
    limiter.hit(key, limit=8, window_seconds=900)
    user = users_repository.find_by_email(email)
    valid = check_password_hash(user["password_hash"] if user else DUMMY_HASH, password)
    if not user or not valid or not user["is_active"]:
        audit_service.log("auth.login_failed", "user", user["id"] if user else None, {"email": email}, user["id"] if user else None)
        raise UnauthorizedError("Incorrect email or password.")
    limiter.reset(key)
    session.clear()
    session.permanent = True
    session["user_id"] = user["id"]
    token = issue_csrf_token()
    audit_service.log("auth.login", "user", user["id"], user_id=user["id"])
    return user, token


def logout(user):
    audit_service.log("auth.logout", "user", user["id"])
    session.clear()


def change_password(user, current_password, new_password):
    if not check_password_hash(user["password_hash"], current_password):
        raise ValidationError({"current_password": "The current password is incorrect."})
    ensure_password_strength(new_password)
    if check_password_hash(user["password_hash"], new_password):
        raise ValidationError({"new_password": "Choose a password different from the current one."})
    with transaction():
        users_repository.set_password(user["id"], hash_password(new_password), False)
        audit_service.log("auth.password_changed", "user", user["id"])
