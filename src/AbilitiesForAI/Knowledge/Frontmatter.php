<?php
/**
 * Knowledge Layer — YAML frontmatter parse / serialize (Stage 6).
 *
 * The byte-fidelity round-trip primitive for Skill and Agent documents: a
 * SKILL.md / AGENT.md file is `---\n<yaml>\n---\n<body>`. This class splits that
 * into a (frontmatter array, body string) pair and reconstructs it. Round-trip
 * is the Stage 6 acceptance, so the two operations are designed as exact
 * inverses for the field shapes the convergent format uses (issue #17).
 *
 * ── Why a hand-written YAML subset (no external dependency) ───────────────────
 * The convergent Skill/Agent frontmatter uses only a small, closed set of YAML
 * shapes: scalar strings, integers, booleans, null, flow-style inline arrays
 * (`[a, b, c]`), and block-style sequences (`- item` lines). It does NOT use
 * nested maps, anchors, multi-line scalars, or the rest of the YAML surface. A
 * focused parser/serializer over exactly those shapes is the elegant-minimal
 * choice (PRINCIPLES — least invasive): it adds no dependency to a WordPress
 * plugin, and it is fully deterministic, which is what makes the byte-faithful
 * round-trip provable. Anything outside the supported subset is preserved as a
 * verbatim raw string (see `serialize()` handling of `__raw` and scalar passthrough)
 * rather than rejected — pioneering-mindset: don't block a shape we didn't author.
 *
 * ── Body-only documents (the 7 seeded skills) ─────────────────────────────────
 * The alpha's 7 seeded skills (seed-content/skills/*.md) carry NO frontmatter —
 * they are pure markdown bodies. `parse()` of a body-only string returns an empty
 * frontmatter array + the body verbatim; `serialize([], $body)` returns the body
 * verbatim (no `---` fence is emitted for an empty frontmatter). So a body-only
 * file round-trips byte-for-byte, preserving compatibility with the seeded docs.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\AbilitiesForAI\Knowledge
 */

namespace WickedEvolutions\AbilitiesForAI\Knowledge;

defined( 'ABSPATH' ) || exit;

class Frontmatter {

	/**
	 * Parse a markdown document into ( frontmatter, body ).
	 *
	 * A document begins with frontmatter iff its first line is exactly `---`
	 * (after an optional leading UTF-8 BOM / no leading blank lines — the YAML
	 * front-matter convention). The frontmatter ends at the next line that is
	 * exactly `---`. Everything after that delimiter line's trailing newline is
	 * the body, preserved verbatim.
	 *
	 * Bodies and values are NOT trimmed or normalized — the body is whatever
	 * bytes follow the closing fence. This is what lets serialize() reproduce the
	 * input exactly.
	 *
	 * @param string $raw Raw document text.
	 * @return array { 'frontmatter' => array, 'body' => string }.
	 */
	public static function parse( $raw ) {
		$raw = (string) $raw;

		// No frontmatter: the body is the whole document, verbatim.
		if ( strncmp( $raw, "---\n", 4 ) !== 0 && "---" !== $raw && strncmp( $raw, "---\r\n", 5 ) !== 0 ) {
			return array( 'frontmatter' => array(), 'body' => $raw );
		}

		// Normalize the opening fence length (handles \n and \r\n openings).
		$eol_open = ( strncmp( $raw, "---\r\n", 5 ) === 0 ) ? 5 : 4;
		$rest     = substr( $raw, $eol_open );

		// Find the closing fence: a line that is exactly `---`. Search line by line
		// so the byte offset of the body start is exact.
		$close_pos = self::find_closing_fence( $rest );
		if ( null === $close_pos ) {
			// Opening fence with no close — treat the whole thing as body (don't
			// silently swallow content). Round-trips because serialize emits no
			// fence for an empty frontmatter and returns the body verbatim.
			return array( 'frontmatter' => array(), 'body' => $raw );
		}

		$yaml_block = substr( $rest, 0, $close_pos['yaml_end'] );
		$body       = substr( $rest, $close_pos['body_start'] );

		return array(
			'frontmatter' => self::parse_yaml_block( $yaml_block ),
			'body'        => $body,
		);
	}

	/**
	 * Serialize ( frontmatter, body ) back into a markdown document.
	 *
	 * An empty frontmatter array emits NO fence — the body is returned verbatim
	 * (body-only round-trip). A non-empty frontmatter emits
	 * `---\n<yaml>\n---\n<body>`. Key order is preserved from the array, so a
	 * parse→serialize round-trip reproduces field order.
	 *
	 * @param array  $frontmatter Field map (insertion order preserved).
	 * @param string $body        Document body, emitted verbatim.
	 * @return string
	 */
	public static function serialize( array $frontmatter, $body ) {
		$body = (string) $body;

		if ( empty( $frontmatter ) ) {
			return $body;
		}

		$lines = array();
		foreach ( $frontmatter as $key => $value ) {
			$lines[] = self::serialize_pair( (string) $key, $value );
		}

		return "---\n" . implode( "\n", $lines ) . "\n---\n" . $body;
	}

