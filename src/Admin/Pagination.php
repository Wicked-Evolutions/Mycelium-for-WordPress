<?php
/** Shared pagination for Mycelium's native administration lists. */

declare( strict_types=1 );

namespace WickedEvolutions\Mycelium\Admin;

final class Pagination {
	public const PAGE_SIZES = array( 10, 20, 50, 100, 150, 300 );

	public static function page_size( mixed $value ): int {
		return ( is_int( $value ) || is_string( $value ) ) && in_array( (string) $value, array_map( 'strval', self::PAGE_SIZES ), true ) ? (int) $value : 20;
	}

	/** The URL contains only the caller's whitelisted route and filter values. */
	public static function render( array $result, string $url, string $page_key ): void {
		$total = (int) $result['total'];
		$per_page = self::page_size( $result['per_page'] );
		$pages = max( 1, (int) ceil( $total / $per_page ) );
		$page = max( 1, min( $pages, (int) $result['page'] ) );
		$start = $total ? ( $page - 1 ) * $per_page + 1 : 0;
		$end = min( $page * $per_page, $total );
		$current = add_query_arg( array( $page_key => $page, 'per_page' => $per_page ), $url );
		echo '<nav class="mycelium-pagination" aria-label="' . esc_attr__( 'Pagination', 'mycelium' ) . '">';
		echo '<span class="mycelium-pagination-info">' . sprintf( esc_html__( '%1$d–%2$d of %3$d', 'mycelium' ), $start, $end, $total ) . '</span>';
		echo '<label>' . esc_html__( 'Rows per page', 'mycelium' ) . ' <select data-mycelium-page-size data-current-url="' . esc_url( $current ) . '">';
		foreach ( self::PAGE_SIZES as $size ) {
			$destination = add_query_arg( array( $page_key => 1, 'per_page' => $size ), $url );
			// The selected option retains this page until a different size is chosen.
			echo '<option value="' . esc_url( $size === $per_page ? $current : $destination ) . '"' . ( $size === $per_page ? ' selected' : '' ) . '>' . esc_html( (string) $size ) . '</option>';
		}
		echo '</select></label><span class="mycelium-pagination-pages">';
		self::render_link( __( 'Previous', 'mycelium' ), $page > 1 ? add_query_arg( array( $page_key => $page - 1, 'per_page' => $per_page ), $url ) : '' );
		echo '<span>' . sprintf( esc_html__( 'Page %1$d of %2$d', 'mycelium' ), $page, $pages ) . '</span>';
		self::render_link( __( 'Next', 'mycelium' ), $page < $pages ? add_query_arg( array( $page_key => $page + 1, 'per_page' => $per_page ), $url ) : '' );
		echo '</span></nav>';
	}

	private static function render_link( string $label, string $url ): void {
		if ( '' === $url ) {
			echo '<button class="button" type="button" disabled>' . esc_html( $label ) . '</button>';
		} else {
			echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
	}
}
