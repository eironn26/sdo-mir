import os
import secrets
from dataclasses import dataclass
from pathlib import Path

ROOT_DIR = Path(__file__).resolve().parent.parent


@dataclass(frozen=True)
class Config:
    secret_key: str
    database_path: Path
    storage_root: Path
    frontend_dist: Path
    cookie_secure: bool
    session_hours: int
    max_request_bytes: int
    environment: str


def load_config() -> Config:
    environment = os.environ.get("APP_ENV", "development")
    secret_key = os.environ.get("SECRET_KEY")
    if not secret_key:
        if environment == "production":
            raise RuntimeError("SECRET_KEY must be set when APP_ENV=production")
        secret_key = secrets.token_hex(32)
    return Config(
        secret_key=secret_key,
        database_path=Path(os.environ.get("DATABASE_PATH", ROOT_DIR / "data" / "mir.sqlite3")),
        storage_root=Path(os.environ.get("STORAGE_ROOT", ROOT_DIR / "data" / "files")),
        frontend_dist=Path(os.environ.get("FRONTEND_DIST", ROOT_DIR / "frontend" / "dist")),
        cookie_secure=os.environ.get("COOKIE_SECURE", "true" if environment == "production" else "false") == "true",
        session_hours=int(os.environ.get("SESSION_HOURS", "8")),
        max_request_bytes=int(os.environ.get("MAX_REQUEST_MB", "30")) * 1024 * 1024,
        environment=environment,
    )
