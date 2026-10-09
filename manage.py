import argparse
import getpass
import sys

from app import create_app, seed
from app.errors import AppError
from app.services import user_service
from app.services.auth_service import ensure_password_strength


def command_init(_arguments):
    imported = seed.seed_reference_data()
    print("Reference data ready. Activities imported: %d" % imported)


def command_create_user(arguments):
    password = arguments.password or getpass.getpass("Password: ")
    ensure_password_strength(password)
    user, _ = user_service.create_user(
        {"email": arguments.email, "full_name": arguments.name, "role": arguments.role, "position_id": None, "password": password}
    )
    print("Created %s (%s)" % (user["email"], user["role"]))


def command_import_schools(arguments):
    print("Schools imported: %d" % seed.import_schools(arguments.file))


def build_parser():
    parser = argparse.ArgumentParser(description="Monthly Individual Accomplishment Report administration")
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("init").set_defaults(handler=command_init)
    create = commands.add_parser("create-user")
    create.add_argument("--email", required=True)
    create.add_argument("--name", required=True)
    create.add_argument("--role", required=True, choices=["employee", "reviewer", "approver", "admin"])
    create.add_argument("--password")
    create.set_defaults(handler=command_create_user)
    schools = commands.add_parser("import-schools")
    schools.add_argument("--file", required=True)
    schools.set_defaults(handler=command_import_schools)
    return parser


def main():
    arguments = build_parser().parse_args()
    app = create_app()
    with app.app_context():
        try:
            arguments.handler(arguments)
        except AppError as error:
            print("Error: %s %s" % (error.message, error.details or ""), file=sys.stderr)
            return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
