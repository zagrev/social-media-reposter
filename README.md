# Social Media Reposter

A standalone WordPress plugin that queues newly published standard posts for Facebook Pages, linked Instagram professional accounts, and TikTok.

## Install and configure

1. Install or copy this directory into `wp-content/plugins/social-media-reposter` and activate **Social Media Reposter**.
2. Use HTTPS on the WordPress site. In **Settings > Social Media Reposter**, enter the credentials for your Meta and TikTok developer apps, then save.
3. Add the displayed callback URLs to each developer app exactly as shown.
4. Connect your Facebook Page and TikTok account. Select the Meta Page to use.
5. Enable reposting overall, enable the destinations to use, and save the settings.

The plugin stores app credentials and authorization tokens in the WordPress options table. Restrict administrator access and protect database backups. Disconnecting an account removes its saved tokens from this site; it does not revoke the app in the social platform's account settings.

## Platform prerequisites

- **Facebook and Instagram:** The Meta app needs the Page and Instagram publishing permissions requested by the plugin and any required app review/advanced access. The Facebook Page must be manageable by the authorizing user. Instagram must be a professional account linked to the selected Page. Instagram publishing needs a public HTTPS featured image in JPEG format.
- **TikTok:** The TikTok app needs Login Kit and the Content Posting API with the `video.publish` scope. Public posting requires TikTok's app audit and approval; unaudited apps may be restricted to private posts. TikTok must be able to fetch the attached video from a public HTTPS URL, and the URL domain or prefix must be verified for the app. TikTok requires a creator-facing review, explicit consent, and per-post choices. The app must be intended for a broad audience; TikTok does not accept an app designed only for internal/team accounts.

Platform access, permission, and account eligibility remain subject to each provider's approval and policies.

## Publishing behavior

- Reposting is controlled by an overall switch and a switch for each destination in settings. The post editor shows an on/off choice only for globally enabled destinations; by default, these are selected. Only destinations enabled overall, globally, and on the post are queued when a standard WordPress post is first published. Facebook and Instagram are approved automatically; TikTok waits for an administrator to review and approve the post. Later edits and republishing an already queued post do not create duplicate submissions.
- The title, excerpt (or a short content fallback), and permalink form the caption.
- Facebook uses the featured image when present; otherwise it publishes a link post.
- Instagram uses the featured JPEG and requires the connected professional account.
- TikTok uses the first video attachment associated with the post. Add the video as an attachment in the WordPress editor/media library; a featured image alone is not a TikTok video. The review step displays the current creator account and video preview, enforces TikTok's current video-duration limit, and requires a manually selected privacy level, interaction settings, and explicit consent. Commercial-content disclosures are available when needed.
- Each enabled platform's result is shown in the **Social Media Reposter** post-editor box. Posts awaiting TikTok review link to the review screen; approved TikTok posts remain processing while the plugin polls TikTok's publishing-status endpoint.
- Publishing is queued with WordPress Cron. On low-traffic sites, configure a system scheduler to trigger `wp-cron.php` regularly so queued publishing and status checks are not delayed. Failed submissions are recorded and are not retried automatically, to avoid duplicate posts when a provider accepted a request but its response was lost.

## Destination architecture

Each platform is implemented in its own PHP file under `includes/destinations`. A destination implements `Social_Media_Destination`, provides its stable ID and publishing lifecycle, and registers itself with `Social_Media_Reposter`; queueing, status display, and post-editor actions are driven by the registered destinations.

## Updates and packaging

The plugin checks GitHub releases for updates. Run `composer install --no-dev` before packaging a release so the package includes the updater dependency in `vendor/`.

## Provider documentation

- [Meta Pages API: Posts](https://developers.facebook.com/documentation/pages-api/posts/)
- [Instagram Platform: Content Publishing](https://developers.facebook.com/documentation/instagram-platform/content-publishing)
- [TikTok Content Posting API: Get Started](https://developers.tiktok.com/docs/en/content-posting-api-get-started)
- [TikTok Content Posting API: Get Post Status](https://developers.tiktok.com/docs/en/content-posting-api-reference-get-video-status)
