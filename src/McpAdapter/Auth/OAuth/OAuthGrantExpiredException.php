<?php
/**
 * Typed internal outcome for a grant whose fixed authorization deadline passed
 * while its token-pair write was completing.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth;

/** Lets the token endpoint retain its existing public invalid_grant response. */
final class OAuthGrantExpiredException extends \RuntimeException {}
