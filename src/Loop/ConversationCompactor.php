<?php
/**
 * Loop — ConversationCompactor: bounds the prompt message window.
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

interface ConversationCompactor {

	/**
	 * @param array<int,array{role:string,content:string}> $messages
	 * @return array<int,array{role:string,content:string}>
	 */
	public function compact( array $messages );
}
