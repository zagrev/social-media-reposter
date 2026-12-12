<?php
/**
 * Social Media Reposter plugin implementation.
 *
 * @package Social_Media_Reposter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queue and publish WordPress posts to connected social platforms.
 *
 * @package Social_Media_Reposter
 */
final class Social_Media_Reposter {
	const OPTION            = 'social_media_reposter_options';
	const SETTINGS_GROUP    = 'social_media_reposter';
	const SETTINGS_PAGE     = 'social-media-reposter';
	const CRON_HOOK         = 'social_media_reposter_publish';
	const POST_META         = '_social_media_reposter_status';
	const POST_TARGETS_META = '_social_media_reposter_targets';
	const LOCK_META         = '_social_media_reposter_lock';
	const META_VERSION      = 'v27.0';

	/**
	 * Registered social publishing destinations, keyed by their stable IDs.
	 *
	 * @var array<string, Social_Media_Destination>
	 */
	private array $destinations = array();

	/**
	 * Register plugin hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_social_media_reposter_connect', array( $this, 'start_connection' ) );
		add_action( 'admin_post_social_media_reposter_disconnect', array( $this, 'disconnect_account' ) );
		add_action( 'rest_api_init', array( $this, 'register_oauth_route' ) );
		add_action( 'wp_after_insert_post', array( $this, 'queue_new_post_after_insert' ), 10, 4 );
		add_action( self::CRON_HOOK, array( $this, 'process_queue' ), 10, 1 );
		add_action( 'add_meta_boxes_post', array( $this, 'add_post_meta_box' ) );
		add_action( 'save_post_post', array( $this, 'save_post_preferences' ), 10, 2 );
	}

	/**
	 * Register a destination with the plugin.
	 *
	 * @param Social_Media_Destination $destination Destination implementation.
	 * @throws LogicException If the destination ID is empty or already registered.
	 */
	public function register_destination( Social_Media_Destination $destination ): void {
		$id = sanitize_key( $destination->get_id() );
		if ( '' === $id || isset( $this->destinations[ $id ] ) ) {
			throw new LogicException( 'Social destination IDs must be non-empty and unique.' );
		}
		$this->destinations[ $id ] = $destination;
		$destination->register( $this );
	}

	/**
	 * Return registered destinations.
	 *
	 * @return array<string, Social_Media_Destination>
	 */
	public function get_destinations(): array {
		return $this->destinations;
	}

