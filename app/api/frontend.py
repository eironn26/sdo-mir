from flask import Blueprint, abort, current_app, send_from_directory

blueprint = Blueprint("frontend", __name__)


@blueprint.get("/", defaults={"path": ""})
@blueprint.get("/<path:path>")
def serve(path):
    if path.startswith("api/"):
        abort(404)
    dist = current_app.config["FRONTEND_DIST"]
    if path and (dist / path).is_file():
        return send_from_directory(dist, path)
    if not (dist / "index.html").is_file():
        abort(404)
    return send_from_directory(dist, "index.html", max_age=0)
