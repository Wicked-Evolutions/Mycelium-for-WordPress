<?php
/**
 * Ability discovery and governed call abilities (Stage C7).
 *
 * Mycelium-native discovery/call pair:
 *   mycelium/abilities-search read  — discover registered abilities by query,
 *                                      category, and operation.
 *   mycelium/abilities-call   write — call one registered ability by name.
 *
 * The call ability is intentionally also recognized by TurnEngine as a
 * meta-dispatcher. An agent using it does not gain extra power: the engine
 * preflights the inner target through the same scope and approval gates before
 * this wrapper can execute.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\Mycelium\Core\Registrar;

add_action(
	'wp_abilities_api_init',
	static function () {
		$args = array( 'capability' => 'manage_options' );
		if ( function_exists( 'mycelium_permission_gate' ) ) {
			$args['permission_gate'] = mycelium_permission_gate();
		}
		$reg = new Registrar( 'abilities', 'abilities', $args );

		$ability_entry_schema = array(
			'type'       => 'object',
			'properties' => array(
				'slug'         => array( 'type' => 'string', 'description' => 'Registered ability slug.' ),
				'category'     => array( 'type' => 'string', 'description' => 'Registered ability category.' ),
				'operation'    => array( 'type' => 'string', 'enum' => array( 'read', 'write', 'delete' ), 'description' => 'Operation inferred from ability annotations.' ),
				'tier'         => array( 'type' => 'string', 'description' => 'Ability tier from emitted metadata.' ),
				'readonly'     => array( 'type' => 'boolean', 'description' => 'Whether the ability is read-only.' ),
				'destructive'  => array( 'type' => 'boolean', 'description' => 'Whether the ability is destructive.' ),
				'idempotent'   => array( 'type' => 'boolean', 'description' => 'Whether the ability is idempotent.' ),
				'description'  => array( 'type' => 'string', 'description' => 'Human-readable ability description when available.' ),
				'input_schema' => array( 'description' => 'Input schema when include_schemas is true.' ),
				'output_schema'=> array( 'description' => 'Output schema when include_schemas is true and the ability declares one.' ),
			),
		);

		$reg->read(
			'mycelium/abilities-search',
			array(
				'label'         => 'Search Abilities',
				'description'   => 'Search the live WordPress Abilities registry by slug, category, operation, or description. Returns compact metadata by default; schemas are included only when requested.',
				'input_schema'  => array(
					'type'       => 'object',
					'properties' => array(
						'query'           => array( 'type' => 'string', 'description' => 'Optional case-insensitive search text matched against slug, category, and description.' ),
						'category'        => array( 'type' => 'string', 'description' => 'Optional category filter.' ),
						'operation'       => array( 'type' => 'string', 'enum' => array( 'read', 'write', 'delete' ), 'description' => 'Optional operation filter.' ),
						'limit'           => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Maximum results to return. Default 50, max 200.' ),
						'include_schemas' => array( 'type' => 'boolean', 'description' => 'Include input_schema and output_schema for each match. Default false.' ),
					),
				),
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'abilities' => array(
							'type'        => 'array',
							'items'       => $ability_entry_schema,
							'description' => 'Matching abilities in stable slug order.',
						),
						'total'     => array( 'type' => 'integer', 'description' => 'Total matches before limit.' ),
						'limit'     => array( 'type' => 'integer', 'description' => 'Applied result limit.' ),
					),
				),
				'callback'      => static function ( $input = null ) {
					$input           = is_array( $input ) ? $input : array();
					$query           = isset( $input['query'] ) ? strtolower( trim( (string) $input['query'] ) ) : '';
					$category_filter = isset( $input['category'] ) ? trim( (string) $input['category'] ) : '';
					$operation_filter= isset( $input['operation'] ) ? trim( (string) $input['operation'] ) : '';
					$limit           = isset( $input['limit'] ) ? max( 1, min( 200, (int) $input['limit'] ) ) : 50;
					$include_schemas = ! empty( $input['include_schemas'] );

					$abilities = function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : array();
					if ( ! is_array( $abilities ) && ! ( $abilities instanceof \Traversable ) ) {
						$abilities = array();
					}

					$matches = array();
					foreach ( $abilities as $slug => $ability ) {
						$entry = mycelium_ability_discovery_entry( (string) $slug, $ability, $include_schemas );
						if ( '' !== $category_filter && $entry['category'] !== $category_filter ) {
							continue;
						}
						if ( '' !== $operation_filter && $entry['operation'] !== $operation_filter ) {
							continue;
						}
						if ( '' !== $query ) {
							$haystack = strtolower( $entry['slug'] . ' ' . $entry['category'] . ' ' . $entry['description'] );
							if ( false === strpos( $haystack, $query ) ) {
								continue;
							}
						}
						$matches[] = $entry;
					}

					usort(
						$matches,
						static function ( $a, $b ) {
							return strcmp( $a['slug'], $b['slug'] );
						}
					);

					$total = count( $matches );
					return array(
						'abilities' => array_slice( $matches, 0, $limit ),
						'total'     => $total,
						'limit'     => $limit,
					);
				},
			)
		);

		$reg->write(
			'mycelium/abilities-call',
			array(
				'label'         => 'Call Ability',
				'description'   => 'Call one registered ability by name with parameters. When used by TurnEngine, the inner ability is preflighted through the agent scope and approval gates before this wrapper executes.',
				'input_schema'  => array(
					'type'       => 'object',
					'required'   => array( 'ability_name' ),
					'properties' => array(
						'ability_name' => array( 'type' => 'string', 'description' => 'Registered ability slug to call.' ),
						'parameters'   => array( 'type' => 'object', 'description' => 'Parameters passed to the inner ability.' ),
					),
				),
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'success'        => array( 'type' => 'boolean', 'description' => 'Whether the inner ability returned without a WP_Error.' ),
						'target_ability' => array( 'type' => 'string', 'description' => 'The inner ability slug.' ),
						'result'         => array( 'description' => 'The inner ability result when successful.' ),
						'error_code'     => array( 'type' => 'string', 'description' => 'WP_Error code when unsuccessful; empty on success.' ),
						'error_message'  => array( 'type' => 'string', 'description' => 'WP_Error message when unsuccessful; empty on success.' ),
					),
				),
				'callback'      => static function ( $input = null ) {
					$input       = is_array( $input ) ? $input : array();
					$target_slug = isset( $input['ability_name'] ) ? trim( (string) $input['ability_name'] ) : '';
					$params      = isset( $input['parameters'] ) && is_array( $input['parameters'] ) ? $input['parameters'] : array();

					if ( '' === $target_slug ) {
						return new \WP_Error(
							'mycelium_missing_ability_name',
							'ability_name is required.',
							array( 'status' => 400 )
						);
					}

					$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $target_slug ) : null;
					if ( ! $ability || ! method_exists( $ability, 'execute' ) ) {
						return new \WP_Error(
							'mycelium_unknown_ability',
							'The requested ability is not registered: ' . $target_slug,
							array( 'status' => 404, 'ability_name' => $target_slug )
						);
					}

					$permission = mycelium_ability_call_target_permission( $ability, $params );
					if ( $permission instanceof \WP_Error ) {
						return array(
							'success'        => false,
							'target_ability' => $target_slug,
							'result'         => null,
							'error_code'     => $permission->get_error_code(),
							'error_message'  => $permission->get_error_message(),
						);
					}
					if ( true !== $permission ) {
						return array(
							'success'        => false,
							'target_ability' => $target_slug,
							'result'         => null,
							'error_code'     => 'mycelium_target_ability_permission_denied',
							'error_message'  => 'Permission denied for target ability: ' . $target_slug,
						);
					}

					$result = $ability->execute( $params );
					if ( $result instanceof \WP_Error ) {
						return array(
							'success'        => false,
							'target_ability' => $target_slug,
							'result'         => null,
							'error_code'     => $result->get_error_code(),
							'error_message'  => $result->get_error_message(),
						);
					}

					return array(
						'success'        => true,
						'target_ability' => $target_slug,
						'result'         => $result,
						'error_code'     => '',
						'error_message'  => '',
					);
				},
			)
		);
	}
);

if ( ! function_exists( 'mycelium_ability_discovery_entry' ) ) {
	/**
	 * Project a registered ability into the compact discovery shape.
	 *
	 * @param string $slug
	 * @param mixed  $ability
	 * @param bool   $include_schemas
	 * @return array
	 */
	function mycelium_ability_discovery_entry( $slug, $ability, $include_schemas = false ) {
		$args        = is_array( $ability ) ? $ability : array();
		$real_slug   = is_object( $ability ) && method_exists( $ability, 'get_name' ) ? (string) $ability->get_name() : $slug;
		$category    = is_object( $ability ) && method_exists( $ability, 'get_category' ) ? (string) $ability->get_category() : (string) ( $args['category'] ?? '' );
		$description = is_object( $ability ) && method_exists( $ability, 'get_description' ) ? (string) $ability->get_description() : (string) ( $args['description'] ?? '' );
		$meta        = is_object( $ability ) && method_exists( $ability, 'get_meta' ) ? $ability->get_meta() : ( $args['meta'] ?? array() );
		$meta        = is_array( $meta ) ? $meta : array();
		$annotations = isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();

		$readonly    = ! empty( $annotations['readonly'] );
		$destructive = ! empty( $annotations['destructive'] );
		$operation   = isset( $annotations['permission'] ) && in_array( $annotations['permission'], array( 'read', 'write', 'delete' ), true )
			? $annotations['permission']
			: ( $readonly ? 'read' : ( $destructive ? 'delete' : 'write' ) );

		$entry = array(
			'slug'        => '' !== $real_slug ? $real_slug : $slug,
			'category'    => $category,
			'operation'   => $operation,
			'tier'        => (string) ( $meta['tier'] ?? 'free' ),
			'readonly'    => $readonly,
			'destructive' => $destructive,
			'idempotent'  => array_key_exists( 'idempotent', $annotations ) ? (bool) $annotations['idempotent'] : true,
			'description' => $description,
		);

		if ( $include_schemas ) {
			$entry['input_schema'] = is_object( $ability ) && method_exists( $ability, 'get_input_schema' )
				? $ability->get_input_schema()
				: ( $args['input_schema'] ?? array() );
			if ( is_object( $ability ) && method_exists( $ability, 'get_output_schema' ) ) {
				$entry['output_schema'] = $ability->get_output_schema();
			} elseif ( isset( $args['output_schema'] ) ) {
				$entry['output_schema'] = $args['output_schema'];
			}
		}

		return $entry;
	}
}

if ( ! function_exists( 'mycelium_ability_call_target_permission' ) ) {
	/**
	 * Check the target ability's own permission callback before wrapper execution.
	 *
	 * @param mixed $ability
	 * @param array $params
	 * @return bool|\WP_Error
	 */
	function mycelium_ability_call_target_permission( $ability, array $params ) {
		if ( is_object( $ability ) && method_exists( $ability, 'check_permissions' ) ) {
			$permission = $ability->check_permissions( $params );
			if ( $permission instanceof \WP_Error ) {
				return $permission;
			}
			return (bool) $permission;
		}

		return true;
	}
}
