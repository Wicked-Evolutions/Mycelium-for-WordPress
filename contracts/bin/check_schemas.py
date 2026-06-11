#!/usr/bin/env python3
"""Schema meta-validation check (design "Strict draft-2020-12 schema validation").

For every ability in the candidate snapshot, take its input_schema and
output_schema and validate EACH AS A SCHEMA (not as data) against the JSON
Schema draft 2020-12 meta-schema. This catches the known silent-failure class
that WordPress core tolerates and then drops/misbehaves on:

  - `'properties' => (object) array()`  -> an empty {} where the validator
    elsewhere expects object-of-schemas vs. a real property map; more
    importantly, `properties` whose value is not an object at all,
  - array `type` with no `items`,
  - invalid / misspelled `type` names,
  - non-object schema bodies, boolean schemas used where an object is required,
  - `required` that is not an array of strings,
  - `enum` that is not a non-empty array,
  - keyword value-type violations (properties/$defs not objects, etc.).

Stdlib-only: Python ships no `jsonschema`, so this is a focused draft-2020-12
meta-validator covering the structural keywords that the Abilities API uses
and the failure classes above. It is intentionally STRICT (rejects unknown
`type` names, requires `items` for array types). It is not a 100% complete
implementation of every draft-2020-12 keyword; coverage is documented in
SCHEMA_KEYWORD_COVERAGE below and in contracts/HARNESS-DESIGN.md.

Snapshot shape: schemas live at ability["input_schema"] / ability["output_schema"]
when present (runtime `discover-abilities` dumps carry them; the static
extraction fixtures do NOT — they are slug inventories). When a snapshot
carries no schemas the check reports "0 schemas found" and PASSES: there is
nothing to meta-validate, which is the correct, honest result for a static
inventory. The check earns its keep against runtime/registry snapshots.

  PASS: every schema found is a valid draft-2020-12 schema (or none found).
  FAIL: any schema rejected; the ability slug + verbatim validator error is
        reported.
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import _common as c  # noqa: E402

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURES = os.path.join(HERE, os.pardir, "fixtures")

# JSON Schema draft 2020-12 simple type names.
VALID_TYPES = {"null", "boolean", "object", "array", "number", "string", "integer"}

SCHEMA_KEYWORD_COVERAGE = (
    "type, properties, items, prefixItems, required, enum, const, $ref, $defs, "
    "additionalProperties, patternProperties, allOf/anyOf/oneOf/not, "
    "minimum/maximum/minLength/maxLength/minItems/maxItems, format. Structural "
    "(meta) validation only."
)


class SchemaError(Exception):
    pass


def _is_schema_object(node):
    # draft 2020-12 allows boolean schemas (true/false) anywhere a schema is allowed.
    return isinstance(node, (dict, bool))


def validate_schema(node, path="<root>"):
    """Raise SchemaError if `node` is not a valid draft-2020-12 schema.
    `node` is being treated as a SCHEMA, not as data."""
    if isinstance(node, bool):
        return  # boolean schema: always valid
    if not isinstance(node, dict):
        raise SchemaError(f"{path}: schema must be an object or boolean, got {type(node).__name__}")

    # type
    if "type" in node:
        t = node["type"]
        types = t if isinstance(t, list) else [t]
        if isinstance(t, list) and not t:
            raise SchemaError(f"{path}.type: empty type array")
        for one in types:
            if not isinstance(one, str):
                raise SchemaError(f"{path}.type: type entries must be strings, got {one!r}")
            if one not in VALID_TYPES:
                raise SchemaError(f"{path}.type: invalid type name {one!r} "
                                  f"(allowed: {sorted(VALID_TYPES)})")
        # array type MUST declare items (the known silent-failure class)
        if "array" in types and "items" not in node and "prefixItems" not in node:
            raise SchemaError(f"{path}: type 'array' without 'items' (or 'prefixItems') — "
                              "WordPress validates leniently then misbehaves silently")

    # properties / patternProperties / $defs : maps of name -> schema
    for kw in ("properties", "patternProperties", "$defs"):
        if kw in node:
            val = node[kw]
            if not isinstance(val, dict):
                raise SchemaError(f"{path}.{kw}: must be an object mapping names to schemas, "
                                  f"got {type(val).__name__}")
            for name, sub in val.items():
                if not _is_schema_object(sub):
                    raise SchemaError(f"{path}.{kw}.{name}: value must be a schema, "
                                      f"got {type(sub).__name__}")
                validate_schema(sub, f"{path}.{kw}.{name}")

    # additionalProperties / unevaluatedProperties : schema or boolean
    for kw in ("additionalProperties", "unevaluatedProperties",
               "additionalItems", "unevaluatedItems", "contains", "propertyNames"):
        if kw in node:
            validate_schema(node[kw], f"{path}.{kw}")

    # items : schema (draft 2020-12) — reject the old tuple-array form gently
    if "items" in node:
        items = node["items"]
        if isinstance(items, list):
            for i, sub in enumerate(items):
                validate_schema(sub, f"{path}.items[{i}]")
        else:
            validate_schema(items, f"{path}.items")

    if "prefixItems" in node:
        pi = node["prefixItems"]
        if not isinstance(pi, list):
            raise SchemaError(f"{path}.prefixItems: must be an array of schemas, "
                              f"got {type(pi).__name__}")
        for i, sub in enumerate(pi):
            validate_schema(sub, f"{path}.prefixItems[{i}]")

    # required : array of strings
    if "required" in node:
        req = node["required"]
        if not isinstance(req, list) or not all(isinstance(x, str) for x in req):
            raise SchemaError(f"{path}.required: must be an array of strings, got {req!r}")

    # enum : non-empty array
    if "enum" in node:
        en = node["enum"]
        if not isinstance(en, list) or not en:
            raise SchemaError(f"{path}.enum: must be a non-empty array, got {en!r}")

    # combinators : array of schemas
    for kw in ("allOf", "anyOf", "oneOf"):
        if kw in node:
            arr = node[kw]
            if not isinstance(arr, list) or not arr:
                raise SchemaError(f"{path}.{kw}: must be a non-empty array of schemas, got {arr!r}")
            for i, sub in enumerate(arr):
                validate_schema(sub, f"{path}.{kw}[{i}]")
    if "not" in node:
        validate_schema(node["not"], f"{path}.not")

    # numeric / length / count keywords : numbers (and bool is NOT a number here)
    for kw in ("minimum", "maximum", "exclusiveMinimum", "exclusiveMaximum",
               "minLength", "maxLength", "minItems", "maxItems",
               "minProperties", "maxProperties", "multipleOf"):
        if kw in node:
            val = node[kw]
            if isinstance(val, bool) or not isinstance(val, (int, float)):
                raise SchemaError(f"{path}.{kw}: must be a number, got {val!r}")

    # $ref : string
    if "$ref" in node and not isinstance(node["$ref"], str):
        raise SchemaError(f"{path}.$ref: must be a string, got {node['$ref']!r}")


def _add_args(p):
    p.add_argument(
        "--min-schemas", type=int, default=None,
        help="Minimum number of schemas the candidate must carry. Overrides the "
        "runtime-mode default floor of 1. Must be >= 1 — a floor of 0 (or "
        "negative) would disarm the runtime schema floor entirely (issue #1 C2). "
        "Ignored for static snapshots (mode absent / mode=static), which carry "
        "no schemas by design.",
    )


def main():
    args = c.standard_args(
        "Strict draft-2020-12 meta-validation of every ability schema in a snapshot.",
        # default fixture is informational; this check iterates abilities in the
        # candidate. Use any ability fixture as the nominal --fixture default.
        default_fixture=os.path.join(FIXTURES, "afa-abilities.json"),
        add_args=_add_args,
    )
    # --- C2: clamp the runtime schema floor (issue #1 reviewer condition) ----
    # `--min-schemas 0` (or negative) disarms the runtime schema floor entirely:
    # a stripped/degraded runtime dump carrying 0 schemas would then PASS. Reject
    # any invalid value outright — the floor exists to catch exactly that
    # regression, so it must never be satisfiable at 0. Static snapshots are
    # unaffected (they carry no schemas by design and ignore an absent flag).
    if args.min_schemas is not None and args.min_schemas < 1:
        c.fail_hard(
            f"--min-schemas {args.min_schemas} is invalid: the runtime schema "
            f"floor must be >= 1 (a floor of 0 or negative would disarm it; "
            f"issue #1 C2)")

    candidate = c.load_json(args.candidate)
    abilities = candidate.get("abilities", [])

    missing = []  # we route schema rejections through `missing` so report() FAILs
    failed = []   # runtime-mode schema-floor violations
    notices = []
    schemas_found = 0
    abilities_with_schema = 0
    for a in abilities:
        slug = a.get("slug", "<no-slug>")
        had = False
        for kind in ("input_schema", "output_schema"):
            schema = a.get(kind)
            if schema is None:
                continue
            had = True
            schemas_found += 1
            try:
                validate_schema(schema, path=f"{slug}.{kind}")
            except SchemaError as e:
                missing.append(f"INVALID SCHEMA {slug}.{kind}: {e}")
        if had:
            abilities_with_schema += 1

    print(f"(schemas found: {schemas_found} across {abilities_with_schema} abilities; "
          f"{len(abilities)} abilities scanned)")

    # --- Runtime-mode schema floor (issue #1 Finding 1) ----------------------
    # A static inventory legitimately carries 0 schemas. But a runtime/registry
    # snapshot whose schemas were stripped by a regression produces a
    # byte-identical 0-schema result and would silently PASS. When the snapshot
    # declares a runtime mode, REQUIRE schema presence: floor = --min-schemas if
    # given, else 1. A degraded/stripped runtime dump then FAILs.
    is_runtime = c.is_runtime_snapshot(candidate)
    if is_runtime:
        floor = args.min_schemas if args.min_schemas is not None else 1
        if schemas_found < floor:
            failed.append(
                f"runtime snapshot ({c.runtime_mode(candidate)}) carries "
                f"{schemas_found} schema(s), below the required floor of {floor} "
                f"— schemas may have been stripped/degraded by a regression")
    else:
        if args.min_schemas is not None and args.min_schemas > 0 and schemas_found < args.min_schemas:
            # Static snapshot but caller explicitly demanded a floor: honor it.
            failed.append(
                f"static snapshot carries {schemas_found} schema(s), below the "
                f"explicit --min-schemas {args.min_schemas}")
        elif schemas_found == 0:
            print("(snapshot carries no input/output schemas — static inventory; "
                  "nothing to meta-validate. This check gates runtime/registry snapshots.)")

    sys.exit(c.report(
        "check_schemas (draft-2020-12 meta-validation)",
        checked=schemas_found,
        missing=missing,
        changed=[],
        added=[],
        failed=failed,
        notices=notices,
    ))


if __name__ == "__main__":
    main()
