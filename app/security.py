import hmac
import secrets
import threading
import time
from collections import defaultdict, deque
from functools import wraps

from flask import Flask, g, request, session

from .errors import ForbiddenError, RateLimitError, UnauthorizedError
from .repositories import users as users_repository

SAFE_METHODS = {"GET", "HEAD", "OPTIONS"}


class RateLimiter:
    def __init__(self):
        self.events = defaultdict(deque)
        self.lock = threading.Lock()

    def hit(self, key, limit, window_seconds):
        now = time.monotonic()
        with self.lock:
            bucket = self.events[key]
            while bucket and now - bucket[0] > window_seconds:
                bucket.popleft()
            if len(bucket) >= limit:
                raise RateLimitError()
            bucket.append(now)

    def reset(self, key):
        with self.lock:
            self.events.pop(key, None)


limiter = RateLimiter()


def client_address() -> str:
    return request.remote_addr or "unknown"


def issue_csrf_token() -> str:
    token = secrets.token_urlsafe(32)
    session["csrf_token"] = token
    return token


def current_csrf_token() -> str:
    return session.get("csrf_token") or issue_csrf_token()


def verify_csrf() -> None:
    expected = session.get("csrf_token")
    supplied = request.headers.get("X-CSRF-Token", "")
    if not expected or not hmac.compare_digest(expected, supplied):
        raise ForbiddenError("Your session has expired. Please refresh the page and try again.")


def load_user() -> None:
    g.user = None
    user_id = session.get("user_id")
    if user_id:
        user = users_repository.find_by_id(user_id)
        if user and user["is_active"]:
            g.user = user
        else:
            session.pop("user_id", None)


def login_required(view):
    @wraps(view)
    def wrapper(*args, **kwargs):
        if g.user is None:
            raise UnauthorizedError()
        return view(*args, **kwargs)

    return wrapper


def roles_required(*roles):
    def decorator(view):
        @wraps(view)
        def wrapper(*args, **kwargs):
            if g.user is None:
                raise UnauthorizedError()
            if g.user["role"] not in roles:
                raise ForbiddenError()
            return view(*args, **kwargs)

        return wrapper

    return decorator


def add_security_headers(response):
    response.headers.setdefault("X-Content-Type-Options", "nosniff")
    response.headers.setdefault("X-Frame-Options", "SAMEORIGIN")
    response.headers.setdefault("Referrer-Policy", "same-origin")
    response.headers.setdefault(
        "Content-Security-Policy",
        "default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; "
        "frame-src 'self' blob:; object-src 'self' blob:; base-uri 'self'; form-action 'self'; frame-ancestors 'self'",
    )
    if request.path.startswith("/api/"):
        response.headers.setdefault("Cache-Control", "no-store")
    return response


def init_app(app: Flask) -> None:
    @app.before_request
    def guard_request():
        if not request.path.startswith("/api/"):
            return
        load_user()
        if request.method not in SAFE_METHODS:
            verify_csrf()

    app.after_request(add_security_headers)
