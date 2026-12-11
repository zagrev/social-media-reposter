<?php
/**
 * Shared helpers for destinations that publish through Meta Graph API.
 *
 * @package Social_Media_Reposter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared lifecycle and Meta Graph API helpers for Meta destinations.
 */
abstract class Social_Media_Meta_Destination implements Social_Media_Destination {
	/**
	 * {@inheritDoc}
	 */
	public function initial_status(): string {
		return 'queued';
	}

	/**
	 * {@inheritDoc}
	 */
	public function requires_review(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function has_async_completion(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 */
	public function register( Social_Media_Reposter $plugin ): void {}

	/**
	 * {@inheritDoc}
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 * @param int                   $post_id WordPress post ID.
	 * @param array                 $item Saved destination status.
	 */
	public function poll( Social_Media_Reposter $plugin, int $post_id, array $item ): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 * @param WP_Post               $post Source post.
	 * @param array                 $item Saved destination status.
	 */
	public function render_post_action( Social_Media_Reposter $plugin, WP_Post $post, array $item ): void {}

	/**
	 * Return the connected Page selected in plugin settings.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 * @return array<string, string>|WP_Error
	 */
	protected function selected_page( Social_Media_Reposter $plugin ) {
		$options = $plugin->get_options();
		foreach ( $options['meta_pages'] ?? array() as $page ) {
			if ( (string) ( $options['meta_page_id'] ?? '' ) === (string) ( $page['id'] ?? '' )
				&& ! empty( $page['access_token'] )
			) {
				return $page;
			}
		}
		return new WP_Error( 'social_media_reposter_meta_page', __( 'Connect Meta and select a Facebook Page in Social Media Reposter settings.', 'social-media-reposter' ) );
	}

	/**
	 * Send a request to Meta Graph API.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 * @param string                $method HTTP method.
	 * @param string                $path Graph API path.
	 * @param array<string, mixed>  $parameters Query or form parameters.
	 * @param string                $access_token Page access token.
	 * @return array<string, mixed>|WP_Error
	 */
	protected function meta_request( Social_Media_Reposter $plugin, string $method, string $path, array $parameters, string $access_token ) {
		return $plugin->request_json(
			$method,
			'https://graph.facebook.com/' . Social_Media_Reposter::META_VERSION . '/' . ltrim( $path, '/' ),
			$parameters,
			array( 'Authorization' => 'Bearer ' . $access_token ),
			'form'
		);
	}
}
