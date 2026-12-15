<?php
/**
 * Exercise selected registered abilities on the package smoke WordPress site.
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

use WickedEvolutions\McpAdapter\Admin\PermissionManager;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || 'http://mycelium.test' !== get_option( 'home' ) ) {
	throw new RuntimeException( 'Ability behavior verification requires the disposable package smoke site.' );
}

function myc_behavior_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		WP_CLI::error( $message );
	}
}

function myc_behavior_ability( string $name, string $permission ): WP_Ability {
	$ability = wp_get_ability( $name );
	myc_behavior_assert( $ability instanceof WP_Ability, "Missing registered ability: {$name}." );
	myc_behavior_assert( $permission === PermissionManager::get_permission( $ability ), "Unexpected permission operation: {$name}." );
	return $ability;
}

/**
 * Observe durable fixture state around actual invocations. Missing snapshot
 * keys identify removed records. Capturing the second state is optional.
 */
function myc_behavior_observe( callable $invoke, callable $snapshot, bool $repeat ): array {
	$before = $snapshot();
	$first  = $invoke();
	$after  = $snapshot();
	$second = $repeat ? $invoke() : null;
	return array(
		'before'       => $before,
		'first'        => $first,
		'after'        => $after,
		'second'       => $second,
		'after_second' => $repeat ? $snapshot() : $after,
	);
}

function myc_behavior_violations( array $flags, array $effect ): array {
	$violations = array();
	if ( true === ( $flags['readonly'] ?? null ) && ( $effect['before'] !== $effect['after'] || $effect['after'] !== $effect['after_second'] ) ) {
		$violations[] = 'readonly';
	}
	if ( false === ( $flags['destructive'] ?? null ) && ( array_diff_key( $effect['before'], $effect['after'] ) || array_diff_key( $effect['after'], $effect['after_second'] ) ) ) {
		$violations[] = 'destructive';
	}
	if ( true === ( $flags['idempotent'] ?? null ) && $effect['after'] !== $effect['after_second'] ) {
		$violations[] = 'idempotent';
	}
	return $violations;
}

