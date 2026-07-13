<?php
/**
 * Member-bridge provider guard that prevents oversized final text persistence.
 *
 * @package WickedEvolutions\Mycelium\Loop\Chat
 */

namespace WickedEvolutions\Mycelium\Loop\Chat;

use WickedEvolutions\Mycelium\Loop\PromptSpec;
use WickedEvolutions\Mycelium\Loop\ProviderResult;
use WickedEvolutions\Mycelium\Loop\ProviderSeam;

defined( 'ABSPATH' ) || exit;

final class BoundedFluentMessagingProvider implements ProviderSeam {

	/** @var ProviderSeam */
	private $inner;

	/** @var int */
	private $limit;

	/** @var string */
	private $fallback;

	/** @var bool */
	private $oversized_final = false;

	public function __construct( ProviderSeam $inner, $limit, $fallback ) {
		$this->inner    = $inner;
		$this->limit    = max( 1, (int) $limit );
		$this->fallback = (string) $fallback;
	}

	public function is_available() {
		try {
			return true === $this->inner->is_available();
		} catch ( \Throwable $throwable ) {
			return false;
		}
	}

	public function generate( PromptSpec $spec ) {
		try {
			$result = $this->inner->generate( $spec );
		} catch ( \Throwable $throwable ) {
			return ProviderResult::from_error(
				'mycelium_member_messaging_provider_exception',
				'The member messaging provider failed before returning a result.'
			);
		}
		if ( ! $result instanceof ProviderResult ) {
			throw new \UnexpectedValueException( 'Provider returned an invalid result.' );
		}
		if ( $result->is_final() && self::text_length( $result->text ) > $this->limit ) {
			$this->oversized_final = true;
			return new ProviderResult( $this->fallback, array(), null, $result->usage, $result->served_model );
		}
		return $result;
	}

	public function model_id() {
		try {
			return (string) $this->inner->model_id();
		} catch ( \Throwable $throwable ) {
			return 'member-provider';
		}
	}

	public function oversized_final() {
		return $this->oversized_final;
	}

	private static function text_length( $text ) {
		if ( function_exists( 'mb_strlen' ) ) {
			$length = mb_strlen( (string) $text, 'UTF-8' );
			return false === $length ? PHP_INT_MAX : $length;
		}
		return strlen( (string) $text );
	}
}
