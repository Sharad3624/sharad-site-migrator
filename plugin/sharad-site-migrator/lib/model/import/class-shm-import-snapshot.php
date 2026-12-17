<?php
/**
 * Copyright (C) 2026 Sharad
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Kangaroos cannot jump here' );
}

/**
 * The last step before an import starts overwriting files and tables:
 * 1. check that this database server can take the dump at all (pre-flight),
 * 2. save the current database as an ordinary backup, by running the export steps with their own parameters
 *    (files are not included). Turn off with add_filter( 'shm_import_snapshot', '__return_false' ).
 */
class Shm_Import_Snapshot {

	public static function execute( $params ) {

		// An archive without a database overwrites none
		if ( ! is_file( shm_database_path( $params ) ) ) {
			return $params;
		}

		// A request repeated while the first run is still busy must not write into the same files
		$lock = shm_open( shm_storage_path( $params ) . DIRECTORY_SEPARATOR . 'snapshot.lock', 'c' );
		@flock( $lock, LOCK_EX );

		if ( ! isset( $params['snapshot'] ) ) {
			self::preflight( $params );
		}

		// wp-config.php: define( 'SHM_NO_IMPORT_SNAPSHOT', true ); when the copy cannot be made
		if ( ! apply_filters( 'shm_import_snapshot', ! ( defined( 'SHM_NO_IMPORT_SNAPSHOT' ) && SHM_NO_IMPORT_SNAPSHOT ) ) ) {
			return $params;
		}

		if ( isset( $params['snapshot'] ) ) {
			$snapshot = json_decode( base64_decode( $params['snapshot'] ), true );
		} else {
			$snapshot = array(
				'step'    => 0,
				'storage' => $params['storage'] . '-before',
				'archive' => shm_archive_file(),
				'options' => array( 'no_media' => 1, 'no_themes' => 1, 'no_muplugins' => 1, 'no_plugins' => 1 ),
			);
		}

		$steps = array( 'Shm_Export_Archive', 'Shm_Export_Config', 'Shm_Export_Config_File', 'Shm_Export_Database', 'Shm_Export_Database_File' );

		try {
			// (a repeated request after the copy was finished skips straight to the end)
			while ( ! is_file( shm_backup_path( $snapshot ) ) && $snapshot['step'] < count( $steps ) ) {
				$snapshot = call_user_func( array( $steps[ $snapshot['step'] ], 'execute' ), $snapshot );

				// Out of time: come back in a new request
				if ( isset( $snapshot['completed'] ) && ! $snapshot['completed'] ) {
					$params['snapshot']  = base64_encode( json_encode( $snapshot ) );
					$params['completed'] = false;

					return $params;
				}

				$snapshot['step']++;
			}

			if ( ! is_file( shm_backup_path( $snapshot ) ) ) {
				$archive = new Shm_Compressor( shm_archive_path( $snapshot ) );
				$archive->close( true );

				if ( ! @rename( shm_archive_path( $snapshot ), shm_backup_path( $snapshot ) ) ) {
					throw new Shm_Import_Exception( __( 'Unable to write into wp-content/shm-backups.', SHM_PLUGIN_NAME ) );
				}
			}
		} catch ( Exception $e ) {
			throw new Shm_Import_Exception( sprintf( __( 'Could not save a copy of the current database, so nothing was imported. To import without that copy, add define( \'SHM_NO_IMPORT_SNAPSHOT\', true ); to wp-config.php. %s', SHM_PLUGIN_NAME ), $e->getMessage() ) );
		}

		Shm_Backups::set_label( $snapshot['archive'], sprintf( __( 'Database before import, %s', SHM_PLUGIN_NAME ), date_i18n( 'j M Y H:i' ) ) );
		Shm_Directory::delete( shm_storage_path( $snapshot ) );

		unset( $params['snapshot'], $params['completed'] );
		$params['snapshot_file'] = $snapshot['archive'];

		return $params;
	}

	/**
	 * Dry-run the dump: a row bigger than max_allowed_packet is certain to fail and stops here. Anything else
	 * (a table probe the server mis-detects, no CREATE/DROP right for the throw-away probe table) is only logged,
	 * because it must not block a restore that would otherwise succeed.
	 *
	 * @param  array $params Request parameters
	 * @return void
	 */
	protected static function preflight( $params ) {
		global $wpdb;

		Shm_Status::info( __( 'Checking that your database server can restore this backup...', SHM_PLUGIN_NAME ) );

		$mysql = empty( $wpdb->use_mysqli ) ? new Shm_Database_Mysql( $wpdb ) : new Shm_Database_Mysqli( $wpdb );

		try {
			$mysql->preflight( shm_database_path( $params ) );
		} catch ( Exception $e ) {
			if ( $e->getCode() === 1153 ) {
				throw $e;
			}

			Shm_Log::error( array( 'preflight_warning' => $e->getMessage() ) );
		}
	}
}
