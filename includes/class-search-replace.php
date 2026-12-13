<?php

/**
 * Serialized-safe URL rewrite.
 *
 * @package SiternetWebsiteMigration
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- URL replacement scans validated tables during migration.

class SITEWEMI_Search_Replace {

	const BATCH_ROWS = 400;
	const MAX_FILE   = 33554432; // 32MB

	const PERCENT_PLACEHOLDERS = array(
		'{ea9e4e996b81efc47f5df6aebbdddc980ef102716d8382a2b216734cdf456bab}',
		'{10f907b876ed6a8b969b10354a29a5a1c2420b14d762eef57f580a4aa6f41b32}',
	);

	/**
	 * Prefer tables that commonly hold absolute URLs (faster post-SQL cleanup).
	 *
	 * @return string[]
	 */
	public static function priority_tables_for_replace() {
		global $wpdb;

		$preferred = array();
		$candidates = array(
			$wpdb->options,
			$wpdb->posts,
			$wpdb->postmeta,
			$wpdb->usermeta,
			$wpdb->comments,
			$wpdb->commentmeta,
			$wpdb->terms,
			$wpdb->termmeta,
		);
		if ( ! empty( $wpdb->term_taxonomy ) ) {
			$candidates[] = $wpdb->term_taxonomy;
		}

		$all = SITEWEMI_Database::tables();
		foreach ( $candidates as $table ) {
			if ( $table && in_array( $table, $all, true ) ) {
				$preferred[] = $table;
			}
		}

		// Then any remaining prefixed tables (Elementor / builders / etc.).
		foreach ( $all as $table ) {
			if ( ! in_array( $table, $preferred, true ) ) {
				$preferred[] = $table;
			}
		}

		return $preferred;
	}

	/**
	 * @param array $job
	 * @return array
	 */
	public static function batch( $job ) {
		global $wpdb;

		SITEWEMI_Plugin::boost();

		$tables = isset( $job['data']['replace_tables'] ) ? $job['data']['replace_tables'] : self::priority_tables_for_replace();
		$index  = isset( $job['data']['replace_table_index'] ) ? (int) $job['data']['replace_table_index'] : 0;
		$offset = isset( $job['data']['replace_row_offset'] ) ? (int) $job['data']['replace_row_offset'] : 0;

		if ( 0 === $index && 0 === $offset && empty( $job['data']['replace_enriched'] ) ) {
			self::enrich_source_urls_from_database( $job );
			$job['data']['replace_enriched'] = 1;
		}

		// One-shot rewrite of page HTML, excerpts, and GUIDs to the destination URL.
		if ( empty( $job['data']['plain_posts_rewritten'] ) ) {
			self::rewrite_plain_post_urls( $job );
			self::rewrite_builder_content( $job );
			$job['data']['plain_posts_rewritten'] = 1;
			self::force_site_options_from_job( $job );
		}

		$pairs = self::pairs_from_job( $job );
		if ( empty( $pairs ) ) {
			self::force_site_options_from_job( $job );
			$job['step']     = 'finish';
			$job['progress'] = 95;
			$job['message']  = __( 'Cleaning up…', 'siternet-website-migration' );
			return $job;
		}

		// SQL dump is imported as-is — this step does the full serialized-safe URL rewrite.
		$job['data']['replace_tables'] = $tables;

		if ( $index >= count( $tables ) ) {
			self::force_site_options_from_job( $job );
			$job['data']['needs_url_sweep'] = 1;
			$job['step']     = 'finish';
			$job['progress'] = 95;
			$job['message']  = __( 'Cleaning up…', 'siternet-website-migration' );
			return $job;
		}

		$table = $tables[ $index ];
		if ( ! SITEWEMI_Database::valid_table_name( $table ) ) {
			$job['data']['replace_table_index'] = $index + 1;
			$job['data']['replace_row_offset']  = 0;
			return $job;
		}

		$pks  = self::primary_keys( $table );
		$cols = self::text_columns( $table );

		if ( empty( $pks ) || empty( $cols ) ) {
			$job['data']['replace_table_index'] = $index + 1;
			$job['data']['replace_row_offset']  = 0;
			return $job;
		}

		$select = array_unique( array_merge( $pks, $cols ) );
		$col_sql = '`' . implode( '`,`', $select ) . '`';
		$start   = microtime( true );
		$limit   = SITEWEMI_Plugin::paced_batch( $job, self::BATCH_ROWS, 40, 400 );

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT {$col_sql} FROM `{$table}` LIMIT %d OFFSET %d", $limit, $offset ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);

			if ( $rows ) {
				foreach ( $rows as $row ) {
					if ( ! empty( $wpdb->options ) && $table === $wpdb->options && isset( $row['option_name'] ) && self::is_protected_permalink_option( $row['option_name'] ) ) {
						continue;
					}
					if ( ! empty( $wpdb->postmeta ) && $table === $wpdb->postmeta && isset( $row['meta_key'] ) && self::is_builder_meta_key( $row['meta_key'] ) ) {
						continue;
					}
					$update = array();
					foreach ( $cols as $col ) {
						if ( ! isset( $row[ $col ] ) || ! is_string( $row[ $col ] ) || '' === $row[ $col ] ) {
							continue;
						}
					$replaced = self::replace_serialized_values( array_keys( $pairs ), array_values( $pairs ), $row[ $col ] );
						if ( $replaced !== $row[ $col ] ) {
							$update[ $col ] = $replaced;
						}
					}
					if ( $update ) {
						$where = array();
						foreach ( $pks as $pk ) {
							$where[ $pk ] = $row[ $pk ];
						}
						$wpdb->update( $table, $update, $where );
					}
				}
				$offset += count( $rows );
			}

			if ( ! $rows || count( $rows ) < $limit ) {
				$index++;
				$offset = 0;
				break;
			}
		} while ( ! SITEWEMI_Plugin::should_yield( $start, 'import' ) );

		$total = max( 1, count( $tables ) );
		$job['data']['replace_table_index'] = $index;
		$job['data']['replace_row_offset']  = $offset;
		$job['step']                        = 'replace';
		$job['progress']                    = 78 + (int) floor( ( $index / $total ) * 16 );
		$job['message']                     = sprintf(
			/* translators: 1: current table number, 2: total tables */
			__( 'Updating URLs to the new domain (%1$d/%2$d)…', 'siternet-website-migration' ),
			min( $index + 1, $total ),
			$total
		);

		SITEWEMI_Plugin::adapt_pace( $job, $start, 'import' );
		return $job;
	}

	/**
	 * Destination home and siteurl, preserving path offset from the source site.
	 *
	 * @param array $job
	 * @return array{home:string,siteurl:string}
	 */
	public static function destination_urls_from_job( $job ) {
		// Prefer destination URLs captured before the DB was overwritten.
		if ( ! empty( $job['data']['dest_home'] ) && preg_match( '#^https?://#i', (string) $job['data']['dest_home'] ) ) {
			$new_home = untrailingslashit( (string) $job['data']['dest_home'] );
			$new_siteurl = ! empty( $job['data']['dest_siteurl'] )
				? untrailingslashit( (string) $job['data']['dest_siteurl'] )
				: $new_home;

			return array(
				'home'    => $new_home,
				'siteurl' => $new_siteurl,
			);
		}

		$new_home = '';
		if ( ! empty( $job['data']['new_url'] ) ) {
			$new_home = untrailingslashit( (string) $job['data']['new_url'] );
		}
		if ( ! $new_home ) {
			if ( class_exists( 'SITEWEMI_URL_Repair', false ) ) {
				$new_home = SITEWEMI_URL_Repair::destination_from_request();
			}
			if ( ! $new_home ) {
				$new_home = untrailingslashit( home_url() );
			}
		}

		$old_home    = ! empty( $job['data']['old_home'] ) ? untrailingslashit( $job['data']['old_home'] ) : '';
		$old_siteurl = ! empty( $job['data']['old_siteurl'] ) ? untrailingslashit( $job['data']['old_siteurl'] ) : '';
		$old_url     = ! empty( $job['data']['old_url'] ) ? untrailingslashit( $job['data']['old_url'] ) : '';

		if ( ! $old_home && $old_url ) {
			$old_home = $old_url;
		}
		if ( ! $old_siteurl && $old_url ) {
			$old_siteurl = $old_url;
		}

		$new_siteurl = $new_home;
		if ( $old_home && $old_siteurl && $old_home !== $old_siteurl ) {
			if ( 0 === strpos( $old_siteurl, $old_home ) ) {
				$new_siteurl = untrailingslashit( $new_home . substr( $old_siteurl, strlen( $old_home ) ) );
			} else {
				$old_home_path    = (string) wp_parse_url( $old_home, PHP_URL_PATH );
				$old_siteurl_path = (string) wp_parse_url( $old_siteurl, PHP_URL_PATH );
				if ( $old_home_path && $old_siteurl_path && 0 === strpos( $old_siteurl_path, $old_home_path ) ) {
					$suffix = substr( $old_siteurl_path, strlen( $old_home_path ) );
					if ( '' !== $suffix ) {
						$new_siteurl = untrailingslashit( $new_home . $suffix );
					}
				}
			}
		}

		return array(
			'home'    => $new_home,
			'siteurl' => $new_siteurl,
		);
	}

	/**
	 * Permalink settings must stay exactly as exported; rewrite rules are rebuilt later.
	 *
	 * @param string $option_name
	 * @return bool
	 */
	public static function is_protected_permalink_option( $option_name ) {
		return in_array(
			(string) $option_name,
			array(
				'permalink_structure',
				'category_base',
				'tag_base',
				'rewrite_rules',
			),
			true
		);
	}

	/**
	 * @param array $job
	 */
	public static function force_site_options_from_job( $job ) {
		$urls = self::destination_urls_from_job( $job );
		self::force_site_options( $urls['home'], $urls['siteurl'] );
		self::neutralize_ssl_redirect_plugins( $job, $urls );
		self::verify_site_options( $urls['home'], $urls['siteurl'] );
	}

	/**
	 * @param array                          $job
	 * @param array{home:string,siteurl:string} $urls
	 */
	public static function neutralize_ssl_redirect_plugins( $job, $urls ) {
		global $wpdb;

		$dest_scheme = wp_parse_url( $urls['home'], PHP_URL_SCHEME );
		$dest_host   = wp_parse_url( $urls['home'], PHP_URL_HOST );
		$old_hosts   = self::old_hosts_from_job( $job );

		if ( 'http' === $dest_scheme ) {
			self::verify_site_options( $urls['home'], $urls['siteurl'] );
		}

		$rlrsssl = get_option( 'rlrsssl_options' );
		if ( is_array( $rlrsssl ) ) {
			$rlrsssl['ssl_enabled'] = false;
			if ( $dest_host ) {
				$rlrsssl['site_url'] = $urls['siteurl'];
				$rlrsssl['home_url'] = $urls['home'];
			}
			update_option( 'rlrsssl_options', $rlrsssl, false );
		}

		foreach ( array(
			'rlrsssl_ssl_enabled',
			'rlrsssl_activation_completed',
			'rlrsssl_redirect',
			'https_migration_required',
			'https_redirection',
			'wp_force_ssl',
			'jetpack_sync_https_history',
		) as $option ) {
			if ( false !== get_option( $option, false ) ) {
				delete_option( $option );
			}
		}

		if ( $old_hosts && $dest_host && ! empty( $wpdb->options ) ) {
			foreach ( $old_hosts as $old_host ) {
				if ( ! $old_host || strtolower( $old_host ) === strtolower( (string) $dest_host ) ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT option_id, option_name, option_value FROM {$wpdb->options}
						WHERE option_name LIKE %s AND option_value LIKE %s LIMIT 50",
						'%ssl%',
						'%' . $wpdb->esc_like( $old_host ) . '%'
					),
					ARRAY_A
				);
				if ( ! $rows ) {
					continue;
				}
				$pairs = self::pairs_from_job( $job );
				foreach ( $rows as $row ) {
					$raw   = isset( $row['option_value'] ) ? (string) $row['option_value'] : '';
					$fixed = $pairs ? self::replace_value( $raw, $pairs ) : $raw;
					if ( $fixed !== $raw ) {
						$wpdb->update(
							$wpdb->options,
							array( 'option_value' => $fixed ),
							array( 'option_id' => (int) $row['option_id'] )
						);
					}
				}
			}
		}
	}

	/**
	 * @param string      $home
	 * @param string|null $siteurl
	 */
	public static function verify_site_options( $home, $siteurl = null ) {
		global $wpdb;

		$home = untrailingslashit( (string) $home );
		if ( null === $siteurl || '' === $siteurl ) {
			$siteurl = $home;
		} else {
			$siteurl = untrailingslashit( (string) $siteurl );
		}

		if ( ! $home || empty( $wpdb->options ) ) {
			return;
		}

		foreach ( array( 'siteurl' => $siteurl, 'home' => $home ) as $option => $expected ) {
			$actual = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
					$option
				)
			);
			if ( untrailingslashit( (string) $actual ) === $expected ) {
				continue;
			}
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s",
					$expected,
					$option
				)
			);
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $option, 'options' );
			}
		}

		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'alloptions', 'options' );
		}
	}

	/**
	 * @param array $job
	 * @return string[]
	 */
	public static function old_hosts_from_job( $job ) {
		$hosts = array();
		foreach ( array( 'old_url', 'old_home', 'old_siteurl', 'internal_home', 'internal_siteurl' ) as $key ) {
			if ( empty( $job['data'][ $key ] ) ) {
				continue;
			}
			$host = wp_parse_url( $job['data'][ $key ], PHP_URL_HOST );
			if ( $host ) {
				$hosts[] = strtolower( (string) $host );
				foreach ( self::host_forms( $host ) as $form ) {
					$hosts[] = strtolower( $form );
				}
			}
		}

		return array_values( array_unique( array_filter( $hosts ) ) );
	}

	/**
	 * Remove .htaccess rules that send traffic back to the source domain.
	 *
	 * @param string $contents
	 * @param array  $job
	 * @return string
	 */
	public static function strip_htaccess_external_redirects( $contents, $job ) {
		$old_hosts = self::old_hosts_from_job( $job );
		if ( ! $old_hosts ) {
			return $contents;
		}

		$updated = preg_replace( '/#\s*BEGIN Really Simple SSL.*?#\s*END Really Simple SSL\s*/is', '', $contents );
		if ( ! is_string( $updated ) ) {
			$updated = $contents;
		}

		foreach ( $old_hosts as $host ) {
			$host_esc = preg_quote( $host, '/' );
			$patterns = array(
				'/^\s*Redirect\s+(?:permanent|temp|301|302)?\s*https?:\/\/(?:www\.)?' . $host_esc . '[^\n]*$/im',
				'/^\s*RewriteRule\s+[^\n]*https?:\/\/(?:www\.)?' . $host_esc . '[^\n]*\[R=301[^\n]*$/im',
				'/^\s*RewriteRule\s+[^\n]*https?:\/\/(?:www\.)?' . $host_esc . '[^\n]*\[R=302[^\n]*$/im',
			);
			foreach ( $patterns as $pattern ) {
				$result = preg_replace( $pattern, '', $updated );
				if ( is_string( $result ) ) {
					$updated = $result;
				}
			}
		}

		return trim( $updated ) . "\n";
	}

	/**
	 * @param string      $home
	 * @param string|null $siteurl
	 */
	public static function force_site_options( $home, $siteurl = null ) {
		global $wpdb;

		$home = untrailingslashit( (string) $home );
		if ( null === $siteurl || '' === $siteurl ) {
			$siteurl = $home;
		} else {
			$siteurl = untrailingslashit( (string) $siteurl );
		}

		if ( ! $home || ! preg_match( '#^https?://#i', $home ) || empty( $wpdb->options ) ) {
			return;
		}

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->options ) ) );
		if ( ! $found ) {
			return;
		}

		// Clear caches/filters, then write destination home/siteurl with update_option.
		if ( class_exists( 'SITEWEMI_Plugin', false ) ) {
			SITEWEMI_Plugin::flush_runtime_cache();
		}

		foreach ( array( 'siteurl' => $siteurl, 'home' => $home ) as $option => $value ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s",
					$value,
					$option
				)
			);
			$rows = (int) $wpdb->rows_affected;
			if ( $rows < 1 ) {
				$exists = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT option_id FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
						$option
					)
				);
				if ( ! $exists ) {
					$wpdb->insert(
						$wpdb->options,
						array(
							'option_name'  => $option,
							'option_value' => $value,
							'autoload'     => 'yes',
						)
					);
				}
			}
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $option, 'options' );
			}
		}

		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'alloptions', 'options' );
		}

		// Second pass via update_option so WP APIs see the destination.
		if ( function_exists( 'update_option' ) ) {
			if ( class_exists( 'SITEWEMI_URL_Repair', false ) ) {
				// Avoid our own pre_option filters feeding stale hosts back into update_option.
				remove_filter( 'pre_option_home', array( 'SITEWEMI_URL_Repair', 'filter_pre_option_url' ), 0 );
				remove_filter( 'pre_option_siteurl', array( 'SITEWEMI_URL_Repair', 'filter_pre_option_url' ), 0 );
				remove_filter( 'option_home', array( 'SITEWEMI_URL_Repair', 'filter_option_url' ), PHP_INT_MAX );
				remove_filter( 'option_siteurl', array( 'SITEWEMI_URL_Repair', 'filter_option_url' ), PHP_INT_MAX );
			}
			if ( function_exists( 'remove_all_filters' ) ) {
				remove_all_filters( 'sanitize_option_siteurl' );
				remove_all_filters( 'sanitize_option_home' );
			}
			update_option( 'siteurl', $siteurl );
			update_option( 'home', $home );
			if ( class_exists( 'SITEWEMI_URL_Repair', false ) ) {
				add_filter( 'pre_option_home', array( 'SITEWEMI_URL_Repair', 'filter_pre_option_url' ), 0, 3 );
				add_filter( 'pre_option_siteurl', array( 'SITEWEMI_URL_Repair', 'filter_pre_option_url' ), 0, 3 );
				add_filter( 'option_home', array( 'SITEWEMI_URL_Repair', 'filter_option_url' ), PHP_INT_MAX );
				add_filter( 'option_siteurl', array( 'SITEWEMI_URL_Repair', 'filter_option_url' ), PHP_INT_MAX );
			}
		}

		foreach ( array( 'upload_path', 'upload_url_path' ) as $option ) {
			$value = get_option( $option );
			if ( is_string( $value ) && preg_match( '#^https?://#i', $value ) ) {
				delete_option( $option );
			}
		}
	}

	/**
	 * @param string $from_path
	 * @param string $to_path
	 * @param array  $pairs
	 * @return bool True if a rewritten file was written.
	 */
	public static function rewrite_file( $from_path, $to_path, $pairs ) {
		if ( empty( $pairs ) || ! self::is_rewritable_file( $from_path ) ) {
			return false;
		}

		if ( self::is_lottie_animation_file( $from_path ) ) {
			return false;
		}

		$contents = file_get_contents( $from_path );
		if ( false === $contents || '' === $contents ) {
			return false;
		}

		$replaced = self::replace_value( $contents, $pairs );
		$replaced = self::restore_percent_placeholders( $replaced );
		if ( $replaced === $contents ) {
			return false;
		}

		wp_mkdir_p( dirname( $to_path ) );
		file_put_contents( $to_path, $replaced );
		return true;
	}

	/**
	 * @param string $path
	 * @return bool
	 */
	public static function is_rewritable_file( $path ) {
		if ( ! is_file( $path ) || filesize( $path ) > self::MAX_FILE ) {
			return false;
		}

		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$ok  = array(
			'css', 'js', 'json', 'html', 'htm', 'xml', 'svg', 'txt', 'csv',
			'twig', 'liquid', 'scss', 'less', 'map', 'webmanifest',
		);

		return in_array( $ext, $ok, true );
	}

	/**
	 * @param string $path
	 * @return bool
	 */
	public static function is_lottie_animation_file( $path ) {
		if ( 'json' !== strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
			return false;
		}

		$size = filesize( $path );
		if ( false === $size || $size < 32 || $size > self::MAX_FILE ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a small head only.
		$head = (string) file_get_contents( $path, false, null, 0, 4096 );
		if ( '' === $head || '{' !== substr( ltrim( $head ), 0, 1 ) ) {
			return false;
		}

		$has_layers = false !== strpos( $head, '"layers"' ) || false !== strpos( $head, '"assets"' );
		$has_meta   = false !== strpos( $head, '"v"' ) || false !== strpos( $head, '"fr"' ) || false !== strpos( $head, '"ip"' );

		return $has_layers && $has_meta;
	}

	/**
	 * @param array $job
	 * @return array
	 */
	public static function pairs_from_job( $job ) {
		$urls      = self::destination_urls_from_job( $job );
		$new_home  = $urls['home'];
		$new_site  = $urls['siteurl'];

		$map = array();
		foreach ( array( 'old_home', 'old_siteurl', 'old_url', 'internal_home', 'internal_siteurl' ) as $key ) {
			if ( empty( $job['data'][ $key ] ) ) {
				continue;
			}
			$old = untrailingslashit( (string) $job['data'][ $key ] );
			if ( '' === $old ) {
				continue;
			}
			$target = ( false !== strpos( $key, 'siteurl' ) ) ? $new_site : $new_home;
			if ( ! isset( $map[ $old ] ) ) {
				$map[ $old ] = $target;
			}
		}

		$pairs = array();
		foreach ( $map as $from => $to ) {
			if ( $from && $from !== $to ) {
				$pairs = $pairs + self::pairs( $from, $to );
			}
		}

		// Filesystem content path (uploads/theme absolute paths stored in options/meta).
		$old_content = ! empty( $job['data']['old_content_dir'] ) ? wp_normalize_path( (string) $job['data']['old_content_dir'] ) : '';
		$new_content = wp_normalize_path( (string) SITEWEMI_Plugin::content_dir() );
		if ( $old_content && $new_content && $old_content !== $new_content ) {
			$pairs[ $old_content ] = $new_content;
			$pairs[ str_replace( '/', '\\/', $old_content ) ] = str_replace( '/', '\\/', $new_content );
			$pairs[ str_replace( '/', '\\\\', $old_content ) ] = str_replace( '/', '\\\\', $new_content );
		}
		$old_abs = ! empty( $job['data']['old_abspath'] ) ? wp_normalize_path( (string) $job['data']['old_abspath'] ) : '';
		$new_abs = wp_normalize_path( (string) ABSPATH );
		if ( $old_abs && $new_abs && $old_abs !== $new_abs ) {
			$pairs[ $old_abs ] = $new_abs;
			$pairs[ str_replace( '/', '\\/', $old_abs ) ] = str_replace( '/', '\\/', $new_abs );
		}

		if ( $pairs ) {
			$pairs = self::with_scheme_variants( $pairs, $new_home );
			$pairs = self::with_trailing_slash_variants( $pairs );
			$pairs = self::with_html_escape_variants( $pairs );
			$pairs = self::with_domain_path_raw_variants( $pairs, $map, $new_home, $new_site );
			uksort(
				$pairs,
				static function ( $a, $b ) {
					return strlen( (string) $b ) - strlen( (string) $a );
				}
			);
		}

		return $pairs;
	}

	/**
	 * Domain+path patterns used inside SQL/attrs (e.g. ='old.example.com/blog).
	 *
	 * @param array  $pairs
	 * @param array  $map    old_url => new_url
	 * @param string $new_home
	 * @param string $new_site
	 * @return array
	 */
	public static function with_domain_path_raw_variants( $pairs, $map, $new_home, $new_site ) {
		unset( $new_site );
		$extra = array();
		foreach ( $map as $from => $to ) {
			if ( ! is_string( $from ) || ! is_string( $to ) || '' === $from ) {
				continue;
			}
			$old_host = (string) wp_parse_url( $from, PHP_URL_HOST );
			$new_host = (string) wp_parse_url( $to ? $to : $new_home, PHP_URL_HOST );
			$old_path = (string) wp_parse_url( $from, PHP_URL_PATH );
			$new_path = (string) wp_parse_url( $to ? $to : $new_home, PHP_URL_PATH );
			if ( ! $old_host || ! $new_host ) {
				continue;
			}
			foreach ( self::host_forms( $old_host ) as $h ) {
				$old_combo = $h . untrailingslashit( $old_path );
				$new_combo = $new_host . untrailingslashit( $new_path );
				if ( $old_combo === $new_combo ) {
					continue;
				}
				$extra[ "='" . $old_combo ]  = "='" . $new_combo;
				$extra[ '="' . $old_combo ]  = '="' . $new_combo;
				$extra[ "'" . $old_host . "','" . trailingslashit( $old_path ) . "'" ] =
					"'" . $new_host . "','" . trailingslashit( $new_path ) . "'";
			}
		}
		return $pairs + $extra;
	}

	/**
	 * Add http/https/scheme-relative variants of each URL pair.
	 *
	 * @param array  $pairs
	 * @param string $new_home Destination home URL (scheme source).
	 * @return array
	 */
	public static function with_scheme_variants( $pairs, $new_home ) {
		if ( empty( $pairs ) ) {
			return array();
		}

		$new_scheme = wp_parse_url( (string) $new_home, PHP_URL_SCHEME );
		$new_scheme = $new_scheme ? $new_scheme : 'http';
		$extra      = array();

		foreach ( $pairs as $old => $new ) {
			if ( ! is_string( $old ) || '' === $old || ! preg_match( '#^\w+://#', $old ) ) {
				continue;
			}
			foreach ( array( 'http', 'https', '' ) as $scheme ) {
				$old_v = self::url_scheme( $old, $scheme );
				$new_v = self::url_scheme( $new, '' === $scheme ? '' : $new_scheme );
				if ( $old_v && $old_v !== $new_v && ! isset( $pairs[ $old_v ] ) ) {
					$extra[ $old_v ] = $new_v;
				}
			}
		}

		return $pairs + $extra;
	}

	/**
	 * @param string $url
	 * @param string $scheme Empty string → scheme-relative //.
	 * @return string
	 */
	public static function url_scheme( $url, $scheme = '' ) {
		$url = (string) $url;
		if ( '' === $scheme ) {
			return (string) preg_replace( '#^\w+://#', '//', $url );
		}
		return (string) preg_replace( '#^\w+://#', $scheme . '://', $url );
	}

	/**
	 * Serialized-safe old→new replace (strtr, longest key first). Plain strings and PHP serialized data.
	 *
	 * @param string[] $from
	 * @param string[] $to
	 * @param mixed    $data
	 * @param bool     $serialized
	 * @return mixed
	 */
	public static function replace_serialized_values( $from, $to, $data, $serialized = false ) {
		try {
			if ( is_string( $data ) && function_exists( 'is_serialized' ) && is_serialized( $data ) ) {
				$unserialized = @unserialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
				if ( false !== $unserialized || 'b:0;' === $data ) {
					$data = self::replace_serialized_values( $from, $to, $unserialized, true );
				} else {
					$data = self::strtr_pairs( $data, $from, $to );
				}
			} elseif ( is_array( $data ) ) {
				$tmp = array();
				foreach ( $data as $key => $value ) {
					$tmp[ $key ] = self::replace_serialized_values( $from, $to, $value, false );
				}
				$data = $tmp;
			} elseif ( is_object( $data ) ) {
				if ( ! ( $data instanceof __PHP_Incomplete_Class ) ) {
					foreach ( get_object_vars( $data ) as $key => $value ) {
						$data->$key = self::replace_serialized_values( $from, $to, $value, false );
					}
				}
			} elseif ( is_string( $data ) ) {
				$data = self::strtr_pairs( $data, $from, $to );
			}

			if ( $serialized ) {
				return serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			}
		} catch ( Exception $e ) {
			unset( $e );
		}

		return $data;
	}

	/**
	 * @param string   $data
	 * @param string[] $from
	 * @param string[] $to
	 * @return string
	 */
	private static function strtr_pairs( $data, $from, $to ) {
		if ( ! is_string( $data ) || '' === $data || empty( $from ) || empty( $to ) || count( $from ) !== count( $to ) ) {
			return (string) $data;
		}
		$map = array();
		foreach ( $from as $i => $old ) {
			if ( ! is_string( $old ) || '' === $old || ! isset( $to[ $i ] ) || ! is_string( $to[ $i ] ) || $old === $to[ $i ] ) {
				continue;
			}
			$map[ $old ] = $to[ $i ];
		}
		if ( ! $map ) {
			return $data;
		}
		return strtr( $data, $map );
	}

	/**
	 * URL pairs that are safe inside JSON/HTML (no quote or backslash tricks).
	 *
	 * @param array $job
	 * @return array
	 */
	public static function strict_url_map( $job ) {
		$map = array();
		foreach ( self::pairs_from_job( $job ) as $old => $new ) {
			if ( ! is_string( $old ) || ! is_string( $new ) || '' === $old || $old === $new || strlen( $old ) < 8 ) {
				continue;
			}
			if ( false !== strpos( $old, '\\' ) || false !== strpos( $old, "'" ) || false !== strpos( $old, '"' ) ) {
				continue;
			}
			if ( false === strpos( $old, '://' ) && 0 !== strpos( $old, '//' ) ) {
				continue;
			}
			$map[ $old ] = $new;
		}
		uksort(
			$map,
			static function ( $a, $b ) {
				return strlen( (string) $b ) - strlen( (string) $a );
			}
		);
		return $map;
	}

	/**
	 * @param string $key
	 * @return bool
	 */
	public static function is_builder_meta_key( $key ) {
		return in_array(
			(string) $key,
			array(
				'_elementor_data',
				'_elementor_page_settings',
				'_elementor_css',
				'_elementor_element_cache',
				'_Elementor_element_cache',
			),
			true
		);
	}

	/**
	 * Footer templates and the homepage are JSON, not plain HTML.
	 * Decode, replace real URLs, encode again. Skip the write if JSON would become invalid.
	 *
	 * @param array $job
	 */
	public static function rewrite_builder_content( $job ) {
		global $wpdb;

		$map = self::strict_url_map( $job );
		if ( ! $map ) {
			return;
		}

		$wpdb->query( 'SET SESSION max_allowed_packet=268435456' );

		if ( ! empty( $wpdb->postmeta ) ) {
			$offset = 0;
			while ( true ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT meta_id, meta_value FROM {$wpdb->postmeta}
						WHERE meta_key IN ('_elementor_data','_elementor_page_settings')
						ORDER BY meta_id ASC LIMIT %d OFFSET %d",
						40,
						$offset
					),
					ARRAY_A
				);
				if ( ! $rows ) {
					break;
				}
				foreach ( $rows as $row ) {
					$raw = isset( $row['meta_value'] ) ? (string) $row['meta_value'] : '';
					if ( '' === $raw ) {
						continue;
					}
					$fixed = self::replace_json_urls( $raw, $map );
					if ( ! is_string( $fixed ) || $fixed === $raw ) {
						continue;
					}
					$wpdb->update(
						$wpdb->postmeta,
						array( 'meta_value' => $fixed ),
						array( 'meta_id' => (int) $row['meta_id'] )
					);
				}
				if ( count( $rows ) < 40 ) {
					break;
				}
				$offset += 40;
			}

			// Stale generated CSS still points at the old site and breaks the homepage.
			$wpdb->query(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_elementor_css','_elementor_element_cache','_Elementor_element_cache')"
			);
		}

		if ( ! empty( $wpdb->options ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$options = $wpdb->get_results(
				"SELECT option_id, option_value FROM {$wpdb->options}
				WHERE option_name LIKE 'widget\\_%' OR option_name LIKE 'theme_mods\\_%' OR option_name = 'sidebars_widgets'",
				ARRAY_A
			);
			$from = array_keys( $map );
			$to   = array_values( $map );
			foreach ( (array) $options as $row ) {
				$raw = isset( $row['option_value'] ) ? (string) $row['option_value'] : '';
				if ( '' === $raw ) {
					continue;
				}
				$fixed = self::replace_serialized_values( $from, $to, $raw );
				if ( ! is_string( $fixed ) || $fixed === $raw ) {
					continue;
				}
				$wpdb->update(
					$wpdb->options,
					array( 'option_value' => $fixed ),
					array( 'option_id' => (int) $row['option_id'] )
				);
			}
		}
	}

	/**
	 * Replace URLs inside a JSON document and keep it valid JSON.
	 *
	 * @param string $raw
	 * @param array  $map
	 * @return string
	 */
	public static function replace_json_urls( $raw, $map ) {
		$decoded = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return $raw;
		}

		$replaced = self::replace_json_node( $decoded, $map );
		$encoded  = wp_json_encode( $replaced );
		if ( ! is_string( $encoded ) || '' === $encoded ) {
			return $raw;
		}
		json_decode( $encoded );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return $raw;
		}
		return $encoded;
	}

	/**
	 * @param mixed $node
	 * @param array $map
	 * @return mixed
	 */
	private static function replace_json_node( $node, $map ) {
		if ( is_string( $node ) ) {
			if ( '' === $node || ( false === strpos( $node, '://' ) && false === strpos( $node, '//' ) ) ) {
				return $node;
			}
			return strtr( $node, $map );
		}
		if ( is_array( $node ) ) {
			foreach ( $node as $key => $value ) {
				$node[ $key ] = self::replace_json_node( $value, $map );
			}
		}
		return $node;
	}

	/**
	 * Rewrite page HTML, excerpts, and GUIDs from the export URL to this site.
	 *
	 * @param array $job
	 */
	public static function rewrite_plain_post_urls( $job ) {
		global $wpdb;

		if ( empty( $wpdb->posts ) ) {
			return;
		}

		$map = array();
		foreach ( self::pairs_from_job( $job ) as $old => $new ) {
			if ( ! is_string( $old ) || ! is_string( $new ) || '' === $old || $old === $new || strlen( $old ) < 8 ) {
				continue;
			}
			if ( false === strpos( $old, '://' ) && 0 !== strpos( $old, '//' ) ) {
				continue;
			}
			$map[ $old ] = $new;
		}
		if ( ! $map ) {
			return;
		}

		uksort(
			$map,
			static function ( $a, $b ) {
				return strlen( (string) $b ) - strlen( (string) $a );
			}
		);

		foreach ( $map as $old => $new ) {
			$like = '%' . $wpdb->esc_like( $old ) . '%';
			foreach ( array( 'post_content', 'post_excerpt', 'guid' ) as $col ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->posts} SET `{$col}` = REPLACE(`{$col}`, %s, %s) WHERE `{$col}` LIKE %s",
						$old,
						$new,
						$like
					)
				);
			}
		}
	}

	/**
	 * Value replacements (inside quoted SQL) and raw SQL replacements.
	 *
	 * @param array $job
	 * @return array{values:array<string,string>,raw:array<string,string>}
	 */
	public static function sql_replacement_sets( $job ) {
		$urls     = self::destination_urls_from_job( $job );
		$new_home = isset( $urls['home'] ) ? (string) $urls['home'] : '';
		$new_site = ! empty( $urls['siteurl'] ) ? (string) $urls['siteurl'] : $new_home;

		$values = array();
		$raw    = array();

		$add_value = static function ( $old, $new ) use ( &$values ) {
			$old = (string) $old;
			$new = (string) $new;
			if ( '' === $old || $old === $new || isset( $values[ $old ] ) ) {
				return;
			}
			$values[ $old ] = $new;
		};
		$add_raw = static function ( $old, $new ) use ( &$raw ) {
			$old = (string) $old;
			$new = (string) $new;
			if ( '' === $old || $old === $new || isset( $raw[ $old ] ) ) {
				return;
			}
			$raw[ $old ] = $new;
		};
		$add_encoded = static function ( $old, $new ) use ( $add_value ) {
			$add_value( $old, $new );
			$add_value( urlencode( $old ), urlencode( $new ) );
			$add_value( rawurlencode( $old ), rawurlencode( $new ) );
			$add_value( addcslashes( $old, '/' ), addcslashes( $new, '/' ) );
		};

		$groups = array();
		$push   = static function ( $url, $dest, $require_parts ) use ( &$groups ) {
			$url = untrailingslashit( (string) $url );
			if ( '' === $url ) {
				return;
			}
			if ( $require_parts && ( ! wp_parse_url( $url, PHP_URL_SCHEME ) || ! wp_parse_url( $url, PHP_URL_HOST ) ) ) {
				return;
			}
			$groups[] = array( $url, (string) $dest );
		};
		if ( ! empty( $job['data']['old_siteurl'] ) ) {
			$push( $job['data']['old_siteurl'], $new_site, false );
		}
		if ( ! empty( $job['data']['internal_siteurl'] ) ) {
			$push( $job['data']['internal_siteurl'], $new_site, true );
		}
		if ( ! empty( $job['data']['old_home'] ) ) {
			$push( $job['data']['old_home'], $new_home, false );
		}
		if ( ! empty( $job['data']['internal_home'] ) ) {
			$push( $job['data']['internal_home'], $new_home, true );
		}

		foreach ( $groups as $group ) {
			$old_url = $group[0];
			$new_url = $group[1];
			if ( '' === $old_url || '' === $new_url || $old_url === $new_url ) {
				continue;
			}
			$www = ( false !== stripos( $old_url, '//www.' ) )
				? str_ireplace( '//www.', '//', $old_url )
				: str_ireplace( '//', '//www.', $old_url );
			$new_scheme = wp_parse_url( $new_url, PHP_URL_SCHEME );
			$new_scheme = $new_scheme ? $new_scheme : 'http';

			foreach ( array( $old_url, $www ) as $url ) {
				$old_domain = (string) wp_parse_url( $url, PHP_URL_HOST );
				$new_domain = (string) wp_parse_url( $new_url, PHP_URL_HOST );
				$old_path   = (string) wp_parse_url( $url, PHP_URL_PATH );
				$new_path   = (string) wp_parse_url( $new_url, PHP_URL_PATH );

				if ( '' !== $old_domain && '' !== $new_domain ) {
					$add_raw(
						"'" . $old_domain . "','" . trailingslashit( $old_path ) . "'",
						"'" . $new_domain . "','" . trailingslashit( $new_path ) . "'"
					);
					// A column that holds only the host (domain mapping and license tables).
					$add_raw( "'" . $old_domain . "'", "'" . $new_domain . "'" );
					$add_value(
						"='" . $old_domain . untrailingslashit( $old_path ),
						"='" . $new_domain . untrailingslashit( $new_path )
					);
					$add_value(
						'="' . $old_domain . untrailingslashit( $old_path ),
						'="' . $new_domain . untrailingslashit( $new_path )
					);
				}

				foreach ( array( 'http', 'https', '' ) as $scheme ) {
					$old_form = self::url_scheme( $url, $scheme );
					$new_form = self::url_scheme( $new_url, '' === $scheme ? '' : $new_scheme );
					if ( '' === $old_form || $old_form === $new_form ) {
						continue;
					}
					$add_encoded( $old_form, $new_form );
				}

				if ( '' !== $old_domain && '' !== $new_domain ) {
					$add_value( '@' . $old_domain, '@' . $new_domain );
				}
			}
		}

		$old_content = ! empty( $job['data']['old_content_dir'] ) ? (string) $job['data']['old_content_dir'] : '';
		$new_content = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '';
		if ( '' === $new_content && class_exists( 'SITEWEMI_Plugin', false ) ) {
			$new_content = (string) SITEWEMI_Plugin::content_dir();
		}
		if ( '' !== $old_content && '' !== $new_content && $old_content !== $new_content ) {
			$add_encoded( $old_content, $new_content );
		}

		return array(
			'values' => $values,
			'raw'    => $raw,
		);
	}

	/**
	 * @param array $job
	 * @return array{0:string[],1:string[]}
	 */
	public static function url_replacement_lists( $job ) {
		$sets = self::sql_replacement_sets( $job );
		return array( array_keys( $sets['values'] ), array_values( $sets['values'] ) );
	}

	/**
	 * @param array $job
	 * @return array
	 */
	public static function sql_replace_pairs( $job ) {
		$sets = self::sql_replacement_sets( $job );
		return $sets['values'];
	}

	/**
	 * Rewrite old→new URLs inside a SQL statement before execution.
	 * Quoted values are unescaped, replaced (serialized-safe), then escaped again.
	 * If the quote scan cannot run, the same URL tokens are replaced in the SQL text.
	 *
	 * @param string $sql
	 * @param array  $pairs Associative old=>new map applied inside quoted values.
	 * @param array  $raw   Associative old=>new map applied to the SQL text.
	 * @return string
	 */
	public static function replace_sql_query( $sql, $pairs, $raw = array() ) {
		if ( ! is_string( $sql ) || '' === $sql ) {
			return $sql;
		}
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$from = array();
		$to   = array();
		foreach ( $pairs as $old => $new ) {
			if ( ! is_string( $old ) || ! is_string( $new ) || '' === $old || $old === $new ) {
				continue;
			}
			$from[] = $old;
			$to[]   = $new;
		}

		$needs = false;
		foreach ( $from as $old ) {
			if ( false !== strpos( $sql, self::escape_mysql( $old ) ) ) {
				$needs = true;
				break;
			}
		}
		if ( ! $needs ) {
			foreach ( $raw as $old => $new ) {
				if ( is_string( $old ) && '' !== $old && false !== strpos( $sql, $old ) ) {
					$needs = true;
					break;
				}
			}
		}
		if ( ! $needs && false === strpos( $sql, '[vc_raw_html]' ) && false === strpos( $sql, 'mfn-page-items' ) ) {
			return $sql;
		}

		if ( function_exists( 'ini_set' ) ) {
			@ini_set( 'pcre.backtrack_limit', '10000000' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@ini_set( 'pcre.recursion_limit', '100000' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$sql = self::replace_base64_fields( $sql, $from, $to );

		$replaced = $sql;
		if ( $from ) {
			// One quoted literal: plain runs or backslash pairs. A value that ends in an escaped
			// backslash ('C:\\') closes at its own quote instead of merging with the next value.
			$replaced = preg_replace_callback(
				"/'((?:[^'\\\\]++|\\\\.)*+)'/s",
				static function ( $m ) use ( $from, $to ) {
					$inner = SITEWEMI_Search_Replace::unescape_mysql( $m[1] );
					$fixed = SITEWEMI_Search_Replace::replace_serialized_values( $from, $to, $inner );
					if ( ! is_string( $fixed ) ) {
						return "'" . $m[1] . "'";
					}
					return "'" . SITEWEMI_Search_Replace::escape_mysql( $fixed ) . "'";
				},
				$sql
			);
		}

		if ( ! is_string( $replaced ) ) {
			$map = array();
			foreach ( $from as $i => $old ) {
				$map[ self::escape_mysql( $old ) ] = self::escape_mysql( $to[ $i ] );
				$map[ $old ]                        = $to[ $i ];
			}
			$replaced = strtr( $sql, $map );
		}

		if ( $raw ) {
			$raw_map = array();
			foreach ( $raw as $old => $new ) {
				if ( is_string( $old ) && is_string( $new ) && '' !== $old && $old !== $new ) {
					$raw_map[ $old ] = $new;
				}
			}
			if ( $raw_map ) {
				$replaced = strtr( $replaced, $raw_map );
			}
		}

		return $replaced;
	}

	/**
	 * Decode base64 builder fields, replace URLs, encode again.
	 *
	 * @param string   $sql
	 * @param string[] $from
	 * @param string[] $to
	 * @return string
	 */
	private static function replace_base64_fields( $sql, $from, $to ) {
		if ( ! $from || '' === $sql ) {
			return $sql;
		}

		$plugin_dir = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '';
		if ( $plugin_dir && is_file( $plugin_dir . '/js_composer/js_composer.php' ) && false !== strpos( $sql, '[vc_raw_html]' ) ) {
			$next = preg_replace_callback(
				'/\[vc_raw_html\](.+?)\[\/vc_raw_html\]/s',
				static function ( $m ) use ( $from, $to ) {
					$decoded = base64_decode( $m[1] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
					if ( ! is_string( $decoded ) || '' === $decoded ) {
						return $m[0];
					}
					$fixed = self::strtr_pairs( $decoded, $from, $to );
					return '[vc_raw_html]' . base64_encode( $fixed ) . '[/vc_raw_html]'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				},
				$sql
			);
			if ( is_string( $next ) ) {
				$sql = $next;
			}
		}

		$theme_root = function_exists( 'get_theme_root' ) ? get_theme_root() : '';
		if ( $theme_root && is_file( $theme_root . '/betheme/style.css' ) && false !== strpos( $sql, 'mfn-page-items' ) ) {
			$next = preg_replace_callback(
				"/'mfn-page-items','(.*?)'/s",
				static function ( $m ) use ( $from, $to ) {
					$decoded = base64_decode( $m[1] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
					if ( ! is_string( $decoded ) || '' === $decoded ) {
						return $m[0];
					}
					$fixed = SITEWEMI_Search_Replace::replace_serialized_values( $from, $to, $decoded );
					if ( ! is_string( $fixed ) ) {
						return $m[0];
					}
					return "'mfn-page-items','" . base64_encode( $fixed ) . "'"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				},
				$sql
			);
			if ( is_string( $next ) ) {
				$sql = $next;
			}
		}

		return $sql;
	}

	/**
	 * Escape MySQL special characters (via strtr).
	 *
	 * @param string $data
	 * @return string
	 */
	public static function escape_mysql( $data ) {
		return strtr(
			(string) $data,
			array(
				"\x00" => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				'\\'   => '\\\\',
				"'"    => "\\'",
				'"'    => '\\"',
				"\x1a" => '\\Z',
			)
		);
	}

	/**
	 * Unescape MySQL special characters (via strtr).
	 *
	 * @param string $data
	 * @return string
	 */
	public static function unescape_mysql( $data ) {
		return strtr(
			(string) $data,
			array(
				'\\0'  => "\x00",
				'\\n'  => "\n",
				'\\r'  => "\r",
				'\\\\' => '\\',
				"\\'"  => "'",
				'\\"'  => '"',
				'\\Z'  => "\x1a",
			)
		);
	}

	/**
	 * Read siteurl/home from the imported database so URL replacement matches what was restored.
	 * Never overwrites manifest source URLs, and never treats the destination as "old".
	 *
	 * @param array $job Job data (passed by reference).
	 */
	public static function enrich_source_urls_from_database( &$job ) {
		global $wpdb;

		if ( empty( $wpdb->options ) ) {
			return;
		}

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->options ) ) );
		if ( ! $found ) {
			return;
		}

		$dest      = self::destination_urls_from_job( $job );
		$dest_home = ! empty( $dest['home'] ) ? untrailingslashit( (string) $dest['home'] ) : '';
		$dest_site = ! empty( $dest['siteurl'] ) ? untrailingslashit( (string) $dest['siteurl'] ) : '';
		$dest_host = $dest_home ? strtolower( (string) wp_parse_url( $dest_home, PHP_URL_HOST ) ) : '';

		foreach ( array(
			'home'    => 'old_home',
			'siteurl' => 'old_siteurl',
		) as $option => $key ) {
			// Preserve URLs captured from the backup manifest.
			if ( ! empty( $job['data'][ $key ] ) ) {
				continue;
			}

			$value = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
					$option
				)
			);
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}
			$url = untrailingslashit( $value );
			if ( ! $url || $url === $dest_home || $url === $dest_site ) {
				continue;
			}
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( $dest_host && $host && $host === $dest_host ) {
				continue;
			}
			$job['data'][ $key ] = $url;
		}

		if ( empty( $job['data']['old_url'] ) ) {
			$job['data']['old_url'] = ! empty( $job['data']['old_home'] )
				? $job['data']['old_home']
				: ( ! empty( $job['data']['old_siteurl'] ) ? $job['data']['old_siteurl'] : '' );
		}
	}

	/**
	 * Final pass on options and usermeta rows that may still reference the old domain.
	 *
	 * @param array $job
	 */
	public static function sweep_url_holding_rows( $job ) {
		global $wpdb;

		$pairs = self::pairs_from_job( $job );
		if ( empty( $pairs ) ) {
			return;
		}

		$needles = self::search_needles_from_job( $job );
		if ( empty( $needles ) ) {
			return;
		}

		$targets = array();
		if ( ! empty( $wpdb->options ) ) {
			$targets[] = array(
				'table' => $wpdb->options,
				'id'    => 'option_id',
				'col'   => 'option_value',
			);
		}
		if ( ! empty( $wpdb->usermeta ) ) {
			$targets[] = array(
				'table' => $wpdb->usermeta,
				'id'    => 'umeta_id',
				'col'   => 'meta_value',
			);
		}
		if ( ! empty( $wpdb->posts ) ) {
			foreach ( array( 'post_content', 'post_excerpt', 'guid' ) as $col ) {
				$targets[] = array(
					'table' => $wpdb->posts,
					'id'    => 'ID',
					'col'   => $col,
				);
			}
		}
		if ( ! empty( $wpdb->postmeta ) ) {
			$targets[] = array(
				'table' => $wpdb->postmeta,
				'id'    => 'meta_id',
				'col'   => 'meta_value',
			);
		}

		foreach ( $targets as $target ) {
			foreach ( $needles as $needle ) {
				if ( '' === $needle ) {
					continue;
				}
				$select = "`{$target['id']}`, `{$target['col']}` AS stored_value";
				$where  = "`{$target['col']}` LIKE %s";
				if ( ! empty( $wpdb->options ) && $target['table'] === $wpdb->options ) {
					$select = "`{$target['id']}`, `option_name`, `{$target['col']}` AS stored_value";
					$where  = "`{$target['col']}` LIKE %s AND option_name NOT IN ('permalink_structure','category_base','tag_base','rewrite_rules')";
				}

				$offset = 0;
				$limit  = 500;
				while ( true ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT {$select} FROM `{$target['table']}` WHERE {$where} LIMIT %d OFFSET %d",
							'%' . $wpdb->esc_like( $needle ) . '%',
							$limit,
							$offset
						),
						ARRAY_A
					);

					if ( ! $rows ) {
						break;
					}

					foreach ( $rows as $row ) {
						$raw = isset( $row['stored_value'] ) ? (string) $row['stored_value'] : '';
						if ( '' === $raw ) {
							continue;
						}
						$fixed = self::replace_serialized_values( array_keys( $pairs ), array_values( $pairs ), $raw );
						if ( $fixed === $raw ) {
							continue;
						}
						$wpdb->update(
							$target['table'],
							array( $target['col'] => $fixed ),
							array( $target['id'] => $row[ $target['id'] ] )
						);
					}

					if ( count( $rows ) < $limit ) {
						break;
					}
					$offset += $limit;
					if ( $offset >= 10000 ) {
						break;
					}
				}
			}
		}

		self::force_site_options_from_job( $job );
	}

	/**
	 * @param array $job
	 * @return string[]
	 */
	public static function search_needles_from_job( $job ) {
		$needles = array();
		foreach ( array( 'old_home', 'old_siteurl', 'old_url', 'internal_home', 'internal_siteurl' ) as $key ) {
			if ( empty( $job['data'][ $key ] ) ) {
				continue;
			}
			$url = untrailingslashit( (string) $job['data'][ $key ] );
			if ( '' === $url ) {
				continue;
			}
			$needles[] = $url;
			$host      = wp_parse_url( $url, PHP_URL_HOST );
			if ( $host ) {
				foreach ( self::host_forms( $host ) as $form ) {
					$needles[] = $form;
					$needles[] = '://' . $form;
				}
			}
		}

		return array_values( array_unique( array_filter( $needles ) ) );
	}

	/**
	 * @param array $pairs
	 * @return array
	 */
	public static function with_trailing_slash_variants( $pairs ) {
		if ( empty( $pairs ) ) {
			return array();
		}

		$extra = array();
		foreach ( $pairs as $old => $new ) {
			if ( '' === $old || $old === $new || '/' === substr( $old, -1 ) ) {
				continue;
			}
			$extra[ $old . '/' ] = $new . '/';
		}

		return $pairs + $extra;
	}

	/**
	 * @param array $pairs
	 * @return array
	 */
	public static function with_html_escape_variants( $pairs ) {
		if ( empty( $pairs ) ) {
			return array();
		}

		$extra = array();
		foreach ( $pairs as $old => $new ) {
			if ( '' === $old || $old === $new ) {
				continue;
			}
			$extra[ str_replace( '/', '\\/', $old ) ]   = str_replace( '/', '\\/', $new );
			$extra[ str_replace( '/', '\\\\/', $old ) ] = str_replace( '/', '\\\\/', $new );
			$extra[ str_replace( '/', '\\\\\\/', $old ) ] = str_replace( '/', '\\\\\\/', $new );
			$extra[ htmlspecialchars( $old, ENT_QUOTES ) ] = htmlspecialchars( $new, ENT_QUOTES );
			$extra[ str_replace( '/', '\\/', htmlspecialchars( $old, ENT_QUOTES ) ) ] = str_replace( '/', '\\/', htmlspecialchars( $new, ENT_QUOTES ) );
		}

		$pairs = $pairs + $extra;
		uksort(
			$pairs,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		return $pairs;
	}

	/**
	 * @param string $from
	 * @param string $to
	 * @return array
	 */
	public static function pairs( $from, $to ) {
		$from = untrailingslashit( $from );
		$to   = untrailingslashit( $to );
		if ( '' === $from || $from === $to ) {
			return array();
		}

		$raw = array();
		foreach ( self::url_forms( $from ) as $old ) {
			$raw[ $old ] = self::retarget( $old, $from, $to );
		}

		$pairs = array();
		foreach ( $raw as $old => $new ) {
			if ( '' === $old || $old === $new ) {
				continue;
			}
			$pairs[ $old ] = $new;
			$pairs[ str_replace( '/', '\\/', $old ) ] = str_replace( '/', '\\/', $new );
			$pairs[ str_replace( '/', '%2F', $old ) ] = str_replace( '/', '%2F', $new );
			$pairs[ urlencode( $old ) ]               = urlencode( $new );
			$pairs[ rawurlencode( $old ) ]            = rawurlencode( $new );
		}

		$old_host = wp_parse_url( $from, PHP_URL_HOST );
		$new_host = wp_parse_url( $to, PHP_URL_HOST );
		if ( $old_host && $new_host && strtolower( $old_host ) !== strtolower( $new_host ) ) {
			$host_pairs = array();
			foreach ( self::host_forms( $old_host ) as $h ) {
				foreach ( self::host_case_variants( $h ) as $variant ) {
					if ( strtolower( $variant ) !== strtolower( $new_host ) ) {
						$host_pairs[ '://' . $variant ] = '://' . $new_host;
					}
				}
			}
			uksort(
				$host_pairs,
				function ( $a, $b ) {
					return strlen( $b ) - strlen( $a );
				}
			);
			$pairs = $pairs + $host_pairs;
		}

		uksort(
			$pairs,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		return $pairs;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public static function restore_percent_placeholders( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		if ( false === strpos( $value, '{' ) ) {
			return $value;
		}

		$value = str_replace( self::PERCENT_PLACEHOLDERS, '%', $value );

		if ( preg_match( '/\{[a-fA-F0-9]{64}\}/', $value ) ) {
			$value = preg_replace( '/\{[a-fA-F0-9]{64}\}/', '%', $value );
		}

		return $value;
	}

	public static function restore_percent_placeholders_sitewide() {
		global $wpdb;

		if ( ! empty( $wpdb->options ) ) {
			foreach ( array( 'permalink_structure', 'category_base', 'tag_base' ) as $option_name ) {
				$raw = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
						$option_name
					)
				);
				if ( ! is_string( $raw ) || '' === $raw ) {
					continue;
				}
				$fixed = self::restore_percent_placeholders( $raw );
				if ( $fixed !== $raw ) {
					update_option( $option_name, $fixed, false );
				}
			}
		}

		if ( ! empty( $wpdb->postmeta ) ) {
			foreach ( self::PERCENT_PLACEHOLDERS as $placeholder ) {
				// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One-shot migration repair by exact placeholder token, not a meta_query.
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->postmeta} SET meta_value = REPLACE(meta_value, %s, %s) WHERE meta_value LIKE %s",
						$placeholder,
						'%',
						'%' . $wpdb->esc_like( $placeholder ) . '%'
					)
				);
				// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			}

			while ( true ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT meta_id, meta_value FROM {$wpdb->postmeta}
						WHERE meta_value REGEXP %s
						ORDER BY meta_id ASC LIMIT %d",
						'[{][a-fA-F0-9]{64}[}]',
						80
					),
					ARRAY_A
				);

				if ( ! $rows ) {
					break;
				}

				$changed = 0;
				foreach ( $rows as $row ) {
					$raw   = isset( $row['meta_value'] ) ? (string) $row['meta_value'] : '';
					$fixed = self::restore_percent_placeholders( $raw );
					if ( $fixed !== $raw ) {
						// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Targeted UPDATE by primary key meta_id.
						$wpdb->query(
							$wpdb->prepare(
								"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d",
								$fixed,
								(int) $row['meta_id']
							)
						);
						// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_value
						$changed++;
					}
				}

				if ( ! $changed ) {
					break;
				}
			}
		}

		$uploads = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : null;
		if ( empty( $uploads['basedir'] ) || ! empty( $uploads['error'] ) ) {
			return;
		}

		$dirs = array(
			trailingslashit( $uploads['basedir'] ) . 'elementor',
			trailingslashit( $uploads['basedir'] ) . 'elementor-pro',
			trailingslashit( $uploads['basedir'] ) . 'elementor_css',
		);

		foreach ( $dirs as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $file ) {
				if ( ! $file->isFile() ) {
					continue;
				}
				$path = $file->getPathname();
				$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
				if ( 'css' !== $ext && 'json' !== $ext && 'html' !== $ext ) {
					continue;
				}
				$contents = file_get_contents( $path );
				if ( false === $contents || '' === $contents ) {
					continue;
				}
				$fixed = self::restore_percent_placeholders( $contents );
				if ( $fixed !== $contents ) {
					file_put_contents( $path, $fixed );
				}
			}
		}
	}

	/**
	 * @param mixed $value
	 * @param array $pairs
	 * @return mixed
	 */
	public static function replace_value( $value, $pairs ) {
		if ( empty( $pairs ) ) {
			if ( is_string( $value ) ) {
				$value = self::restore_percent_placeholders( $value );
				return self::repair_spurious_escapes( $value );
			}
			return self::restore_percent_placeholders( $value );
		}
		return self::walk( $value, $pairs );
	}

	/**
	 * @param mixed $data
	 * @param array $pairs
	 * @return mixed
	 */
	private static function walk( $data, $pairs ) {
		$wrap = 0;
		while ( is_string( $data ) && $wrap < 3 ) {
			if ( ! self::looks_serialized( $data ) ) {
				break;
			}
			$unserialized = self::maybe_unserialize( $data );
			// If unserialize fails, fall through and replace inside the raw string
			// so old domains do not remain in posts/CSS/options.
			if ( false === $unserialized || $unserialized === $data ) {
				break;
			}
			$data = $unserialized;
			$wrap++;
		}

		if ( is_array( $data ) ) {
			foreach ( $data as $key => $item ) {
				if ( is_string( $key ) && self::is_elementor_size_key( $key ) && is_string( $item ) && ! self::string_looks_like_url( $item ) ) {
					$data[ $key ] = self::restore_percent_placeholders( $item );
					continue;
				}
				$data[ $key ] = self::walk( $item, $pairs );
			}
		} elseif ( is_object( $data ) ) {
			if ( $data instanceof __PHP_Incomplete_Class ) {
				return $wrap ? self::reserialize( $data, $wrap ) : $data;
			}
			foreach ( get_object_vars( $data ) as $key => $item ) {
				$data->{$key} = self::walk( $item, $pairs );
			}
		} elseif ( is_string( $data ) ) {
			if ( self::looks_like_permalink_structure( $data ) ) {
				$data = self::restore_percent_placeholders( $data );
			} elseif ( self::string_needs_url_replace( $data, $pairs ) ) {
			$data = self::str_replace_pairs( $data, $pairs );
				$data = self::restore_percent_placeholders( $data );
			} else {
				$data = self::restore_percent_placeholders( $data );
			}
			$data = self::repair_spurious_escapes( $data );
		}

		return $wrap ? self::reserialize( $data, $wrap ) : $data;
	}

	/**
	 * Undo accidental \" / \/ left by botched SQL-literal rewrites (shows as \"DrSEO\" in HTML).
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function repair_spurious_escapes( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		if ( false === strpos( $value, '\\' ) ) {
			return $value;
		}
		// Only touch common JSON/HTML over-escapes — not Windows paths like C:\.
		if ( ! preg_match( '/\\\\["\'\/]/', $value ) ) {
			return $value;
		}
		return str_replace( array( '\\"', "\\'", '\\/' ), array( '"', "'", '/' ), $value );
	}

	/**
	 * Sweep posts/postmeta/options for leftover \" corruption after a bad import.
	 */
	public static function repair_spurious_escapes_sitewide() {
		global $wpdb;

		$targets = array();
		if ( ! empty( $wpdb->posts ) ) {
			foreach ( array( 'post_content', 'post_excerpt', 'post_title' ) as $col ) {
				$targets[] = array( 'table' => $wpdb->posts, 'id' => 'ID', 'col' => $col );
			}
		}
		if ( ! empty( $wpdb->options ) ) {
			$targets[] = array( 'table' => $wpdb->options, 'id' => 'option_id', 'col' => 'option_value' );
		}

		foreach ( $targets as $target ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results(
				"SELECT `{$target['id']}` AS row_id, `{$target['col']}` AS stored_value
				FROM `{$target['table']}`
				WHERE `{$target['col']}` LIKE '%\\\\\"%' OR `{$target['col']}` LIKE '%\\\\/%'
				LIMIT 500",
				ARRAY_A
			);
			if ( ! $rows ) {
				continue;
			}
			foreach ( $rows as $row ) {
				$raw   = isset( $row['stored_value'] ) ? (string) $row['stored_value'] : '';
				$fixed = self::replace_value( $raw, array() );
				if ( ! is_string( $fixed ) || $fixed === $raw ) {
					$fixed = self::repair_spurious_escapes( $raw );
				}
				if ( is_string( $fixed ) && $fixed !== $raw ) {
					$wpdb->update(
						$target['table'],
						array( $target['col'] => $fixed ),
						array( $target['id'] => $row['row_id'] )
					);
				}
			}
		}
	}

	/**
	 * @param string $data
	 * @return bool
	 */
	private static function looks_like_permalink_structure( $data ) {
		if ( ! is_string( $data ) || '' === $data ) {
			return false;
		}

		if ( preg_match( '/%(?:postname|year|monthnum|day|hour|minute|second|author|category|post_id|pagename)%/', $data ) ) {
			return true;
		}

		return (bool) preg_match(
			'/\{[a-fA-F0-9]{64}\}(?:postname|year|monthnum|day|hour|minute|second|author|category|post_id|pagename)\{[a-fA-F0-9]{64}\}/',
			$data
		);
	}

	/**
	 * @param string $data
	 * @param array  $pairs
	 * @return bool
	 */
	private static function string_needs_url_replace( $data, $pairs ) {
		if ( self::looks_like_permalink_structure( $data ) && ! self::string_looks_like_url( $data ) ) {
			return false;
		}
		if ( '' === $data ) {
			return false;
		}

		if ( preg_match( '/^-?\d+(\.\d+)?(px|em|rem|%|vh|vw|pt)?$/i', $data ) ) {
			return false;
		}

		if ( ! self::string_looks_like_url( $data )
			&& preg_match( '/^[\d.\s%pxemremvhvwpt\-]+$/i', $data )
			&& preg_match( '/\d/', $data ) ) {
			return false;
		}

		if ( strlen( $data ) < 4 && ! self::string_looks_like_url( $data ) ) {
			return false;
		}

		foreach ( array_keys( $pairs ) as $old ) {
			if ( '' !== $old && false !== strpos( $data, $old ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string $data
	 * @return bool
	 */
	private static function string_looks_like_url( $data ) {
		return (bool) preg_match( '/https?:|www\.|\/\/[a-z0-9.-]+/i', $data );
	}

	/**
	 * @param string $key
	 * @return bool
	 */
	private static function is_elementor_size_key( $key ) {
		static $keys = null;
		if ( null === $keys ) {
			$keys = array_flip(
				array(
					'size',
					'sizes',
					'width',
					'height',
					'max_width',
					'min_width',
					'max_height',
					'min_height',
					'top',
					'right',
					'bottom',
					'left',
					'gap',
					'row_gap',
					'column_gap',
					'border_radius',
					'border_width',
					'padding',
					'margin',
					'font_size',
					'line_height',
					'letter_spacing',
					'container_width',
					'flex_grow',
					'flex_shrink',
					'opacity',
					'scale',
					'rotate',
					'z_index',
				)
			);
		}
		return isset( $keys[ $key ] );
	}

	/**
	 * @param string $data
	 * @return bool
	 */
	private static function looks_serialized( $data ) {
		$data = ltrim( $data );
		if ( '' === $data ) {
			return false;
		}
		return (bool) preg_match( '/^[aOCsidb]:/', $data );
	}

	/**
	 * @param mixed $data
	 * @param int   $times
	 * @return string
	 */
	private static function reserialize( $data, $times ) {
		while ( $times > 0 ) {
			$data = serialize( $data );
			$times--;
		}
		return $data;
	}

	/**
	 * @param string $url
	 * @return string[]
	 */
	private static function url_forms( $url ) {
		$url    = untrailingslashit( $url );
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
		$forms  = array( $url );
		$hosts  = array();

		if ( $host ) {
			$hosts[] = $host;
			if ( 0 === strpos( $host, 'www.' ) ) {
				$hosts[] = substr( $host, 4 );
			} else {
				$hosts[] = 'www.' . $host;
			}
			$hosts = array_unique( $hosts );
			foreach ( $hosts as $h ) {
				$forms[] = 'https://' . $h . $path;
				$forms[] = 'http://' . $h . $path;
				$forms[] = '//' . $h . $path;
			}
		}

		return array_unique( $forms );
	}

	/**
	 * @param string $host
	 * @return string[]
	 */
	private static function host_forms( $host ) {
		$host  = strtolower( (string) $host );
		$hosts = array( $host );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$hosts[] = substr( $host, 4 );
		} else {
			$hosts[] = 'www.' . $host;
		}

		$port = wp_parse_url( 'http://' . $host, PHP_URL_PORT );
		if ( $port ) {
			$base = preg_replace( '/:\d+$/', '', $host );
			if ( $base ) {
				$hosts[] = $base;
				if ( 0 === strpos( $base, 'www.' ) ) {
					$hosts[] = substr( $base, 4 );
				} else {
					$hosts[] = 'www.' . $base;
				}
			}
		}

		return array_unique( array_filter( $hosts ) );
	}

	/**
	 * @param string $host
	 * @return string[]
	 */
	private static function host_case_variants( $host ) {
		$host = (string) $host;
		return array_unique(
			array(
				$host,
				strtolower( $host ),
				strtoupper( $host ),
				ucfirst( strtolower( $host ) ),
			)
		);
	}

	/**
	 * @param string $old_form
	 * @param string $from
	 * @param string $to
	 * @return string
	 */
	private static function retarget( $old_form, $from, $to ) {
		$parsed  = wp_parse_url( $to );
		$host    = isset( $parsed['host'] ) ? $parsed['host'] : '';
		$path    = isset( $parsed['path'] ) ? $parsed['path'] : '';
		$scheme  = isset( $parsed['scheme'] ) ? $parsed['scheme'] : 'https';

		if ( 0 === strpos( $old_form, '//' ) ) {
			return '//' . $host . $path;
		}

		return $scheme . '://' . $host . $path;
	}

	/**
	 * @param string $data
	 * @param array  $pairs
	 * @return string
	 */
	private static function str_replace_pairs( $data, $pairs ) {
		return str_replace( array_keys( $pairs ), array_values( $pairs ), $data );
	}

	/**
	 * @param string $data
	 * @return mixed
	 */
	private static function maybe_unserialize( $data ) {
		if ( ! is_string( $data ) || strlen( $data ) < 4 ) {
			return false;
		}

		$trim = ltrim( $data );
		$c    = substr( $trim, 0, 1 );
		if ( ! in_array( $c, array( 'a', 'O', 's', 'b', 'i', 'd' ), true ) ) {
			return false;
		}

		$unserialized = @unserialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		if ( false === $unserialized && 'b:0;' !== $data ) {
			return false;
		}

		return $unserialized;
	}

	/**
	 * @param string $table
	 * @return string[]
	 */
	private static function primary_keys( $table ) {
		global $wpdb;

		$rows = $wpdb->get_results( "SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Migration schema probe on a validated table name.
		$keys = array();
		foreach ( (array) $rows as $row ) {
			if ( ! empty( $row['Column_name'] ) ) {
				$keys[] = $row['Column_name'];
			}
		}

		return $keys;
	}

	/**
	 * @param string $table
	 * @return string[]
	 */
	private static function text_columns( $table ) {
		global $wpdb;

		$cols = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Migration schema probe on a validated table name.
		$out  = array();

		foreach ( (array) $cols as $col ) {
			$type = strtolower( $col['Type'] );
			if ( preg_match( '/char|text|blob|binary|json/i', $type ) ) {
				$out[] = $col['Field'];
			}
		}

		return $out;
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