	/**
	 * Add the plugin settings screen.
	 */
	public function add_settings_page(): void {
		add_options_page(
			__( 'Social Media Reposter', 'social-media-reposter' ),
			__( 'Social Media Reposter', 'social-media-reposter' ),
			'manage_options',
			self::SETTINGS_PAGE,
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Register the settings option.
	 */
	public function register_settings(): void {
		register_setting(
			self::SETTINGS_GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_options' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Preserve stored credentials while sanitizing the editable settings.
	 *
	 * @param mixed $input Submitted settings.
	 * @return array<string, mixed>
	 */
	public function sanitize_options( $input ): array {
		$options = $this->get_options();
		$input   = is_array( $input ) ? $input : array();

		foreach ( array( 'meta_app_id', 'tiktok_client_key' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ) {
				$options[ $key ] = sanitize_text_field( $input[ $key ] );
			}
		}

		foreach ( array( 'meta_app_secret', 'tiktok_client_secret' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) && '' !== trim( (string) $input[ $key ] ) ) {
				$options[ $key ] = sanitize_text_field( $input[ $key ] );
			}
		}

		$options['reposter_enabled'] = array_key_exists( 'reposter_enabled', $input )
			? is_scalar( $input['reposter_enabled'] ) && '1' === (string) $input['reposter_enabled']
			: ( ! array_key_exists( 'reposter_enabled', $options ) || ! empty( $options['reposter_enabled'] ) );

		$enabled            = isset( $input['enabled'] ) && is_array( $input['enabled'] ) ? $input['enabled'] : array();
		$options['enabled'] = array();
		foreach ( array_keys( $this->destinations ) as $provider ) {
			$options['enabled'][ $provider ] = isset( $enabled[ $provider ] )
				&& is_scalar( $enabled[ $provider ] )
				&& '1' === (string) $enabled[ $provider ];
		}

		$selected_page = isset( $input['meta_page_id'] ) && is_scalar( $input['meta_page_id'] )
			? sanitize_text_field( $input['meta_page_id'] )
			: '';
		$page_ids      = array_map(
			static function ( $page ) {
				return isset( $page['id'] ) ? (string) $page['id'] : '';
			},
			isset( $options['meta_pages'] ) && is_array( $options['meta_pages'] ) ? $options['meta_pages'] : array()
		);
		if ( in_array( $selected_page, $page_ids, true ) ) {
			$options['meta_page_id'] = $selected_page;
		}

		return $options;
	}

	/**
	 * Render connection and publishing settings.
	 */
	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$options = $this->get_options();
		// This value only selects a fixed, escaped admin notice; it does not perform an action.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice  = isset( $_GET['social_media_reposter_notice'] ) ? sanitize_key( wp_unslash( $_GET['social_media_reposter_notice'] ) ) : '';
		$notices = array(
			'connected'         => __( 'Account connected.', 'social-media-reposter' ),
			'disconnected'      => __( 'Account disconnected.', 'social-media-reposter' ),
			'connection_failed' => __( 'Connection failed. Review the error below and try again.', 'social-media-reposter' ),
			'oauth_denied'      => __( 'The platform authorization was cancelled or denied.', 'social-media-reposter' ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Social Media Reposter', 'social-media-reposter' ); ?></h1>
			<?php if ( isset( $notices[ $notice ] ) ) : ?>
				<div class="notice <?php echo 'connection_failed' === $notice || 'oauth_denied' === $notice ? 'notice-error' : 'notice-success'; ?> is-dismissible"><p><?php echo esc_html( $notices[ $notice ] ); ?></p></div>
			<?php endif; ?>
			<?php $this->render_connection_error( $options, 'meta' ); ?>
			<?php $this->render_connection_error( $options, 'tiktok' ); ?>
			<p><?php esc_html_e( 'Choose whether reposting is available overall and which destinations are enabled. For each post, select the destinations to use before publishing. Facebook and Instagram are approved automatically; TikTok waits for a creator-facing review and explicit consent.', 'social-media-reposter' ); ?></p>
			<form method="post" action="options.php">
				<?php settings_fields( self::SETTINGS_GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Reposting', 'social-media-reposter' ); ?></th>
						<td>
							<input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[reposter_enabled]" value="0">
							<label>
								<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[reposter_enabled]" value="1" <?php checked( ! array_key_exists( 'reposter_enabled', $options ) || ! empty( $options['reposter_enabled'] ) ); ?>>
								<?php esc_html_e( 'Enable social reposting for newly published posts', 'social-media-reposter' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Enabled destinations', 'social-media-reposter' ); ?></th>
						<td>
							<?php
							$enabled_destinations = isset( $options['enabled'] ) && is_array( $options['enabled'] ) ? $options['enabled'] : array();
							foreach ( $this->destinations as $provider => $destination ) :
								?>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enabled][<?php echo esc_attr( $provider ); ?>]" value="1" <?php checked( ! empty( $enabled_destinations[ $provider ] ) ); ?>>
											<?php echo esc_html( $destination->get_label() ); ?>
								</label><br>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Meta app', 'social-media-reposter' ); ?></th>
						<td>
							<p><label><?php esc_html_e( 'App ID', 'social-media-reposter' ); ?><br>
								<input class="regular-text" type="text" name="<?php echo esc_attr( self::OPTION ); ?>[meta_app_id]" value="<?php echo esc_attr( $options['meta_app_id'] ?? '' ); ?>" autocomplete="off"></label></p>
							<p><label><?php esc_html_e( 'App secret (leave blank to keep the current value)', 'social-media-reposter' ); ?><br>
								<input class="regular-text" type="password" name="<?php echo esc_attr( self::OPTION ); ?>[meta_app_secret]" value="" autocomplete="new-password"></label></p>
							<p><?php esc_html_e( 'Register this callback URL in your Meta app:', 'social-media-reposter' ); ?><br><code><?php echo esc_html( $this->callback_url( 'meta' ) ); ?></code></p>
							<?php $this->render_connect_button( 'meta', __( 'Connect Facebook Page', 'social-media-reposter' ), ! empty( $options['meta_app_id'] ) && ! empty( $options['meta_app_secret'] ) ); ?>
							<?php $this->render_meta_pages( $options ); ?>
							<?php $this->render_disconnect_button( 'meta', ! empty( $options['meta_pages'] ) ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'TikTok app', 'social-media-reposter' ); ?></th>
						<td>
							<p><label><?php esc_html_e( 'Client key', 'social-media-reposter' ); ?><br>
								<input class="regular-text" type="text" name="<?php echo esc_attr( self::OPTION ); ?>[tiktok_client_key]" value="<?php echo esc_attr( $options['tiktok_client_key'] ?? '' ); ?>" autocomplete="off"></label></p>
							<p><label><?php esc_html_e( 'Client secret (leave blank to keep the current value)', 'social-media-reposter' ); ?><br>
								<input class="regular-text" type="password" name="<?php echo esc_attr( self::OPTION ); ?>[tiktok_client_secret]" value="" autocomplete="new-password"></label></p>
							<p><?php esc_html_e( 'Register this HTTPS redirect URI in your TikTok app:', 'social-media-reposter' ); ?><br><code><?php echo esc_html( $this->callback_url( 'tiktok' ) ); ?></code></p>
							<?php $this->render_connect_button( 'tiktok', __( 'Connect TikTok account', 'social-media-reposter' ), ! empty( $options['tiktok_client_key'] ) && ! empty( $options['tiktok_client_secret'] ) ); ?>
							<?php if ( ! empty( $options['tiktok_creator']['creator_nickname'] ) ) : ?>
								<?php /* translators: %s is the TikTok account display name. */ ?>
								<p><?php echo esc_html( sprintf( __( 'Connected account: %s', 'social-media-reposter' ), $options['tiktok_creator']['creator_nickname'] ) ); ?></p>
							<?php endif; ?>
							<?php $this->render_disconnect_button( 'tiktok', ! empty( $options['tiktok_access_token'] ) ); ?>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<p><?php esc_html_e( 'App credentials and authorization tokens are stored in this WordPress site’s options table. Use HTTPS and restrict administrator access.', 'social-media-reposter' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render an OAuth connect link.
	 *
	 * @param string $provider Provider key.
	 * @param string $label Button label.
	 * @param bool   $enabled Whether credentials are configured.
	 */
	private function render_connect_button( string $provider, string $label, bool $enabled ): void {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'social_media_reposter_connect',
					'provider' => $provider,
				),
				admin_url( 'admin-post.php' )
			),
			'social_media_reposter_connect_' . $provider
		);
		printf(
			'<a class="button button-secondary%s" href="%s">%s</a>',
			$enabled ? '' : ' disabled',
			$enabled ? esc_url( $url ) : '#',
			esc_html( $label )
		);
		if ( ! $enabled ) {
			echo '<p class="description">' . esc_html__( 'Save the app credentials before connecting.', 'social-media-reposter' ) . '</p>';
		}
	}

	/**
	 * Render a disconnect action.
	 *
	 * @param string $provider Provider key.
	 * @param bool   $connected Whether an account is connected.
	 */
	private function render_disconnect_button( string $provider, bool $connected ): void {
		if ( ! $connected ) {
			return;
		}
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'social_media_reposter_disconnect',
					'provider' => $provider,
				),
				admin_url( 'admin-post.php' )
			),
			'social_media_reposter_disconnect_' . $provider
		);
		echo ' <a class="button button-link-delete" href="' . esc_url( $url ) . '">' . esc_html__( 'Disconnect', 'social-media-reposter' ) . '</a>';
	}

	/**
	 * Render available Facebook Pages and their linked Instagram accounts.
	 *
	 * @param array<string, mixed> $options Plugin options.
	 */
	private function render_meta_pages( array $options ): void {
		if ( empty( $options['meta_pages'] ) || ! is_array( $options['meta_pages'] ) ) {
			return;
		}
		?>
		<p><label><?php esc_html_e( 'Facebook Page / linked Instagram account', 'social-media-reposter' ); ?><br>
			<select name="<?php echo esc_attr( self::OPTION ); ?>[meta_page_id]">
				<?php foreach ( $options['meta_pages'] as $page ) : ?>
					<?php if ( empty( $page['id'] ) ) : ?>
						<?php continue; ?>
					<?php endif; ?>
					<option value="<?php echo esc_attr( $page['id'] ); ?>" <?php selected( (string) ( $options['meta_page_id'] ?? '' ), (string) $page['id'] ); ?>>
						<?php
						$label = $page['name'] ?? $page['id'];
						if ( ! empty( $page['instagram_username'] ) ) {
							$label .= ' — @' . $page['instagram_username'];
						}
						echo esc_html( $label );
						?>
					</option>
				<?php endforeach; ?>
			</select></label></p>
		<?php
	}

	/**
	 * Render the last connection error for one provider.
	 *
	 * @param array<string, mixed> $options Plugin options.
	 * @param string               $provider Provider key.
	 */
	private function render_connection_error( array $options, string $provider ): void {
		if ( empty( $options['connection_errors'][ $provider ] ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html( ucfirst( $provider ) ) . ':</strong> ' . esc_html( $options['connection_errors'][ $provider ] ) . '</p></div>';
	}

	/**
	 * Begin OAuth after checking the administrator and request nonce.
	 */
	public function start_connection(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to connect social accounts.', 'social-media-reposter' ) );
		}

		$provider = isset( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : '';
		if ( ! in_array( $provider, array( 'meta', 'tiktok' ), true ) ) {
			wp_die( esc_html__( 'Unknown social platform.', 'social-media-reposter' ) );
		}
		check_admin_referer( 'social_media_reposter_connect_' . $provider );

		$options = $this->get_options();
		if ( 'meta' === $provider && ( empty( $options['meta_app_id'] ) || empty( $options['meta_app_secret'] ) ) ) {
			wp_die( esc_html__( 'Configure the Meta app credentials first.', 'social-media-reposter' ) );
		}
		if ( 'tiktok' === $provider && ( empty( $options['tiktok_client_key'] ) || empty( $options['tiktok_client_secret'] ) ) ) {
			wp_die( esc_html__( 'Configure the TikTok app credentials first.', 'social-media-reposter' ) );
		}

		$state = wp_generate_password( 40, false, false );
		set_transient(
			$this->state_transient_key( $state ),
			array(
				'provider' => $provider,
				'user_id'  => get_current_user_id(),
			),
			10 * MINUTE_IN_SECONDS
		);
		$callback = $this->callback_url( $provider );

		if ( 'meta' === $provider ) {
			$url = add_query_arg(
				array(
					'client_id'     => $options['meta_app_id'],
					'redirect_uri'  => $callback,
					'state'         => $state,
					'response_type' => 'code',
					'scope'         => 'pages_show_list,pages_read_engagement,pages_manage_posts,instagram_basic,instagram_content_publish',
				),
				'https://www.facebook.com/' . self::META_VERSION . '/dialog/oauth'
			);
		} else {
			$url = add_query_arg(
				array(
					'client_key'    => $options['tiktok_client_key'],
					'redirect_uri'  => $callback,
					'state'         => $state,
					'response_type' => 'code',
					'scope'         => 'user.info.basic,video.publish',
				),
				'https://www.tiktok.com/v2/auth/authorize/'
			);
		}

		$allowed_host  = 'meta' === $provider ? 'www.facebook.com' : 'www.tiktok.com';
		$allowed_hosts = static function ( array $hosts ) use ( $allowed_host ): array {
			$hosts[] = $allowed_host;
			return $hosts;
		};
		add_filter( 'allowed_redirect_hosts', $allowed_hosts );
		$redirected = wp_safe_redirect( $url );
		remove_filter( 'allowed_redirect_hosts', $allowed_hosts );
		if ( ! $redirected ) {
			wp_die( esc_html__( 'Could not start the social platform authorization.', 'social-media-reposter' ) );
		}
		exit;
	}

	/**
	 * Register public OAuth callbacks; each callback verifies a one-time state bound to an administrator.
	 */
	public function register_oauth_route(): void {
		register_rest_route(
			'social-media/v1',
			'/oauth/(?P<provider>meta|tiktok)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_oauth_callback' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Handle a provider's OAuth redirect.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public function handle_oauth_callback( WP_REST_Request $request ): WP_REST_Response {
		$provider   = sanitize_key( (string) $request->get_param( 'provider' ) );
		$state      = sanitize_text_field( (string) $request->get_param( 'state' ) );
		$state_key  = $this->state_transient_key( $state );
		$state_data = get_transient( $state_key );
		delete_transient( $state_key );

		if ( ! is_array( $state_data )
			|| ( $state_data['provider'] ?? '' ) !== $provider
			|| empty( $state_data['user_id'] )
			|| ! user_can( (int) $state_data['user_id'], 'manage_options' )
		) {
			return new WP_REST_Response( __( 'OAuth state is invalid or expired. Start the connection again.', 'social-media-reposter' ), 403 );
		}

		$provider_error = $request->get_param( 'error' );
		if ( $provider_error ) {
			$this->redirect_to_settings( 'oauth_denied' );
		}

		$code = sanitize_text_field( (string) $request->get_param( 'code' ) );
		if ( '' === $code ) {
			$this->save_connection_error( $provider, __( 'The platform did not return an authorization code.', 'social-media-reposter' ) );
			return $this->settings_redirect_response( 'connection_failed' );
		}

		$result = 'meta' === $provider ? $this->connect_meta( $code ) : $this->connect_tiktok( $code );
		if ( is_wp_error( $result ) ) {
			$this->save_connection_error( $provider, $result->get_error_message() );
			return $this->settings_redirect_response( 'connection_failed' );
		}

		$options = $this->get_options();
		unset( $options['connection_errors'][ $provider ] );
		update_option( self::OPTION, $options, false );
		return $this->settings_redirect_response( 'connected' );
	}

	/**
	 * Exchange the Meta authorization code and load accessible Pages.
	 *
	 * @param string $code Authorization code.
	 * @return true|WP_Error
	 */
	private function connect_meta( string $code ) {
		$options  = $this->get_options();
		$callback = $this->callback_url( 'meta' );
		$token    = $this->request_json(
			'GET',
			'https://graph.facebook.com/' . self::META_VERSION . '/oauth/access_token',
			array(
				'client_id'     => $options['meta_app_id'],
				'client_secret' => $options['meta_app_secret'],
				'redirect_uri'  => $callback,
				'code'          => $code,
			)
		);
		if ( is_wp_error( $token ) || empty( $token['access_token'] ) ) {
			return is_wp_error( $token ) ? $token : new WP_Error( 'social_media_reposter_meta_token', __( 'Meta did not return an access token.', 'social-media-reposter' ) );
		}

		$long_token = $this->request_json(
			'GET',
			'https://graph.facebook.com/' . self::META_VERSION . '/oauth/access_token',
			array(
				'grant_type'        => 'fb_exchange_token',
				'client_id'         => $options['meta_app_id'],
				'client_secret'     => $options['meta_app_secret'],
				'fb_exchange_token' => $token['access_token'],
			)
		);
		if ( is_wp_error( $long_token ) || empty( $long_token['access_token'] ) ) {
			return is_wp_error( $long_token ) ? $long_token : new WP_Error( 'social_media_reposter_meta_long_token', __( 'Meta did not return a long-lived access token.', 'social-media-reposter' ) );
		}

		$pages = $this->meta_request(
			'GET',
			'me/accounts',
			array(
				'fields' => 'id,name,access_token,instagram_business_account{id,username}',
				'limit'  => 100,
			),
			$long_token['access_token']
		);
		if ( is_wp_error( $pages ) ) {
			return $pages;
		}
		if ( empty( $pages['data'] ) || ! is_array( $pages['data'] ) ) {
			return new WP_Error( 'social_media_reposter_meta_no_pages', __( 'No Facebook Pages were returned. Confirm the app permissions and Page access.', 'social-media-reposter' ) );
		}

		$connected_pages = array();
		foreach ( $pages['data'] as $page ) {
			if ( empty( $page['id'] ) || empty( $page['access_token'] ) ) {
				continue;
			}
			$connected_pages[] = array(
				'id'                 => (string) $page['id'],
				'name'               => sanitize_text_field( $page['name'] ?? $page['id'] ),
				'access_token'       => (string) $page['access_token'],
				'instagram_id'       => (string) ( $page['instagram_business_account']['id'] ?? '' ),
				'instagram_username' => sanitize_text_field( $page['instagram_business_account']['username'] ?? '' ),
			);
		}
		if ( empty( $connected_pages ) ) {
			return new WP_Error( 'social_media_reposter_meta_no_pages', __( 'No usable Facebook Pages were returned.', 'social-media-reposter' ) );
		}

		$options['meta_pages']   = $connected_pages;
		$options['meta_page_id'] = $connected_pages[0]['id'];
		unset( $options['connection_errors']['meta'] );
		update_option( self::OPTION, $options, false );
		return true;
	}

	/**
	 * Exchange the TikTok authorization code and load creator publishing options.
	 *
	 * @param string $code Authorization code.
	 * @return true|WP_Error
	 */
	private function connect_tiktok( string $code ) {
		$options = $this->get_options();
		$tokens  = $this->request_json(
			'POST',
			'https://open.tiktokapis.com/v2/oauth/token/',
			array(
				'client_key'    => $options['tiktok_client_key'],
				'client_secret' => $options['tiktok_client_secret'],
				'code'          => $code,
				'grant_type'    => 'authorization_code',
				'redirect_uri'  => $this->callback_url( 'tiktok' ),
			),
			array(),
			'form'
		);
		if ( is_wp_error( $tokens ) || empty( $tokens['access_token'] ) || empty( $tokens['refresh_token'] ) ) {
			return is_wp_error( $tokens ) ? $tokens : new WP_Error( 'social_media_reposter_tiktok_token', __( 'TikTok did not return usable access and refresh tokens.', 'social-media-reposter' ) );
		}

		$profile = $this->tiktok_request(
			'GET',
			'/v2/user/info/',
			array( 'fields' => 'open_id,display_name' ),
			$tokens['access_token']
		);
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}
		$creator = $this->tiktok_request(
			'POST',
			'/v2/post/publish/creator_info/query/',
			array(),
			$tokens['access_token']
		);
		if ( is_wp_error( $creator ) ) {
			return $creator;
		}

		$privacy_options = isset( $creator['data']['privacy_level_options'] ) && is_array( $creator['data']['privacy_level_options'] )
			? array_values( array_map( 'sanitize_text_field', $creator['data']['privacy_level_options'] ) )
			: array();
		if ( empty( $privacy_options ) ) {
			return new WP_Error( 'social_media_reposter_tiktok_privacy', __( 'TikTok did not return any available privacy choices.', 'social-media-reposter' ) );
		}

		$options['tiktok_access_token']    = (string) $tokens['access_token'];
		$options['tiktok_refresh_token']   = (string) $tokens['refresh_token'];
		$options['tiktok_open_id']         = sanitize_text_field( $tokens['open_id'] ?? $profile['data']['user']['open_id'] ?? '' );
		$options['tiktok_token_expires']   = time() + absint( $tokens['expires_in'] ?? 7200 );
		$options['tiktok_refresh_expires'] = time() + absint( $tokens['refresh_expires_in'] ?? 0 );
		$options['tiktok_creator']         = array(
			'creator_nickname'      => sanitize_text_field( $creator['data']['creator_nickname'] ?? $profile['data']['user']['display_name'] ?? '' ),
			'creator_username'      => sanitize_text_field( $creator['data']['creator_username'] ?? '' ),
			'privacy_level_options' => $privacy_options,
		);
		unset( $options['connection_errors']['tiktok'] );
		update_option( self::OPTION, $options, false );
		return true;
	}

	/**
	 * Start asynchronous publishing only for first-time publication of a standard post.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post Post object.
	 */
	public function queue_new_post( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status || 'post' !== $post->post_type || wp_is_post_revision( $post->ID ) ) {
			return;
		}
		$options = $this->get_options();
		if ( array_key_exists( 'reposter_enabled', $options ) && empty( $options['reposter_enabled'] ) ) {
			return;
		}

		$enabled          = isset( $options['enabled'] ) && is_array( $options['enabled'] ) ? $options['enabled'] : array();
		$selected_targets = metadata_exists( 'post', $post->ID, self::POST_TARGETS_META )
			? get_post_meta( $post->ID, self::POST_TARGETS_META, true )
			: array_keys( array_filter( $enabled ) );
		$selected_targets = is_array( $selected_targets )
			? array_map( 'sanitize_key', array_filter( $selected_targets, 'is_scalar' ) )
			: array();
		$targets          = array_values(
			array_filter(
				array_keys( $this->destinations ),
				static function ( $target ) use ( $enabled, $selected_targets ) {
					return ! empty( $enabled[ $target ] ) && in_array( $target, $selected_targets, true );
				}
			)
		);
		if ( empty( $targets ) || metadata_exists( 'post', $post->ID, self::POST_META ) ) {
			return;
		}

		$status = array();
		foreach ( $targets as $target ) {
			$destination       = $this->destinations[ $target ];
			$status[ $target ] = array(
				'status'     => $destination->initial_status(),
				'updated_at' => time(),
			);
		}
		update_post_meta( $post->ID, self::POST_META, $status );
		$automatic_targets = array_values(
			array_filter(
				$targets,
				function ( $target ) {
					return ! $this->destinations[ $target ]->requires_review();
				}
			)
		);
		if ( ! empty( $automatic_targets ) && ! wp_next_scheduled( self::CRON_HOOK, array( $post->ID ) ) ) {
			$scheduled = wp_schedule_single_event( time() + 5, self::CRON_HOOK, array( $post->ID ) );
			if ( is_wp_error( $scheduled ) || false === $scheduled ) {
				$message = is_wp_error( $scheduled )
					? $scheduled->get_error_message()
					: __( 'WordPress could not schedule the social publishing job.', 'social-media-reposter' );
				foreach ( $automatic_targets as $target ) {
					$this->set_post_status( $post->ID, $target, 'failed', array( 'message' => sanitize_text_field( $message ) ) );
				}
			}
		}
	}

	/**
	 * Queue a newly published post after its editor preferences have been saved.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post      $post Post object.
	 * @param bool         $update Whether this is an update.
	 * @param WP_Post|null $post_before Post object before the update.
	 */
	public function queue_new_post_after_insert( int $post_id, WP_Post $post, bool $update, ?WP_Post $post_before ): void {
		$old_status = $update && $post_before instanceof WP_Post ? $post_before->post_status : 'new';
		$this->queue_new_post( $post->post_status, $old_status, $post );
	}

	/**
	 * Publish queued destinations and poll those still processing asynchronously.
	 *
	 * @param int $post_id WordPress post ID.
	 */
	public function process_queue( int $post_id ): void {
		$lock = time() . ':' . wp_generate_password( 16, false, false );
		if ( ! add_post_meta( $post_id, self::LOCK_META, $lock, true ) ) {
			$existing_lock = get_post_meta( $post_id, self::LOCK_META, true );
			if ( ! is_string( $existing_lock ) || (int) $existing_lock > time() - 600 ) {
				return;
			}
			delete_post_meta( $post_id, self::LOCK_META, $existing_lock );
			if ( ! add_post_meta( $post_id, self::LOCK_META, $lock, true ) ) {
				return;
			}
		}

		try {
			$post   = get_post( $post_id );
			$status = get_post_meta( $post_id, self::POST_META, true );
			if ( ! $post instanceof WP_Post || ! is_array( $status ) ) {
				return;
			}
			$is_published                = 'publish' === $post->post_status;
			$has_unpublished_async_posts = false;
			$pending                     = false;
			if ( ! $is_published ) {
				foreach ( $status as $provider => $item ) {
					if ( ! isset( $this->destinations[ $provider ] ) || ! is_array( $item ) ) {
						continue;
					}
					if ( 'processing' === ( $item['status'] ?? '' ) && $this->destinations[ $provider ]->has_async_completion() ) {
						$has_unpublished_async_posts = true;
						continue;
					}
					if ( in_array( $item['status'] ?? '', array( 'queued', 'awaiting_review' ), true ) ) {
						$this->set_post_status(
							$post_id,
							$provider,
							'cancelled',
							array( 'message' => __( 'The post was unpublished before social publishing began.', 'social-media-reposter' ) )
						);
					}
				}
				if ( ! $has_unpublished_async_posts ) {
					return;
				}
			}

			foreach ( $status as $provider => $item ) {
				if ( ! isset( $this->destinations[ $provider ] ) || ! is_array( $item ) ) {
					continue;
				}
				$destination = $this->destinations[ $provider ];
				if ( ! $is_published && ( ! $destination->has_async_completion() || 'processing' !== ( $item['status'] ?? '' ) ) ) {
					continue;
				}
				if ( 'processing' === ( $item['status'] ?? '' ) && $destination->has_async_completion() ) {
					$pending = $destination->poll( $this, $post_id, $item ) || $pending;
					continue;
				}
				if ( 'queued' !== ( $item['status'] ?? '' ) ) {
					continue;
				}

				$this->set_post_status( $post_id, $provider, 'publishing' );
				$result = $destination->publish( $this, $post, $item );
				if ( is_wp_error( $result ) ) {
					$this->set_post_status( $post_id, $provider, 'failed', array( 'message' => $result->get_error_message() ) );
				} elseif ( $destination->has_async_completion() ) {
					$this->set_post_status(
						$post_id,
						$provider,
						'processing',
						array(
							'publish_id' => $result,
							'started_at' => time(),
							'polls'      => 0,
						)
					);
					$pending = true;
				} else {
					$this->set_post_status( $post_id, $provider, 'published', array( 'remote_id' => $result ) );
				}
			}

			if ( $pending && ! wp_next_scheduled( self::CRON_HOOK, array( $post_id ) ) ) {
				$scheduled = wp_schedule_single_event( time() + 60, self::CRON_HOOK, array( $post_id ) );
				if ( is_wp_error( $scheduled ) || false === $scheduled ) {
					$message        = is_wp_error( $scheduled )
						? $scheduled->get_error_message()
						: __( 'WordPress could not schedule the social publishing status check.', 'social-media-reposter' );
					$current_status = get_post_meta( $post_id, self::POST_META, true );
					$current_status = is_array( $current_status ) ? $current_status : array();
					foreach ( $this->destinations as $provider => $destination ) {
						$item = isset( $current_status[ $provider ] ) && is_array( $current_status[ $provider ] ) ? $current_status[ $provider ] : array();
						if ( $destination->has_async_completion() && 'processing' === ( $item['status'] ?? '' ) ) {
							$this->set_post_status( $post_id, $provider, 'failed', array( 'message' => sanitize_text_field( $message ) ) );
						}
					}
				}
			}
		} finally {
			delete_post_meta( $post_id, self::LOCK_META, $lock );
		}
	}

	/**
	 * Refresh the TikTok access token when it is close to expiry.
	 *
	 * @param array<string, mixed> $options Plugin options.
	 * @return string|WP_Error
	 */
	public function get_valid_tiktok_token( array $options ) {
		if ( empty( $options['tiktok_access_token'] ) || empty( $options['tiktok_refresh_token'] ) ) {
			return new WP_Error( 'social_media_reposter_tiktok_account', __( 'Connect a TikTok account in Social Media Reposter settings.', 'social-media-reposter' ) );
		}
		if ( absint( $options['tiktok_token_expires'] ?? 0 ) > time() + 300 ) {
			return (string) $options['tiktok_access_token'];
		}
		if ( absint( $options['tiktok_refresh_expires'] ?? 0 ) < time() ) {
			return new WP_Error( 'social_media_reposter_tiktok_refresh_expired', __( 'TikTok authorization expired. Reconnect the account in Social Media Reposter settings.', 'social-media-reposter' ) );
		}

		$tokens = $this->request_json(
			'POST',
			'https://open.tiktokapis.com/v2/oauth/token/',
			array(
				'client_key'    => $options['tiktok_client_key'] ?? '',
				'client_secret' => $options['tiktok_client_secret'] ?? '',
				'grant_type'    => 'refresh_token',
				'refresh_token' => $options['tiktok_refresh_token'],
			),
			array(),
			'form'
		);
		if ( is_wp_error( $tokens ) || empty( $tokens['access_token'] ) || empty( $tokens['refresh_token'] ) ) {
			return is_wp_error( $tokens ) ? $tokens : new WP_Error( 'social_media_reposter_tiktok_refresh', __( 'TikTok could not refresh the account token. Reconnect the account.', 'social-media-reposter' ) );
		}

		$options['tiktok_access_token']    = (string) $tokens['access_token'];
		$options['tiktok_refresh_token']   = (string) $tokens['refresh_token'];
		$options['tiktok_token_expires']   = time() + absint( $tokens['expires_in'] ?? 7200 );
		$options['tiktok_refresh_expires'] = time() + absint( $tokens['refresh_expires_in'] ?? 0 );
		update_option( self::OPTION, $options, false );
		return (string) $tokens['access_token'];
	}

	/**
	 * Send a request to Meta Graph API.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path Graph API path.
	 * @param array<string, mixed> $parameters Query or form parameters.
	 * @param string               $access_token Access token.
	 * @return array<string, mixed>|WP_Error
	 */
	public function meta_request( string $method, string $path, array $parameters, string $access_token ) {
		$url = 'https://graph.facebook.com/' . self::META_VERSION . '/' . ltrim( $path, '/' );
		return $this->request_json(
			$method,
			$url,
			$parameters,
			array( 'Authorization' => 'Bearer ' . $access_token ),
			'form'
		);
	}

	/**
	 * Send a request to TikTok Open API.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path API path.
	 * @param array<string, mixed> $parameters Request data.
	 * @param string               $access_token User access token.
	 * @return array<string, mixed>|WP_Error
	 */
	public function tiktok_request( string $method, string $path, array $parameters, string $access_token ) {
		$response = $this->request_json(
			$method,
			'https://open.tiktokapis.com' . $path,
			$parameters,
			array( 'Authorization' => 'Bearer ' . $access_token ),
			'json'
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( isset( $response['error']['code'] ) && 'ok' !== $response['error']['code'] ) {
			return new WP_Error(
				'social_media_reposter_tiktok_api',
				sanitize_text_field( $response['error']['message'] ?? $response['error']['code'] )
			);
		}
		return $response;
	}

	/**
	 * Make a JSON API request and return a decoded response.
	 *
	 * @param string                $method HTTP method.
	 * @param string                $url Request URL.
	 * @param array<string, mixed>  $parameters Request data.
	 * @param array<string, string> $headers Request headers.
	 * @param string                $encoding Body encoding: json or form.
	 * @return array<string, mixed>|WP_Error
	 */
	public function request_json( string $method, string $url, array $parameters, array $headers = array(), string $encoding = 'json' ) {
		$args = array(
			'method'      => $method,
			'timeout'     => 30,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => $headers,
		);

		if ( 'GET' === $method ) {
			$url = add_query_arg( $parameters, $url );
		} elseif ( 'form' === $encoding ) {
			$args['body'] = $parameters;
		} else {
			$args['headers']['Content-Type'] = 'application/json; charset=UTF-8';
			$args['body']                    = empty( $parameters ) ? '{}' : wp_json_encode( $parameters );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'social_media_reposter_http', sanitize_text_field( $response->get_error_message() ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'social_media_reposter_invalid_response', __( 'A social platform returned an invalid response.', 'social-media-reposter' ) );
		}
		if ( $code < 200 || $code >= 300 || ( ! empty( $data['error'] ) && is_string( $data['error'] ) ) ) {
			$message = is_array( $data['error'] ?? null )
				? ( $data['error']['message'] ?? __( 'The social platform rejected the request.', 'social-media-reposter' ) )
				: ( $data['error_description'] ?? $data['error'] ?? __( 'The social platform rejected the request.', 'social-media-reposter' ) );
			return new WP_Error( 'social_media_reposter_api_error', sanitize_text_field( $message ) );
		}
		return $data;
	}

	/**
	 * Compose a bounded caption with the post title, excerpt, and permalink.
	 *
	 * @param WP_Post $post Post object.
	 * @param int     $limit Maximum UTF-16 code units.
	 * @return string
	 */
	public function post_caption( WP_Post $post, int $limit ): string {
		$title   = wp_strip_all_tags( get_the_title( $post ) );
		$excerpt = wp_strip_all_tags( get_the_excerpt( $post ) );
		$link    = get_permalink( $post );
		if ( '' === trim( $excerpt ) ) {
			$excerpt = wp_trim_words( wp_strip_all_tags( $post->post_content ), 45, '…' );
		}
		return $this->truncate_utf16( implode( "\n\n", array_filter( array( $title, $excerpt, $link ) ) ), $limit );
	}

	/**
	 * Truncate text without splitting UTF-8 characters and count supplementary characters as two UTF-16 units.
	 *
	 * @param string $text Text to truncate.
	 * @param int    $limit Maximum UTF-16 code units.
	 * @return string
	 */
	public function truncate_utf16( string $text, int $limit ): string {
		$characters = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $characters ) {
			return substr( $text, 0, $limit );
		}
		$result = '';
		$units  = 0;
		foreach ( $characters as $character ) {
			$character_units = strlen( $character ) === 4 ? 2 : 1;
			if ( $units + $character_units > $limit ) {
				break;
			}
			$result .= $character;
			$units  += $character_units;
		}
		return $result;
	}

	/**
	 * Save one provider's publishing state on the source post.
	 *
	 * @param int                  $post_id Post ID.
	 * @param string               $provider Provider key.
	 * @param string               $status New status.
	 * @param array<string, mixed> $details Optional result details.
	 */
	public function set_post_status( int $post_id, string $provider, string $status, array $details = array() ): void {
		$statuses              = get_post_meta( $post_id, self::POST_META, true );
		$statuses              = is_array( $statuses ) ? $statuses : array();
		$previous              = isset( $statuses[ $provider ] ) && is_array( $statuses[ $provider ] ) ? $statuses[ $provider ] : array();
		$statuses[ $provider ] = array_merge(
			$previous,
			$details,
			array(
				'status'     => $status,
				'updated_at' => time(),
			)
		);
		update_post_meta( $post_id, self::POST_META, $statuses );
	}

	/**
	 * Add a post editor box showing delivery results.
	 */
	public function add_post_meta_box(): void {
		add_meta_box(
			'social-media-reposter-status',
			__( 'Social Media Reposter', 'social-media-reposter' ),
			array( $this, 'render_post_meta_box' ),
			'post',
			'side'
		);
	}

	/**
	 * Render delivery results for a post.
	 *
	 * @param WP_Post $post Post object.
	 */
	public function render_post_meta_box( WP_Post $post ): void {
		$options              = $this->get_options();
		$enabled_destinations = isset( $options['enabled'] ) && is_array( $options['enabled'] ) ? $options['enabled'] : array();
		$reposter_enabled     = ! array_key_exists( 'reposter_enabled', $options ) || ! empty( $options['reposter_enabled'] );
		$active_destinations  = array();
		if ( $reposter_enabled ) {
			foreach ( $this->destinations as $provider => $destination ) {
				if ( ! empty( $enabled_destinations[ $provider ] ) ) {
					$active_destinations[ $provider ] = $destination;
				}
			}
		}

		$targets_meta_exists = metadata_exists( 'post', $post->ID, self::POST_TARGETS_META );
		$selected_targets    = $targets_meta_exists
			? get_post_meta( $post->ID, self::POST_TARGETS_META, true )
			: array_keys( $active_destinations );
		$selected_targets    = is_array( $selected_targets ) ? $selected_targets : array();
		$selected_targets    = array_intersect( $selected_targets, array_keys( $active_destinations ) );

		if ( empty( $active_destinations ) ) {
			esc_html_e( 'Reposting is disabled or no destinations are enabled in Social Media Reposter settings.', 'social-media-reposter' );
		} else {
			wp_nonce_field( 'social_media_reposter_save_post_preferences', 'social_media_reposter_nonce' );
			echo '<fieldset><legend><strong>' . esc_html__( 'Repost this post to', 'social-media-reposter' ) . '</strong></legend>';
			foreach ( $active_destinations as $provider => $destination ) {
				echo '<label><input type="checkbox" name="social_media_reposter_targets[]" value="' . esc_attr( $provider ) . '" ' . checked( in_array( $provider, $selected_targets, true ), true, false ) . '> ' . esc_html( $destination->get_label() ) . '</label><br>';
			}
			echo '<p class="description">' . esc_html__( 'These choices apply when this post is first published.', 'social-media-reposter' ) . '</p></fieldset>';
		}

		$statuses = get_post_meta( $post->ID, self::POST_META, true );
		$statuses = is_array( $statuses ) ? $statuses : array();
		if ( empty( $statuses ) ) {
			esc_html_e( 'This post has not been queued for social publishing.', 'social-media-reposter' );
		} else {
			echo '<ul>';
			foreach ( $statuses as $provider => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				echo '<li><strong>' . esc_html( ucfirst( $provider ) ) . ':</strong> ' . esc_html( $item['status'] ?? '' );
				if ( ! empty( $item['message'] ) ) {
					echo '<br>' . esc_html( $item['message'] );
				}
				if ( ! empty( $item['last_error'] ) ) {
					echo '<br>' . esc_html( $item['last_error'] );
				}
				echo '</li>';
			}
			echo '</ul>';
		}

		foreach ( $this->destinations as $provider => $destination ) {
			$item = isset( $statuses[ $provider ] ) && is_array( $statuses[ $provider ] ) ? $statuses[ $provider ] : array();
			$destination->render_post_action( $this, $post, $item );
		}
	}

	/**
	 * Save the selected destinations for a standard post.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post Post object.
	 */
	public function save_post_preferences( int $post_id, WP_Post $post ): void {
		if ( 'post' !== $post->post_type || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if (
			! isset( $_POST['social_media_reposter_nonce'] )
			|| ! is_string( $_POST['social_media_reposter_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['social_media_reposter_nonce'] ) ), 'social_media_reposter_save_post_preferences' )
			|| ! current_user_can( 'edit_post', $post_id )
		) {
			return;
		}

		$post_data = wp_unslash( $_POST );
		$targets   = isset( $post_data['social_media_reposter_targets'] ) && is_array( $post_data['social_media_reposter_targets'] )
			? $post_data['social_media_reposter_targets']
			: array();
		$targets   = array_map(
			'sanitize_key',
			array_filter( $targets, 'is_scalar' )
		);
		$targets   = array_values(
			array_unique(
				array_filter(
					$targets,
					function ( $target ) {
						return isset( $this->destinations[ $target ] );
					}
				)
			)
		);
		update_post_meta( $post_id, self::POST_TARGETS_META, $targets );
	}

	/**
	 * Disconnect a provider after nonce and capability checks.
	 */
	public function disconnect_account(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to disconnect social accounts.', 'social-media-reposter' ) );
		}
		$provider = isset( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : '';
		if ( ! in_array( $provider, array( 'meta', 'tiktok' ), true ) ) {
			wp_die( esc_html__( 'Unknown social platform.', 'social-media-reposter' ) );
		}
		check_admin_referer( 'social_media_reposter_disconnect_' . $provider );

		$options = $this->get_options();
		if ( 'meta' === $provider ) {
			unset( $options['meta_pages'], $options['meta_page_id'] );
		} else {
			unset(
				$options['tiktok_access_token'],
				$options['tiktok_refresh_token'],
				$options['tiktok_open_id'],
				$options['tiktok_token_expires'],
				$options['tiktok_refresh_expires'],
				$options['tiktok_creator']
			);
		}
		update_option( self::OPTION, $options, false );
		$this->redirect_to_settings( 'disconnected' );
	}

	/**
	 * Persist a connection error for administrators to inspect.
	 *
	 * @param string $provider Provider key.
	 * @param string $message Error message.
	 */
	private function save_connection_error( string $provider, string $message ): void {
		$options                                   = $this->get_options();
		$options['connection_errors'][ $provider ] = sanitize_text_field( $message );
		update_option( self::OPTION, $options, false );
	}

	/**
	 * Read the plugin option.
	 *
	 * @return array<string, mixed>
	 */
	public function get_options(): array {
		$options = get_option( self::OPTION, array() );
		return is_array( $options ) ? $options : array();
	}

	/**
	 * Return the OAuth callback URL.
	 *
	 * @param string $provider Provider key.
	 * @return string
	 */
	private function callback_url( string $provider ): string {
		return rest_url( 'social-media/v1/oauth/' . $provider );
	}

	/**
	 * Return the transient key for an OAuth state.
	 *
	 * @param string $state OAuth state.
	 * @return string
	 */
	private function state_transient_key( string $state ): string {
		return 'social_media_reposter_oauth_' . hash( 'sha256', $state );
	}

	/**
	 * Redirect to plugin settings after a completed admin action.
	 *
	 * @param string $notice Notice code.
	 */
	private function redirect_to_settings( string $notice ): void {
		wp_safe_redirect( add_query_arg( 'social_media_reposter_notice', $notice, admin_url( 'options-general.php?page=' . self::SETTINGS_PAGE ) ) );
		exit;
	}

	/**
	 * Return a REST redirect to plugin settings.
	 *
	 * @param string $notice Notice code.
	 * @return WP_REST_Response
	 */
	private function settings_redirect_response( string $notice ): WP_REST_Response {
		$url = add_query_arg( 'social_media_reposter_notice', $notice, admin_url( 'options-general.php?page=' . self::SETTINGS_PAGE ) );
		return new WP_REST_Response( '', 302, array( 'Location' => $url ) );
	}
}

