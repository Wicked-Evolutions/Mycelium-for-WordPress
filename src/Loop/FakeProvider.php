<?php
/**
 * Loop — FakeProvider: a scripted ProviderSeam for tests (Stage 7a).
 *
 * The deterministic provider the full-loop tests drive. It returns a queued
 * sequence of ProviderResults, one per generate() call — letting a test script an
 * exact conversation (request tool X, then tool Y, then a final answer) with no
 * network and no WordPress. When the script runs dry it returns a final empty
 * answer (the loop completes), so an over-long loop can never hang on the fake.
 *
 * It also records every PromptSpec it received, so a test can assert what the
 * engine assembled (skill injection, memory context, the offered scope).
 *
 * This is the ONLY ProviderSeam implementation exercised end-to-end in 7a;
 * WpAiClientProvider is verified statically against the cloned SDK (no WP 7.0
 * runtime in this lane).
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class FakeProvider implements ProviderSeam {

	/** @var ProviderResult[] Queued results, consumed in order. */
	private $script;

	/** @var int Next script index. */
	private $cursor = 0;

	/** @var PromptSpec[] Every spec generate() was called with (for assertions). */
	public $seen = array();

	/** @var bool Whether is_available() reports true. */
	private $available;

	/** @var string Reported model id. */
	private $model_id;

	/**
	 * @param ProviderResult[] $script    Results to return, one per turn.
	 * @param bool             $available is_available() return value (default true).
	 * @param string           $model_id  Reported model id.
	 */
	public function __construct( array $script = array(), $available = true, $model_id = 'fake/echo' ) {
		$this->script    = array_values( $script );
		$this->available = (bool) $available;
		$this->model_id  = (string) $model_id;
	}

	/** @return bool */
	public function is_available() {
		return $this->available;
	}

	/**
	 * Return the next scripted result; a final empty answer once the script is dry.
	 *
	 * @param PromptSpec $spec
	 * @return ProviderResult
	 */
	public function generate( PromptSpec $spec ) {
		$this->seen[] = $spec;
		if ( isset( $this->script[ $this->cursor ] ) ) {
			return $this->script[ $this->cursor++ ];
		}
		return new ProviderResult( '(end)', array() );
	}

	/** @return string */
	public function model_id() {
		return $this->model_id;
	}
}
