<?php
/**
 * Plugin Name: Social Media Reposter
 * Plugin URI: https://github.com/zagrev/social-media-reposter
 * Description: Publishes newly published WordPress posts to connected Facebook, Instagram, and TikTok accounts.
 * Version: 1.0.0
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Author: Dayton Metro Barbershop Chorus
 * Text Domain: social-media-reposter
 *
 * @package Social_Media_Reposter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( file_exists( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
}

if (
	class_exists( \YahnisElsts\PluginUpdateChecker\v5p7\Vcs\GitHubApi::class )
	&& class_exists( \YahnisElsts\PluginUpdateChecker\v5p7\Vcs\PluginUpdateChecker::class )
	&& function_exists( 'add_filter' )
) {
	$github_api = new \YahnisElsts\PluginUpdateChecker\v5p7\Vcs\GitHubApi( 'https://github.com/zagrev/social-media-reposter' );
	$github_api->enableReleaseAssets();
	new \YahnisElsts\PluginUpdateChecker\v5p7\Vcs\PluginUpdateChecker( $github_api, __FILE__ );
}

require_once __DIR__ . '/includes/class-social-media-reposter.php';
require_once __DIR__ . '/includes/destinations/interface-social-media-destination.php';
require_once __DIR__ . '/includes/destinations/class-social-media-meta-destination.php';
require_once __DIR__ . '/includes/destinations/class-social-media-facebook-destination.php';
require_once __DIR__ . '/includes/destinations/class-social-media-instagram-destination.php';
require_once __DIR__ . '/includes/destinations/class-social-media-tiktok-destination.php';

register_activation_hook(
	__FILE__,
	static function (): void {
		add_option( Social_Media_Reposter::OPTION, array(), '', false );
	}
);

$social_media_reposter = new Social_Media_Reposter();
Social_Media_Facebook_Destination::register_with( $social_media_reposter );
Social_Media_Instagram_Destination::register_with( $social_media_reposter );
Social_Media_TikTok_Destination::register_with( $social_media_reposter );
