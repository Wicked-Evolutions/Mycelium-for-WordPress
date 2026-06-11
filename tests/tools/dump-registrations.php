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
//
// This ability also carries `compiled`/`replaces` (issue #1 C1): the kernel
// Registrar namespaces them under meta['wicked_evolutions'] (the #7 F1
// forward-migration). Projecting `meta` below lets check_meta_shape.py run its
// namespaced-PASS path against REAL Registrar-emitted meta — the path that had
// never run green in CI before the first meta-carrying module ports.
$reg->read(
	'cron/list-events',
	array(
		'label'       => 'List Cron Events',
		'description' => 'Returns all scheduled cron events.',
		'compiled'    => false,
		'replaces'    => null,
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

// Project the registered abilities into the contracts snapshot shape. `meta` is
// projected (issue #1 C1) so check_meta_shape.py validates real Registrar-
// emitted meta placement: governed keys (compiled/replaces) must live ONLY
// under meta['wicked_evolutions'], never top-level. Without projecting meta the
// namespaced-PASS path of check_meta_shape was unverifiable in CI.
$abilities = array();
foreach ( wp_get_abilities() as $slug => $args ) {
	$entry = array( 'slug' => $slug );
	if ( isset( $args['input_schema'] ) ) {
		$entry['input_schema'] = $args['input_schema'];
	}
	if ( isset( $args['output_schema'] ) ) {
		$entry['output_schema'] = $args['output_schema'];
	}
	if ( isset( $args['meta'] ) ) {
		$entry['meta'] = $args['meta'];
	}
	$abilities[] = $entry;
}

// `_runtime` marks this as a runtime snapshot (issue #1 Finding 1 + Finding 4):
// check_schemas.py then enforces the schema floor (>= 1) against the dump rather
// than treating it as a static inventory that may legitimately carry 0 schemas.
// mode=partial + guards={} because this is the kernel's own emission with no
// vendor-suite surfaces present — there are no detection guards to assert here.
$doc = array(
	'_runtime'  => array(
		'mode'   => 'partial',
		'guards' => new stdClass(),
	),
	'abilities' => $abilities,
);

echo json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
