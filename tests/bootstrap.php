<?php

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

class WP_Post {
	public int $ID              = 0;
	public string $post_type    = 'post';
	public string $post_status  = 'draft';
	public string $post_content = '';
}

class WP_Error {
	private string $message;

	public function __construct( string $code = '', string $message = '' ) {
		$this->message = $message;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

class WP_REST_Request {}
class WP_REST_Response {}

$GLOBALS['social_media_reposter_test_state'] = array(
	'options'       => array(),
	'posts'         => array(),
	'post_meta'     => array(),
	'scheduled'     => array(),
	'revisions'     => array(),
	'activation_hooks' => array(),
	'option_autoload'  => array(),
	'fail_schedule' => false,
);

function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['social_media_reposter_test_state']['actions'][ $hook ][] = compact( 'callback', 'priority', 'accepted_args' );
}

function register_activation_hook( string $file, callable $callback ): void {
	$GLOBALS['social_media_reposter_test_state']['activation_hooks'][ $file ] = $callback;
}

function add_option( string $option, $value = '', string $deprecated = '', $autoload = true ): bool {
	$GLOBALS['social_media_reposter_test_state']['options'][ $option ] = $value;
	$GLOBALS['social_media_reposter_test_state']['option_autoload'][ $option ] = $autoload;
	return true;
}

function __( string $text, string $domain = '' ): string {
	return $text;
}

function esc_html__( string $text, string $domain = '' ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function esc_html_e( string $text, string $domain = '' ): void {
	echo esc_html__( $text, $domain );
}

function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function checked( $checked, $current = true, bool $display = true ): string {
	$result = (string) $checked === (string) $current ? 'checked="checked"' : '';
	if ( $display ) {
		echo $result;
	}
	return $result;
}

function wp_nonce_field( string $action, string $name ): void {
	echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="nonce">';
}

function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function wp_verify_nonce( string $nonce, string $action ): bool {
	return $GLOBALS['social_media_reposter_test_state']['nonce_valid'] ?? true;
}

function current_user_can( string $capability, ...$args ): bool {
	return $GLOBALS['social_media_reposter_test_state']['current_user_can'] ?? true;
}

function sanitize_text_field( $value ): string {
	return trim( (string) $value );
}

function sanitize_key( string $key ): string {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) );
}

function wp_generate_password( int $length = 12, bool $special_chars = true, bool $extra_special_chars = false ): string {
	return str_repeat( 'x', $length );
}

function get_option( string $option, $default = false ) {
	return $GLOBALS['social_media_reposter_test_state']['options'][ $option ] ?? $default;
}

function update_post_meta( int $post_id, string $key, $value ): void {
	$GLOBALS['social_media_reposter_test_state']['post_meta'][ $post_id ][ $key ] = $value;
}

function add_post_meta( int $post_id, string $key, $value, bool $unique = false ): bool {
	if ( $unique && isset( $GLOBALS['social_media_reposter_test_state']['post_meta'][ $post_id ][ $key ] ) ) {
		return false;
	}
	$GLOBALS['social_media_reposter_test_state']['post_meta'][ $post_id ][ $key ] = $value;
	return true;
}

function delete_post_meta( int $post_id, string $key, $value = '' ): bool {
	$existing = $GLOBALS['social_media_reposter_test_state']['post_meta'][ $post_id ][ $key ] ?? null;
	if ( null === $existing || ( '' !== $value && $existing !== $value ) ) {
		return false;
	}
	unset( $GLOBALS['social_media_reposter_test_state']['post_meta'][ $post_id ][ $key ] );
	return true;
}

function get_post_meta( int $post_id, string $key, bool $single = false ) {
	return $GLOBALS['social_media_reposter_test_state']['post_meta'][ $post_id ][ $key ] ?? '';
}

function get_post( int $post_id ) {
	return $GLOBALS['social_media_reposter_test_state']['posts'][ $post_id ] ?? null;
}

function metadata_exists( string $type, int $post_id, string $key ): bool {
	return isset( $GLOBALS['social_media_reposter_test_state']['post_meta'][ $post_id ][ $key ] );
}

function wp_is_post_revision( int $post_id ): bool {
	return in_array( $post_id, $GLOBALS['social_media_reposter_test_state']['revisions'], true );
}

function wp_next_scheduled( string $hook, array $args = array() ) {
	foreach ( $GLOBALS['social_media_reposter_test_state']['scheduled'] as $event ) {
		if ( $event['hook'] === $hook && $event['args'] === $args ) {
			return $event['timestamp'];
		}
	}
	return false;
}

function wp_schedule_single_event( int $timestamp, string $hook, array $args = array() ) {
	if ( $GLOBALS['social_media_reposter_test_state']['fail_schedule'] ) {
		return false;
	}
	$GLOBALS['social_media_reposter_test_state']['scheduled'][] = compact( 'timestamp', 'hook', 'args' );
	return true;
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

require dirname( __DIR__ ) . DIRECTORY_SEPARATOR . 'social-media-reposter.php';
