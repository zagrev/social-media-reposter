<?php
/**
 * Contract for a social publishing destination.
 *
 * @package Social_Media_Reposter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Social_Media_Destination {
	/**
	 * Return the stable destination ID used in saved post statuses and settings.
	 */
	public function get_id(): string;

	/**
	 * Return the human-readable destination label.
	 */
	public function get_label(): string;

	/**
	 * Return the status assigned when a post first enters the queue.
	 */
	public function initial_status(): string;

	/**
	 * Whether publication requires an explicit review step.
	 */
	public function requires_review(): bool;

	/**
	 * Whether publication completes asynchronously and requires polling.
	 */
	public function has_async_completion(): bool;

	/**
	 * Register destination-specific WordPress hooks.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 */
	public function register( Social_Media_Reposter $plugin ): void;

	/**
	 * Publish one queued post.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 * @param WP_Post               $post Source post.
	 * @param array                 $item Saved destination status and review data.
	 * @return string|WP_Error Remote ID or an error.
	 */
	public function publish( Social_Media_Reposter $plugin, WP_Post $post, array $item );

	/**
	 * Poll an asynchronous publication.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 * @param int                   $post_id WordPress post ID.
	 * @param array                 $item Saved destination status.
	 * @return bool Whether another poll is required.
	 */
	public function poll( Social_Media_Reposter $plugin, int $post_id, array $item ): bool;

	/**
	 * Render an optional action in the post editor.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 * @param WP_Post               $post Source post.
	 * @param array                 $item Saved destination status.
	 */
	public function render_post_action( Social_Media_Reposter $plugin, WP_Post $post, array $item ): void;
}
