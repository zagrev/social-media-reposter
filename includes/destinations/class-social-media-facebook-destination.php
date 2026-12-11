<?php
/**
 * Facebook Page publishing destination.
 *
 * @package Social_Media_Reposter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Facebook Page publishing destination.
 */
final class Social_Media_Facebook_Destination extends Social_Media_Meta_Destination {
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
		return 'facebook';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Facebook';
	}

	/**
	 * Publish a Page post with a featured image or link.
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

		$caption    = $plugin->post_caption( $post, 5000 );
		$image_id   = get_post_thumbnail_id( $post->ID );
		$image_url  = $image_id ? wp_get_attachment_url( $image_id ) : false;
		$endpoint   = $image_url ? $page['id'] . '/photos' : $page['id'] . '/feed';
		$parameters = $image_url
			? array(
				'url'     => $image_url,
				'caption' => $caption,
			)
			: array(
				'message' => $caption,
				'link'    => get_permalink( $post ),
			);
		$response   = $this->meta_request( $plugin, 'POST', $endpoint, $parameters, $page['access_token'] );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return (string) ( $response['post_id'] ?? $response['id'] ?? '' );
	}
}
