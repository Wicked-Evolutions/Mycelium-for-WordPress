<?php
/**
 * Loop — VisitorScope: the frontend-agent safety guarantee (Stage 7c, SHAPE only).
 *
 * The by-construction guarantee the brief mandates for a frontend (visitor) agent:
 * its resolved scope must contain ZERO destructive abilities. This helper makes
 * that guarantee CHECKABLE and ENFORCEABLE — it is the assertion surface for the
 * visitor-agent shape, not a public endpoint.
 *
 * Two static helpers:
 *
 *   has_destructive( $resolved, $known_annotations )
 *     — true when ANY slug in a resolved scope is annotated destructive. The
 *       frontend-shape test asserts this is FALSE for a visitor agent (the
 *       zero-destructive-by-construction property).
 *
 *   harden( $resolved, $known_annotations )
 *     — returns the resolved scope with every destructive (and every unannotated /
 *       unknown-shape) ability REMOVED. A defence-in-depth filter: even if a future
 *       edit widened a frontend agent's allow-list, harden() strips anything that
 *       is not provably a read before the engine ever offers it. This composes ON
 *       TOP of the engine's read-only approval policy (the policy DENYs writes at
 *       decision time; harden removes them from the offered set entirely) — belt
 *       and braces for anonymous traffic, where deny-when-unsure is binding.
 *
 * ── What this is NOT ──────────────────────────────────────────────────────────
 * This does NOT open any anonymous/public REST surface, does NOT wire a frontend
 * widget, and does NOT change the engine. It is the SHAPE: the construction rule
 * for a safe visitor agent + the test hook that proves it holds. The actual public
 * widget (theme integration, REST/nonce for anonymous traffic) is a separate
 * security-review-requiring lane gated on the WordPress 7.0 runtime pass — FLAGGED,
 * not shipped here.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class VisitorScope {

	/**
	 * Whether a resolved scope contains any destructive ability.
	 *
	 * @param string[] $resolved          The agent's resolved scope (slugs).
	 * @param array    $known_annotations slug => annotations bucket (readonly,
	 *                                    destructive). A slug missing from the map is
	 *                                    treated as unknown-shape => NOT a read.
	 * @return bool True when at least one resolved slug is destructive.
	 */
	public static function has_destructive( array $resolved, array $known_annotations ) {
		foreach ( $resolved as $slug ) {
			$ann = $known_annotations[ $slug ] ?? array();
			if ( ! empty( $ann['destructive'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a resolved scope is provably read-ONLY: every slug is annotated and
	 * readonly. An unannotated (unknown-shape) slug fails this — the conservative
	 * frontend posture treats unknown as not-a-read.
	 *
	 * @param string[] $resolved
	 * @param array    $known_annotations
	 * @return bool
	 */
	public static function is_read_only( array $resolved, array $known_annotations ) {
		foreach ( $resolved as $slug ) {
			$ann = $known_annotations[ $slug ] ?? array();
			if ( empty( $ann['readonly'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Return only the provably-read slugs of a resolved scope (defence in depth).
	 *
	 * Strips destructive, write, and unannotated/unknown-shape abilities — a
	 * frontend agent is offered ONLY abilities that are annotated readonly. This is
	 * the deny-when-unsure filter the brief mandates for anonymous traffic.
	 *
	 * @param string[] $resolved
	 * @param array    $known_annotations
	 * @return string[] The hardened (read-only) scope, order preserved.
	 */
	public static function harden( array $resolved, array $known_annotations ) {
		$out = array();
		foreach ( $resolved as $slug ) {
			$ann = $known_annotations[ $slug ] ?? array();
			if ( ! empty( $ann['readonly'] ) && empty( $ann['destructive'] ) ) {
				$out[] = $slug;
			}
		}
		return array_values( $out );
	}
}
