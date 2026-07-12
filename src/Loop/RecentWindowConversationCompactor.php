<?php
/**
 * Loop — RecentWindowConversationCompactor: safe prompt windowing.
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class RecentWindowConversationCompactor implements ConversationCompactor {

	const DEFAULT_MAX_MESSAGES = 24;

	/** @var int */
	private $max_messages;

	/** @var callable|null */
	private $summarizer;

	/**
	 * @param int           $max_messages Maximum messages sent to the provider.
	 * @param callable|null $summarizer   Optional future summary hook; failures are fail-safe.
	 */
	public function __construct( $max_messages = self::DEFAULT_MAX_MESSAGES, $summarizer = null ) {
		$this->max_messages = max( 4, (int) $max_messages );
		$this->summarizer   = is_callable( $summarizer ) ? $summarizer : null;
	}

	/**
	 * @inheritDoc
	 */
	public function compact( array $messages ) {
		if ( count( $messages ) <= $this->max_messages ) {
			return array_values( $messages );
		}
		$initial = isset( $messages[0] ) && is_array( $messages[0] ) ? $messages[0] : null;

		$denial_pair = $this->last_denial_pair( $messages );
		$reserve     = is_array( $denial_pair ) ? count( $denial_pair ) : 0;
		$window_max  = max( 2, $this->max_messages - $reserve );

		$start = max( 0, count( $messages ) - $window_max );
		while ( $start > 0 && 'tool' === (string) ( $messages[ $start ]['role'] ?? '' ) ) {
			$start--;
		}

		$window = array_slice( $messages, $start );
		if ( count( $window ) > $window_max ) {
			$window = array_slice( $window, count( $window ) - $window_max );
			while ( ! empty( $window ) && 'tool' === (string) ( $window[0]['role'] ?? '' ) ) {
				array_shift( $window );
			}
		}
		$window = $this->prepend_denial_pair( $window, $denial_pair );

		if ( null === $this->summarizer || 0 === $start ) {
			return $this->preserve_initial( $initial, $window );
		}

		try {
			$summary = call_user_func( $this->summarizer, array_slice( $messages, 0, $start ) );
			if ( is_string( $summary ) && '' !== trim( $summary ) && count( $window ) < $this->max_messages ) {
				array_unshift( $window, array( 'role' => 'system', 'content' => trim( $summary ) ) );
			}
		} catch ( \Throwable $e ) {
			return $this->preserve_initial( $initial, $window );
		}

		return $this->preserve_initial( $initial, $window );
	}

	/**
	 * Keep the first message (the run's original objective) in every compacted view.
	 *
	 * When the selected window is already full, fold one adjacent assistant/tool pair
	 * into a single assistant context message. No content is discarded, the objective
	 * regains a slot, and any remaining tool messages still have an assistant ancestor.
	 *
	 * @param array|null $initial
	 * @param array<int,array{role:string,content:string}> $window
	 * @return array<int,array{role:string,content:string}>
	 */
	private function preserve_initial( $initial, array $window ) {
		$window = array_values( $window );
		if ( ! is_array( $initial ) ) {
			return $window;
		}

		while ( count( $window ) >= $this->max_messages ) {
			$compacted = $this->fold_assistant_tool_pair( $window );
			if ( $compacted === $window ) {
				array_shift( $window );
				while ( ! empty( $window ) && 'tool' === (string) ( $window[0]['role'] ?? '' ) ) {
					array_shift( $window );
				}
			} else {
				$window = $compacted;
			}
		}

		array_unshift( $window, $initial );
		return array_values( $window );
	}

	/**
	 * Fold one assistant request and its immediate tool feedback to free one slot.
	 * Prefer ordinary feedback so a preserved denial remains a structured tool message
	 * whenever the window has another pair available.
	 *
	 * @param array<int,array{role:string,content:string}> $window
	 * @return array<int,array{role:string,content:string}>
	 */
	private function fold_assistant_tool_pair( array $window ) {
		$fallback = null;
		for ( $i = count( $window ) - 2; $i >= 0; $i-- ) {
			if ( 'assistant' !== (string) ( $window[ $i ]['role'] ?? '' ) || 'tool' !== (string) ( $window[ $i + 1 ]['role'] ?? '' ) ) {
				continue;
			}
			if ( null === $fallback ) {
				$fallback = $i;
			}
			if ( ! $this->is_denial_message( $window[ $i + 1 ] ) ) {
				return $this->fold_pair_at( $window, $i );
			}
		}
		return null === $fallback ? $window : $this->fold_pair_at( $window, $fallback );
	}

	/**
	 * @param array<int,array{role:string,content:string}> $window
	 * @param int $index
	 * @return array<int,array{role:string,content:string}>
	 */
	private function fold_pair_at( array $window, $index ) {
		$assistant            = $window[ $index ];
		$assistant['content'] = rtrim( (string) ( $assistant['content'] ?? '' ) )
			. "\n\nTool feedback:\n"
			. (string) ( $window[ $index + 1 ]['content'] ?? '' );
		array_splice( $window, $index, 2, array( $assistant ) );
		return array_values( $window );
	}

	/**
	 * @param array{role?:string,content?:string} $message
	 * @return bool
	 */
	private function is_denial_message( array $message ) {
		$payload = json_decode( (string) ( $message['content'] ?? '' ), true );
		return is_array( $payload ) && true === ( $payload['denied'] ?? false );
	}

	/**
	 * @param array<int,array{role:string,content:string}> $messages
	 * @return array<int,array{role:string,content:string}>|null
	 */
	private function last_denial_pair( array $messages ) {
		for ( $i = count( $messages ) - 1; $i >= 1; $i-- ) {
			if ( 'tool' !== (string) ( $messages[ $i ]['role'] ?? '' ) ) {
				continue;
			}
			$payload = json_decode( (string) ( $messages[ $i ]['content'] ?? '' ), true );
			if ( ! is_array( $payload ) || true !== ( $payload['denied'] ?? false ) ) {
				continue;
			}
			for ( $j = $i - 1; $j >= 0; $j-- ) {
				if ( 'assistant' === (string) ( $messages[ $j ]['role'] ?? '' ) ) {
					return $this->trim_denial_cluster( array_slice( $messages, $j, $i - $j + 1 ) );
				}
				if ( 'user' === (string) ( $messages[ $j ]['role'] ?? '' ) ) {
					break;
				}
			}
		}
		return null;
	}

	/**
	 * @param array<int,array{role:string,content:string}> $window
	 * @param array<int,array{role:string,content:string}>|null $denial_pair
	 * @return array<int,array{role:string,content:string}>
	 */
	private function prepend_denial_pair( array $window, $denial_pair ) {
		if ( null === $denial_pair ) {
			return $window;
		}
		foreach ( $window as $message ) {
			if ( $message === $denial_pair[ count( $denial_pair ) - 1 ] ) {
				return $window;
			}
		}
		$available = $this->max_messages - count( $window );
		if ( $available < 2 ) {
			return $window;
		}
		$denial_pair = $this->trim_denial_cluster_to( $denial_pair, $available );
		$window = array_merge( $denial_pair, $window );
		return $window;
	}

	/**
	 * Keep the assistant request and the tail of its tool feedback, always including
	 * the denied tool itself when cap pressure is severe.
	 *
	 * @param array<int,array{role:string,content:string}> $cluster
	 * @return array<int,array{role:string,content:string}>
	 */
	private function trim_denial_cluster( array $cluster ) {
		return $this->trim_denial_cluster_to( $cluster, $this->max_messages );
	}

	/**
	 * @param array<int,array{role:string,content:string}> $cluster
	 * @param int $limit
	 * @return array<int,array{role:string,content:string}>
	 */
	private function trim_denial_cluster_to( array $cluster, $limit ) {
		$limit = (int) $limit;
		if ( count( $cluster ) <= $limit ) {
			return $cluster;
		}
		if ( $limit < 2 ) {
			return array();
		}
		$assistant = $cluster[0];
		$tail      = array_slice( $cluster, -1 * max( 1, $limit - 1 ) );
		return array_merge( array( $assistant ), $tail );
	}
}
