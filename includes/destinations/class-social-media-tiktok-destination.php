<?php
/**
 * TikTok video publishing destination and its creator review workflow.
 *
 * @package Social_Media_Reposter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TikTok video publishing destination and its creator review workflow.
 */
final class Social_Media_TikTok_Destination implements Social_Media_Destination {
	/**
	 * Main plugin instance set when this destination is registered.
	 *
	 * @var Social_Media_Reposter|null
	 */
	private ?Social_Media_Reposter $plugin = null;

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
		return 'tiktok';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'TikTok';
	}

	/**
	 * {@inheritDoc}
	 */
	public function initial_status(): string {
		return 'awaiting_review';
	}

	/**
	 * {@inheritDoc}
	 */
	public function requires_review(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function has_async_completion(): bool {
		return true;
	}

	/**
	 * Register the TikTok review and approval actions.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 */
	public function register( Social_Media_Reposter $plugin ): void {
		$this->plugin = $plugin;
		add_action( 'admin_post_social_media_reposter_review_tiktok', array( $this, 'render_review' ) );
		add_action( 'admin_post_social_media_reposter_approve_tiktok', array( $this, 'approve_review' ) );
	}

	/**
	 * Render the TikTok review action for a post awaiting approval.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 * @param WP_Post               $post Source post.
	 * @param array                 $item Saved destination status.
	 */
	public function render_post_action( Social_Media_Reposter $plugin, WP_Post $post, array $item ): void {
		if ( 'awaiting_review' !== ( $item['status'] ?? '' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$review_url = wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'social_media_reposter_review_tiktok',
					'post_id' => $post->ID,
				),
				admin_url( 'admin-post.php' )
			),
			'social_media_reposter_review_tiktok_' . $post->ID
		);
		echo '<a class="button button-primary" href="' . esc_url( $review_url ) . '">' . esc_html__( 'Review TikTok post', 'social-media-reposter' ) . '</a>';
	}

	/**
	 * Start TikTok direct publishing for the reviewed post.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 * @param WP_Post               $post Source post.
	 * @param array                 $item Saved destination status and review data.
	 * @return string|WP_Error TikTok publish ID or an error.
	 */
	public function publish( Social_Media_Reposter $plugin, WP_Post $post, array $item ) {
		$options = $plugin->get_options();
		$token   = $plugin->get_valid_tiktok_token( $options );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$review = $item['review'] ?? array();
		if ( empty( $review['title'] ) || empty( $review['privacy_level'] ) ) {
			return new WP_Error( 'social_media_reposter_tiktok_review', __( 'Complete the TikTok review before publishing.', 'social-media-reposter' ) );
		}

		$video = $this->get_video_context( $post );
		if ( is_wp_error( $video ) ) {
			return $video;
		}
		$creator = $plugin->tiktok_request( 'POST', '/v2/post/publish/creator_info/query/', array(), $token );
		if ( is_wp_error( $creator ) ) {
			return $creator;
		}
		$creator_data    = $creator['data'] ?? array();
		$privacy_options = $creator_data['privacy_level_options'] ?? array();
		if ( ! is_array( $privacy_options ) || ! in_array( $review['privacy_level'], $privacy_options, true ) ) {
			return new WP_Error( 'social_media_reposter_tiktok_privacy', __( 'The reviewed TikTok privacy choice is no longer available. Review the post again.', 'social-media-reposter' ) );
		}
		$max_duration = absint( $creator_data['max_video_post_duration_sec'] ?? 0 );
		if ( 0 === $max_duration || $video['duration'] > $max_duration ) {
			return new WP_Error( 'social_media_reposter_tiktok_duration', __( 'The attached video exceeds TikTok’s current duration limit or its duration could not be verified.', 'social-media-reposter' ) );
		}

		$response = $plugin->tiktok_request(
			'POST',
			'/v2/post/publish/video/init/',
			array(
				'post_info'   => array(
					'title'                => $review['title'],
					'privacy_level'        => $review['privacy_level'],
					'disable_comment'      => ! empty( $creator_data['comment_disabled'] ) || ! empty( $review['disable_comment'] ),
					'disable_duet'         => ! empty( $creator_data['duet_disabled'] ) || ! empty( $review['disable_duet'] ),
					'disable_stitch'       => ! empty( $creator_data['stitch_disabled'] ) || ! empty( $review['disable_stitch'] ),
					'brand_content_toggle' => ! empty( $review['brand_content_toggle'] ),
					'brand_organic_toggle' => ! empty( $review['brand_organic_toggle'] ),
				),
				'source_info' => array(
					'source'    => 'PULL_FROM_URL',
					'video_url' => $video['url'],
				),
			),
			$token
		);
		if ( is_wp_error( $response ) || empty( $response['data']['publish_id'] ) ) {
			return is_wp_error( $response ) ? $response : new WP_Error( 'social_media_reposter_tiktok_publish', __( 'TikTok did not return a publish ID.', 'social-media-reposter' ) );
		}
		return (string) $response['data']['publish_id'];
	}

	/**
	 * Poll TikTok until publishing succeeds or fails.
	 *
	 * @param Social_Media_Reposter $plugin Main plugin services.
	 * @param int                   $post_id WordPress post ID.
	 * @param array                 $item Current destination status.
	 * @return bool Whether another poll is required.
	 */
	public function poll( Social_Media_Reposter $plugin, int $post_id, array $item ): bool {
		$options = $plugin->get_options();
		$token   = $plugin->get_valid_tiktok_token( $options );
		if ( is_wp_error( $token ) ) {
			$plugin->set_post_status( $post_id, 'tiktok', 'failed', array( 'message' => $token->get_error_message() ) );
			return false;
		}
		$polls = absint( $item['polls'] ?? 0 );
		if ( $polls >= 720 || time() - absint( $item['started_at'] ?? time() ) > DAY_IN_SECONDS ) {
			$plugin->set_post_status( $post_id, 'tiktok', 'failed', array( 'message' => __( 'TikTok publishing did not finish within 24 hours.', 'social-media-reposter' ) ) );
			return false;
		}

		$result = $plugin->tiktok_request(
			'POST',
			'/v2/post/publish/status/fetch/',
			array( 'publish_id' => $item['publish_id'] ?? '' ),
			$token
		);
		if ( is_wp_error( $result ) ) {
			$plugin->set_post_status(
				$post_id,
				'tiktok',
				'processing',
				array(
					'polls'      => $polls + 1,
					'last_error' => $result->get_error_message(),
				)
			);
			return true;
		}

		$remote_status = $result['data']['status'] ?? '';
		if ( 'PUBLISH_COMPLETE' === $remote_status ) {
			$plugin->set_post_status( $post_id, 'tiktok', 'published', array( 'remote_id' => $result['data']['publicaly_available_post_id'][0] ?? '' ) );
			return false;
		}
		if ( 'FAILED' === $remote_status ) {
			$plugin->set_post_status( $post_id, 'tiktok', 'failed', array( 'message' => sanitize_text_field( $result['data']['fail_reason'] ?? __( 'TikTok rejected the post.', 'social-media-reposter' ) ) ) );
			return false;
		}

		$plugin->set_post_status( $post_id, 'tiktok', 'processing', array( 'polls' => $polls + 1 ) );
		return true;
	}

	/**
	 * Render the creator-facing review page using current creator information.
	 */
	public function render_review(): void {
		$plugin = $this->get_plugin();
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to review TikTok posts.', 'social-media-reposter' ) );
		}
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		check_admin_referer( 'social_media_reposter_review_tiktok_' . $post_id );
		$post     = get_post( $post_id );
		$statuses = get_post_meta( $post_id, Social_Media_Reposter::POST_META, true );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status
			|| ! is_array( $statuses )
			|| 'awaiting_review' !== ( $statuses['tiktok']['status'] ?? '' )
		) {
			wp_die( esc_html__( 'This post is not waiting for TikTok review.', 'social-media-reposter' ) );
		}

		$video = $this->get_video_context( $post );
		if ( is_wp_error( $video ) ) {
			wp_die( esc_html( $video->get_error_message() ) );
		}
		$token = $plugin->get_valid_tiktok_token( $plugin->get_options() );
		if ( is_wp_error( $token ) ) {
			wp_die( esc_html( $token->get_error_message() ) );
		}
		$creator = $plugin->tiktok_request( 'POST', '/v2/post/publish/creator_info/query/', array(), $token );
		if ( is_wp_error( $creator ) ) {
			wp_die( esc_html( $creator->get_error_message() ) );
		}

		$creator_data    = $creator['data'] ?? array();
		$privacy_options = isset( $creator_data['privacy_level_options'] ) && is_array( $creator_data['privacy_level_options'] )
			? $creator_data['privacy_level_options']
			: array();
		$max_duration    = absint( $creator_data['max_video_post_duration_sec'] ?? 0 );
		if ( empty( $privacy_options ) || 0 === $max_duration ) {
			wp_die( esc_html__( 'TikTok did not provide current publishing options. Try again later.', 'social-media-reposter' ) );
		}
		$duration_error = $video['duration'] > $max_duration;
		$creator_name   = sanitize_text_field( $creator_data['creator_nickname'] ?? '' );
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php esc_html_e( 'Review TikTok post', 'social-media-reposter' ); ?></title>
			<?php wp_head(); ?>
			<style>
				.social-media-reposter-review { max-width: 760px; margin: 32px auto; }
				.social-media-reposter-review video { display: block; max-width: 100%; max-height: 480px; }
				.social-media-reposter-review .social-media-reposter-section { margin: 20px 0; padding: 16px; background: #fff; border: 1px solid #c3c4c7; }
				.social-media-reposter-review label { display: block; margin: 10px 0; }
				.social-media-reposter-review .description { color: #646970; }
			</style>
		</head>
		<body class="wp-admin">
			<div class="wrap social-media-reposter-review">
				<h1><?php esc_html_e( 'Review TikTok post', 'social-media-reposter' ); ?></h1>
				<?php /* translators: %s is the TikTok creator's nickname. */ ?>
				<p><?php echo esc_html( sprintf( __( 'Posting as %s. Review the content and settings before approving this TikTok post.', 'social-media-reposter' ), $creator_name ) ); ?></p>
				<?php if ( $duration_error ) : ?>
					<?php /* translators: %1$d is the video duration and %2$d is the creator's maximum video duration. */ ?>
					<div class="notice notice-error"><p><?php echo esc_html( sprintf( __( 'This video is %1$d seconds long, exceeding the current creator limit of %2$d seconds.', 'social-media-reposter' ), $video['duration'], $max_duration ) ); ?></p></div>
				<?php endif; ?>
				<div class="social-media-reposter-section">
					<h2><?php esc_html_e( 'Content preview', 'social-media-reposter' ); ?></h2>
					<video controls preload="metadata" src="<?php echo esc_url( $video['url'] ); ?>"></video>
					<p><?php echo esc_html( get_the_excerpt( $post ) ); ?></p>
					<p><a href="<?php echo esc_url( get_permalink( $post ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View the WordPress post', 'social-media-reposter' ); ?></a></p>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="social-media-reposter-tiktok-review">
					<input type="hidden" name="action" value="social_media_reposter_approve_tiktok">
					<input type="hidden" name="post_id" value="<?php echo esc_attr( $post->ID ); ?>">
					<?php wp_nonce_field( 'social_media_reposter_approve_tiktok_' . $post->ID ); ?>
					<div class="social-media-reposter-section">
						<h2><?php esc_html_e( 'Post details', 'social-media-reposter' ); ?></h2>
						<label for="social-media-reposter-title"><?php esc_html_e( 'Title', 'social-media-reposter' ); ?></label>
						<textarea required maxlength="2200" rows="5" class="large-text" id="social-media-reposter-title" name="tiktok[title]"><?php echo esc_textarea( $plugin->post_caption( $post, 2200 ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Edit this title before sending it to TikTok.', 'social-media-reposter' ); ?></p>
						<label for="social-media-reposter-privacy"><?php esc_html_e( 'Privacy status (select one)', 'social-media-reposter' ); ?></label>
						<select required id="social-media-reposter-privacy" name="tiktok[privacy_level]">
							<option value="" selected disabled><?php esc_html_e( 'Choose a privacy setting', 'social-media-reposter' ); ?></option>
							<?php foreach ( $privacy_options as $privacy ) : ?>
								<option value="<?php echo esc_attr( $privacy ); ?>"><?php echo esc_html( $privacy ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="social-media-reposter-section">
						<h2><?php esc_html_e( 'Allow interactions', 'social-media-reposter' ); ?></h2>
						<?php
						foreach (
							array(
								'comment' => array( 'Allow comments', ! empty( $creator_data['comment_disabled'] ) ),
								'duet'    => array( 'Allow Duet', ! empty( $creator_data['duet_disabled'] ) ),
								'stitch'  => array( 'Allow Stitch', ! empty( $creator_data['stitch_disabled'] ) ),
							) as $interaction => $settings
						) :
							?>
							<label>
								<input type="checkbox" name="tiktok[allow_<?php echo esc_attr( $interaction ); ?>]" value="1" <?php disabled( $settings[1] ); ?>>
								<?php echo esc_html( $settings[0] ); ?>
								<?php if ( $settings[1] ) : ?>
									<span class="description"><?php esc_html_e( '(disabled by creator settings)', 'social-media-reposter' ); ?></span>
								<?php endif; ?>
							</label>
						<?php endforeach; ?>
					</div>
					<div class="social-media-reposter-section">
						<h2><?php esc_html_e( 'Commercial content disclosure', 'social-media-reposter' ); ?></h2>
						<label><input type="checkbox" id="social-media-reposter-commercial" name="tiktok[commercial_disclosure]" value="1"> <?php esc_html_e( 'This content promotes a brand, product, or service', 'social-media-reposter' ); ?></label>
						<div id="social-media-reposter-commercial-options" hidden>
							<label><input type="checkbox" id="social-media-reposter-own-brand" name="tiktok[brand_organic]" value="1"> <?php esc_html_e( 'Your brand (promoting yourself or your own business)', 'social-media-reposter' ); ?></label>
							<label><input type="checkbox" id="social-media-reposter-branded-content" name="tiktok[brand_content]" value="1"> <?php esc_html_e( 'Branded content (promoting another brand)', 'social-media-reposter' ); ?></label>
							<p id="social-media-reposter-disclosure-warning" class="description" hidden></p>
							<p id="social-media-reposter-branded-privacy-note" class="description" hidden><?php esc_html_e( 'Branded content visibility cannot be private. Select public or friends.', 'social-media-reposter' ); ?></p>
						</div>
					</div>
					<div class="social-media-reposter-section">
						<h2><?php esc_html_e( 'Consent', 'social-media-reposter' ); ?></h2>
						<p id="social-media-reposter-declaration">By posting, you agree to TikTok's <a href="https://www.tiktok.com/legal/page/global/music-usage-confirmation/en" target="_blank" rel="noopener noreferrer">Music Usage Confirmation</a>.</p>
						<label><input type="checkbox" id="social-media-reposter-consent" name="tiktok[consent]" value="1" required> <?php esc_html_e( 'I have reviewed this content and consent to sending it to TikTok.', 'social-media-reposter' ); ?></label>
						<p><?php esc_html_e( 'TikTok may take several minutes to process a post before it appears on the profile.', 'social-media-reposter' ); ?></p>
					</div>
					<button type="submit" class="button button-primary" id="social-media-reposter-submit" <?php disabled( $duration_error ); ?>><?php esc_html_e( 'Approve and queue TikTok post', 'social-media-reposter' ); ?></button>
				</form>
				<p><a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php esc_html_e( 'Return to the WordPress post', 'social-media-reposter' ); ?></a></p>
			</div>
			<script>
				(function () {
					const form = document.getElementById('social-media-reposter-tiktok-review');
					const commercial = document.getElementById('social-media-reposter-commercial');
					const commercialOptions = document.getElementById('social-media-reposter-commercial-options');
					const ownBrand = document.getElementById('social-media-reposter-own-brand');
					const branded = document.getElementById('social-media-reposter-branded-content');
					const privacy = document.getElementById('social-media-reposter-privacy');
					const consent = document.getElementById('social-media-reposter-consent');
					const submit = document.getElementById('social-media-reposter-submit');
					const declaration = document.getElementById('social-media-reposter-declaration');
					const warning = document.getElementById('social-media-reposter-disclosure-warning');
					const brandedPrivacyNote = document.getElementById('social-media-reposter-branded-privacy-note');
					const music = '<a href="https://www.tiktok.com/legal/page/global/music-usage-confirmation/en" target="_blank" rel="noopener noreferrer">Music Usage Confirmation</a>';
					const policy = '<a href="https://www.tiktok.com/legal/page/global/bc-policy/en" target="_blank" rel="noopener noreferrer">Branded Content Policy</a>';
					const update = function () {
						commercialOptions.hidden = !commercial.checked;
						const selectedBrand = commercial.checked && branded.checked;
						const allowedBrandedPrivacy = ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS'];
						Array.from(privacy.options).forEach(function (option) {
							if (option.value) {
								option.disabled = selectedBrand && !allowedBrandedPrivacy.includes(option.value);
							}
						});
						if (selectedBrand && !allowedBrandedPrivacy.includes(privacy.value)) {
							privacy.value = '';
						}
						warning.hidden = !commercial.checked;
						warning.textContent = !ownBrand.checked && !branded.checked
							? 'You need to indicate if your content promotes yourself, a third party, or both.'
							: branded.checked
								? "Your photo/video will be labeled as 'Paid partnership'."
								: "Your photo/video will be labeled as 'Promotional content'.";
						brandedPrivacyNote.hidden = !selectedBrand;
						declaration.innerHTML = "By posting, you agree to TikTok's " + (selectedBrand ? policy + ' and ' : '') + music + '.';
						submit.disabled = !consent.checked || !privacy.value || (commercial.checked && !ownBrand.checked && !branded.checked) || <?php echo $duration_error ? 'true' : 'false'; ?>;
					};
					form.addEventListener('change', update);
					update();
				})();
			</script>
			<?php wp_footer(); ?>
		</body>
		</html>
		<?php
		exit;
	}

	/**
	 * Validate review input and queue an approved TikTok post asynchronously.
	 */
	public function approve_review(): void {
		$plugin = $this->get_plugin();
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to approve TikTok posts.', 'social-media-reposter' ) );
		}
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_admin_referer( 'social_media_reposter_approve_tiktok_' . $post_id );
		$post     = get_post( $post_id );
		$statuses = get_post_meta( $post_id, Social_Media_Reposter::POST_META, true );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status
			|| ! is_array( $statuses )
			|| 'awaiting_review' !== ( $statuses['tiktok']['status'] ?? '' )
		) {
			wp_die( esc_html__( 'This post is no longer waiting for TikTok review.', 'social-media-reposter' ) );
		}

		$video = $this->get_video_context( $post );
		if ( is_wp_error( $video ) ) {
			wp_die( esc_html( $video->get_error_message() ) );
		}
		$token = $plugin->get_valid_tiktok_token( $plugin->get_options() );
		if ( is_wp_error( $token ) ) {
			wp_die( esc_html( $token->get_error_message() ) );
		}
		$creator = $plugin->tiktok_request( 'POST', '/v2/post/publish/creator_info/query/', array(), $token );
		if ( is_wp_error( $creator ) ) {
			wp_die( esc_html( $creator->get_error_message() ) );
		}
		$creator_data    = $creator['data'] ?? array();
		$privacy_options = $creator_data['privacy_level_options'] ?? array();
		$max_duration    = absint( $creator_data['max_video_post_duration_sec'] ?? 0 );
		if ( ! is_array( $privacy_options ) || 0 === $max_duration || $video['duration'] > $max_duration ) {
			wp_die( esc_html__( 'TikTok’s current account settings do not allow this video to be published. Review the video and try again.', 'social-media-reposter' ) );
		}

		// Nested fields are checked for scalar values and sanitized individually below.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$input         = isset( $_POST['tiktok'] ) && is_array( $_POST['tiktok'] ) ? wp_unslash( $_POST['tiktok'] ) : array();
		$title         = isset( $input['title'] ) && is_scalar( $input['title'] ) ? sanitize_text_field( $input['title'] ) : '';
		$privacy       = isset( $input['privacy_level'] ) && is_scalar( $input['privacy_level'] )
			? sanitize_text_field( $input['privacy_level'] )
			: '';
		$checked       = static function ( string $key ) use ( $input ): bool {
			return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) && '1' === (string) $input[ $key ];
		};
		$commercial    = $checked( 'commercial_disclosure' );
		$brand_organic = $commercial && $checked( 'brand_organic' );
		$brand_content = $commercial && $checked( 'brand_content' );
		if ( '' === $title || $plugin->truncate_utf16( $title, 2200 ) !== $title ) {
			wp_die( esc_html__( 'Enter a TikTok title no longer than 2,200 UTF-16 characters.', 'social-media-reposter' ) );
		}
		if ( ! in_array( $privacy, $privacy_options, true ) ) {
			wp_die( esc_html__( 'Select a privacy status returned for this TikTok account.', 'social-media-reposter' ) );
		}
		if ( ! $checked( 'consent' ) ) {
			wp_die( esc_html__( 'Review the content and provide consent before posting to TikTok.', 'social-media-reposter' ) );
		}
		if ( $commercial && ! $brand_organic && ! $brand_content ) {
			wp_die( esc_html__( 'Select whether this content promotes your brand, branded content, or both.', 'social-media-reposter' ) );
		}
		if ( $brand_content && ! in_array( $privacy, array( 'PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS' ), true ) ) {
			wp_die( esc_html__( 'Branded content must be visible to the public or friends.', 'social-media-reposter' ) );
		}

		$review = array(
			'title'                => $title,
			'privacy_level'        => $privacy,
			'disable_comment'      => ! empty( $creator_data['comment_disabled'] ) || ! $checked( 'allow_comment' ),
			'disable_duet'         => ! empty( $creator_data['duet_disabled'] ) || ! $checked( 'allow_duet' ),
			'disable_stitch'       => ! empty( $creator_data['stitch_disabled'] ) || ! $checked( 'allow_stitch' ),
			'brand_content_toggle' => $brand_content,
			'brand_organic_toggle' => $brand_organic,
			'consented_at'         => time(),
			'reviewed_by'          => get_current_user_id(),
		);
		$plugin->set_post_status(
			$post_id,
			'tiktok',
			'queued',
			array(
				'review'  => $review,
				'message' => '',
			)
		);
		if ( ! wp_next_scheduled( Social_Media_Reposter::CRON_HOOK, array( $post_id ) ) ) {
			$scheduled = wp_schedule_single_event( time() + 5, Social_Media_Reposter::CRON_HOOK, array( $post_id ) );
			if ( is_wp_error( $scheduled ) || false === $scheduled ) {
				$message = is_wp_error( $scheduled )
					? $scheduled->get_error_message()
					: __( 'WordPress could not schedule the TikTok publishing job.', 'social-media-reposter' );
				$plugin->set_post_status( $post_id, 'tiktok', 'failed', array( 'message' => sanitize_text_field( $message ) ) );
			}
		}
		wp_safe_redirect( get_edit_post_link( $post_id, 'url' ) );
		exit;
	}

	/**
	 * Return the first attached video and verify its public URL and local duration metadata.
	 *
	 * @param WP_Post $post Source post.
	 * @return array<string, mixed>|WP_Error
	 */
	private function get_video_context( WP_Post $post ) {
		$videos = get_attached_media( 'video', $post->ID );
		if ( empty( $videos ) ) {
			return new WP_Error( 'social_media_reposter_tiktok_video', __( 'TikTok publishing requires a video attachment on the post.', 'social-media-reposter' ) );
		}
		$video = reset( $videos );
		$url   = wp_get_attachment_url( $video->ID );
		if ( ! $url || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return new WP_Error( 'social_media_reposter_tiktok_video_url', __( 'The attached video must have a publicly accessible HTTPS URL.', 'social-media-reposter' ) );
		}
		$file = get_attached_file( $video->ID );
		if ( ! $file || ! is_readable( $file ) ) {
			return new WP_Error( 'social_media_reposter_tiktok_video_file', __( 'The attached video file is not available for duration validation.', 'social-media-reposter' ) );
		}
		if ( ! function_exists( 'wp_read_video_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
		$metadata = wp_read_video_metadata( $file );
		$duration = is_array( $metadata ) ? (float) ( $metadata['duration'] ?? $metadata['length'] ?? 0 ) : 0;
		if ( $duration <= 0 ) {
			return new WP_Error( 'social_media_reposter_tiktok_video_duration', __( 'Could not read the attached video duration required by TikTok.', 'social-media-reposter' ) );
		}
		return array(
			'attachment_id' => (int) $video->ID,
			'url'           => $url,
			'duration'      => (int) ceil( $duration ),
		);
	}

	/**
	 * Return the main plugin instance.
	 *
	 * @return Social_Media_Reposter
	 * @throws LogicException If the destination has not been registered.
	 */
	private function get_plugin(): Social_Media_Reposter {
		if ( ! $this->plugin instanceof Social_Media_Reposter ) {
			throw new LogicException( 'TikTok destination has not been registered.' );
		}
		return $this->plugin;
	}
}
