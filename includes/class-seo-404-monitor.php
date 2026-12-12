<?php
/**
 * Advanced 404 Error Monitor
 *
 * Tracks 404 requests with IP detection (Cloudflare-ready), Referer, User-Agent,
 * File-Type categorization (Pages vs Images vs Assets), Hit counting and One-Click 301 Redirection.
 *
 * @package SeoCoreBest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seo_Core_404_Monitor {

	/**
	 * Table name
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'seo_core_404_logs';
	}

	const BLOCKED_IPS_OPTION = 'seo_core_blocked_ips';
	const BOT_FEED_OPTION    = 'seo_core_bot_feed_ips';
	const CRON_HOOK          = 'seo_core_refresh_bot_feed';

	public function __construct() {
		// Early IP block check (works on shared hosting & behind Cloudflare)
		$this->check_blocked_ip();

		if ( Seo_Core_Options::get( 'enable_404_monitor', 1 ) ) {
			add_action( 'template_redirect', array( $this, 'log_404' ), 99 );
		}

		// Background WP-Cron feed refresh
		add_action( self::CRON_HOOK, array( __CLASS__, 'refresh_bot_feed' ) );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) && '' !== trim( (string) Seo_Core_Options::get( 'autoban_feed_url', '' ) ) ) {
			wp_schedule_event( time() + 60, 'twicedaily', self::CRON_HOOK );
		}

		if ( is_admin() ) {
			add_action( 'wp_ajax_seo_core_export_banned_ips', array( $this, 'ajax_export_banned_ips' ) );
			add_action( 'wp_ajax_seo_core_refresh_bot_feed', array( $this, 'ajax_refresh_bot_feed' ) );
		}
	}

	/**
	 * Check if IP is in Whitelist or is a verified search engine bot
	 */
	public static function is_whitelisted_ip( $ip, $user_agent = '' ) {
		if ( '127.0.0.1' === $ip || '::1' === $ip ) {
			return true;
		}
		if ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
			return true;
		}
		$wl_raw = (string) Seo_Core_Options::get( 'autoban_whitelist_ips', '' );
		if ( ! empty( $wl_raw ) ) {
			$wl = array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $wl_raw ) ) );
			if ( in_array( $ip, $wl, true ) ) {
				return true;
			}
		}
		// Verified major search bots (Googlebot / YandexBot / Bingbot)
		if ( ! empty( $user_agent ) && preg_match( '/(Googlebot|YandexBot|YandexMobileBot|bingbot)/i', $user_agent ) ) {
			$host = @gethostbyaddr( $ip );
			if ( $host && preg_match( '/\.(googlebot\.com|google\.com|yandex\.(ru|net|com)|search\.msn\.com)$/i', $host ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Block requests from banned IPs as early as possible (403 Forbidden)
	 */
	public function check_blocked_ip() {
		if ( is_admin() || wp_doing_cron() ) {
			return;
		}
		$ip = self::get_client_ip();
		if ( empty( $ip ) ) {
			return;
		}

		$ua = ! empty( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( self::is_whitelisted_ip( $ip, $ua ) ) {
			return;
		}

		$blocked = self::get_blocked_ips();
		if ( isset( $blocked[ $ip ] ) ) {
			$expires = intval( $blocked[ $ip ]['expires_at'] ?? 0 );
			if ( $expires > 0 && time() > $expires ) {
				unset( $blocked[ $ip ] );
				update_option( self::BLOCKED_IPS_OPTION, $blocked, true );
			} else {
				$blocked[ $ip ]['hits_blocked'] = intval( $blocked[ $ip ]['hits_blocked'] ?? 0 ) + 1;
				update_option( self::BLOCKED_IPS_OPTION, $blocked, true );

				status_header( 403 );
				header( 'X-Robots-Tag: noindex, nofollow', true );
				header( 'Content-Type: text/plain; charset=utf-8' );
				exit( '403 Forbidden - Your IP (' . esc_html( $ip ) . ') is blocked.' );
			}
		}

		// Check cached local bot feed (0 network requests on frontend)
		$feed_ips = get_option( self::BOT_FEED_OPTION, array() );
		if ( is_array( $feed_ips ) && isset( $feed_ips[ $ip ] ) ) {
			status_header( 403 );
			header( 'X-Robots-Tag: noindex, nofollow', true );
			header( 'Content-Type: text/plain; charset=utf-8' );
			exit( '403 Forbidden - Bot Feed Block.' );
		}
	}

	/**
	 * Get all blocked IPs
	 *
	 * @return array
	 */
	public static function get_blocked_ips() {
		$ips = get_option( self::BLOCKED_IPS_OPTION, array() );
		return is_array( $ips ) ? $ips : array();
	}

	/**
	 * Check if IP is blocked
	 *
	 * @param string $ip
	 * @return bool
	 */
	public static function is_ip_blocked( $ip ) {
		$ips = self::get_blocked_ips();
		return isset( $ips[ $ip ] );
	}

	/**
	 * Ban an IP address (with self-lockout & whitelist protection)
	 *
	 * @param string $ip
	 * @param string $reason
	 * @param string $duration '24h'|'7d'|'forever'
	 * @return bool|WP_Error
	 */
	public static function ban_ip( $ip, $reason = '', $duration = 'forever' ) {
		$ip = trim( $ip );
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return new WP_Error( 'invalid_ip', 'Некорректный IP-адрес.' );
		}
		if ( '127.0.0.1' === $ip || '::1' === $ip ) {
			return new WP_Error( 'localhost_ip', 'Нельзя заблокировать локальный IP.' );
		}
		if ( $ip === self::get_client_ip() ) {
			return new WP_Error( 'self_ip', 'Защита от самоблокировки: нельзя забанить ваш собственный текущий IP (' . $ip . ').' );
		}

		$expires_at = 0;
		if ( '24h' === $duration ) {
			$expires_at = time() + DAY_IN_SECONDS;
		} elseif ( '7d' === $duration ) {
			$expires_at = time() + ( 7 * DAY_IN_SECONDS );
		}

		$ips = self::get_blocked_ips();
		$ips[ $ip ] = array(
			'reason'       => sanitize_text_field( mb_substr( $reason, 0, 200 ) ),
			'date'         => current_time( 'mysql' ),
			'expires_at'   => $expires_at,
			'hits_blocked' => intval( $ips[ $ip ]['hits_blocked'] ?? 0 ),
		);
		update_option( self::BLOCKED_IPS_OPTION, $ips, true );
		return true;
	}

	/**
	 * Background WP-Cron: refresh cached bad IP feed (<= 3s timeout)
	 */
	public static function refresh_bot_feed() {
		$feed_url = trim( (string) Seo_Core_Options::get( 'autoban_feed_url', '' ) );
		if ( empty( $feed_url ) ) {
			return new WP_Error( 'no_feed', 'URL фида не задан.' );
		}

		$resp = wp_remote_get( $feed_url, array( 'timeout' => 3 ) );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		if ( 200 !== wp_remote_retrieve_response_code( $resp ) ) {
			return new WP_Error( 'http_err', 'HTTP ' . wp_remote_retrieve_response_code( $resp ) );
		}

		$body = wp_remote_retrieve_body( $resp );
		$list = json_decode( $body, true );
		if ( ! is_array( $list ) ) {
			$list = preg_split( '/[\r\n,;]+/', $body );
		}

		$map = array();
		foreach ( $list as $item ) {
			$ip = trim( (string) $item );
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				$map[ $ip ] = 1;
			}
		}

		update_option( self::BOT_FEED_OPTION, $map, true );
		update_option( 'seo_core_bot_feed_updated', current_time( 'mysql' ), false );
		return count( $map );
	}

	/**
	 * AJAX: manual refresh of bot feed
	 */
	public function ajax_refresh_bot_feed() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_admin_action', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}
		$res = self::refresh_bot_feed();
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( $res->get_error_message() );
		}
		wp_send_json_success( 'Фид обновлён! Загружено IP: ' . intval( $res ) );
	}

	/**
	 * AJAX: Export banned IPs (TXT, JSON, Nginx, Cloudflare)
	 */
	public function ajax_export_banned_ips() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_admin_action', 'nonce', false ) ) {
			wp_die( 'Нет доступа.' );
		}
		$format  = sanitize_key( $_GET['format'] ?? 'txt' );
		$blocked = self::get_blocked_ips();
		$ips     = array_keys( $blocked );
		$fname   = 'seo-core-banned-ips-' . date( 'Y-m-d' );

		if ( 'json' === $format ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $fname . '.json"' );
			echo wp_json_encode( $blocked, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
			exit;
		}
		if ( 'nginx' === $format ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $fname . '-nginx.conf"' );
			foreach ( $ips as $ip ) {
				echo "deny {$ip};\n";
			}
			exit;
		}
		if ( 'cloudflare' === $format ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $fname . '-cf-expr.txt"' );
			if ( ! empty( $ips ) ) {
				echo '(ip.src in {' . implode( ' ', $ips ) . '})';
			}
			exit;
		}

		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $fname . '.txt"' );
		echo implode( "\n", $ips );
		exit;
	}

	/**
	 * Unban an IP address
	 *
	 * @param string $ip
	 */
	public static function unban_ip( $ip ) {
		$ips = self::get_blocked_ips();
		if ( isset( $ips[ $ip ] ) ) {
			unset( $ips[ $ip ] );
			update_option( self::BLOCKED_IPS_OPTION, $ips, true );
		}
	}

	/**
	 * Clear all blocked IPs
	 */
	public static function clear_blocked_ips() {
		update_option( self::BLOCKED_IPS_OPTION, array(), true );
	}

	/**
	 * Create database table if not exists
	 */
	public static function install_table() {
		global $wpdb;
		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			uri varchar(500) NOT NULL,
			file_type varchar(20) NOT NULL DEFAULT 'page',
			ip_address varchar(45) NOT NULL DEFAULT '',
			referer varchar(500) NOT NULL DEFAULT '',
			user_agent varchar(300) NOT NULL DEFAULT '',
			hits bigint(20) unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			last_accessed datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY uri (uri(191)),
			KEY file_type (file_type),
			KEY last_accessed (last_accessed),
			KEY hits (hits)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Intercept 404 request and log details
	 */
	public function log_404() {
		if ( ! is_404() || is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}

		$request_uri = $_SERVER['REQUEST_URI'];
		$parsed_path = wp_parse_url( $request_uri, PHP_URL_PATH );
		if ( empty( $parsed_path ) ) {
			$parsed_path = '/';
		}

		$file_type = self::detect_file_type( $parsed_path );

		// Skip images if disabled in settings
		if ( 'image' === $file_type && ! Seo_Core_Options::get( 'log_404_images', 1 ) ) {
			return;
		}

		// Skip common favicon / robots / sitemap noise if desired or keep clean
		$clean_uri  = '/' . ltrim( $parsed_path, '/' );
		$ip         = self::get_client_ip();
		$referer    = ! empty( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$user_agent = ! empty( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		// Instant scanner / exploit / non-WP probe protection (never logged into 404 table)
		$probe_reason = self::is_scanner_probe( $clean_uri, $user_agent );
		if ( false !== $probe_reason ) {
			if ( ! self::is_whitelisted_ip( $ip, $user_agent ) && ( Seo_Core_Options::get( 'autoban_scanners_instant', 1 ) || Seo_Core_Options::get( 'autoban_enabled', 0 ) ) ) {
				$duration = Seo_Core_Options::get( 'autoban_duration', '24h' );
				self::ban_ip( $ip, 'Auto: ' . $probe_reason . ' (' . mb_substr( $clean_uri, 0, 120 ) . ')', $duration );
				status_header( 403 );
				exit( '403 Forbidden' );
			}
			return;
		}

		// Auto-Ban rate limit checks (only if enabled & IP is not whitelisted)
		if ( Seo_Core_Options::get( 'autoban_enabled', 0 ) && ! self::is_whitelisted_ip( $ip, $user_agent ) ) {
			$duration  = Seo_Core_Options::get( 'autoban_duration', '24h' );
			$threshold = max( 3, intval( Seo_Core_Options::get( 'autoban_404_threshold', 15 ) ) );
			$rate_key  = 'seo_core_404_rate_' . md5( $ip );
			$rate_cnt  = intval( get_transient( $rate_key ) ) + 1;
			set_transient( $rate_key, $rate_cnt, 5 * MINUTE_IN_SECONDS );

			if ( $rate_cnt >= $threshold ) {
				$should_ban = true;
				$endpoint   = trim( (string) Seo_Core_Options::get( 'autoban_check_endpoint', '' ) );
				if ( ! empty( $endpoint ) ) {
					$ep_cache_key = 'seo_core_ep_chk_' . md5( $ip );
					$cached_ep    = get_transient( $ep_cache_key );
					if ( false === $cached_ep ) {
						$ep_url = add_query_arg( 'ip', $ip, $endpoint );
						$ep_res = wp_remote_get( $ep_url, array( 'timeout' => 1 ) );
						if ( is_wp_error( $ep_res ) || 200 !== wp_remote_retrieve_response_code( $ep_res ) ) {
							// Network error: cache for 1 hour so we do not hammer down host
							set_transient( $ep_cache_key, 'error', HOUR_IN_SECONDS );
							$should_ban = true;
						} else {
							$ep_body = json_decode( wp_remote_retrieve_body( $ep_res ), true );
							$verdict = ! empty( $ep_body['block'] ) || ! empty( $ep_body['is_bot'] ) ? 'ban' : 'allow';
							set_transient( $ep_cache_key, $verdict, DAY_IN_SECONDS );
							$should_ban = ( 'ban' === $verdict );
						}
					} else {
						$should_ban = ( 'allow' !== $cached_ep );
					}
				}
				if ( $should_ban ) {
					self::ban_ip( $ip, 'Auto: ' . $rate_cnt . 'x 404 / 5m', $duration );
				}
			}
		}

		// Hide bots / crawlers / empty-UA requests and JS /null /undefined noise from 404 log
		if ( Seo_Core_Options::get( 'hide_bots_from_404', 1 ) ) {
			if ( preg_match( '#/(?:null|undefined)/?$#i', $clean_uri ) ) {
				return;
			}
			$site_host   = wp_parse_url( home_url(), PHP_URL_HOST );
			$is_internal = ( ! empty( $referer ) && ! empty( $site_host ) && false !== stripos( $referer, $site_host ) );
			if ( ! $is_internal && self::is_bot_user_agent( $user_agent ) ) {
				return;
			}
		}

		// Ignore 404 patterns (do not write noisy scanner/system URLs to 404 table)
		$ignore_raw = (string) Seo_Core_Options::get( 'ignore_404_patterns', '' );
		if ( ! empty( $ignore_raw ) ) {
			$patterns = array_filter( array_map( 'trim', preg_split( '/[\r\n]+/', $ignore_raw ) ) );
			foreach ( $patterns as $pat ) {
				if ( false !== strpos( $pat, '*' ) ) {
					$regex = '#' . str_replace( '\*', '.*', preg_quote( $pat, '#' ) ) . '#i';
					if ( @preg_match( $regex, $clean_uri ) ) {
						return;
					}
				} elseif ( false !== stripos( $clean_uri, $pat ) ) {
					return;
				}
			}
		}

		// Trim lengths to fit schema
		$referer    = mb_substr( $referer, 0, 500 );
		$user_agent = mb_substr( $user_agent, 0, 300 );

		global $wpdb;
		$table = self::get_table_name();

		// Check if table exists
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) {
			self::install_table();
		}

		// Insert or increment hits on duplicate URI
		$query = "INSERT INTO {$table} (uri, file_type, ip_address, referer, user_agent, hits, created_at, last_accessed)
				  VALUES (%s, %s, %s, %s, %s, 1, NOW(), NOW())
				  ON DUPLICATE KEY UPDATE 
				      hits = hits + 1, 
				      last_accessed = NOW(), 
				      ip_address = VALUES(ip_address), 
				      referer = VALUES(referer), 
				      user_agent = VALUES(user_agent),
				      file_type = VALUES(file_type)";

		$wpdb->query( $wpdb->prepare( $query, $clean_uri, $file_type, $ip, $referer, $user_agent ) );
	}

	/**
	 * Detect file type based on extension
	 *
	 * @param string $path
	 * @return string 'page'|'image'|'asset'|'other'
	 */
	public static function detect_file_type( $path ) {
		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

		if ( empty( $ext ) || in_array( $ext, array( 'html', 'htm', 'php' ), true ) ) {
			return 'page';
		}

		if ( in_array( $ext, array( 'jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'avif', 'ico', 'bmp', 'tiff' ), true ) ) {
			return 'image';
		}

		if ( in_array( $ext, array( 'css', 'js', 'map', 'woff', 'woff2', 'ttf', 'eot', 'otf' ), true ) ) {
			return 'asset';
		}

		return 'other';
	}

	/**
	 * Get real client IP address (Cloudflare, Proxy and direct support)
	 *
	 * @return string
	 */
	public static function get_client_ip() {
		$remote_addr     = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
		$trusted_raw     = (string) Seo_Core_Options::get( 'autoban_trusted_proxies', '' );
		$trust_forwarded = true;

		if ( '' !== trim( $trusted_raw ) ) {
			$trusted_list    = array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $trusted_raw ) ) );
			$trust_forwarded = in_array( $remote_addr, $trusted_list, true );
		}

		$ip_keys = $trust_forwarded
			? array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP', 'REMOTE_ADDR' )
			: array( 'REMOTE_ADDR' );

		foreach ( $ip_keys as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				$raw_ip = $_SERVER[ $key ];
				// If multiple IPs (X-Forwarded-For: client, proxy1, proxy2), take first
				if ( false !== strpos( $raw_ip, ',' ) ) {
					$parts  = explode( ',', $raw_ip );
					$raw_ip = trim( $parts[0] );
				}

				$filtered = filter_var( $raw_ip, FILTER_VALIDATE_IP );
				if ( false !== $filtered ) {
					return $filtered;
				}
			}
		}

		return '127.0.0.1';
	}

	/**
	 * Get logs with pagination and filters
	 *
	 * @param array $args
	 * @return array
	 */
	public static function get_logs( $args = array() ) {
		global $wpdb;
		$table = self::get_table_name();

		$defaults = array(
			'paged'        => 1,
			'per_page'     => 50,
			'file_type'    => '',
			'referer_type' => '',
			'ua_type'      => '',
			'search'       => '',
			'orderby'      => 'last_accessed',
			'order'        => 'DESC',
		);
		$r = wp_parse_args( $args, $defaults );

		$where = array( '1=1' );
		$values = array();

		if ( ! empty( $r['file_type'] ) && 'all' !== $r['file_type'] ) {
			$where[] = 'file_type = %s';
			$values[] = sanitize_text_field( $r['file_type'] );
		}

		if ( 'internal' === $r['referer_type'] ) {
			$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			$where[]  = 'referer LIKE %s';
			$values[] = '%' . $wpdb->esc_like( $host ) . '%';
		}

		if ( 'bots' === $r['ua_type'] ) {
			$where[] = "user_agent REGEXP 'bot|crawl|spider|slurp|curl|python|wget|scan|nikto|ahrefs|semrush'";
		}

		// Hide entries whose IPs are currently banned
		if ( empty( $r['include_banned'] ) ) {
			$blocked_ips = array_keys( self::get_blocked_ips() );
			if ( ! empty( $blocked_ips ) ) {
				$placeholders = implode( ',', array_fill( 0, count( $blocked_ips ), '%s' ) );
				$where[]      = "ip_address NOT IN ({$placeholders})";
				$values       = array_merge( $values, $blocked_ips );
			}
		}

		if ( ! empty( $r['search'] ) ) {
			$search_like = '%' . $wpdb->esc_like( trim( $r['search'] ) ) . '%';
			$where[]     = '(uri LIKE %s OR ip_address LIKE %s OR referer LIKE %s OR user_agent LIKE %s)';
			$values[]    = $search_like;
			$values[]    = $search_like;
			$values[]    = $search_like;
			$values[]    = $search_like;
		}

		$where_sql = implode( ' AND ', $where );

		// Ordering
		$valid_orderby = array( 'last_accessed', 'hits', 'created_at', 'uri' );
		$orderby = in_array( $r['orderby'], $valid_orderby, true ) ? $r['orderby'] : 'last_accessed';
		$order   = ( 'ASC' === strtoupper( $r['order'] ) ) ? 'ASC' : 'DESC';

		$offset = ( max( 1, intval( $r['paged'] ) ) - 1 ) * intval( $r['per_page'] );
		$limit  = intval( $r['per_page'] );

		// Count total
		$count_query = "SELECT COUNT(id) FROM {$table} WHERE {$where_sql}";
		if ( ! empty( $values ) ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( $count_query, $values ) );
		} else {
			$total = (int) $wpdb->get_var( $count_query );
		}

		// Items query
		$items_query = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT {$limit} OFFSET {$offset}";
		if ( ! empty( $values ) ) {
			$items = $wpdb->get_results( $wpdb->prepare( $items_query, $values ), ARRAY_A );
		} else {
			$items = $wpdb->get_results( $items_query, ARRAY_A );
		}

		return array(
			'items'       => $items,
			'total'       => $total,
			'total_pages' => ceil( $total / $limit ),
		);
	}

	/**
	 * Get total stats (total hits, unique URLs, images count, pages count)
	 *
	 * @return array
	 */
	public static function get_stats() {
		global $wpdb;
		$table = self::get_table_name();

		if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) {
			return array(
				'total_urls'  => 0,
				'total_hits'  => 0,
				'pages_count' => 0,
				'images_count'=> 0,
				'assets_count'=> 0,
			);
		}

		$stats = $wpdb->get_row( "SELECT 
			COUNT(id) as total_urls, 
			COALESCE(SUM(hits), 0) as total_hits,
			SUM(CASE WHEN file_type = 'page' THEN 1 ELSE 0 END) as pages_count,
			SUM(CASE WHEN file_type = 'image' THEN 1 ELSE 0 END) as images_count,
			SUM(CASE WHEN file_type = 'asset' THEN 1 ELSE 0 END) as assets_count
		FROM {$table}", ARRAY_A );

		return $stats ? $stats : array(
			'total_urls'  => 0,
			'total_hits'  => 0,
			'pages_count' => 0,
			'images_count'=> 0,
			'assets_count'=> 0,
		);
	}

	/**
	 * Delete a single log entry
	 *
	 * @param int $id
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;
		$table = self::get_table_name();
		return (bool) $wpdb->delete( $table, array( 'id' => intval( $id ) ), array( '%d' ) );
	}

	/**
	 * Clear all 404 logs
	 *
	 * @return bool
	 */
	public static function clear_all() {
		global $wpdb;
		$table = self::get_table_name();
		return (bool) $wpdb->query( "TRUNCATE TABLE {$table}" );
	}

	/**
	 * Detect vulnerability scanner / exploit / non-WordPress probe by URI or User-Agent
	 *
	 * @param string $clean_uri
	 * @param string $user_agent
	 * @return string|false Reason string if scanner detected, false otherwise
	 */
	public static function is_scanner_probe( $clean_uri, $user_agent = '' ) {
		$path_lower = strtolower( (string) $clean_uri );

		// 1. Dangerous / non-WP extensions hitting 404 (real visitors never request missing .php/.sql/.env/.bak files)
		if ( preg_match( '/\.(?:php[0-9]?|phtml|phar|asp|aspx|jsp|cgi|pl|py|sh|bat|sql|sqlite3?|db|bak|old|orig|save|swp|swo|tar|gz|tgz|zip|rar|7z|ini|conf|env|log|yml|yaml|toml|key|pem|crt)$/i', $path_lower ) ) {
			return 'non-WP/exploit file';
		}

		// 2. Known exploit / config / scanner path fragments
		$scanner_paths = array(
			'.env', '.git', '.svn', '.hg', '.aws', '.ssh', '.vscode', '.idea', '.ds_store',
			'wp-config', 'xmlrpc.php', 'wlwmanifest.xml', 'phpmyadmin', 'pma/', 'adminer',
			'phpunit', 'vendor/', 'node_modules/', 'cgi-bin', 'boaform', 'thinkphp',
			'actuator', 'autodiscover', 'owa/', 'ecp/', 'solr', 'jenkins', 'sftp-config',
			'credentials.json', 'aws-credentials', 'firebase-credentials', 'claude_desktop_config',
			'terraform.tfstate', 'phpinfo', 'webshell', 'backdoor', 'eval-stdin', 'passwd',
			'etc/shadow', 'proc/self', '../', '/alfa', '/wso', '/c99', '/r57', '/b374k',
			'/shell', '/uploadify', '/filemanager', '/elfinder', '/kcfinder', '/fckeditor',
			'wp-content/uploads/wp', 'wp-includes/wlwmanifest', 'license.txt', 'readme.html',
			'/horizon', '/telescope', '/filament', '/_ignition', '/debug-bar',
			'/admin/orders', '/admin/reports', '/admin/products', '/admin/users', '/admin/dashboard', '/admin/settings',
		);
		foreach ( $scanner_paths as $sp ) {
			if ( false !== strpos( $path_lower, $sp ) ) {
				return 'scanner path';
			}
		}

		// Точные сканерные маршруты Laravel / чужих CMS (чтобы не цеплять возможные подстроки в статьях)
		if ( in_array( rtrim( $path_lower, '/' ), array( '/pulse', '/nova', '/admin', '/administrator', '/manager', '/backend', '/graphql', '/swagger', '/api-docs' ), true ) ) {
			return 'scanner route';
		}

		// 3. Exploit / script scanner User-Agents (outside search engine whitelist)
		if ( ! empty( $user_agent ) ) {
			$ua_lower   = strtolower( (string) $user_agent );
			$bad_agents = array(
				'sqlmap', 'nikto', 'wpscan', 'nuclei', 'nessus', 'masscan', 'zgrab',
				'dirbuster', 'gobuster', 'ffuf', 'feroxbuster', 'acunetix', 'netsparker',
				'burp', 'python-requests', 'python-urllib', 'aiohttp', 'httpx',
				'go-http-client', 'curl/', 'wget/', 'libwww-perl', 'scrapy', 'okhttp',
				'apache-httpclient',
			);
			foreach ( $bad_agents as $ba ) {
				if ( false !== strpos( $ua_lower, $ba ) ) {
					return 'scanner UA';
				}
			}
		}

		return false;
	}

	/**
	 * Detect bot/crawler or empty User-Agent for filtering out noise from 404 log
	 *
	 * @param string $user_agent
	 * @return bool
	 */
	public static function is_bot_user_agent( $user_agent ) {
		$ua = trim( (string) $user_agent );
		if ( '' === $ua ) {
			return true;
		}
		return (bool) preg_match( '/(bot|crawl|spider|slurp|mediapartners|ahrefs|semrush|mj12|dotbot|blex|bytespider|petalbot|gptbot|claudebot|ccbot|amazonbot|dataforseo|serpstat|barkrowler|megaindex|headlesschrome|phantomjs|python|curl|wget|go-http-client|libwww-perl|scrapy|java\/|okhttp|facebookexternalhit|meta-externalagent|meta-externalfetcher|meta-webindexer|vkshare|telegrambot|whatsapp|bingpreview|yandex|google)/i', $ua );
	}

	/**
	 * Purge already logged bot/scanner 404 entries from the database
	 *
	 * @return int Number of deleted rows
	 */
	public static function purge_bots_and_scanners() {
		global $wpdb;
		$table = self::get_table_name();
		$rows  = $wpdb->get_results( "SELECT id, uri, referer, user_agent FROM {$table}", ARRAY_A );
		if ( empty( $rows ) || ! is_array( $rows ) ) {
			return 0;
		}

		$site_host  = wp_parse_url( home_url(), PHP_URL_HOST );
		$delete_ids = array();

		foreach ( $rows as $row ) {
			$uri = (string) ( $row['uri'] ?? '' );
			$ua  = (string) ( $row['user_agent'] ?? '' );
			$ref = (string) ( $row['referer'] ?? '' );

			$is_internal = ( '' !== $ref && ! empty( $site_host ) && false !== stripos( $ref, $site_host ) );
			if ( preg_match( '#/(?:null|undefined)/?$#i', $uri ) || false !== self::is_scanner_probe( $uri, $ua ) || ( ! $is_internal && self::is_bot_user_agent( $ua ) ) ) {
				$delete_ids[] = intval( $row['id'] );
			}
		}

		if ( empty( $delete_ids ) ) {
			return 0;
		}

		$deleted = 0;
		foreach ( array_chunk( $delete_ids, 500 ) as $chunk ) {
			$ids_sql  = implode( ',', $chunk );
			$deleted += (int) $wpdb->query( "DELETE FROM {$table} WHERE id IN ({$ids_sql})" );
		}

		return $deleted;
	}
}
