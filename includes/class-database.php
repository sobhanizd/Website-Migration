<?php

/**
 * Database dump and restore.
 *
 * @package SiternetWebsiteMigration
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Database migration requires direct SQL against validated table names.

class SITEWEMI_Database {

	const MARKER                   = '-- SITEWEMI_NEXT --';
	const QUERIES_PER_TRANSACTION = 1000;
	const BATCH_ROWS = 3000;
	const BATCH_SQL  = 2000;

	/**
	 * @return string[]
	 */
	public static function tables() {
		global $wpdb;

		$all    = $wpdb->get_col( 'SHOW TABLES' );
		$prefix = $wpdb->prefix;
		$out    = array();

		foreach ( (array) $all as $table ) {
			if ( ! self::valid_table_name( $table ) ) {
				continue;
			}
			// Leftover side tables from an interrupted import.
			if ( preg_match( '/sitewemi_(?:tmp|old)_options$/', $table ) ) {
				continue;
			}
			if ( 0 === strpos( $table, $prefix ) ) {
				$out[] = $table;
			}
		}

		return $out;
	}

	/**
	 * @param array $job
	 * @return array Updated job.
	 */
	public static function export_batch( $job ) {
		global $wpdb;

		SITEWEMI_Plugin::boost();

		$file   = $job['data']['sql_file'];
		$tables = isset( $job['data']['tables'] ) ? $job['data']['tables'] : self::tables();
		$index  = isset( $job['data']['table_index'] ) ? (int) $job['data']['table_index'] : 0;
		$offset = isset( $job['data']['row_offset'] ) ? (int) $job['data']['row_offset'] : 0;
		$prefix = $wpdb->prefix;

		/*
		 * Stream the dump to a private system-temp file (get_temp_dir), not uploads.
		 * The .sql only exists inside the final ZIP archive; the scratch file is deleted after packing.
		 */
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream SQL dump to private system temp in batches.

		if ( empty( $job['data']['tables'] ) ) {
			$job['data']['tables']      = $tables;
			$job['data']['table_count'] = count( $tables );

			$fh = fopen( $file, 'wb' );
			if ( ! $fh ) {
				$job['error'] = __( 'Could not write the database export.', 'siternet-website-migration' );
				return $job;
			}

			fwrite(
				$fh,
				"-- Siternet Website Migration SQL dump\n--\n-- Host: " . $wpdb->dbhost . "\n-- Database: " . $wpdb->dbname . "\n--\n"
			);
			fwrite( $fh, "SET NAMES utf8mb4;\n" );
			fwrite( $fh, "SET FOREIGN_KEY_CHECKS=0;\n" );
			fwrite( $fh, "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n" );
			fclose( $fh );
		}

		if ( $index >= count( $tables ) ) {
			$fh = fopen( $file, 'ab' );
			fwrite( $fh, "SET FOREIGN_KEY_CHECKS=1;\n" );
			fclose( $fh );

			$job['step']     = 'scan';
			$job['progress'] = 35;
			$job['message']  = __( 'Database exported. Scanning files…', 'siternet-website-migration' );
			$job['data']['table_index'] = $index;
			$job['data']['row_offset']  = 0;
			return $job;
		}

		$fh = fopen( $file, 'ab' );
		if ( ! $fh ) {
			$job['error'] = __( 'Could not write the database export.', 'siternet-website-migration' );
			return $job;
		}

		$start  = microtime( true );
		$limit  = SITEWEMI_Plugin::paced_batch( $job, self::BATCH_ROWS, 500, 5000 );
		$buffer = '';

		// Keep dumping tables in this request until the time budget is spent.
		while ( $index < count( $tables ) && ! SITEWEMI_Plugin::should_yield( $start, 'export' ) ) {
			$table = $tables[ $index ];
			$short = ( 0 === strpos( $table, $prefix ) ) ? substr( $table, strlen( $prefix ) ) : $table;
			$token = SITEWEMI_Job::PREFIX_TOKEN . $short;
			$where = self::export_where( $job, $short );

			if ( 0 === $offset ) {
				$create = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$ddl    = isset( $create[1] ) ? (string) $create[1] : '';
				$ddl    = self::replace_prefix_at( $ddl, $prefix, SITEWEMI_Job::PREFIX_TOKEN, 14 );
				$ddl    = self::strip_create_constraints( $ddl );
				$ddl    = self::replace_create_options( $ddl );

				$buffer .= "\nDROP TABLE IF EXISTS `{$token}`;\n";
				$buffer .= $ddl . ";\n\n";
			}

			$select = self::export_select( $table, $where, $offset, $limit );
			$rows   = $wpdb->get_results( $select, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( 1194 === self::raw_errno() ) {
				// Table is marked as crashed.
				self::raw_query( "REPAIR TABLE `{$table}`" );
				$rows = $wpdb->get_results( $select, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}

			if ( $rows ) {
				foreach ( $rows as $row ) {
					if ( 0 === $offset % self::QUERIES_PER_TRANSACTION ) {
						$buffer .= "START TRANSACTION;\n";
					}
					$row = self::prefix_row_keys( $short, $row, $prefix );
					$buffer .= self::build_insert( $token, $row ) . "\n";
					$offset++;
					if ( 0 === $offset % self::QUERIES_PER_TRANSACTION ) {
						$buffer .= "COMMIT;\n";
					}
				}
				if ( strlen( $buffer ) > 1048576 ) {
					fwrite( $fh, $buffer );
					$buffer = '';
				}
			}

			if ( ! $rows || count( $rows ) < $limit ) {
				if ( 0 !== $offset % self::QUERIES_PER_TRANSACTION ) {
					$buffer .= "COMMIT;\n";
				}
				$index++;
				$offset = 0;
				continue;
			}
		}

		if ( '' !== $buffer ) {
			fwrite( $fh, $buffer );
		}

		fclose( $fh );

		$total_tables = max( 1, count( $tables ) );
		$job['data']['table_index'] = $index;
		$job['data']['row_offset']  = $offset;

		if ( $index >= count( $tables ) ) {
			$fh = fopen( $file, 'ab' );
			if ( $fh ) {
				fwrite( $fh, "SET FOREIGN_KEY_CHECKS=1;\n" );
				fclose( $fh );
			}
			$job['step']     = 'scan';
			$job['progress'] = 35;
			$job['message']  = __( 'Database exported. Scanning files…', 'siternet-website-migration' );
			SITEWEMI_Plugin::adapt_pace( $job, $start, 'export' );
			return $job;
		}

		$job['step']     = 'db';
		$job['progress'] = 5 + (int) floor( ( $index / $total_tables ) * 30 );
		$job['message']  = sprintf(
			/* translators: 1: current table number, 2: total tables, 3: table name */
			__( 'Exporting database (%1$d/%2$d): %3$s', 'siternet-website-migration' ),
			min( $index + 1, $total_tables ),
			$total_tables,
			isset( $tables[ min( $index, $total_tables - 1 ) ] ) ? $tables[ min( $index, $total_tables - 1 ) ] : ''
		);

		SITEWEMI_Plugin::adapt_pace( $job, $start, 'export' );

		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $job;
	}

	/**
	 * Restore the SQL export in time-boxed batches.
	 *
	 * Each request runs its statements in one transaction and commits before the job is saved,
	 * so an interrupted request leaves nothing half-written. The options table is restored into
	 * a side table and swapped in with one RENAME, so every request can still load WordPress.
	 *
	 * @param array $job
	 * @return array
	 */
	public static function import_batch( $job ) {
		global $wpdb;

		SITEWEMI_Plugin::boost();

		$file = $job['data']['sql_file'];
		$pos  = isset( $job['data']['sql_pos'] ) ? (int) $job['data']['sql_pos'] : 0;
		$size = is_file( $file ) ? filesize( $file ) : 0;

		if ( ! is_readable( $file ) ) {
			$job['error'] = __( 'Database export not found in the backup.', 'siternet-website-migration' );
			return $job;
		}

		if ( $size <= 0 ) {
			$job['error'] = __( 'Database export is empty.', 'siternet-website-migration' );
			return $job;
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Resume large SQL imports from a byte offset.
		$fh = fopen( $file, 'rb' );
		if ( ! $fh ) {
			$job['error'] = __( 'Could not read the database export.', 'siternet-website-migration' );
			return $job;
		}

		if ( -1 === fseek( $fh, $pos ) ) {
			fclose( $fh );
			$job['error'] = __( 'Could not resume the database export.', 'siternet-website-migration' );
			return $job;
		}

		$start    = microtime( true );
		$buffer   = isset( $job['data']['sql_buffer'] ) ? (string) $job['data']['sql_buffer'] : '';
		$executed = 0;
		$max_sql  = SITEWEMI_Plugin::paced_batch( $job, self::BATCH_SQL, 500, 20000 );
		$wpdb->suppress_errors( true );
		if ( method_exists( $wpdb, 'hide_errors' ) ) {
			$wpdb->hide_errors();
		}

		$dest_urls = array( 'home' => '', 'siteurl' => '' );
		$pairs     = array();
		$raw       = array();
		if ( class_exists( 'SITEWEMI_Search_Replace', false ) ) {
			$dest_urls = SITEWEMI_Search_Replace::destination_urls_from_job( $job );
			$sets      = SITEWEMI_Search_Replace::sql_replacement_sets( $job );
			$pairs     = $sets['values'];
			$raw       = $sets['raw'];
		}

		self::prepare_import_session();
		$state = array(
			'in_txn' => false,
			'packet' => self::max_allowed_packet(),
			'pairs'  => $pairs,
			'raw'    => $raw,
		);

		while ( ! feof( $fh ) ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				break;
			}

			if ( self::MARKER === rtrim( $line, "\r\n" ) ) {
				$sql    = $buffer;
				$buffer = '';
			} else {
				$buffer .= $line;
				if ( ! preg_match( '/;\s*$/', $line ) ) {
					continue;
				}
				$sql    = $buffer;
				$buffer = '';
			}

			$ran = self::import_statement( $sql, $job, $state );
			$pos = (int) ftell( $fh );
			if ( '' === $ran ) {
				continue;
			}
			$executed++;

			// Never stop between DROP and CREATE of a table.
			if ( ! self::is_atomic_sql( $ran ) && ( $executed >= $max_sql || SITEWEMI_Plugin::should_yield( $start, 'import' ) ) ) {
				break;
			}
		}

		$eof = feof( $fh );
		$pos = (int) ftell( $fh );
		fclose( $fh );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( $eof && '' !== trim( $buffer ) ) {
			self::import_statement( $buffer, $job, $state );
			$buffer = '';
		}

		self::commit_import( $state );

		$job['data']['sql_pos']    = $pos;
		$job['data']['sql_buffer'] = $buffer;

		$done = ( $pos >= $size || $eof ) && '' === trim( $buffer );

		// The options table was the last table in the export.
		if ( $done && ! empty( $job['data']['options_tmp'] ) ) {
			self::swap_options_table( $job );
		}

		// After every batch: clear caches, keep this plugin active, and put this site's
		// home/siteurl back in case the batch wrote the exported values.
		SITEWEMI_Plugin::flush_runtime_cache();
		SITEWEMI_Plugin::keep_self_active();
		self::restore_site_urls( $dest_urls['home'], $dest_urls['siteurl'] );

		if ( $done ) {
			if ( ! empty( $job['data']['sql_file'] ) ) {
				SITEWEMI_Job::delete_file( $job['data']['sql_file'] );
				SITEWEMI_Job::rrmdir( SITEWEMI_Job::private_temp_dir( isset( $job['id'] ) ? $job['id'] : '' ) );
				$job['data']['sql_file'] = '';
			}

			$job['step']     = 'finish';
			$job['progress'] = 90;
			$job['message']  = __( 'Database restored. Activating plugins and theme…', 'siternet-website-migration' );
			SITEWEMI_Plugin::adapt_pace( $job, $start, 'import' );
			return $job;
		}

		$pct             = (int) floor( ( $pos / $size ) * 100 );
		$job['step']     = 'db';
		$job['progress'] = 52 + (int) floor( ( $pos / $size ) * 38 );
		$job['message']  = sprintf(
			/* translators: %d: percent of SQL file restored */
			__( 'Restoring database… %d%%', 'siternet-website-migration' ),
			min( 99, max( 0, $pct ) )
		);

		SITEWEMI_Plugin::adapt_pace( $job, $start, 'import' );
		return $job;
	}

	/**
	 * Run one statement from the export.
	 *
	 * @param string $sql
	 * @param array  $job   Job (options_tmp and sql_skipped may change).
	 * @param array  $state in_txn, packet, pairs, raw.
	 * @return string The SQL that ran, or '' when the statement was skipped.
	 */
	private static function import_statement( $sql, &$job, &$state ) {
		global $wpdb;

		$sql = trim( (string) $sql );
		if ( 0 === strpos( $sql, '--' ) ) {
			// Comment lines are glued to the statement that follows them.
			$sql = trim( (string) preg_replace( '/^(?:--[^\n]*(?:\n|$)\s*)+/', '', $sql ) );
		}
		if ( '' === $sql ) {
			return '';
		}

		// Each request runs its own transaction, so the export's transaction lines are skipped.
		if ( preg_match( '/^(?:START\s+TRANSACTION|BEGIN|COMMIT|ROLLBACK)\s*;?$/i', $sql ) ) {
			return '';
		}

		$sql = str_replace( SITEWEMI_Job::PREFIX_TOKEN, $wpdb->prefix, $sql );
		$sql = self::adapt_sql( $sql );

		// Exports before 1.2.14 wrote every % as a {64 hex} placeholder. The placeholder was added
		// after serialize(), so turning it back restores the original bytes and string lengths.
		if ( false !== strpos( $sql, '{' ) ) {
			$fixed = preg_replace( '/\{[0-9a-f]{64}\}/', '%', $sql );
			if ( is_string( $fixed ) ) {
				$sql = $fixed;
			}
		}

		if ( preg_match( '/^DROP TABLE(?: IF EXISTS)?\s+`([^`]+)`/i', $sql, $drop ) ) {
			if ( $drop[1] === $wpdb->options ) {
				self::commit_import( $state );
				$job['data']['options_tmp'] = self::options_side_table();
			} elseif ( ! empty( $job['data']['options_tmp'] ) ) {
				// The options rows are complete. Swap them in before the next table.
				self::commit_import( $state );
				self::swap_options_table( $job );
			}
		}

		if ( ! empty( $job['data']['options_tmp'] ) ) {
			$sql = self::redirect_options_sql( $sql, $wpdb->options, $job['data']['options_tmp'] );
		}

		if ( strlen( $sql ) > (int) $state['packet'] ) {
			$job['data']['sql_skipped'] = ( isset( $job['data']['sql_skipped'] ) ? (int) $job['data']['sql_skipped'] : 0 ) + 1;
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only notice for oversized rows.
				error_log( sprintf( 'Siternet Website Migration: skipped a %d byte SQL statement (max_allowed_packet %d).', strlen( $sql ), (int) $state['packet'] ) );
			}
			return '';
		}

		if ( $state['pairs'] || $state['raw'] ) {
			$sql = SITEWEMI_Search_Replace::replace_sql_query( $sql, $state['pairs'], $state['raw'] );
		}

		if ( preg_match( '/^(?:DROP|CREATE|ALTER|RENAME|TRUNCATE|LOCK|UNLOCK)\s/i', $sql ) ) {
			// DDL commits on its own. Close the open transaction first.
			self::commit_import( $state );
		} elseif ( ! $state['in_txn'] && preg_match( '/^(?:INSERT|REPLACE|UPDATE|DELETE)\s/i', $sql ) ) {
			self::raw_query( 'START TRANSACTION' );
			$state['in_txn'] = true;
		}

		self::run_sql( $sql );

		return $sql;
	}

	/**
	 * @param array $state
	 */
	private static function commit_import( &$state ) {
		if ( ! empty( $state['in_txn'] ) ) {
			self::raw_query( 'COMMIT' );
			$state['in_txn'] = false;
		}
	}

	/**
	 * Side table that receives the imported options rows.
	 *
	 * @return string
	 */
	private static function options_side_table() {
		global $wpdb;
		return $wpdb->prefix . 'sitewemi_tmp_options';
	}

	/**
	 * Point a statement for the live options table at the side table.
	 *
	 * @param string $sql
	 * @param string $live
	 * @param string $side
	 * @return string
	 */
	private static function redirect_options_sql( $sql, $live, $side ) {
		if ( ! self::valid_table_name( $side ) || false === strpos( substr( $sql, 0, 200 ), '`' . $live . '`' ) ) {
			return $sql;
		}

		$out = preg_replace(
			'/^((?:DROP TABLE(?: IF EXISTS)?|CREATE TABLE(?: IF NOT EXISTS)?|INSERT(?: IGNORE)? INTO|REPLACE INTO|ALTER TABLE|LOCK TABLES)\s+)`' . preg_quote( $live, '/' ) . '`/i',
			'${1}`' . $side . '`',
			$sql,
			1
		);

		return is_string( $out ) ? $out : $sql;
	}

	/**
	 * Replace the live options table with the imported one in a single RENAME.
	 *
	 * Options the export leaves out (theme, plugins, this plugin's own state) keep this
	 * site's values until the finish step, and home/siteurl are set to this site.
	 *
	 * @param array $job
	 */
	private static function swap_options_table( &$job ) {
		global $wpdb;

		$side = isset( $job['data']['options_tmp'] ) ? (string) $job['data']['options_tmp'] : '';
		unset( $job['data']['options_tmp'] );

		$live = $wpdb->options;
		$old  = $wpdb->prefix . 'sitewemi_old_options';
		if ( '' === $side || ! self::valid_table_name( $side ) || ! self::table_exists( $side ) ) {
			return;
		}

		$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$side}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $rows < 1 ) {
			// Nothing was restored (the CREATE failed or the export had no rows): keep this site's options.
			self::raw_query( "DROP TABLE IF EXISTS `{$side}`" );
			return;
		}

		$live_exists = self::table_exists( $live );
		if ( $live_exists ) {
			// This plugin's own options stay with this site.
			$keep = "option_name LIKE 'sitewemi\\_%' OR option_name LIKE '\\_transient\\_sitewemi\\_%' OR option_name LIKE '\\_transient\\_timeout\\_sitewemi\\_%'";
			self::raw_query( "DELETE FROM `{$side}` WHERE {$keep}" );
			self::raw_query( "INSERT INTO `{$side}` (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM `{$live}` WHERE {$keep}" );
		}

		// Until the finish step only this plugin is active, and the exported theme is set.
		// Other plugins would otherwise run against tables that are still being restored.
		$pinned = array( 'active_plugins' => maybe_serialize( array( SITEWEMI_PLUGIN_BASENAME ) ) );
		$manifest = isset( $job['data']['manifest'] ) && is_array( $job['data']['manifest'] ) ? $job['data']['manifest'] : array();
		foreach ( array( 'template', 'stylesheet' ) as $name ) {
			if ( ! empty( $manifest[ $name ] ) && is_string( $manifest[ $name ] ) ) {
				$pinned[ $name ] = $manifest[ $name ];
			}
		}

		$urls = class_exists( 'SITEWEMI_Search_Replace', false )
			? SITEWEMI_Search_Replace::destination_urls_from_job( $job )
			: array( 'home' => '', 'siteurl' => '' );
		$home = untrailingslashit( isset( $urls['home'] ) ? (string) $urls['home'] : '' );
		$site = untrailingslashit( ! empty( $urls['siteurl'] ) ? (string) $urls['siteurl'] : $home );
		if ( '' === $home || ! preg_match( '#^https?://#i', $home ) ) {
			$home = untrailingslashit( (string) home_url() );
			$site = untrailingslashit( (string) site_url() );
		}
		foreach ( array_merge( array( 'siteurl' => $site, 'home' => $home ), $pinned ) as $name => $value ) {
			if ( '' === $value ) {
				continue;
			}
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM `{$side}` WHERE option_name = %s LIMIT 1", $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $exists ) {
				$wpdb->update( $side, array( 'option_value' => $value ), array( 'option_name' => $name ) );
			} else {
				$wpdb->insert(
					$side,
					array(
						'option_name'  => $name,
						'option_value' => $value,
						'autoload'     => 'yes',
					)
				);
			}
		}

		self::raw_query( "DROP TABLE IF EXISTS `{$old}`" );
		if ( $live_exists ) {
			self::raw_query( "RENAME TABLE `{$live}` TO `{$old}`, `{$side}` TO `{$live}`" );
		} else {
			self::raw_query( "RENAME TABLE `{$side}` TO `{$live}`" );
		}

		if ( self::table_exists( $side ) ) {
			// RENAME was refused. Copy the rows in one transaction instead.
			self::raw_query( 'START TRANSACTION' );
			self::raw_query( "DELETE FROM `{$live}`" );
			$copied = self::raw_query( "INSERT INTO `{$live}` SELECT * FROM `{$side}`" );
			self::raw_query( false === $copied ? 'ROLLBACK' : 'COMMIT' );
			self::raw_query( "DROP TABLE IF EXISTS `{$side}`" );
		}
		if ( self::table_exists( $live ) ) {
			self::raw_query( "DROP TABLE IF EXISTS `{$old}`" );
		}

		SITEWEMI_Plugin::flush_runtime_cache();
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'is_blog_installed' );
		}
	}

	/**
	 * @param string $table
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	private static function prepare_import_session() {
		self::raw_query( "SET SESSION sql_mode = ''" );
		self::raw_query( 'SET NAMES utf8mb4' );
		self::raw_query( 'SET FOREIGN_KEY_CHECKS=0' );
		self::raw_query( 'SET UNIQUE_CHECKS=0' );
		self::raw_query( 'SET SESSION wait_timeout=28800' );
		self::raw_query( 'SET SESSION max_allowed_packet=268435456' );
	}

	/**
	 * @return int
	 */
	private static function max_allowed_packet() {
		$row = self::raw_row( "SHOW VARIABLES LIKE 'max_allowed_packet'" );
		if ( ! empty( $row['Value'] ) ) {
			return (int) $row['Value'];
		}

		return 1048576;
	}

	/**
	 * @param string $sql
	 * @return string
	 */
	private static function adapt_sql( $sql ) {
		global $wpdb;

		$is_create = ( 0 === stripos( $sql, 'CREATE TABLE' ) );

		// MySQL 8 collations do not exist on MariaDB or MySQL 5.7.
		if ( $is_create && false !== stripos( $sql, 'utf8mb4_0900_' ) ) {
			static $has_0900 = null;
			if ( null === $has_0900 ) {
				$has_0900 = (bool) self::raw_row( "SHOW COLLATION LIKE 'utf8mb4_0900_ai_ci'" );
			}
			if ( ! $has_0900 ) {
				$sql = (string) preg_replace( '/utf8mb4_0900_[a-z_]+/i', 'utf8mb4_unicode_520_ci', $sql );
			}
		}

		if ( method_exists( $wpdb, 'has_cap' ) ) {
			if ( ! $wpdb->has_cap( 'utf8mb4_520' ) ) {
				if ( ! $wpdb->has_cap( 'utf8mb4' ) ) {
					$sql = str_replace( array( 'utf8mb4_unicode_520_ci', 'utf8mb4' ), array( 'utf8_unicode_ci', 'utf8' ), $sql );
				} else {
					$sql = str_replace( 'utf8mb4_unicode_520_ci', 'utf8mb4_unicode_ci', $sql );
				}
			}
		}

		// Engine and row-format options only appear in CREATE TABLE. Leave row data untouched.
		return $is_create ? self::replace_create_options( $sql ) : $sql;
	}

	/**
	 * Replace a prefix only when it sits at $position.
	 *
	 * @param string $input
	 * @param string $old
	 * @param string $new
	 * @param int    $position
	 * @return string
	 */
	private static function replace_prefix_at( $input, $old, $new, $position ) {
		if ( '' === $old || '' === $input ) {
			return $input;
		}
		$current = stripos( $input, $old );
		if ( $current === $position ) {
			return substr_replace( $input, $new, $current, strlen( $old ) );
		}
		return $input;
	}

	/**
	 * @param string $value
	 * @param string $old
	 * @param string $new
	 * @return string
	 */
	private static function replace_prefix_at_start( $value, $old, $new ) {
		return self::replace_prefix_at( (string) $value, $old, $new, 0 );
	}

	/**
	 * Tokenise option_name and meta_key values that start with the table prefix.
	 *
	 * @param string $short
	 * @param array  $row
	 * @param string $prefix
	 * @return array
	 */
	private static function prefix_row_keys( $short, $row, $prefix ) {
		$token = SITEWEMI_Job::PREFIX_TOKEN;
		if ( 'options' === $short && isset( $row['option_name'] ) && is_string( $row['option_name'] ) ) {
			if ( '' === $prefix && 'user_roles' === $row['option_name'] ) {
				$row['option_name'] = $token . 'user_roles';
			} else {
				$row['option_name'] = self::replace_prefix_at_start( $row['option_name'], $prefix, $token );
			}
		}
		if ( 'usermeta' === $short && isset( $row['meta_key'] ) && is_string( $row['meta_key'] ) ) {
			$bare = array( 'capabilities', 'user_level', 'dashboard_quick_press_last_post_id', 'user-settings', 'user-settings-time' );
			if ( '' === $prefix && in_array( $row['meta_key'], $bare, true ) ) {
				$row['meta_key'] = $token . $row['meta_key'];
			} else {
				$row['meta_key'] = self::replace_prefix_at_start( $row['meta_key'], $prefix, $token );
			}
		}
		return $row;
	}

	/**
	 * @param string $sql
	 * @return string
	 */
	private static function strip_create_constraints( $sql ) {
		return (string) preg_replace(
			array(
				'/\s+CONSTRAINT(.+)REFERENCES(.+),/i',
				'/,\s+CONSTRAINT(.+)REFERENCES(.+)/i',
			),
			'',
			$sql
		);
	}

	/**
	 * @param string $sql
	 * @return string
	 */
	private static function replace_create_options( $sql ) {
		$search  = array(
			'TYPE=InnoDB',
			'TYPE=MyISAM',
			'ENGINE=Aria',
			'TRANSACTIONAL=0',
			'TRANSACTIONAL=1',
			'PAGE_CHECKSUM=0',
			'PAGE_CHECKSUM=1',
			'TABLE_CHECKSUM=0',
			'TABLE_CHECKSUM=1',
			'ROW_FORMAT=PAGE',
			'ROW_FORMAT=FIXED',
			'ROW_FORMAT=DYNAMIC',
		);
		$replace = array(
			'ENGINE=InnoDB',
			'ENGINE=MyISAM',
			'ENGINE=MyISAM',
			'',
			'',
			'',
			'',
			'',
			'',
			'',
			'',
			'',
		);

		return str_ireplace( $search, $replace, $sql );
	}

	/**
	 * Statements after which the import must not pause.
	 * Options rows go to a side table, so they no longer need to finish in one request.
	 *
	 * @param string $sql
	 * @return bool
	 */
	private static function is_atomic_sql( $sql ) {
		return 0 === stripos( $sql, 'DROP TABLE' ) || 0 === stripos( $sql, 'CREATE TABLE' ) || 0 === stripos( $sql, 'SET ' );
	}

	/**
	 * @param string $sql
	 */
	private static function run_sql( $sql ) {
		self::raw_query( $sql );
		$errno = self::raw_errno();

		if ( 1030 === $errno ) {
			$sql = str_ireplace( array( 'ENGINE=MyISAM', 'ENGINE=Aria' ), 'ENGINE=InnoDB', $sql );
			self::raw_query( $sql );
			$errno = self::raw_errno();
		}

		// A table this server rejects loses all of its rows. MariaDB exports long unique keys
		// as "USING HASH", which MySQL cannot build on MyISAM ("key too long"): drop the hint
		// and use InnoDB, which allows longer keys.
		if ( 0 !== $errno && 0 === stripos( $sql, 'CREATE TABLE' ) ) {
			$retry = (string) preg_replace( '/\s+USING\s+HASH\b/i', '', $sql );
			$retry = str_ireplace( array( 'ENGINE=MyISAM', 'ENGINE=Aria' ), 'ENGINE=InnoDB', $retry );
			if ( $retry !== $sql ) {
				self::raw_query( $retry );
			}
		}
	}

	/**
	 * @param string $sql
	 * @return mixed
	 */
	private static function raw_query( $sql ) {
		global $wpdb;

		$previous = $wpdb->suppress_errors( true );
		$result   = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Migration SQL is rebuilt from a trusted dump with validated identifiers.
		$wpdb->suppress_errors( $previous );

		return $result;
	}

	/**
	 * @return int
	 */
	private static function raw_errno() {
		global $wpdb;

		// wpdb keeps no error number of its own; read it from the connection.
		$dbh = $wpdb->dbh;
		if ( $dbh instanceof mysqli ) {
			return (int) mysqli_errno( $dbh );
		}
		return 0;
	}

	/**
	 * @param string $sql
	 * @return array
	 */
	private static function raw_row( $sql ) {
		global $wpdb;

		$previous = $wpdb->suppress_errors( true );
		$row      = $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Migration schema probes use validated table names.
		$wpdb->suppress_errors( $previous );

		return is_array( $row ) ? $row : array();
	}

	/**
	 * @param array $job
	 */
	public static function migrate_prefix_keys( $job ) {
		global $wpdb;

		$old_prefix = isset( $job['data']['old_prefix'] ) ? (string) $job['data']['old_prefix'] : '';
		$new_prefix = (string) $wpdb->prefix;

		if ( '' === $old_prefix || '' === $new_prefix || $old_prefix === $new_prefix ) {
			return;
		}

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->options ) ) );
		if ( ! $found ) {
			return;
		}

		$option_pairs = array(
			$old_prefix . 'user_roles' => $new_prefix . 'user_roles',
		);

		foreach ( $option_pairs as $old_name => $new_name ) {
			$value = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
					$old_name
				)
			);
			if ( null === $value ) {
				continue;
			}

			$exists = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_id FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
					$new_name
				)
			);

			if ( $exists ) {
				$wpdb->update(
					$wpdb->options,
					array( 'option_value' => $value ),
					array( 'option_name' => $new_name )
				);
			} else {
				$wpdb->insert(
					$wpdb->options,
					array(
						'option_name'  => $new_name,
						'option_value' => $value,
						'autoload'     => 'yes',
					)
				);
			}
		}

		$meta_pairs = array(
			$old_prefix . 'capabilities'          => $new_prefix . 'capabilities',
			$old_prefix . 'user_level'            => $new_prefix . 'user_level',
			$old_prefix . 'dashboard_quick_press_last_post_id' => $new_prefix . 'dashboard_quick_press_last_post_id',
			$old_prefix . 'user-settings'         => $new_prefix . 'user-settings',
			$old_prefix . 'user-settings-time'    => $new_prefix . 'user-settings-time',
		);

		foreach ( $meta_pairs as $old_key => $new_key ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s",
					$old_key
				),
				ARRAY_A
			);

			foreach ( (array) $rows as $row ) {
				$user_id = isset( $row['user_id'] ) ? (int) $row['user_id'] : 0;
				if ( $user_id < 1 ) {
					continue;
				}

				$meta_value = isset( $row['meta_value'] ) ? $row['meta_value'] : '';
				$exists     = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT umeta_id FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s LIMIT 1",
						$user_id,
						$new_key
					)
				);

				if ( $exists ) {
					$wpdb->update(
						$wpdb->usermeta,
						array( 'meta_value' => $meta_value ),
						array(
							'user_id'  => $user_id,
							'meta_key' => $new_key,
						)
					);
				} else {
					$wpdb->insert(
						$wpdb->usermeta,
						array(
							'user_id'    => $user_id,
							'meta_key'   => $new_key,
							'meta_value' => $meta_value,
						)
					);
				}
			}
		}

		SITEWEMI_Plugin::flush_runtime_cache();
	}

	/**
	 * Activate the exported site's plugins and theme.
	 *
	 * Plugins are added to the active list when their files exist here. Theme options are
	 * set directly; switch_theme() is not called because it rearranges the restored widgets.
	 *
	 * @param array $manifest
	 */
	public static function apply_manifest_plugins_theme( $manifest ) {
		if ( ! is_array( $manifest ) ) {
			return;
		}

		if ( ! function_exists( 'validate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$active = get_option( 'active_plugins', array() );
		if ( ! is_array( $active ) ) {
			$active = array();
		}
		$wanted = ! empty( $manifest['plugins'] ) && is_array( $manifest['plugins'] ) ? $manifest['plugins'] : array();
		if ( defined( 'SITEWEMI_PLUGIN_BASENAME' ) ) {
			$wanted[] = SITEWEMI_PLUGIN_BASENAME;
		}
		foreach ( $wanted as $plugin ) {
			if ( is_string( $plugin ) && '' !== $plugin && ! in_array( $plugin, $active, true ) && ! is_wp_error( validate_plugin( $plugin ) ) ) {
				$active[] = $plugin;
			}
		}
		$active = array_values( $active );
		sort( $active );
		update_option( 'active_plugins', $active );

		if ( ! empty( $manifest['template'] ) && is_string( $manifest['template'] ) ) {
			update_option( 'template', $manifest['template'] );
		}
		if ( ! empty( $manifest['stylesheet'] ) && is_string( $manifest['stylesheet'] ) ) {
			update_option( 'stylesheet', $manifest['stylesheet'] );
		}

		SITEWEMI_Plugin::flush_runtime_cache();
	}

	/**
	 * Delete cached values the exported site built for its own URLs (menus, domain lists,
	 * rendered HTML). WordPress and plugins rebuild transients when they need them.
	 */
	public static function delete_transients() {
		global $wpdb;
		self::raw_query( "DELETE FROM `{$wpdb->options}` WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" );
		SITEWEMI_Plugin::flush_runtime_cache();
	}

	/**
	 * Put this site's home/siteurl back after a restore batch.
	 *
	 * @param string $home
	 * @param string $siteurl
	 */
	public static function restore_site_urls( $home, $siteurl ) {
		$home    = untrailingslashit( (string) $home );
		$siteurl = untrailingslashit( '' !== (string) $siteurl ? (string) $siteurl : $home );
		if ( '' === $home || ! preg_match( '#^https?://#i', $home ) ) {
			return;
		}
		update_option( 'siteurl', $siteurl );
		update_option( 'home', $home );
	}

	/**
	 * One page of rows in a stable order: by primary key when the table has one.
	 * Without ORDER BY, LIMIT/OFFSET pages can skip or repeat rows.
	 *
	 * @param string $table
	 * @param string $where
	 * @param int    $offset
	 * @param int    $limit
	 * @return string
	 */
	private static function export_select( $table, $where, $offset, $limit ) {
		global $wpdb;

		$cond   = $where ? $where : '1';
		$offset = max( 0, (int) $offset );
		$limit  = max( 1, (int) $limit );

		$keys = array();
		foreach ( (array) $wpdb->get_results( "SHOW KEYS FROM `{$table}` WHERE `Key_name` = 'PRIMARY'", ARRAY_A ) as $key ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! empty( $key['Column_name'] ) && self::valid_table_name( $key['Column_name'] ) ) {
				$keys[] = '`' . $key['Column_name'] . '`';
			}
		}

		if ( ! $keys ) {
			return "SELECT * FROM `{$table}` WHERE {$cond} ORDER BY 1 LIMIT {$offset}, {$limit}";
		}

		$cols = implode( ', ', $keys );
		return "SELECT t1.* FROM `{$table}` AS t1 JOIN (SELECT {$cols} FROM `{$table}` WHERE {$cond} ORDER BY {$cols} LIMIT {$offset}, {$limit}) AS t2 USING ({$cols})";
	}

	/**
	 * @param string $table Tokenised table name.
	 * @param array  $row
	 * @return string
	 */
	private static function build_insert( $table, $row ) {
		global $wpdb;

		$vals = array();

		foreach ( $row as $value ) {
			if ( is_null( $value ) ) {
				$vals[] = 'NULL';
			} else {
				// _real_escape() swaps every % for a random placeholder meant for prepare(); put the % back.
				$vals[] = "'" . $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $value ) ) . "'";
			}
		}

		return 'INSERT INTO `' . $table . '` VALUES (' . implode( ',', $vals ) . ');';
	}

	/**
	 * @param array  $job
	 * @param string $short Table name without prefix.
	 * @return string
	 */
	private static function export_where( $job, $short ) {
		if ( 'posts' === $short && ! empty( $job['data']['exclude_revisions'] ) ) {
			return "`post_type` != 'revision'";
		}
		if ( 'comments' === $short && ! empty( $job['data']['exclude_spam'] ) ) {
			return "`comment_approved` != 'spam'";
		}
		if ( 'commentmeta' === $short && ! empty( $job['data']['exclude_spam'] ) ) {
			global $wpdb;
			return '`comment_ID` IN ( SELECT `comment_ID` FROM `' . $wpdb->comments . "` WHERE `comment_approved` != 'spam' )";
		}
		// Theme/plugins stay off the SQL export and are applied from the manifest at the end.
		// home/siteurl travel in the export and are rewritten to this site while the SQL runs.
		if ( 'options' === $short ) {
			$exclude = array(
				'active_plugins',
				'template',
				'stylesheet',
				'sitewemi_status',
				'sitewemi_needs_url_repair',
				'sitewemi_needs_flush',
				'sitewemi_ask_review',
				'sitewemi_review_dismissed',
				'sitewemi_import_target',
				'sitewemi_pinned_destination',
				'sitewemi_destination_urls',
				'sitewemi_import_old_hosts',
				'sitewemi_content_swept',
			);
			$quoted = array();
			foreach ( $exclude as $name ) {
				$quoted[] = "'" . esc_sql( $name ) . "'";
			}
			return '`option_name` NOT IN (' . implode( ',', $quoted ) . ')';
		}
		return '';
	}

	/**
	 * @param string $name
	 * @return bool
	 */
	public static function valid_table_name( $name ) {
		return (bool) preg_match( '/^[A-Za-z0-9_]+$/', $name );
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
