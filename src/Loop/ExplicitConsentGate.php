<?php
/**
 * Loop — ExplicitConsentGate: deny by default until interactive consent exists.
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class ExplicitConsentGate implements ConsentGate {

	/** @var array<string,bool> */
	private $allowed = array();

	/** @var bool */
	private $interactive;

	/**
	 * @param string[] $allowed_operations Explicitly consented operation names.
	 * @param bool     $interactive        Whether consent came from an interactive visitor action.
	 */
	public function __construct( array $allowed_operations = array(), $interactive = false ) {
		$this->interactive = (bool) $interactive;

		$vocabulary = array_fill_keys( self::operations(), true );
		foreach ( $allowed_operations as $operation ) {
			$operation = (string) $operation;
			if ( isset( $vocabulary[ $operation ] ) ) {
				$this->allowed[ $operation ] = true;
			}
		}
	}

	/**
	 * @inheritDoc
	 */
	public function permits( $operation, array $context = array() ) {
		return $this->interactive && isset( $this->allowed[ (string) $operation ] );
	}

	/**
	 * @return string[]
	 */
	public static function operations() {
		return array(
			ConsentGate::STORE_MEMORY,
			ConsentGate::USE_MEMORY,
			ConsentGate::STORE_TRANSCRIPT,
			ConsentGate::SHARE_TRANSCRIPT,
			ConsentGate::ESCALATE_TO_HUMAN,
		);
	}
}
