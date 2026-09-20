<?php

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Admin\Pagination;

final class AdminPaginationTest extends TestCase {
	public function test_sizes_are_explicit_and_invalid_inputs_fall_back_safely(): void {
		foreach ( array( 10, 20, 50, 100, 150, 300 ) as $size ) {
			$this->assertSame( $size, Pagination::page_size( (string) $size ) );
		}
		foreach ( array( null, array( 300 ), '300x', -1, 0, 10000, 30 ) as $invalid ) {
			$this->assertSame( 20, Pagination::page_size( $invalid ) );
		}
	}

	public function test_empty_and_single_page_lists_keep_the_size_control_and_disabled_navigation(): void {
		foreach ( array( 0, 7 ) as $total ) {
			ob_start();
			Pagination::render( array( 'total' => $total, 'per_page' => 20, 'page' => 1 ), 'https://example.test/wp-admin/admin.php?page=mycelium', 'ability_page' );
			$html = (string) ob_get_clean();
			$this->assertSame( 6, substr_count( $html, '<option ' ) );
			$this->assertSame( 2, substr_count( $html, 'type="button" disabled' ) );
			$this->assertStringContainsString( ( $total ? '1–7 of 7' : '0–0 of 0' ), $html );
			$this->assertStringContainsString( 'Rows per page', $html );
		}
	}

	public function test_page_size_links_reset_to_first_page_and_keep_filters(): void {
		ob_start();
		Pagination::render( array( 'total' => 249, 'per_page' => 20, 'page' => 3 ), 'https://example.test/wp-admin/admin.php?page=mycelium&permission_panel=abilities&ability_query=activate', 'ability_page' );
		$html = html_entity_decode( (string) ob_get_clean(), ENT_QUOTES );
		$this->assertStringContainsString( '41–60 of 249', $html );
		$this->assertStringContainsString( 'permission_panel=abilities&ability_query=activate&ability_page=1&per_page=300', $html );
		$this->assertStringContainsString( 'ability_page=2&per_page=20', $html );
		$this->assertStringContainsString( 'ability_page=4&per_page=20', $html );
	}
}
