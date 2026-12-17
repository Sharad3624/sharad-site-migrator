<?php
/**
 * Copyright (C) 2014-2019 ServMask Inc.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 * ███████╗███████╗██████╗ ██╗   ██╗███╗   ███╗ █████╗ ███████╗██╗  ██╗
 * ██╔════╝██╔════╝██╔══██╗██║   ██║████╗ ████║██╔══██╗██╔════╝██║ ██╔╝
 * ███████╗█████╗  ██████╔╝██║   ██║██╔████╔██║███████║███████╗█████╔╝
 * ╚════██║██╔══╝  ██╔══██╗╚██╗ ██╔╝██║╚██╔╝██║██╔══██║╚════██║██╔═██╗
 * ███████║███████╗██║  ██║ ╚████╔╝ ██║ ╚═╝ ██║██║  ██║███████║██║  ██╗
 * ╚══════╝╚══════╝╚═╝  ╚═╝  ╚═══╝  ╚═╝     ╚═╝╚═╝  ╚═╝╚══════╝╚═╝  ╚═╝
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Kangaroos cannot jump here' );
}

class Shm_Compatibility {

	/**
	 * A destination older than the source is blocked: newer code is fatal there.
	 * A newer destination is allowed, with a warning for the confirm screen.
	 *
	 * @param  mixed       $source PHP version recorded in the backup
	 * @param  string      $target PHP version of this site
	 * @return string|null         Warning to show before the user confirms
	 * @throws Shm_Compatibility_Exception
	 */
	public static function check_php_version( $source, $target ) {
		if ( ! is_string( $source ) || ! preg_match( '/^[0-9]+\.[0-9]+(?:\.[0-9]+)?[a-zA-Z0-9.+~-]*$/D', $source ) ) {
			throw new Shm_Compatibility_Exception( __( 'The backup does not contain a valid PHP version. Create a fresh backup with PHP version metadata before importing.', SHM_PLUGIN_NAME ) );
		}

		$source_branch = implode( '.', array_slice( explode( '.', $source ), 0, 2 ) );
		$target_branch = implode( '.', array_slice( explode( '.', $target ), 0, 2 ) );

		if ( version_compare( $target_branch, $source_branch, '<' ) ) {
			throw new Shm_Compatibility_Exception( sprintf(
				__( 'Import stopped before overwriting your site. Backup PHP: %1$s. Destination PHP: %2$s. This site runs an older PHP than the backup came from. Switch it to PHP %3$s or newer, then retry.', SHM_PLUGIN_NAME ),
				esc_html( $source ),
				esc_html( $target ),
				esc_html( $source_branch )
			) );
		}

		if ( $source_branch !== $target_branch ) {
			return sprintf(
				__( 'PHP versions differ. Backup PHP: %1$s. Destination PHP: %2$s. Old plugins or themes can fail on a newer PHP, so update them first if you can.', SHM_PLUGIN_NAME ),
				esc_html( $source ),
				esc_html( $target )
			);
		}

		return null;
	}

	/**
	 * Run the PHP check from the first bytes of an archive, so a backup that cannot
	 * be imported here is refused before it is uploaded or unpacked. package.json is
	 * the first entry: a 4377 byte header (name, size, ...) followed by the content.
	 * Anything else is left to the confirm step.
	 *
	 * @param  string $file Archive, or at least its first chunk
	 * @return void
	 * @throws Shm_Compatibility_Exception
	 */
	public static function check_archive_head( $file ) {
		$head = (string) @file_get_contents( $file, false, null, 0, 4377 + 65536 );
		if ( strlen( $head ) < 4377 || rtrim( substr( $head, 0, 255 ), "\0" ) !== SHM_PACKAGE_NAME ) {
			return;
		}

		$size = (int) substr( $head, 255, 14 );
		if ( strlen( $head ) < 4377 + $size ) {
			return;
		}

		$package = json_decode( substr( $head, 4377, $size ), true );
		self::check_php_version( $package['PHP']['Version'] ?? null, PHP_VERSION );
	}

	/**
	 * Messages that block an import/export. There are no separately-versioned
	 * extensions in this plugin, so there is never anything to report.
	 *
	 * @param  array $params Request parameters
	 * @return array
	 */
	public static function get( $params ) {
		return array();
	}
}
