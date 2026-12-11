<?php

use PHPUnit\Framework\TestCase;

/**
 * Minimal custom destination used to verify generic queue delegation.
 */
final class Social_Media_Test_Destination extends Social_Media_Meta_Destination {
	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'custom';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Custom';
	}

	/**
	 * Return a fixed remote ID for queue tests.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 * @param WP_Post              $post Source post.
	 * @param array                $item Saved destination status.
	 * @return string Remote post ID.
	 */
	public function publish( Social_Media_Reposter $plugin, WP_Post $post, array $item ) {
		return 'remote-id';
	}
}

final class QueueTest extends TestCase {
	private Social_Media_Reposter $plugin;

	protected function setUp(): void {
		$GLOBALS['social_media_reposter_test_state'] = array(
			'options'       => array(
				Social_Media_Reposter::OPTION => array(
					'enabled' => array(
						'facebook'  => true,
						'instagram' => true,
						'tiktok'    => true,
					),
				),
			),
			'posts'            => array(),
			'post_meta'     => array(),
			'scheduled'     => array(),
			'revisions'     => array(),
			'activation_hooks' => $GLOBALS['social_media_reposter_test_state']['activation_hooks'],
			'option_autoload'  => array(),
			'fail_schedule' => false,
		);
		$this->plugin                  = new Social_Media_Reposter();
		Social_Media_Facebook_Destination::register_with( $this->plugin );
		Social_Media_Instagram_Destination::register_with( $this->plugin );
		Social_Media_TikTok_Destination::register_with( $this->plugin );
	}

	public function test_new_post_is_queued_only_once_for_enabled_platforms(): void {
		$post            = new WP_Post();
		$post->ID        = 24;
		$post->post_type = 'post';

		$this->plugin->queue_new_post( 'publish', 'draft', $post );
		$this->plugin->queue_new_post( 'publish', 'draft', $post );

		$statuses = $GLOBALS['social_media_reposter_test_state']['post_meta'][24][ Social_Media_Reposter::POST_META ];
		self::assertSame( array( 'facebook', 'instagram', 'tiktok' ), array_keys( $statuses ) );
		self::assertSame( 'queued', $statuses['facebook']['status'] );
		self::assertSame( 'awaiting_review', $statuses['tiktok']['status'] );
		self::assertCount( 1, $GLOBALS['social_media_reposter_test_state']['scheduled'] );
	}

	public function test_non_posts_revisions_and_already_published_transitions_are_ignored(): void {
		$post            = new WP_Post();
		$post->ID        = 25;
		$post->post_type = 'page';
		$this->plugin->queue_new_post( 'publish', 'draft', $post );

		$post->ID                                     = 26;
		$post->post_type                              = 'post';
		$GLOBALS['social_media_reposter_test_state']['revisions'][] = 26;
		$this->plugin->queue_new_post( 'publish', 'draft', $post );

		$post->ID = 27;
		$this->plugin->queue_new_post( 'publish', 'publish', $post );

		self::assertSame( array(), $GLOBALS['social_media_reposter_test_state']['scheduled'] );
		self::assertSame( array(), $GLOBALS['social_media_reposter_test_state']['post_meta'] );
	}

	public function test_schedule_failure_is_recorded_on_the_post(): void {
		$GLOBALS['social_media_reposter_test_state']['fail_schedule'] = true;
		$post            = new WP_Post();
		$post->ID        = 28;
		$post->post_type = 'post';

		$this->plugin->queue_new_post( 'publish', 'draft', $post );

		$statuses = $GLOBALS['social_media_reposter_test_state']['post_meta'][28][ Social_Media_Reposter::POST_META ];
		self::assertSame( 'failed', $statuses['facebook']['status'] );
		self::assertSame( 'awaiting_review', $statuses['tiktok']['status'] );
		self::assertNotEmpty( $statuses['facebook']['message'] );
		self::assertSame( array(), $GLOBALS['social_media_reposter_test_state']['scheduled'] );
	}

	public function test_registered_destination_is_queued_through_generic_registry(): void {
		$GLOBALS['social_media_reposter_test_state']['options'][ Social_Media_Reposter::OPTION ]['enabled'] = array( 'custom' => true );
		$this->plugin->register_destination( new Social_Media_Test_Destination() );
		$post     = new WP_Post();
		$post->ID = 29;
		$post->post_status = 'publish';

		$this->plugin->queue_new_post( 'publish', 'draft', $post );
		$GLOBALS['social_media_reposter_test_state']['posts'][29] = $post;
		$this->plugin->process_queue( 29 );

		$statuses = $GLOBALS['social_media_reposter_test_state']['post_meta'][29][ Social_Media_Reposter::POST_META ];
		self::assertSame( 'published', $statuses['custom']['status'] );
		self::assertSame( 'remote-id', $statuses['custom']['remote_id'] );
		self::assertCount( 1, $GLOBALS['social_media_reposter_test_state']['scheduled'] );
	}

	public function test_plugin_option_is_created_without_autoloading_credentials(): void {
		$activation_hooks = array_values( $GLOBALS['social_media_reposter_test_state']['activation_hooks'] );
		self::assertNotEmpty( $activation_hooks );

		$activation_hooks[0]();

		self::assertFalse( $GLOBALS['social_media_reposter_test_state']['option_autoload'][ Social_Media_Reposter::OPTION ] );
	}

}
