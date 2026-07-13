<?php
/**
 * Immutable member-facing run identities.
 *
 * The member principal owns every self-data read. The AI sender principal is
 * carried separately for the eventual outbound Fluent Messaging reply and for
 * audit attribution; it never authorizes or executes a member data ability.
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class RunPrincipals {

	/** @var int */
	private $member_user_id;

	/** @var int */
	private $ai_sender_user_id;

	/** @var bool */
	private $self_data_only;

	/** @var string|null */
	private $member_input_error;

	/** @var string|null */
	private $sender_input_error;

	public function __construct( $member_user_id, $ai_sender_user_id, $self_data_only = true ) {
		list( $this->member_user_id, $this->member_input_error ) = self::normalize_id( $member_user_id );
		list( $this->ai_sender_user_id, $this->sender_input_error ) = self::normalize_id( $ai_sender_user_id );
		$this->self_data_only    = (bool) $self_data_only;
	}

	public function member_user_id() {
		return $this->member_user_id;
	}

	public function ai_sender_user_id() {
		return $this->ai_sender_user_id;
	}

	public function self_data_only() {
		return $this->self_data_only;
	}

	/** Metadata-only audit representation; no profile data is exposed. */
	public function audit_data() {
		return array(
			'member_user_id'    => $this->member_user_id,
			'ai_sender_user_id' => $this->ai_sender_user_id,
			'self_data_only'    => $this->self_data_only,
		);
	}

	/**
	 * Validate both identities and require the member to be the WP execution user.
	 *
	 * @return true|\WP_Error
	 */
	public function validate_runtime() {
		if ( ! $this->self_data_only ) {
			return $this->error( 'policy_disabled' );
		}
		if ( null !== $this->member_input_error || null !== $this->sender_input_error ) {
			$reason = 'missing' === $this->member_input_error || 'missing' === $this->sender_input_error
				? 'missing'
				: 'malformed';
			return $this->error( $reason );
		}
		if ( $this->member_user_id < 1 || $this->ai_sender_user_id < 1 ) {
			return $this->error( 'missing' );
		}
		if ( $this->member_user_id === $this->ai_sender_user_id ) {
			return $this->error( 'ambiguous' );
		}
		if ( ! function_exists( 'get_userdata' ) ) {
			return $this->error( 'stale' );
		}
		$member = get_userdata( $this->member_user_id );
		$sender = get_userdata( $this->ai_sender_user_id );
		if ( ! is_object( $member ) || ! is_object( $sender )
			|| (int) ( $member->ID ?? 0 ) !== $this->member_user_id
			|| (int) ( $sender->ID ?? 0 ) !== $this->ai_sender_user_id ) {
			return $this->error( 'stale' );
		}
		if ( ! function_exists( 'get_current_user_id' )
			|| $this->member_user_id !== (int) get_current_user_id() ) {
			return $this->error( 'inconsistent' );
		}

		return true;
	}

	/**
	 * Accept only a positive PHP integer or its canonical decimal string.
	 *
	 * Validate before canonicalization so booleans, floats, scientific notation,
	 * junk suffixes, leading-zero aliases, and integer overflow cannot collapse to
	 * a real WordPress user ID.
	 *
	 * @param mixed $value Raw principal input.
	 * @return array{0:int,1:string|null}
	 */
	private static function normalize_id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? array( $value, null ) : array( 0, 0 === $value ? 'missing' : 'malformed' );
		}

		if ( is_string( $value ) ) {
			if ( '' === $value || '0' === $value ) {
				return array( 0, 'missing' );
			}
			if ( preg_match( '/^[1-9][0-9]*$/D', $value ) ) {
				$id = (int) $value;
				if ( $id > 0 && (string) $id === $value ) {
					return array( $id, null );
				}
			}
		}

		return array( 0, 'malformed' );
	}

	private function error( $reason ) {
		return new \WP_Error(
			'mycelium_member_principal_invalid',
			'The member-facing run identity could not be validated.',
			array( 'status' => 403, 'reason' => (string) $reason )
		);
	}
}
