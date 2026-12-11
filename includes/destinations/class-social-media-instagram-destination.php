<?php
/**
 * Instagram professional-account publishing destination.
 *
 * @package Social_Media_Reposter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Instagram professional-account publishing destination.
 */
final class Social_Media_Instagram_Destination extends Social_Media_Meta_Destination {
	/**
	 * Register this destination with the plugin.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin instance.
	 */
	public static function register_with( Social_Media_Reposter $plugin ): void {
		$plugin->register_destination( new self() );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'instagram';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Instagram';
	}

	/**
	 * Publish the featured JPEG to the linked Instagram professional account.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 * @param WP_Post               $post Source post.
	 * @param array                 $item Saved destination status.
	 * @return string|WP_Error Remote post ID or an error.
	 */
	public function publish( Social_Media_Reposter $plugin, WP_Post $post, array $item ) {
		$page = $this->selected_page( $plugin );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		if ( empty( $page['instagram_id'] ) ) {
			return new WP_Error( 'social_media_reposter_no_instagram', __( 'The selected Facebook Page is not linked to an Instagram professional account.', 'social-media-reposter' ) );
		}

		$image_id = get_post_thumbnail_id( $post->ID );
		if ( ! $image_id || 'image/jpeg' !== get_post_mime_type( $image_id ) ) {
			return new WP_Error( 'social_media_reposter_instagram_jpeg', __( 'Instagram publishing requires a featured image in JPEG format.', 'social-media-reposter' ) );
		}
		$image_url = wp_get_attachment_url( $image_id );
		if ( ! $image_url || 'https' !== wp_parse_url( $image_url, PHP_URL_SCHEME ) ) {
			return new WP_Error( 'social_media_reposter_instagram_public_image', __( 'The featured JPEG must have a publicly accessible HTTPS URL.', 'social-media-reposter' ) );
		}

		$container = $this->meta_request(
			$plugin,
			'POST',
			$page['instagram_id'] . '/media',
			array(
				'image_url' => $image_url,
				'caption'   => $plugin->post_caption( $post, 2200 ),
			),
			$page['access_token']
		);
		if ( is_wp_error( $container ) || empty( $container['id'] ) ) {
			return is_wp_error( $container ) ? $container : new WP_Error( 'social_media_reposter_instagram_container', __( 'Instagram did not return a media container ID.', 'social-media-reposter' ) );
		}

		$published = $this->meta_request(
			$plugin,
			'POST',
			$page['instagram_id'] . '/media_publish',
			array( 'creation_id' => $container['id'] ),
			$page['access_token']
		);
		if ( is_wp_error( $published ) ) {
			return $published;
		}
		return (string) ( $published['id'] ?? '' );
	}
}
