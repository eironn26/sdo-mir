from flask import Blueprint, g

from ..presenters import public_user
from ..security import client_address, current_csrf_token, login_required
from ..services import auth_service
from ..validation import Schema, email, text
from .http import json_body, success

blueprint = Blueprint("auth", __name__, url_prefix="/api/v1/auth")

LOGIN_SCHEMA = Schema(email=email(), password=text(1, 200))
PASSWORD_SCHEMA = Schema(current_password=text(1, 200), new_password=text(1, 200))


@blueprint.get("/me")
def me():
    user = public_user(g.user) if g.user else None
    return success({"user": user, "csrf_token": current_csrf_token()})


@blueprint.post("/login")
def login():
    data = LOGIN_SCHEMA.validate(json_body())
    user, token = auth_service.login(data["email"], data["password"], client_address())
    return success({"user": public_user(user), "csrf_token": token})


@blueprint.post("/logout")
@login_required
def logout():
    auth_service.logout(g.user)
    return success({"csrf_token": current_csrf_token()})


@blueprint.post("/change-password")
@login_required
def change_password():
    data = PASSWORD_SCHEMA.validate(json_body())
    auth_service.change_password(g.user, data["current_password"], data["new_password"])
    return success({"changed": True})
