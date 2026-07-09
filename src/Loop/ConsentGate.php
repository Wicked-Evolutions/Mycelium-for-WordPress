<?php
/**
 * Loop — ConsentGate: visitor consent operations for agent runs.
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

interface ConsentGate {

	const STORE_MEMORY      = 'store_memory';
	const USE_MEMORY        = 'use_memory';
	const STORE_TRANSCRIPT  = 'store_transcript';
	const SHARE_TRANSCRIPT  = 'share_transcript';
	const ESCALATE_TO_HUMAN = 'escalate_to_human';

	/**
	 * Whether the current visitor context explicitly permits an operation.
	 *
	 * @param string $operation One of the consent operation constants.
	 * @param array  $context   Run context for auditing/future policy.
	 * @return bool
	 */
	public function permits( $operation, array $context = array() );
}