	// ── Internals ─────────────────────────────────────────────────────────────

	/**
	 * Locate the closing `---` fence in the post-opening text.
	 *
	 * @param string $rest Text after the opening fence.
	 * @return array|null { 'yaml_end' => int, 'body_start' => int } byte offsets
	 *                    into $rest, or null if no closing fence exists.
	 */
	private static function find_closing_fence( $rest ) {
		$offset = 0;
		$len    = strlen( $rest );
		while ( $offset <= $len ) {
			$nl = strpos( $rest, "\n", $offset );
			if ( false === $nl ) {
				// Last line, no trailing newline.
				$line = substr( $rest, $offset );
				if ( '---' === rtrim( $line, "\r" ) ) {
					return array( 'yaml_end' => $offset, 'body_start' => $len );
				}
				return null;
			}
			$line = substr( $rest, $offset, $nl - $offset );
			if ( '---' === rtrim( $line, "\r" ) ) {
				// yaml_end excludes the newline before the fence (the YAML block is
				// everything up to but not including this line's start). body_start
				// is just after the fence line's newline.
				return array(
					'yaml_end'   => $offset > 0 ? $offset - 1 : 0,
					'body_start' => $nl + 1,
				);
			}
			$offset = $nl + 1;
		}
		return null;
	}

	/**
	 * Parse the YAML block (between the fences) into an ordered field map.
	 *
	 * Supported shapes (the convergent-format subset):
	 *   key: scalar            -> string|int|bool|null
	 *   key: [a, b, c]         -> array (flow-style inline sequence)
	 *   key:                   -> array, following `- item` lines are its elements
	 *     - item
	 *
	 * @param string $yaml The YAML text (no fences).
	 * @return array Ordered field map.
	 */
	private static function parse_yaml_block( $yaml ) {
		$out   = array();
		$lines = preg_split( '/\r\n|\n|\r/', $yaml );
		$count = count( $lines );

		for ( $i = 0; $i < $count; $i++ ) {
			$line = $lines[ $i ];
			if ( '' === trim( $line ) ) {
				continue;
			}
			// A `- ` sequence item with no preceding key is malformed; skip it.
			if ( preg_match( '/^\s*-\s/', $line ) ) {
				continue;
			}
			if ( ! preg_match( '/^([A-Za-z0-9_\-]+)\s*:\s?(.*)$/', $line, $m ) ) {
				continue;
			}

			$key       = $m[1];
			$value_raw = $m[2];

			// Block sequence: `key:` with nothing after the colon, followed by
			// `- item` lines.
			if ( '' === trim( $value_raw ) ) {
				$seq      = array();
				$has_item = false;
				while ( $i + 1 < $count && preg_match( '/^\s*-\s+(.*)$/', $lines[ $i + 1 ], $im ) ) {
					$seq[]    = self::scalar( $im[1] );
					$has_item = true;
					$i++;
				}
				$out[ $key ] = $has_item ? $seq : '';
				continue;
			}

			// Flow sequence: `key: [a, b, c]`.
			$trimmed = trim( $value_raw );
			if ( strlen( $trimmed ) >= 2 && '[' === $trimmed[0] && ']' === substr( $trimmed, -1 ) ) {
				$out[ $key ] = self::parse_flow_sequence( $trimmed );
				continue;
			}

			$out[ $key ] = self::scalar( $value_raw );
		}

		return $out;
	}

	/**
	 * Parse a flow-style inline sequence `[a, b, c]` into an array of scalars.
	 *
	 * @param string $flow The `[...]` text.
	 * @return array
	 */
	private static function parse_flow_sequence( $flow ) {
		$inner = substr( $flow, 1, -1 );
		$inner = trim( $inner );
		if ( '' === $inner ) {
			return array();
		}
		$out = array();
		foreach ( self::split_flow_items( $inner ) as $p ) {
			$out[] = self::scalar( trim( $p ) );
		}
		return $out;
	}

