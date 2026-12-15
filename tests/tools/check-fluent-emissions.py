#!/usr/bin/env python3
"""Verify the emitted Fluent inventory with and without FluentPlayer Pro."""

import argparse
import json
from pathlib import Path


FIXTURES = Path(__file__).resolve().parents[2] / "contracts" / "fixtures"


# Keep the original MCP object projection and verify the repaired item shapes.
PLAYER_ARRAY_ITEMS = {
    "analytics-user-retention": (("retention_curve", "data"), {"object"}),
    "analytics-user-top-videos": (("videos",), {"object"}),
    "analytics-video-devices": (("devices", "data"), {"object"}),
    "analytics-video-location-breakdown": (("countries", "data"), {"object"}),
    "analytics-video-retention": (("retention_curve", "data"), {"object"}),
    "analytics-video-top-users": (("viewers",), {"object"}),
    "bunny-stream-list-libraries": (("libraries",), {"object", "array", "string"}),
    "get-youtube-captions": (("captions",), {"object", "array", "boolean", "string"}),
    "mux-get-asset-captions": (("items",), {"object", "string"}),
    "mux-get-delivery-usage": (("data",), {"object", "array", "integer", "string"}),
    "mux-list-assets": (("data",), {"object", "array", "integer", "string"}),
    "mux-list-live-streams": (("data",), {"object", "array", "string"}),
    "mux-list-playback-restrictions": (("data",), {"object", "array", "string"}),
    "mux-list-signing-keys": (("data",), {"object", "array", "string"}),
}


def load_json(path):
    with path.open(encoding="utf-8") as handle:
        return json.load(handle)


def index_abilities(path):
    abilities = load_json(path)["abilities"]
    indexed = {ability["slug"]: ability for ability in abilities}
    if len(abilities) != len(indexed):
        raise ValueError(f"{path}: duplicate ability slugs")
    return indexed


def check_emission(label, emitted, expected, dynamic_forms):
    errors = [f"{label}: missing {slug}" for slug in sorted(expected.keys() - emitted.keys())]
    for slug in sorted(expected.keys() & emitted.keys()):
        # The static inventory still governs the full suite's annotations. Check
        # emitted annotations here for the two surfaces covered by this lane.
        if not slug.startswith("fluent-player/") and slug not in dynamic_forms:
            continue
        for field in ("category", "tier", "operation"):
            wanted = expected[slug][field]
            actual = emitted[slug].get(field)
            if actual != wanted:
                errors.append(f"{label}: {slug} {field} expected {wanted!r}, got {actual!r}")
    return errors


def check_player_item_schemas(emitted):
    errors = []
    for name, (field_names, expected_types) in PLAYER_ARRAY_ITEMS.items():
        slug = f"fluent-player/{name}"
        schema = emitted.get(slug, {}).get("output_schema")
        if not isinstance(schema, dict) or schema.get("type") != "object":
            errors.append(f"Player Pro: {slug} must retain an object output schema")
            continue
        fields = schema.get("properties", {})
        for field in field_names:
            collection = fields.get(field, {})
            items = collection.get("items")
            if collection.get("type") != "array" or not isinstance(items, dict):
                errors.append(f"Player Pro: {slug}.{field} must declare array items")
                continue
            item_types = items.get("type")
            types = {item_types} if isinstance(item_types, str) else set(item_types or [])
            if types != expected_types or not items.get("properties"):
                errors.append(
                    f"Player Pro: {slug}.{field} must describe record fields and item types "
                    f"{', '.join(sorted(expected_types))}"
                )
    return errors


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("base", type=Path, help="Fluent emission without FluentPlayer Pro")
    parser.add_argument("player_pro", type=Path, help="Fluent emission with FluentPlayer Pro")
    args = parser.parse_args()

    historical = index_abilities(FIXTURES / "afp-abilities.json")
    gaps = load_json(FIXTURES / "fluent-coverage-gaps.json")
    # These historical records also identify exactly which slugs require the
    # Player edition flag and which Forms settings pairs use dynamic registration.
    player_pro_slugs = set(gaps["unvalidated_slugs"])
    forms = {
        slug: {
            "category": "fluent-forms",
            "tier": "pro",
            "operation": "read" if slug.startswith("fluent-forms/get-") else "write",
        }
        for slug in gaps["fixture_missing_slugs"]
    }

    base = index_abilities(args.base)
    player_pro = index_abilities(args.player_pro)
    expected = historical | forms
    expected_base = {slug: entry for slug, entry in expected.items() if slug not in player_pro_slugs}
    errors = check_emission("base", base, expected_base, forms)
    errors += check_emission("Player Pro", player_pro, expected, forms)
    errors += [f"base: unexpected FluentPlayer Pro ability {slug}" for slug in sorted(base.keys() & player_pro_slugs)]
    errors += [f"Player Pro: missing base ability {slug}" for slug in sorted(base.keys() - player_pro.keys())]
    errors += [
        f"Player Pro: unexplained edition-dependent ability {slug}"
        for slug in sorted(player_pro.keys() - base.keys() - player_pro_slugs)
    ]
    errors += check_player_item_schemas(player_pro)
    for slug in sorted(base.keys() - expected.keys()):
        print(f"Base and Player Pro inventory addition: {slug}")
    if errors:
        print("\n".join(errors))
        return 1

    print(
        f"Fluent registrations passed. Base {len(base)}, Player Pro {len(player_pro)}, "
        f"{len(player_pro_slugs)} gated Player abilities, {len(forms)} dynamic Forms abilities."
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
