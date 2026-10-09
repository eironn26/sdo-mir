from flask import jsonify, request

from ..errors import ValidationError


def success(data=None, status=200, meta=None):
    body = {"data": data}
    if meta is not None:
        body["meta"] = meta
    return jsonify(body), status


def json_body():
    payload = request.get_json(silent=True)
    if not isinstance(payload, dict):
        raise ValidationError({"_": "A JSON object is required."})
    return payload


def pagination():
    try:
        page = max(1, int(request.args.get("page", 1)))
        page_size = min(100, max(1, int(request.args.get("page_size", 10))))
    except ValueError:
        raise ValidationError({"page": "Invalid pagination values."})
    return page, page_size
