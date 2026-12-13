<?php
/**
 * Remove plugin storage on uninstall.
 *
 * @package SiternetWebsiteMigration
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'sitewemi_url_guard' );
delete_option( 'sitewemi_purge_caches' );
delete_option( 'sitewemi_version' );

$sitewemi_storages = array();

if ( function_exists( 'wp_upload_dir' ) ) {
	$sitewemi_uploads = wp_upload_dir( null, false );
	if ( empty( $sitewemi_uploads['error'] ) && ! empty( $sitewemi_uploads['basedir'] ) ) {
		$sitewemi_base         = trailingslashit( $sitewemi_uploads['basedir'] );
		$sitewemi_storages[] = $sitewemi_base . 'Siternet Backup';
		$sitewemi_storages[] = $sitewemi_base . 'siternet-website-migration';
		$sitewemi_storages[] = $sitewemi_base . 'easy-site-migrate';
	}
}

// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove plugin storage during uninstall without requiring filesystem credentials.
foreach ( array_unique( $sitewemi_storages ) as $sitewemi_storage ) {
	if ( ! is_dir( $sitewemi_storage ) ) {
		continue;
	}

	$sitewemi_iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $sitewemi_storage, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ( $sitewemi_iterator as $sitewemi_item ) {
		if ( $sitewemi_item->isDir() ) {
			rmdir( $sitewemi_item->getPathname() );
		} else {
			wp_delete_file( $sitewemi_item->getPathname() );
		}
	}

	rmdir( $sitewemi_storage );
}
// phpcs:enable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
