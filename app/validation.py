import re
import uuid
from datetime import date

from .errors import ValidationError

MISSING = object()
EMAIL_PATTERN = re.compile(r"^[^@\s]+@[^@\s]+\.[^@\s]+$")
CONTROL_CHARACTERS = re.compile(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]")


class Rule:
    def __init__(self, parser, required=True, nullable=False, default=MISSING):
        self.parser = parser
        self.required = required
        self.nullable = nullable
        self.default = default

    def __call__(self, value, path, errors):
        if value is MISSING:
            if self.default is not MISSING:
                return self.default
            if self.required:
                errors[path] = "This field is required."
            return MISSING
        if value is None:
            if self.nullable:
                return None
            errors[path] = "This field is required."
            return MISSING
        return self.parser(value, path, errors)


def _scalar(check):
    def parse(value, path, errors):
        try:
            return check(value)
        except ValueError as error:
            errors[path] = str(error)
            return MISSING

    return parse


def text(min_length=0, max_length=255, **options):
    def check(value):
        if not isinstance(value, str):
            raise ValueError("Must be text.")
        cleaned = CONTROL_CHARACTERS.sub("", value).strip()
        if len(cleaned) < min_length:
            raise ValueError("This field is required." if min_length == 1 else "Must be at least %d characters." % min_length)
        if len(cleaned) > max_length:
            raise ValueError("Must be at most %d characters." % max_length)
        return cleaned

    return Rule(_scalar(check), **options)


def email(**options):
    def check(value):
        if not isinstance(value, str) or len(value) > 254 or not EMAIL_PATTERN.match(value.strip()):
            raise ValueError("Enter a valid email address.")
        return value.strip().lower()

    return Rule(_scalar(check), **options)


def integer(minimum=None, maximum=None, **options):
    def check(value):
        if isinstance(value, bool) or not isinstance(value, int):
            raise ValueError("Must be a whole number.")
        if minimum is not None and value < minimum:
            raise ValueError("Must be at least %d." % minimum)
        if maximum is not None and value > maximum:
            raise ValueError("Must be at most %d." % maximum)
        return value

    return Rule(_scalar(check), **options)


def boolean(**options):
    def check(value):
        if not isinstance(value, bool):
            raise ValueError("Must be true or false.")
        return value

    return Rule(_scalar(check), **options)


def identifier(**options):
    def check(value):
        try:
            return str(uuid.UUID(str(value)))
        except (ValueError, AttributeError):
            raise ValueError("Invalid identifier.")

    return Rule(_scalar(check), **options)


def iso_date(**options):
    def check(value):
        if not isinstance(value, str) or len(value) != 10:
            raise ValueError("Enter a valid date.")
        try:
            return date.fromisoformat(value).isoformat()
        except ValueError:
            raise ValueError("Enter a valid date.")

    return Rule(_scalar(check), **options)


def choice(options_list, **options):
    def check(value):
        if value not in options_list:
            raise ValueError("Must be one of: %s." % ", ".join(options_list))
        return value

    return Rule(_scalar(check), **options)


def array(item_rule, max_items=500, **options):
    def parse(value, path, errors):
        if not isinstance(value, list):
            errors[path] = "Must be a list."
            return MISSING
        if len(value) > max_items:
            errors[path] = "Must contain at most %d items." % max_items
            return MISSING
        result = []
        for index, item in enumerate(value):
            parsed = item_rule(item, "%s[%d]" % (path, index), errors)
            if parsed is not MISSING:
                result.append(parsed)
        return result

    return Rule(parse, **options)


def quantity_map(**options):
    id_rule = identifier()
    value_rule = integer(0, 1000000)

    def parse(value, path, errors):
        if not isinstance(value, dict):
            errors[path] = "Must be an object."
            return MISSING
        result = {}
        for key, amount in value.items():
            parsed_key = id_rule(key, "%s.%s" % (path, key), errors)
            parsed_amount = value_rule(amount, "%s.%s" % (path, key), errors)
            if parsed_key is not MISSING and parsed_amount is not MISSING:
                result[parsed_key] = parsed_amount
        return result

    return Rule(parse, **options)


class Schema:
    def __init__(self, **rules):
        self.rules = rules

    def parse(self, value, path, errors):
        if not isinstance(value, dict):
            errors[path or "_"] = "Expected an object."
            return MISSING
        result = {}
        for name, rule in self.rules.items():
            key = "%s.%s" % (path, name) if path else name
            parsed = rule(value.get(name, MISSING), key, errors)
            if parsed is not MISSING:
                result[name] = parsed
        return result

    def validate(self, payload):
        errors = {}
        result = self.parse(payload, "", errors)
        if errors:
            raise ValidationError(errors)
        return result


def nested(schema, **options):
    return Rule(schema.parse, **options)
