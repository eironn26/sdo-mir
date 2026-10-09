from flask import Blueprint, g, request, send_file

from ..errors import ValidationError
from ..presenters import public_user
from ..repositories import users as users_repository
from ..security import login_required, roles_required
from ..services import user_service
from ..validation import Schema, boolean, choice, email, identifier, text
from .http import json_body, success

blueprint = Blueprint("users", __name__, url_prefix="/api/v1")

USER_SCHEMA = Schema(
    email=email(),
    full_name=text(2, 120),
    role=choice(["employee", "reviewer", "approver", "admin"]),
    position_id=identifier(required=False, nullable=True, default=None),
    is_active=boolean(default=True),
    password=text(10, 200, required=False, default=""),
)


@blueprint.get("/users")
@roles_required("admin")
def list_users():
    return success([public_user(user) for user in users_repository.list_all()])


@blueprint.post("/users")
@roles_required("admin")
def create_user():
    data = USER_SCHEMA.validate(json_body())
    user, password = user_service.create_user(data)
    return success({"user": public_user(user), "temporary_password": None if data["password"] else password}, 201)


@blueprint.put("/users/<user_id>")
@roles_required("admin")
def update_user(user_id):
    data = USER_SCHEMA.validate(json_body())
    return success(public_user(user_service.update_user(g.user, user_id, data)))


@blueprint.post("/users/<user_id>/reset-password")
@roles_required("admin")
def reset_password(user_id):
    return success({"temporary_password": user_service.reset_password(user_id)})


@blueprint.get("/me/signature")
@login_required
def my_signature():
    return send_file(user_service.signature_path(g.user["id"]), mimetype="image/png", max_age=0)


@blueprint.put("/me/signature")
@login_required
def save_signature():
    uploaded = request.files.get("file")
    if uploaded is None:
        raise ValidationError({"file": "Provide a signature image."})
    user_service.replace_signature(g.user, uploaded.stream.read(1024 * 1024 + 1))
    return success({"has_signature": True})


@blueprint.delete("/me/signature")
@login_required
def delete_signature():
    user_service.remove_signature(g.user)
    return success({"has_signature": False})
