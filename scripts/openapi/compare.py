"""Compare the ten Yii operations with the exact WF-003 private Symfony snapshot."""

import hashlib
import json
import sys
from pathlib import Path

BASELINE = "3404c344ae8fd70a0d8f8eabffbe095b330031da824dc8acd5b31a6b6cca4e29"
IDS = {"account_" + name for name in (
    "csrf", "form_schema", "activate", "login", "me", "refresh", "logout", "password_reset",
    "password_reset_complete", "password_change",
)}
METHODS = {"get", "put", "post", "delete", "options", "head", "patch", "trace"}
NAMED_MAPS = {"properties", "patternProperties", "headers", "content", "responses"}
PROSE = {"description", "summary", "title", "tags"}


def wire(value, document, references=(), named=False):
    if isinstance(value, list):
        return [wire(item, document, references, named) for item in value]
    if not isinstance(value, dict):
        return value
    if not named and "$ref" in value:
        (ref,) = value.values()  # A ref with sibling constraints is not an equivalent plain reference.
        if not ref.startswith("#/components/schemas/") or ref in references:
            raise ValueError("Unsupported or cyclic reference")
        return wire(document["components"]["schemas"][ref.rsplit("/", 1)[1]], document, (*references, ref))
    return {
        key: sorted(item) if not named and key in {"required", "enum", "type"} and isinstance(item, list)
        else wire(item, document, references, not named and key in NAMED_MAPS | {"security"})
        for key, item in value.items() if named or key not in PROSE
    }


def read_operations(document, baseline):
    operations = {}
    for path, item in document["paths"].items():
        for method in item.keys() & METHODS:
            operation = item[method]
            name = operation["operationId"]
            if baseline and name not in IDS:
                continue
            if name in operations:
                raise ValueError("Duplicate operation ID")
            operations[name] = {"path": path, "method": method, **wire(operation, document)}
    if operations.keys() != IDS:
        raise ValueError("Missing or additional account operations")
    return operations


def differences(expected, actual, at):
    if isinstance(expected, dict) and isinstance(actual, dict):
        for label, keys in (("missing", expected.keys() - actual.keys()), ("unexpected", actual.keys() - expected.keys())):
            for key in sorted(keys):
                yield f"{at}/{key}: {label}"
        for key in sorted(expected.keys() & actual.keys()):
            yield from differences(expected[key], actual[key], f"{at}/{key}")
    elif expected != actual:
        yield f"{at}: value differs"


def main():
    reference = Path(sys.argv[1]).read_bytes()
    if hashlib.sha256(reference).hexdigest() != BASELINE:
        sys.exit(f"Symfony snapshot digest differs from the pinned WF-003 SHA-256 ({BASELINE}).")
    baseline = json.loads(reference)
    current = json.loads(Path(sys.argv[2]).read_bytes())
    if baseline["openapi"] != "3.1.0" or current["openapi"] != "3.1.0":
        raise ValueError("Expected OpenAPI 3.1.0")
    expected = read_operations(baseline, True)
    actual = read_operations(current, False)
    # WF-005: admitted unexpected refresh failure must clear credentials without asserting revocation.
    expected["account_refresh"]["responses"]["500"]["headers"]["Set-Cookie"] = {"schema": {"type": "string"}}
    # TASK-00019: Yii clears both cookies on admitted logout 409 and 500 responses.
    for status in ("409", "500"):
        expected["account_logout"]["responses"][status]["headers"]["Set-Cookie"] = {"schema": {"type": "string"}}
    schemes = wire(baseline["components"]["securitySchemes"], baseline, named=True)
    schemes["NonceCookie"]["name"] = "__Secure-yii_account_csrf"
    schemes["RefreshCookie"]["name"] = "__Secure-yii_account_refresh"
    failures = [
        *differences(expected, actual, "operations"),
        *differences(schemes, wire(current["components"]["securitySchemes"], current, named=True), "securitySchemes"),
        *differences(baseline.get("security", []), current.get("security", []), "globalSecurity"),
    ]
    if failures:
        for failure in failures:
            print(failure, file=sys.stderr)
        print(f"WF-003 comparison found {len(failures)} structured difference(s); not accepted as equivalent.", file=sys.stderr)
        return 1
    print("WF-003 comparison passed for ten operations (with approved Yii cookie names and "
          "Set-Cookie on refresh 500 and logout 409 and 500).")
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError, KeyError, TypeError):
        sys.exit("Cannot compare the account export with the exact retained WF-003 snapshot.")
