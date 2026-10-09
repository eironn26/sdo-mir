import logging

from flask import Flask, jsonify
from werkzeug.exceptions import HTTPException

logger = logging.getLogger("mir")


class AppError(Exception):
    status = 400
    code = "bad_request"
    message = "The request could not be processed."

    def __init__(self, message=None, details=None):
        super().__init__(message or self.message)
        self.message = message or self.message
        self.details = details or {}


class ValidationError(AppError):
    status = 422
    code = "validation_failed"
    message = "Some fields are invalid."

    def __init__(self, details, message=None):
        super().__init__(message, details)


class UnauthorizedError(AppError):
    status = 401
    code = "unauthorized"
    message = "Authentication is required."


class ForbiddenError(AppError):
    status = 403
    code = "forbidden"
    message = "You do not have permission to perform this action."


class NotFoundError(AppError):
    status = 404
    code = "not_found"
    message = "The requested resource was not found."


class ConflictError(AppError):
    status = 409
    code = "conflict"
    message = "The request conflicts with the current state."


class RateLimitError(AppError):
    status = 429
    code = "rate_limited"
    message = "Too many requests. Please try again later."


def error_response(status, code, message, details=None):
    body = {"error": {"code": code, "message": message, "details": details or {}}}
    return jsonify(body), status


def init_app(app: Flask) -> None:
    @app.errorhandler(AppError)
    def handle_app_error(error):
        return error_response(error.status, error.code, error.message, error.details)

    @app.errorhandler(HTTPException)
    def handle_http_error(error):
        messages = {
            404: "The requested resource was not found.",
            405: "This method is not allowed.",
            413: "The uploaded content is too large.",
        }
        return error_response(error.code, "http_error", messages.get(error.code, "The request could not be processed."))

    @app.errorhandler(Exception)
    def handle_unexpected_error(error):
        logger.exception("Unhandled error")
        return error_response(500, "server_error", "Something went wrong. Please try again.")
