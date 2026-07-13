<?php
/**
 * Fail-closed member self-data binding for the first Fluent Community slice.
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

use WickedEvolutions\McpAdapter\Abilities\MetaDispatchGuard;

defined( 'ABSPATH' ) || exit;

final class SelfDataPolicy {

	const MAX_DISPATCH_DEPTH = 4;

	/** Exact read-only MVP allowlist. Values name member-subject fields to bind. */
	const ABILITIES = array(
		'fluent-community/list-courses'          => array(),
		'fluent-community/get-course'            => array(),
		'fluent-community/get-course-by-slug'    => array(),
		'fluent-community/list-lessons'          => array(),
		'fluent-community/get-lesson'             => array(),
		'fluent-community/get-course-progress'    => array( 'user_id' ),
		'fluent-community/get-course-enrollment'  => array( 'user_id' ),
	);

	/** Offer only the self-data slice (plus explicit transport dispatchers). */
	public function harden_scope( array $resolved_scope ) {
		return array_values( array_filter(
			$resolved_scope,
			static function( $slug ) {
				return array_key_exists( (string) $slug, self::ABILITIES )
					|| MetaDispatchGuard::is_dispatcher( (string) $slug );
			}
		) );
	}

	/**
	 * Bind a direct or meta-dispatched call to the immutable member principal.
	 *
	 * @return ToolCall|\WP_Error
	 */
	public function bind( ToolCall $call, RunPrincipals $principals, $depth = 0 ) {
		if ( ! $principals->self_data_only() ) {
			return $call;
		}
		if ( $depth > self::MAX_DISPATCH_DEPTH ) {
			return $this->error( 'mycelium_self_data_dispatch_depth', 'Nested self-data dispatch is too deep.' );
		}

		$dispatcher = MetaDispatchGuard::canonical_name( $call->ability );
		if ( null !== $dispatcher ) {
			return $this->bind_dispatcher( $call, $principals, $dispatcher, $depth );
		}

		if ( ! array_key_exists( $call->ability, self::ABILITIES ) ) {
			return $this->error( 'mycelium_self_data_ability_denied', 'The ability is outside the member self-data policy.' );
		}

		$args = $call->args;
		foreach ( self::ABILITIES[ $call->ability ] as $field ) {
			if ( array_key_exists( $field, $args ) ) {
				$is_integer_id = is_int( $args[ $field ] )
					|| ( is_string( $args[ $field ] ) && 1 === preg_match( '/\A[1-9][0-9]*\z/', $args[ $field ] ) );
				if ( ! $is_integer_id
					|| (int) $args[ $field ] !== $principals->member_user_id() ) {
					return $this->error( 'mycelium_self_data_subject_mismatch', 'The requested subject does not match the authenticated member.' );
				}
			}
			$args[ $field ] = $principals->member_user_id();
		}

		return new ToolCall( $call->ability, $args, $call->call_id );
	}

	private function bind_dispatcher( ToolCall $call, RunPrincipals $principals, $dispatcher, $depth ) {
		$args = $call->args;
		if ( in_array( $dispatcher, array( 'mcp-adapter/execute-ability', 'mycelium/abilities-call' ), true ) ) {
			$target = $this->ability_name_from_tool_name( $args['ability_name'] ?? '' );
			$params = isset( $args['parameters'] ) && is_array( $args['parameters'] ) ? $args['parameters'] : array();
			if ( '' === $target ) {
				return $this->error( 'mycelium_self_data_dispatch_invalid', 'The self-data dispatcher target is invalid.' );
			}
			$inner = $this->bind( new ToolCall( $target, $params, $call->call_id . ':inner' ), $principals, $depth + 1 );
			if ( $inner instanceof \WP_Error ) {
				return $inner;
			}
			$args['ability_name'] = $inner->ability;
			$args['parameters']   = $inner->args;
			return new ToolCall( $dispatcher, $args, $call->call_id );
		}

		$requests = isset( $args['requests'] ) && is_array( $args['requests'] ) ? $args['requests'] : null;
		if ( null === $requests || empty( $requests ) ) {
			return $this->error( 'mycelium_self_data_dispatch_invalid', 'The self-data batch is invalid.' );
		}
		$bound_requests = array();
		foreach ( $requests as $index => $request ) {
			if ( ! is_array( $request ) ) {
				return $this->error( 'mycelium_self_data_dispatch_invalid', 'The self-data batch is invalid.' );
			}
			$target = $this->ability_name_from_tool_name( $request['name'] ?? '' );
			$params = isset( $request['arguments'] ) && is_array( $request['arguments'] ) ? $request['arguments'] : array();
			if ( '' === $target ) {
				return $this->error( 'mycelium_self_data_dispatch_invalid', 'The self-data batch target is invalid.' );
			}
			$inner = $this->bind( new ToolCall( $target, $params, $call->call_id . ':inner:' . (string) $index ), $principals, $depth + 1 );
			if ( $inner instanceof \WP_Error ) {
				return $inner;
			}
			$request['name']      = $inner->ability;
			$request['arguments'] = $inner->args;
			$bound_requests[]     = $request;
		}
		$args['requests'] = $bound_requests;

		return new ToolCall( $dispatcher, $args, $call->call_id );
	}

	private function ability_name_from_tool_name( $tool_name ) {
		$tool_name = (string) $tool_name;
		if ( '' === $tool_name || false !== strpos( $tool_name, '/' ) || ! function_exists( 'wp_get_abilities' ) ) {
			return $tool_name;
		}
		$abilities = wp_get_abilities();
		if ( ! is_array( $abilities ) && ! ( $abilities instanceof \Traversable ) ) {
			return $tool_name;
		}
		foreach ( $abilities as $slug => $ability ) {
			$slug = is_object( $ability ) && method_exists( $ability, 'get_name' )
				? (string) $ability->get_name()
				: (string) $slug;
			if ( '' !== $slug && str_replace( '/', '-', $slug ) === $tool_name ) {
				return $slug;
			}
		}
		return $tool_name;
	}

	private function error( $code, $message ) {
		return new \WP_Error( $code, $message, array( 'status' => 403 ) );
	}
}
