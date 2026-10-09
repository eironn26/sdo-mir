from datetime import timedelta

from flask import Flask

from . import db, errors, security
from .api import register_blueprints
from .config import Config, load_config


def create_app(config: Config | None = None) -> Flask:
    config = config or load_config()
    app = Flask(__name__, static_folder=None)
    app.config.update(
        SECRET_KEY=config.secret_key,
        DATABASE_PATH=str(config.database_path),
        STORAGE_ROOT=str(config.storage_root),
        FRONTEND_DIST=config.frontend_dist,
        MAX_CONTENT_LENGTH=config.max_request_bytes,
        SESSION_COOKIE_HTTPONLY=True,
        SESSION_COOKIE_SAMESITE="Lax",
        SESSION_COOKIE_SECURE=config.cookie_secure,
        PERMANENT_SESSION_LIFETIME=timedelta(hours=config.session_hours),
    )
    db.init_app(app)
    errors.init_app(app)
    security.init_app(app)
    register_blueprints(app)
    with app.app_context():
        db.ensure_schema()
    return app
