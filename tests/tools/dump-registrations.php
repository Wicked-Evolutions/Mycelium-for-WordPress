<?php
/**
 * Dump emitted Registrar registrations to a contracts-harness snapshot.
 *
 * Registers a representative spread of abilities through the merged
 * Core\Registrar and emits the registration arrays in the SAME SHAPE the
 * contracts harness consumes:
 *
 *   { "abilities": [ { "slug": ..., "input_schema": ..., "output_schema": ... } ] }
 *
 * The output is piped through contracts/bin/check_schemas.py, which strict-
 * validates every emitted input/output schema against JSON Schema draft
 * 2020-12. This is the harness eating its own dog food: the engine that
 * 1,498 abilities re-register through must emit schemas the gate accepts —
 * including the no-arg Class A case (default schema { "type": "object" } with
 * NO properties key) and array-typed schemas (which MUST declare `items`).
 *
 * Run: php tests/tools/dump-registrations.php > candidate.json
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

require_once __DIR__ . '/../stubs/wordpress-stubs.php';
require_once __DIR__ . '/../../src/Core/Registrar.php';

use WickedEvolutions\Mycelium\Core\Registrar;

global $_wp_registered_abilities;
$_wp_registered_abilities = array();

$reg = new Registrar( 'cron', 'cron' );

// No-arg ability — Class A case. Default input_schema = { "type": "object" },
// no `properties` key. The validator rejects an empty properties map; omitting
// the key is the shape the gate must accept.
$reg->read(
	'cron/list-events',
	array(
		'label'       => 'List Cron Events',
		'description' => 'Returns all scheduled cron events.',
		'callback'    => static function () {
			return array();
		},
	)
);

// Read with an explicit object input_schema + array-typed property (items
// declared — the array-without-items silent-failure class the gate catches).
$reg->read(
	'content/list-posts',
	array(
		'label'        => 'List Posts',
		'description'  => 'Returns posts filtered by status.',
		'category'     => 'content',
		'input_schema' => array(
			'type'       => 'object',
			'properties' => array(
				'statuses' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
				),
			),
		),
		'output_schema' => array(
			'type'       => 'object',
			'properties' => array(
				'posts' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'object' ),
				),
			),
		),
		'callback'      => static function ( $input ) {
			return array( 'posts' => array() );
		},
	)
);

// Write ability (pro tier) with a required field + enum.
$reg->write(
	'content/create-post',
	array(
		'label'        => 'Create Post',
		'description'  => 'Creates a post.',
		'category'     => 'content',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'title' ),
			'properties' => array(
				'title'  => array( 'type' => 'string' ),
				'status' => array(
					'type' => 'string',
					'enum' => array( 'draft', 'publish', 'pending' ),
				),
			),
		),
		'callback'     => static function ( $input ) {
			return array( 'id' => 1 );
		},
	)
);

// Delete ability (pro tier, destructive).
$reg->delete(
	'media/delete-file',
	array(
		'label'        => 'Delete Media File',
		'description'  => 'Deletes a media attachment.',
		'category'     => 'media',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'attachment_id' ),
			'properties' => array(
				'attachment_id' => array( 'type' => 'integer' ),
			),
		),
		'callback'     => static function ( $input ) {
			return array( 'deleted' => true );
		},
	)
);

// Project the registered abilities into the contracts snapshot shape.
$abilities = array();
foreach ( wp_get_abilities() as $slug => $args ) {
	$entry = array( 'slug' => $slug );
	if ( isset( $args['input_schema'] ) ) {
		$entry['input_schema'] = $args['input_schema'];
	}
	if ( isset( $args['output_schema'] ) ) {
		$entry['output_schema'] = $args['output_schema'];
	}
	$abilities[] = $entry;
}

echo json_encode( array( 'abilities' => $abilities ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