function myc_behavior_allowed( WP_Ability $ability, array $input, callable $snapshot, bool $repeat ): array {
	$name = $ability->get_name();
	myc_behavior_assert( true === $ability->check_permissions( $input ), "Fixture administrator was denied {$name}." );
	$sample = myc_behavior_observe( static fn() => $ability->execute( $input ), $snapshot, $repeat );
	foreach ( $repeat ? array( 'first', 'second' ) : array( 'first' ) as $invocation ) {
		$result = $sample[ $invocation ];
		myc_behavior_assert( ! is_wp_error( $result ), "Unexpected {$name} error during {$invocation} invocation: " . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
	}
	$violations = myc_behavior_violations( $ability->get_meta()['annotations'] ?? array(), $sample );
	myc_behavior_assert( array() === $violations, "{$name} contradicted its declaration: " . implode( ', ', $violations ) );
	return $sample;
}

add_filter(
	'pre_http_request',
	static function () {
		WP_CLI::error( 'Ability behavior fixture attempted an outbound WordPress HTTP request.' );
	}
);

$admin = get_user_by( 'login', 'admin' );
myc_behavior_assert( $admin instanceof WP_User && in_array( 'administrator', $admin->roles, true ), 'Expected the package smoke administrator.' );
wp_set_current_user( $admin->ID );
$subscriber = wp_insert_user(
	array(
		'user_login' => 'ability-fixture-subscriber',
		'user_pass'  => wp_generate_password(),
		'role'       => 'subscriber',
	)
);
myc_behavior_assert( is_int( $subscriber ) && $subscriber > 0, 'Could not seed the subscriber.' );
$post_id = wp_insert_post(
	array(
		'post_title'   => 'Ability behavior fixture',
		'post_status'  => 'draft',
		'post_content' => 'Only ever stored in the disposable site.',
	),
	true
);
myc_behavior_assert( is_int( $post_id ) && $post_id > 0, 'Could not seed the deletion fixture.' );

global $wpdb;
$original_description = get_option( 'blogdescription' );
$map_option = static function ( string $name ) use ( $wpdb ): array {
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	return null === $value ? array() : array( $name => $value );
};
$snapshot = static function () use ( $map_option, $wpdb, $post_id ): array {
	$state = $map_option( 'blogdescription' );
	$post  = $wpdb->get_row( $wpdb->prepare( "SELECT post_title, post_content, post_status FROM {$wpdb->posts} WHERE ID = %d", $post_id ), ARRAY_A );
	if ( null !== $post ) {
		$state['seeded_post'] = $post;
	}
	return $state;
};

update_option( 'blogdescription', 'Ability behavior baseline' );
$read   = myc_behavior_ability( 'content/get', 'read' );
$update = myc_behavior_ability( 'settings/update', 'write' );
$delete = myc_behavior_ability( 'content/delete', 'delete' );
$single = myc_behavior_ability( 'mcp-adapter/execute-ability', 'read' );
$batch  = myc_behavior_ability( 'mcp-adapter/batch-execute', 'read' );

$read_input   = array( 'id' => $post_id );
$option_input = array( 'option_name' => 'blogdescription' );
$write_input  = $option_input + array( 'option_value' => 'Ability behavior write' );
$delete_input = array( 'id' => $post_id, 'force' => true );
$read_effect  = myc_behavior_allowed( $read, $read_input, $snapshot, true );
myc_behavior_assert( 'Ability behavior fixture' === ( $read_effect['first']['title'] ?? null ), 'Read did not return the seeded post.' );
myc_behavior_assert( $read_effect['before'] === $read_effect['after_second'], 'Read changed sampled business state.' );

$write_effect = myc_behavior_allowed( $update, $write_input, $snapshot, true );
myc_behavior_assert( 'Ability behavior write' === ( $write_effect['after']['blogdescription'] ?? null ), 'Write did not persist the requested option.' );
myc_behavior_assert( true === ( $write_effect['first']['updated'] ?? null ), 'First write did not report a state change.' );
myc_behavior_assert( false === ( $write_effect['second']['updated'] ?? null ) && $write_effect['after'] === $write_effect['after_second'], 'Repeated write changed sampled business state.' );
myc_behavior_assert( $write_effect['before']['seeded_post'] === $write_effect['after']['seeded_post'], 'Write changed the unrelated post.' );

$dispatch_write = array(
	'ability_name' => 'settings/update',
	'parameters'   => $option_input + array( 'option_value' => 'Ability behavior dispatch' ),
);
$forbidden_dispatch = array(
	'ability_name' => 'settings/update',
	'parameters'   => $option_input + array( 'option_value' => 'Prohibited dispatcher write' ),
);
$before_denial  = $snapshot();
wp_set_current_user( $subscriber );
$denied_write = $update->execute( $option_input + array( 'option_value' => 'Prohibited direct write' ) );
$denied_dispatch = $single->execute( $forbidden_dispatch );
myc_behavior_assert( is_wp_error( $denied_write ) && 'ability_invalid_permissions' === $denied_write->get_error_code(), 'Subscriber should be denied by the native write permission check.' );
myc_behavior_assert( is_wp_error( $denied_dispatch ) && 'ability_invalid_permissions' === $denied_dispatch->get_error_code(), 'Subscriber should be denied by the dispatch target permission check.' );
myc_behavior_assert( $before_denial === $snapshot(), 'A denied call changed sampled business state.' );
wp_set_current_user( $admin->ID );

$single_effect = myc_behavior_allowed( $single, $dispatch_write, $snapshot, false );
myc_behavior_assert( true === ( $single_effect['first']['success'] ?? null ) && 'Ability behavior dispatch' === $single_effect['after']['blogdescription'], 'Dispatcher did not execute its permitted write target.' );

$batch_input  = array(
	'requests' => array(
		array( 'name' => 'mcp-adapter-get-started' ),
		array( 'name' => 'mcp-adapter/execute-ability', 'arguments' => $forbidden_dispatch ),
	),
);
$batch_effect = myc_behavior_allowed( $batch, $batch_input, $snapshot, false );
$batch_results = $batch_effect['first']['results'] ?? array();
myc_behavior_assert( 2 === count( $batch_results ), 'Batch should return a result for each requested target.' );
myc_behavior_assert( empty( $batch_results[0]['isError'] ) && ! empty( $batch_results[0]['content'] ), 'Batch did not execute the permitted read target.' );
myc_behavior_assert( true === ( $batch_results[1]['isError'] ?? null ) && 'nested_meta_dispatch' === ( $batch_results[1]['structuredContent']['error']['code'] ?? null ), 'Batch should reject the nested dispatcher explicitly.' );
myc_behavior_assert( $batch_effect['before'] === $batch_effect['after'], 'Batch changed sampled business state.' );

$before_delete = $snapshot();
$denied        = $delete->execute( $delete_input );
myc_behavior_assert( is_wp_error( $denied ) && 'mycelium_ability_disabled' === $denied->get_error_code(), 'Content delete should be disabled by default.' );
myc_behavior_assert( $before_delete === $snapshot(), 'Denied delete changed sampled business state.' );
$store         = mycelium_permission_store();
$original      = $store->resolved();
$enabled       = $original;
$enabled['content']['delete'] = true;
myc_behavior_assert( $store->update_option( $enabled ), 'Could not enable the disposable content delete gate.' );
$delete_effect = myc_behavior_allowed( $delete, $delete_input, $snapshot, false );
myc_behavior_assert( true === ( $delete_effect['first']['deleted'] ?? null ) && ! isset( $delete_effect['after']['seeded_post'] ), 'Enabled delete did not remove the seeded post.' );
myc_behavior_assert( $delete_effect['before']['blogdescription'] === $delete_effect['after']['blogdescription'], 'Delete altered an unrelated option.' );
myc_behavior_assert( $store->update_option( $original ), 'Could not restore the disposable permission store.' );

// Prove the same checker detects effects even when both return values agree.
$counter = 'mycelium_ci_effect_counter';
update_option( $counter, 0 );
$counter_snapshot = static fn() => $map_option( $counter );
$counter_effect   = myc_behavior_observe(
	static function () use ( $counter ) {
		update_option( $counter, (int) get_option( $counter ) + 1 );
		return true;
	},
	$counter_snapshot,
	true
);
myc_behavior_assert( array( 'readonly', 'idempotent' ) === myc_behavior_violations( array( 'readonly' => true, 'idempotent' => true ), $counter_effect ), 'Counter mutation escaped the read-only or idempotency check.' );
$drop_effect = myc_behavior_observe( static fn() => delete_option( $counter ), $counter_snapshot, false );
myc_behavior_assert( array( 'destructive' ) === myc_behavior_violations( array( 'destructive' => false ), $drop_effect ), 'Fixture deletion escaped the destructive check.' );

update_option( 'blogdescription', $original_description );
WP_CLI::success( 'Selected registered ability effects and dispatch controls verified. Three deliberate annotation contradictions rejected.' );
