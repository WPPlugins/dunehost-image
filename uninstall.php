<?php
/**
 * Uninstall cleanup for DuneHost Image.
 *
 * Removes plugin options and attachment meta. Media files themselves —
 * optimized images and preserved originals — are never deleted here;
 * they belong to the site's Media Library.
 *
 * Option and meta keys keep their historical dune_image_optimizer_*
 * prefix so existing installs retain their data across the rename to
 * the dunehost-image slug.
 *
 * @package DuneHostImageOptimizer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete all plugin data for the current site.
 */
function dunehost_image_uninstall_site() {
	$options = array(
		'dune_image_optimizer_settings',
		'dune_image_optimizer_commit_hold',
		'dune_image_optimizer_reference_commit_hold',
		'dune_image_optimizer_reclaimed_total',
		'dune_image_optimizer_last_cleanup',
		'dune_image_optimizer_sweep_job',
		'dune_image_optimizer_site_audit_job',
		'dune_image_optimizer_live_migrations',
		'dune_image_optimizer_theme_migrations',
		'dune_image_optimizer_manual_reference_updates',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Reference-journal entries are stored as prefixed options.
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk removal of prefixed journal options during uninstall; no core API lists options by prefix.
	$journal_options = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'dune_image_optimizer_journal_' ) . '%'
		)
	);
	foreach ( (array) $journal_options as $journal_option ) {
		delete_option( $journal_option );
	}

	$meta_keys = array(
		'_dune_image_optimizer_result',
		'_dune_image_optimizer_original_file',
		'_dune_image_optimizer_theme_migrations',
	);
	foreach ( $meta_keys as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
	}
}

if ( is_multisite() ) {
	$dunehost_image_sites = get_sites( array( 'fields' => 'ids' ) );
	foreach ( $dunehost_image_sites as $dunehost_image_site_id ) {
		switch_to_blog( $dunehost_image_site_id );
		dunehost_image_uninstall_site();
		restore_current_blog();
	}
} else {
	dunehost_image_uninstall_site();
}