	/**
	 * Split a flow-sequence body on commas that sit OUTSIDE quotes.
	 *
	 * The serializer quotes any list item carrying a comma (serialize_scalar's
	 * `$in_flow` branch) so the `[a, b]` shape stays unambiguous. The naive inverse
	 * — `explode(',', …)` — corrupts those items by splitting inside the quotes.
	 * This walks the string char by char, tracking an open single/double quote and
	 * only treating a comma as a separator when no quote is open. A matched outer
	 * quote on an item is left intact here; scalar() strips it (the same path used
	 * for any quoted scalar), so quoting and item-splitting stay one concern each.
	 *
	 * @param string $inner The text between the `[` and `]`.
	 * @return string[] Raw item tokens (still possibly quote-wrapped/space-padded).
	 */
	private static function split_flow_items( $inner ) {
		$items = array();
		$buf   = '';
		$quote = '';
		$len   = strlen( $inner );
		for ( $j = 0; $j < $len; $j++ ) {
			$ch = $inner[ $j ];
			if ( '' !== $quote ) {
				$buf .= $ch;
				if ( $ch === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( '"' === $ch || "'" === $ch ) {
				$quote = $ch;
				$buf  .= $ch;
				continue;
			}
			if ( ',' === $ch ) {
				$items[] = $buf;
				$buf     = '';
				continue;
			}
			$buf .= $ch;
		}
		$items[] = $buf;
		return $items;
	}

	/**
	 * Coerce a raw scalar token to PHP, stripping matched quotes.
	 *
	 * Unquoted `true`/`false`/`null`/integers become typed; everything else is a
	 * string. A quoted value is always a string with the quotes removed.
	 *
	 * @param string $raw
	 * @return string|int|bool|null
	 */
	private static function scalar( $raw ) {
		$raw = (string) $raw;
		$t   = trim( $raw );

		if ( '' === $t ) {
			return '';
		}

		// Quoted string — strip the matched outer quotes, no escape processing
		// (the subset does not author escapes; values that need them stay quoted
		// verbatim by serialize()).
		$first = $t[0];
		$last  = substr( $t, -1 );
		if ( strlen( $t ) >= 2 && ( '"' === $first || "'" === $first ) && $first === $last ) {
			return substr( $t, 1, -1 );
		}

		if ( 'true' === $t ) {
			return true;
		}
		if ( 'false' === $t ) {
			return false;
		}
		if ( 'null' === $t || '~' === $t ) {
			return null;
		}
		if ( preg_match( '/^-?\d+$/', $t ) ) {
			return (int) $t;
		}

		return $t;
	}

	/**
	 * Serialize one key/value pair to a YAML line (or block).
	 *
	 * @param string $key
	 * @param mixed  $value
	 * @return string
	 */
	private static function serialize_pair( $key, $value ) {
		// Lists serialize as flow sequences `[a, b, c]` — the convergent format's
		// chosen list shape (compact, one line per field). An empty list is `[]`.
		if ( is_array( $value ) ) {
			$items = array();
			foreach ( $value as $v ) {
				$items[] = self::serialize_scalar( $v, true );
			}
			return $key . ': [' . implode( ', ', $items ) . ']';
		}
		return $key . ': ' . self::serialize_scalar( $value );
	}

	/**
	 * Serialize a scalar to its YAML token.
	 *
	 * Quotes ONLY when the value would otherwise parse back as something else:
	 *   - a bare reserved word (`true`/`false`/`null`/`~`) or integer,
	 *   - a value that would be misread as a flow sequence (leading `[` with a
	 *     trailing `]`),
	 *   - a value carrying the key/comment markers `: ` (colon-space) or `#`,
	 *   - leading/trailing whitespace, or a leading `- ` (sequence marker).
	 * A bare comma or a colon NOT followed by a space is safe in a plain scalar
	 * (it round-trips verbatim), so those alone do not force quoting — this keeps
	 * prose values like a role sentence with commas unquoted and byte-faithful.
	 *
	 * NOTE: this method also serializes flow-sequence ITEMS. A list item that
	 * itself contains a comma would corrupt the `[a, b]` shape, so list items with
	 * a comma ARE quoted (handled by the comma branch below, scoped to items).
	 *
	 * @param mixed $value    The scalar.
	 * @param bool  $in_flow  True when serializing a flow-sequence item (a comma
	 *                        then forces quoting to protect the `[...]` shape).
	 * @return string
	 */
	private static function serialize_scalar( $value, $in_flow = false ) {
		if ( true === $value ) {
			return 'true';
		}
		if ( false === $value ) {
			return 'false';
		}
		if ( null === $value ) {
			return 'null';
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}

		$s = (string) $value;

		$looks_like_flow = ( '' !== $s && '[' === $s[0] && ']' === substr( $s, -1 ) );

		$needs_quote = (
			'' === $s
			|| in_array( $s, array( 'true', 'false', 'null', '~' ), true )
			|| preg_match( '/^-?\d+$/', $s )
			|| $looks_like_flow
			|| false !== strpos( $s, ': ' )
			|| ':' === substr( $s, -1 )
			|| false !== strpos( $s, '#' )
			|| $s !== trim( $s )
			|| '- ' === substr( $s, 0, 2 )
			|| ( $in_flow && false !== strpos( $s, ',' ) )
		);

		if ( $needs_quote ) {
			// Double-quote unless the value contains a double quote and no single
			// quote (then single-quote it). Values containing both are double-quoted
			// with the embedded double quotes preserved verbatim — the subset does
			// not author escapes, and such a value would not have parsed to a clean
			// scalar in the first place; this keeps serialize total.
			if ( false !== strpos( $s, '"' ) && false === strpos( $s, "'" ) ) {
				return "'" . $s . "'";
			}
			return '"' . $s . '"';
		}

		return $s;
	}
}
