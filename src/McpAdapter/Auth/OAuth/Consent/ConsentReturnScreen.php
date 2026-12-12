<?php
/**
 * First-party continuation screens for interactive HTTPS OAuth consent.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth\Consent;

final class ConsentReturnScreen {

	private const STYLE = 'body{font:1rem/1.55 system-ui,sans-serif;background:#f4f6f7;color:#17262c;margin:0;padding:clamp(1rem,6vw,4rem) 1rem}main{max-width:35rem;margin:auto;background:#fff;border:1px solid #d5dee0;border-radius:1rem;padding:clamp(1.25rem,5vw,2.5rem)}h1{font-size:clamp(1.5rem,5vw,2rem);line-height:1.2;margin:0}strong{display:block;overflow-wrap:anywhere;font-size:1.1rem}p:last-child{margin-bottom:0}.actions{display:flex;flex-wrap:wrap;gap:.8rem;margin-top:1.5rem}.actions button,.actions a{font:inherit;padding:.65rem 1rem;border:1px solid #134a52;border-radius:.375rem;color:#134a52;background:#fff;cursor:pointer}.actions .primary{background:#134a52;color:#fff;text-decoration:none}.actions :focus-visible{outline:3px solid #205f76;outline-offset:3px}';

	public static function render_intent( string $origin, string $action_url, string $selector, bool $denied ): never {
		self::send_headers( 200, true );
		echo self::build_intent_html( $origin, $action_url, $selector, $denied ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the builder.
		exit;
	}

	public static function render_delivery( string $local_url ): never {
		self::send_headers( 200 );
		echo self::build_delivery_html( $local_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the builder.
		exit;
	}

	public static function render_status( string $title, string $detail, int $status = 400 ): never {
		self::send_headers( $status );
		echo self::document( $title, '<p>' . esc_html( $detail ) . '</p>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the builder.
		exit;
	}

	private static function send_headers( int $status, bool $has_form = false ): void {
		status_header( $status );
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Cache-Control: no-store, no-cache, max-age=0' );
		header( 'Pragma: no-cache' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Frame-Options: DENY' );
		$form = $has_form ? "'self'" : "'none'";
		$style_hash = base64_encode( hash( 'sha256', self::STYLE, true ) );
		header( "Content-Security-Policy: default-src 'none'; base-uri 'none'; form-action {$form}; frame-ancestors 'none'; style-src 'sha256-{$style_hash}'" );
	}

	/** Display only the registered origin and a first-party POST with a one-use selector. */
	public static function build_intent_html( string $origin, string $action_url, string $selector, bool $denied ): string {
		$title = $denied ? __( 'Return with your decision', 'mcp-adapter' ) : __( 'Continue to finish connecting', 'mcp-adapter' );
		$detail = $denied
			? __( 'Continue to tell the app you declined access.', 'mcp-adapter' )
			: __( 'Continue only if you started this connection and recognize the address below.', 'mcp-adapter' );

		ob_start();
		?>
<p><?php echo esc_html( $detail ); ?></p>
<p><strong><?php echo esc_html( $origin ); ?></strong></p>
<form class="actions" method="post" action="<?php echo esc_url( $action_url ); ?>">
	<input type="hidden" name="<?php echo esc_attr( ConsentReturn::SELECTOR_FIELD ); ?>" value="<?php echo esc_attr( $selector ); ?>">
	<button type="submit" class="primary" name="<?php echo esc_attr( ConsentReturn::ACTION_FIELD ); ?>" value="<?php echo esc_attr( ConsentReturn::ACTION_CONTINUE ); ?>"><?php esc_html_e( 'Continue', 'mcp-adapter' ); ?></button>
	<button type="submit" name="<?php echo esc_attr( ConsentReturn::ACTION_FIELD ); ?>" value="<?php echo esc_attr( ConsentReturn::ACTION_CANCEL ); ?>"><?php esc_html_e( 'Cancel', 'mcp-adapter' ); ?></button>
</form>
<p><?php esc_html_e( 'No new access has been granted. You have two minutes to continue or cancel.', 'mcp-adapter' ); ?></p>
		<?php
		return self::document( $title, (string) ob_get_clean() );
	}

	/** Start a same-origin GET after the explicit POST, with an ordinary link if refresh is disabled. */
	public static function build_delivery_html( string $local_url ): string {
		$title = __( 'Returning to the app', 'mcp-adapter' );
		ob_start();
		?>
<p><?php esc_html_e( 'If this page does not advance, select Continue.', 'mcp-adapter' ); ?></p>
<p class="actions"><a class="primary" rel="noreferrer" href="<?php echo esc_url( $local_url ); ?>"><?php esc_html_e( 'Continue', 'mcp-adapter' ); ?></a></p>
		<?php
		return self::document( $title, (string) ob_get_clean(), $local_url );
	}

	private static function document( string $title, string $body, ?string $refresh_url = null ): string {
		ob_start();
		?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if ( null !== $refresh_url ) : ?>
<meta http-equiv="refresh" content="<?php echo esc_attr( '0;url=' . $refresh_url ); ?>">
<?php endif; ?>
<title><?php echo esc_html( $title ); ?></title>
<style><?php echo self::STYLE; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static stylesheet, pinned by CSP hash. ?></style>
</head>
<body>
<main>
<h1><?php echo esc_html( $title ); ?></h1>
<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped HTML in the page builders. ?>
</main>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}
}
