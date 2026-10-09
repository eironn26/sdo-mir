from flask import Flask

from . import auth, catalog, frontend, mov, reports, users


def register_blueprints(app: Flask) -> None:
    for module in (auth, users, catalog, reports, mov, frontend):
        app.register_blueprint(module.blueprint)
