<?php
/**
 * Project permission and behavior annotations from emitted registrations.
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

use WickedEvolutions\McpAdapter\Admin\PermissionManager;

require_once __DIR__ . '/../../src/McpAdapter/Admin/PermissionManager.php';

// The array-backed emission harnesses expose registered meta through this
// stand-in. The Adapter harness already uses its own WP_Ability test class.
if ( ! class_exists( 'WP_Ability', false ) ) {
	class_alias( Myc_Test_Ability::class, 'WP_Ability' );
}

/**
 * The permission operation follows the same resolver as MCP scope checks.
 * The three nullable fields preserve what was actually declared.
 *
 * @param WP_Ability  $ability             The emitted ability.
 * @param string|null $contract_operation  Historical operation for a frozen fixture.
 * @return array
 */
function myc_inventory_fields( WP_Ability $ability, ?string $contract_operation = null ): array {
	$annotations = $ability->get_meta()['annotations'] ?? array();
	$permission  = PermissionManager::get_permission( $ability );
	$fields      = array(
		'permission_operation' => $permission,
		'readonly'             => $annotations['readonly'] ?? null,
		'destructive'          => $annotations['destructive'] ?? null,
		'idempotent'           => $annotations['idempotent'] ?? null,
		'operation'            => $contract_operation ?? $permission,
	);
	if ( $fields['operation'] !== $permission ) {
		$fields['contract_operation'] = $fields['operation'];
	}
	return $fields;
}
