<?php
/**
 * 301/302 Redirections Engine
 *
 * @package SeoCoreBest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seo_Core_Redirects {

	/**
	 * Redirections table name
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'seo_core_redirects';
	}

	public function __construct() {
		if ( Seo_Core_Options::get( 'enable_redirects', 1 ) ) {
			add_action( 'template_redirect', array( $this, 'handle_redirect' ), 1 );
			add_action( 'wp_footer', array( $this, 'render_quick_redirect_modal' ), 1001 );
			add_action( 'wp_ajax_seo_core_quick_redirect', array( $this, 'ajax_quick_redirect' ) );
			add_action( 'wp_trash_post', array( $this, 'on_trash_post' ) );
			add_action( 'before_delete_post', array( $this, 'on_trash_post' ) );
			add_action( 'post_updated', array( $this, 'on_slug_changed' ), 10, 3 );
		}
		if ( is_admin() ) {
			add_action( 'admin_notices', array( $this, 'render_trash_redirect_notice' ) );
			add_action( 'wp_ajax_seo_core_trash_redirect_create', array( $this, 'ajax_trash_redirect_create' ) );
			add_action( 'wp_ajax_seo_core_trash_redirect_dismiss', array( $this, 'ajax_trash_redirect_dismiss' ) );

			add_action( 'wp_ajax_seo_core_redirects_count_low_hits', array( $this, 'ajax_count_low_hits' ) );
			add_action( 'wp_ajax_seo_core_redirects_export_zero', array( $this, 'ajax_export_zero' ) );
			add_action( 'wp_ajax_seo_core_redirects_delete_zero_batch', array( $this, 'ajax_delete_zero_batch' ) );
			add_action( 'wp_ajax_seo_core_redirects_check_batch', array( $this, 'ajax_check_batch' ) );
			add_action( 'wp_ajax_seo_core_redirects_collapse_chain', array( $this, 'ajax_collapse_chain' ) );
			add_action( 'wp_ajax_seo_core_redirects_collapse_all_chains', array( $this, 'ajax_collapse_all_chains' ) );
		}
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
			url_from varchar(500) NOT NULL,
			url_to text NOT NULL,
			match_type varchar(20) NOT NULL DEFAULT 'exact',
			redirect_code smallint(4) NOT NULL DEFAULT 301,
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'active',
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			last_accessed datetime DEFAULT NULL,
			PRIMARY KEY (id),
			KEY status (status),
			KEY url_from (url_from(191))
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Intercept incoming request and execute 301/302 redirection if matched
	 */
	public function handle_redirect() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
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

		// Normalize query parameters (strip srsltid, utm_*, fbclid, gclid, etc.)
		$raw_query       = wp_parse_url( $request_uri, PHP_URL_QUERY );
		$normalized_uri  = $parsed_path;
		if ( ! empty( $raw_query ) ) {
			parse_str( $raw_query, $q_params );
			$ignore_raw = (string) Seo_Core_Options::get( 'redirect_ignore_query_params', '' );
			$ignore_arr = array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $ignore_raw ) ) );
			foreach ( $ignore_arr as $ig_key ) {
				unset( $q_params[ $ig_key ] );
			}
			if ( ! empty( $q_params ) ) {
				$normalized_uri .= '?' . http_build_query( $q_params );
			}
		}

		$clean_path      = trim( $parsed_path, '/' );
		$clean_norm_path = trim( $normalized_uri, '/' );

		global $wpdb;
		$table = self::get_table_name();

		// Check if table exists
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) {
			return;
		}

		// 1. Exact match check (fastest)
		// Try matching normalized URI (with remaining query params) and clean path (with/without slashes)
		$exact_candidates = array(
			$clean_norm_path,
			'/' . $clean_norm_path,
			$clean_path,
			$clean_path . '/',
			'/' . $clean_path,
			'/' . $clean_path . '/',
		);
		$exact_candidates = array_unique( $exact_candidates );
		$placeholders     = implode( ',', array_fill( 0, count( $exact_candidates ), '%s' ) );

		$query = $wpdb->prepare(
			"SELECT id, url_to, redirect_code, match_type FROM {$table} 
			 WHERE status = 'active' AND match_type = 'exact' AND url_from IN ($placeholders) 
			 ORDER BY id DESC LIMIT 1",
			$exact_candidates
		);

		$match = $wpdb->get_row( $query, ARRAY_A );

		// 2. Regex match check if exact match not found
		if ( ! $match ) {
			$regex_rules = $wpdb->get_results(
				"SELECT id, url_from, url_to, redirect_code FROM {$table} 
				 WHERE status = 'active' AND match_type = 'regex' 
				 ORDER BY id ASC LIMIT 100",
				ARRAY_A
			);

			if ( ! empty( $regex_rules ) ) {
				foreach ( $regex_rules as $rule ) {
					$pattern = $rule['url_from'];
					// Add delimiters if missing
					if ( substr( $pattern, 0, 1 ) !== '/' && substr( $pattern, 0, 1 ) !== '#' ) {
						$pattern = '#' . $pattern . '#i';
					}

					if ( @preg_match( $pattern, $parsed_path ) || @preg_match( $pattern, $clean_path ) ) {
						$match = $rule;
						break;
					}
				}
			}
		}

		// 3. Contains match check
		if ( ! $match ) {
			$contains_rules = $wpdb->get_results(
				"SELECT id, url_from, url_to, redirect_code FROM {$table} 
				 WHERE status = 'active' AND match_type = 'contains' 
				 ORDER BY id ASC LIMIT 50",
				ARRAY_A
			);

			if ( ! empty( $contains_rules ) ) {
				foreach ( $contains_rules as $rule ) {
					if ( false !== stripos( $parsed_path, $rule['url_from'] ) ) {
						$match = $rule;
						break;
					}
				}
			}
		}

		// Execute redirect
		if ( $match && ! empty( $match['url_to'] ) ) {
			$dest_url = trim( $match['url_to'] );
			$code     = ! empty( $match['redirect_code'] ) ? intval( $match['redirect_code'] ) : 301;

			// If destination is relative, prepend home_url
			if ( 0 !== strpos( $dest_url, 'http://' ) && 0 !== strpos( $dest_url, 'https://' ) ) {
				$dest_url = home_url( '/' . ltrim( $dest_url, '/' ) );
			}

			// Prevent redirect loops
			$dest_path = wp_parse_url( $dest_url, PHP_URL_PATH );
			if ( untrailingslashit( $dest_path ) === untrailingslashit( $parsed_path ) ) {
				return;
			}

			// Record hits
			if ( Seo_Core_Options::get( 'keep_redirect_stats', 1 ) ) {
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$table} SET hits = hits + 1, last_accessed = NOW() WHERE id = %d",
						$match['id']
					)
				);
			}

			wp_redirect( $dest_url, $code );
			exit;
		}

		// 404 Fallback if enabled
		if ( is_404() && Seo_Core_Options::get( 'redirect_fallback_404', 0 ) ) {
			$fallback = Seo_Core_Options::get( 'redirect_fallback_url', '' );
			if ( ! empty( $fallback ) ) {
				wp_redirect( $fallback, 301 );
				exit;
			}
		}
	}

	/**
	 * Add or update single redirection
	 *
	 * @param string $from
	 * @param string $to
	 * @param int    $code
	 * @param string $type
	 * @return int|false
	 */
	public static function add( $from, $to, $code = 301, $type = 'exact' ) {
		global $wpdb;
		$table = self::get_table_name();

		$from = trim( $from );
		$to   = trim( $to );

		if ( empty( $from ) || empty( $to ) ) {
			return false;
		}

		$result = $wpdb->insert(
			$table,
			array(
				'url_from'      => $from,
				'url_to'        => $to,
				'match_type'    => in_array( $type, array( 'exact', 'regex', 'contains' ) ) ? $type : 'exact',
				'redirect_code' => intval( $code ),
				'status'        => 'active',
				'hits'          => 0,
				'created_at'    => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
		);

		return $result ? $wpdb->insert_id : false;
	}

	/**
	 * Delete a redirection by ID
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
	 * Bulk import redirections in batches
	 *
	 * @param array $items Array of arrays ['from', 'to', 'code', 'type', 'hits', 'status']
	 * @return int Number of inserted rows
	 */
	public static function bulk_import( array $items ) {
		global $wpdb;
		$table = self::get_table_name();
		self::install_table();

		if ( empty( $items ) ) {
			return 0;
		}

		$inserted = 0;
		$batch_size = 200;
		$chunks = array_chunk( $items, $batch_size );

		foreach ( $chunks as $chunk ) {
			$values = array();
			$placeholders = array();

			foreach ( $chunk as $row ) {
				$from   = trim( $row['from'] );
				$to     = trim( $row['to'] );
				$code   = isset( $row['code'] ) ? intval( $row['code'] ) : 301;
				$type   = isset( $row['type'] ) ? $row['type'] : 'exact';
				$hits   = isset( $row['hits'] ) ? intval( $row['hits'] ) : 0;
				$status = isset( $row['status'] ) ? $row['status'] : 'active';

				if ( empty( $from ) || empty( $to ) ) {
					continue;
				}

				$placeholders[] = "(%s, %s, %s, %d, %d, %s, NOW())";
				$values[]       = $from;
				$values[]       = $to;
				$values[]       = $type;
				$values[]       = $code;
				$values[]       = $hits;
				$values[]       = $status;
			}

			if ( ! empty( $placeholders ) ) {
				$query = "INSERT INTO {$table} (url_from, url_to, match_type, redirect_code, hits, status, created_at) VALUES " . implode( ', ', $placeholders );
				$wpdb->query( $wpdb->prepare( $query, $values ) );
				$inserted += count( $placeholders );
			}
		}

		return $inserted;
	}

	/**
	 * Get total count
	 *
	 * @return int
	 */
	public static function get_count() {
		global $wpdb;
		$table = self::get_table_name();
		return (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table}" );
	}

	/**
	 * Add "Redirect this page" button to WordPress Admin Bar on Frontend
	 *
	 * @param WP_Admin_Bar $wp_admin_bar
	 */
	public function add_admin_bar_menu( $wp_admin_bar ) {
		if ( is_admin() || ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$request_uri = ! empty( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
		$clean_path  = ltrim( wp_parse_url( $request_uri, PHP_URL_PATH ), '/' );

		if ( is_404() ) {
			$title = '<span style="color: #fbbf24; font-weight: 700;">⚠️ Редирект 404</span>';
		} else {
			$title = '🔀 Сделать редирект';
		}

		$wp_admin_bar->add_node( array(
			'id'    => 'seo-core-redirect-this',
			'title' => $title,
			'href'  => admin_url( 'admin.php?page=seo-core-best-redirects&tab=redirects&from=' . urlencode( $clean_path ) ),
			'meta'  => array(
				'class' => 'seo-core-admin-bar-btn',
				'title' => __( 'Создать 301-редирект для текущего адреса', 'seo-core-best' ),
			),
		) );
	}

	/**
	 * Render Quick Redirect Modal in wp_footer for Admins
	 */
	public function render_quick_redirect_modal() {
		if ( is_admin() || ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$request_uri = ! empty( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
		$clean_path  = ltrim( wp_parse_url( $request_uri, PHP_URL_PATH ), '/' );
		$is_page_404 = is_404();
		$nonce       = wp_create_nonce( 'seo_core_quick_redirect_nonce' );
		?>
		<!-- SEO Core Best: Quick 404/Page Redirect Modal -->
		<div id="seo-core-modal-backdrop" style="display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(15, 23, 42, 0.75); backdrop-filter: blur(4px); z-index: 999998;"></div>
		<div id="seo-core-redirect-modal" style="display: none; position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%); width: 90%; max-width: 540px; background: #ffffff; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.25), 0 8px 10px -6px rgba(0,0,0,0.25); z-index: 999999; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1e293b; overflow: hidden; box-sizing: border-box;">
			<div style="background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%); color: #fff; padding: 18px 24px; display: flex; justify-content: space-between; align-items: center;">
				<h3 style="margin: 0; font-size: 17px; font-weight: 700; color: #fff; display: flex; align-items: center; gap: 8px;">
					<?php if ( $is_page_404 ) : ?>
						<span>⚠️ Перенаправление с 404 страницы</span>
					<?php else : ?>
						<span>🔀 Создать 301-редирект</span>
					<?php endif; ?>
				</h3>
				<button type="button" id="seo-core-modal-close" style="background: transparent; border: none; color: #94a3b8; font-size: 24px; line-height: 1; cursor: pointer; padding: 0 4px;" title="Закрыть">&times;</button>
			</div>

			<form id="seo-core-quick-form" style="padding: 22px 24px; margin: 0;">
				<input type="hidden" name="action" value="seo_core_quick_redirect" />
				<input type="hidden" name="nonce" value="<?php echo esc_attr( $nonce ); ?>" />

				<div style="margin-bottom: 16px;">
					<label style="display: block; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 6px;">Откуда (Исходный адрес / Путь):</label>
					<input type="text" name="redirect_from" id="seo_core_redirect_from" value="<?php echo esc_attr( $clean_path ); ?>" required style="width: 100%; box-sizing: border-box; padding: 10px 12px; font-size: 14px; border: 1px solid #cbd5e1; border-radius: 6px; background: #f8fafc; color: #334155; font-family: monospace;" />
				</div>

				<div style="margin-bottom: 16px;">
					<label style="display: block; font-size: 13px; font-weight: 600; color: #0f172a; margin-bottom: 6px;">Куда (Целевой адрес перенаправления):</label>
					<input type="text" name="redirect_to" id="seo_core_redirect_to" placeholder="https://aliprofi.ru/new-page/ или /new-page/" required style="width: 100%; box-sizing: border-box; padding: 10px 12px; font-size: 14px; border: 2px solid #3b82f6; border-radius: 6px; outline: none; background: #ffffff;" autofocus />
				</div>

				<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 20px;">
					<div>
						<label style="display: block; font-size: 12px; font-weight: 600; color: #64748b; margin-bottom: 4px;">Код перенаправления:</label>
						<select name="redirect_code" style="width: 100%; box-sizing: border-box; padding: 8px 10px; font-size: 13px; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff;">
							<option value="301" selected>301 (Постоянный / Permanent)</option>
							<option value="302">302 (Временный / Temporary)</option>
							<option value="307">307 (Временный / 307)</option>
						</select>
					</div>
					<div>
						<label style="display: block; font-size: 12px; font-weight: 600; color: #64748b; margin-bottom: 4px;">Тип совпадения:</label>
						<select name="redirect_match_type" style="width: 100%; box-sizing: border-box; padding: 8px 10px; font-size: 13px; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff;">
							<option value="exact" selected>Exact (Точное совпадение)</option>
							<option value="contains">Contains (Частичное)</option>
							<option value="regex">Regex (Регулярное выражение)</option>
						</select>
					</div>
				</div>

				<div id="seo-core-quick-msg" style="display: none; padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; font-size: 13px;"></div>

				<div style="display: flex; justify-content: flex-end; align-items: center; gap: 10px;">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=seo-core-best-redirects&tab=redirects&from=' . urlencode( $clean_path ) ) ); ?>" style="font-size: 13px; color: #64748b; text-decoration: none; margin-right: auto;">Открыть в админке &rarr;</a>
					<button type="button" id="seo-core-btn-cancel" style="padding: 9px 16px; font-size: 14px; border: 1px solid #cbd5e1; background: #f8fafc; color: #475569; border-radius: 6px; cursor: pointer;">Отмена</button>
					<button type="submit" id="seo-core-btn-submit" style="padding: 9px 20px; font-size: 14px; font-weight: 600; border: none; background: #2563eb; color: #ffffff; border-radius: 6px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
						<span>Сохранить и перейти</span>
					</button>
				</div>
			</form>
		</div>

		<script>
		(function() {
			var triggerBtn = document.getElementById('wp-admin-bar-seo-core-redirect-this');
			var modal = document.getElementById('seo-core-redirect-modal');
			var backdrop = document.getElementById('seo-core-modal-backdrop');
			var closeBtn = document.getElementById('seo-core-modal-close');
			var cancelBtn = document.getElementById('seo-core-btn-cancel');
			var form = document.getElementById('seo-core-quick-form');
			var toInput = document.getElementById('seo_core_redirect_to');
			var submitBtn = document.getElementById('seo-core-btn-submit');
			var msgBox = document.getElementById('seo-core-quick-msg');

			function openModal(e) {
				if (e) e.preventDefault();
				modal.style.display = 'block';
				backdrop.style.display = 'block';
				setTimeout(function() {
					if (toInput) toInput.focus();
				}, 100);
			}

			function closeModal() {
				modal.style.display = 'none';
				backdrop.style.display = 'none';
				msgBox.style.display = 'none';
			}

			document.addEventListener('click', function(e) {
				var btn = e.target && e.target.closest ? e.target.closest('#wp-admin-bar-seo-core-redirect-this') : null;
				if (btn) {
					e.preventDefault();
					e.stopPropagation();
					openModal(e);
				}
			});
			if (closeBtn) closeBtn.addEventListener('click', closeModal);
			if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
			if (backdrop) backdrop.addEventListener('click', closeModal);

			document.addEventListener('keydown', function(e) {
				if (e.key === 'Escape' && modal.style.display === 'block') {
					closeModal();
				}
			});

			if (form) {
				form.addEventListener('submit', function(e) {
					e.preventDefault();
					var toVal = toInput.value.trim();
					if (!toVal) {
						toInput.focus();
						return;
					}

					submitBtn.disabled = true;
					submitBtn.innerHTML = 'Сохранение...';

					var formData = new FormData(form);

					fetch('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', {
						method: 'POST',
						body: formData
					})
					.then(function(res) { return res.json(); })
					.then(function(data) {
						if (data && data.success) {
							msgBox.style.display = 'block';
							msgBox.style.background = '#dcfce7';
							msgBox.style.color = '#15803d';
							msgBox.style.border = '1px solid #bbf7d0';
							msgBox.innerHTML = '✔ Редирект успешно сохранен! Перенаправление...';

							setTimeout(function() {
								window.location.href = data.data.redirect_to;
							}, 800);
						} else {
							submitBtn.disabled = false;
							submitBtn.innerHTML = 'Сохранить и перейти';
							msgBox.style.display = 'block';
							msgBox.style.background = '#fee2e2';
							msgBox.style.color = '#b91c1c';
							msgBox.style.border = '1px solid #fecaca';
							msgBox.innerHTML = (data && data.data && data.data.message) ? data.data.message : 'Ошибка при сохранении редиректа.';
						}
					})
					.catch(function(err) {
						submitBtn.disabled = false;
						submitBtn.innerHTML = 'Сохранить и перейти';
						msgBox.style.display = 'block';
						msgBox.style.background = '#fee2e2';
						msgBox.style.color = '#b91c1c';
						msgBox.innerHTML = 'Сетевая ошибка при запросе к серверу.';
					});
				});
			}
		})();
		</script>
		<?php
	}

	/**
	 * AJAX Handler for Quick Redirect creation
	 */
	public function ajax_quick_redirect() {
		check_ajax_referer( 'seo_core_quick_redirect_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'У вас недостаточно прав.', 'seo-core-best' ) ) );
		}

		$from = isset( $_POST['redirect_from'] ) ? sanitize_text_field( wp_unslash( $_POST['redirect_from'] ) ) : '';
		$to   = isset( $_POST['redirect_to'] ) ? sanitize_text_field( wp_unslash( $_POST['redirect_to'] ) ) : '';
		$code = isset( $_POST['redirect_code'] ) ? intval( $_POST['redirect_code'] ) : 301;
		$type = isset( $_POST['redirect_match_type'] ) ? sanitize_text_field( wp_unslash( $_POST['redirect_match_type'] ) ) : 'exact';

		if ( empty( $from ) || empty( $to ) ) {
			wp_send_json_error( array( 'message' => __( 'Заполните оба поля (Откуда и Куда).', 'seo-core-best' ) ) );
		}

		$insert_id = self::add( $from, $to, $code, $type );

		if ( $insert_id ) {
			// Resolve target redirect url
			$target_url = $to;
			if ( 0 !== strpos( $target_url, 'http://' ) && 0 !== strpos( $target_url, 'https://' ) ) {
				$target_url = home_url( '/' . ltrim( $target_url, '/' ) );
			}

			wp_send_json_success( array(
				'id'          => $insert_id,
				'redirect_to' => $target_url,
				'message'     => __( '301-редирект успешно создан!', 'seo-core-best' ),
			) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Не удалось сохранить редирект в базу данных.', 'seo-core-best' ) ) );
		}
	}

	/**
	 * Bulk delete selected redirect IDs
	 *
	 * @param array $ids
	 * @return int
	 */
	public static function bulk_delete( array $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( empty( $ids ) ) {
			return 0;
		}
		$table        = self::get_table_name();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids ) );
	}

	/**
	 * Count redirects with 0 hits
	 *
	 * @return int
	 */
	public static function count_zero_hits() {
		global $wpdb;
		$table = self::get_table_name();
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) {
			return 0;
		}
		return (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table} WHERE hits = 0" );
	}

	/**
	 * AJAX: Count redirects with hits <= max_hits
	 */
	public function ajax_count_low_hits() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_redirects_batch', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}
		global $wpdb;
		$table    = self::get_table_name();
		$max_hits = max( 0, intval( $_POST['max_hits'] ?? 0 ) );
		$count    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM {$table} WHERE hits <= %d", $max_hits ) );
		wp_send_json_success( array( 'count' => $count, 'max_hits' => $max_hits ) );
	}

	/**
	 * AJAX: Export low-hit redirects (hits <= max_hits) as JSON or CSV backup before deletion
	 */
	public function ajax_export_zero() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_redirects_batch', 'nonce', false ) ) {
			wp_die( 'Нет доступа.' );
		}

		global $wpdb;
		$table    = self::get_table_name();
		$format   = sanitize_key( $_GET['format'] ?? 'json' );
		$max_hits = max( 0, intval( $_GET['max_hits'] ?? 0 ) );
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT id, url_from, url_to, match_type, redirect_code, hits, created_at FROM {$table} WHERE hits <= %d ORDER BY id DESC", $max_hits ), ARRAY_A );

		$filename = 'redirects-le-' . $max_hits . '-hits-' . date( 'Y-m-d-His' );
		if ( 'csv' === $format ) {
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '.csv"' );
			$out = fopen( 'php://output', 'w' );
			fprintf( $out, chr( 0xEF ) . chr( 0xBB ) . chr( 0xBF ) );
			fputcsv( $out, array( 'id', 'url_from', 'url_to', 'match_type', 'redirect_code', 'hits', 'created_at' ), ';' );
			foreach ( $rows as $r ) {
				fputcsv( $out, $r, ';' );
			}
			fclose( $out );
			exit;
		}

		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '.json"' );
		echo wp_json_encode( $rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
		exit;
	}

	/**
	 * AJAX: Delete low-hit redirects (hits <= max_hits) in batches of 300 to avoid PHP/Nginx timeouts
	 */
	public function ajax_delete_zero_batch() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_redirects_batch', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}

		global $wpdb;
		$table    = self::get_table_name();
		$max_hits = max( 0, intval( $_POST['max_hits'] ?? 0 ) );
		$batch    = 300;
		$deleted  = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE hits <= %d LIMIT %d", $max_hits, $batch ) );
		$left     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM {$table} WHERE hits <= %d", $max_hits ) );

		wp_send_json_success( array(
			'deleted'   => $deleted,
			'remaining' => $left,
		) );
	}

	/**
	 * AJAX: Batch check redirects for chains (A -> B -> C), loops (A -> A), and noindex/404 targets
	 */
	public function ajax_check_batch() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_redirects_batch', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}

		global $wpdb;
		$table  = self::get_table_name();
		$offset = max( 0, intval( $_POST['offset'] ?? 0 ) );
		$limit  = max( 20, min( 200, intval( $_POST['limit'] ?? 100 ) ) );

		$total = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table} WHERE status = 'active'" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, url_from, url_to, match_type, redirect_code FROM {$table} WHERE status = 'active' ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ),
			ARRAY_A
		);

		// Build fast lookup map of exact rules for chain detection
		$all_exact = $wpdb->get_results( "SELECT id, url_from, url_to FROM {$table} WHERE status = 'active' AND match_type = 'exact'", ARRAY_A );
		$exact_map = array();
		foreach ( $all_exact as $ex ) {
			$k = trim( (string) wp_parse_url( $ex['url_from'], PHP_URL_PATH ), '/' );
			$exact_map[ strtolower( $k ) ] = $ex;
		}

		$site_host = strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		$issues    = array();

		foreach ( $rows as $r ) {
			$from_path = trim( (string) wp_parse_url( $r['url_from'], PHP_URL_PATH ), '/' );
			$to_raw    = trim( $r['url_to'] );
			$to_host   = strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( $to_raw, PHP_URL_HOST ) ) );
			$is_local  = empty( $to_host ) || $to_host === $site_host;
			$to_path   = trim( (string) wp_parse_url( $to_raw, PHP_URL_PATH ), '/' );

			// 1. Loop check (A -> A)
			if ( $is_local && strtolower( $from_path ) === strtolower( $to_path ) && 'exact' === $r['match_type'] ) {
				$issues[] = array(
					'id'       => (int) $r['id'],
					'type'     => 'loop',
					'label'    => '🔁 Цикл (A → A)',
					'url_from' => $r['url_from'],
					'url_to'   => $r['url_to'],
				);
				continue;
			}

			// 2. Chain check (A -> B -> C ... -> final target)
			if ( $is_local && isset( $exact_map[ strtolower( $to_path ) ] ) && (int) $exact_map[ strtolower( $to_path ) ]['id'] !== (int) $r['id'] ) {
				$visited      = array( strtolower( $from_path ) => true, strtolower( $to_path ) => true );
				$final_target = $exact_map[ strtolower( $to_path ) ]['url_to'];
				$hops         = 0;
				while ( $hops < 10 ) {
					$hops++;
					$next_host = strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( $final_target, PHP_URL_HOST ) ) );
					if ( ! empty( $next_host ) && $next_host !== $site_host ) {
						break;
					}
					$next_path = strtolower( trim( (string) wp_parse_url( $final_target, PHP_URL_PATH ), '/' ) );
					if ( isset( $visited[ $next_path ] ) || ! isset( $exact_map[ $next_path ] ) ) {
						break;
					}
					$visited[ $next_path ] = true;
					$final_target          = $exact_map[ $next_path ]['url_to'];
				}

				$issues[] = array(
					'id'           => (int) $r['id'],
					'type'         => 'chain',
					'label'        => '⛓️ Цепочка (A → B → C)',
					'url_from'     => $r['url_from'],
					'url_to'       => $r['url_to'],
					'chain_target' => $final_target,
				);
				continue;
			}

			// 3. Target post check (noindex or trash/missing)
			if ( $is_local && ! empty( $to_path ) ) {
				$full_dest = home_url( '/' . $to_path . '/' );
				$post_id   = url_to_postid( $full_dest );
				if ( $post_id > 0 ) {
					$status = get_post_status( $post_id );
					if ( 'publish' !== $status ) {
						$issues[] = array(
							'id'       => (int) $r['id'],
							'type'     => 'broken',
							'label'    => '❌ Цель не опубликована (' . $status . ')',
							'url_from' => $r['url_from'],
							'url_to'   => $r['url_to'],
						);
						continue;
					}
					$robots = get_post_meta( $post_id, '_seo_robots', true ) ?: get_post_meta( $post_id, 'rank_math_robots', true );
					$r_str  = is_array( $robots ) ? implode( ',', $robots ) : (string) $robots;
					if ( false !== stripos( $r_str, 'noindex' ) ) {
						$issues[] = array(
							'id'       => (int) $r['id'],
							'type'     => 'noindex',
							'label'    => '⚠️ Цель в noindex',
							'url_from' => $r['url_from'],
							'url_to'   => $r['url_to'],
						);
					}
				}
			}
		}

		wp_send_json_success( array(
			'checked' => $offset + count( $rows ),
			'total'   => $total,
			'done'    => ( $offset + count( $rows ) >= $total || empty( $rows ) ),
			'issues'  => $issues,
		) );
	}

	/**
	 * AJAX: Collapse redirect chain A -> B -> C into direct A -> C
	 */
	public function ajax_collapse_chain() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_redirects_batch', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}

		global $wpdb;
		$table  = self::get_table_name();
		$id     = intval( $_POST['id'] ?? 0 );
		$target = sanitize_text_field( wp_unslash( $_POST['target'] ?? '' ) );

		if ( ! $id || empty( $target ) ) {
			wp_send_json_error( 'Неверные параметры.' );
		}

		$updated = $wpdb->update(
			$table,
			array( 'url_to' => $target ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			wp_send_json_error( 'Ошибка обновления БД.' );
		}

		wp_send_json_success( array( 'id' => $id, 'url_to' => $target ) );
	}

	/**
	 * AJAX: Batch collapse multiple redirect chains into direct A -> C
	 */
	public function ajax_collapse_all_chains() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_redirects_batch', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}

		global $wpdb;
		$table      = self::get_table_name();
		$chains_raw = isset( $_POST['chains'] ) ? wp_unslash( $_POST['chains'] ) : '[]';
		$chains     = is_array( $chains_raw ) ? $chains_raw : json_decode( $chains_raw, true );

		if ( empty( $chains ) || ! is_array( $chains ) ) {
			wp_send_json_error( 'Список цепочек пуст.' );
		}

		$updated_count = 0;
		foreach ( $chains as $item ) {
			$id     = isset( $item['id'] ) ? intval( $item['id'] ) : 0;
			$target = isset( $item['target'] ) ? sanitize_text_field( $item['target'] ) : '';
			if ( $id > 0 && ! empty( $target ) ) {
				$res = $wpdb->update(
					$table,
					array( 'url_to' => $target ),
					array( 'id' => $id ),
					array( '%s' ),
					array( '%d' )
				);
				if ( false !== $res ) {
					$updated_count++;
				}
			}
		}

		wp_send_json_success( array( 'updated' => $updated_count ) );
	}

	/**
	 * Capture published post URL before it moves to Trash so we can offer a 301 redirect
	 *
	 * @param int $post_id
	 */
	public function on_trash_post( $post_id ) {
		if ( ! Seo_Core_Options::get( 'enable_redirects', 1 ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return;
		}
		$pt_obj = get_post_type_object( $post->post_type );
		$excluded_types = array( 'attachment', 'dwqa-answer', 'ali_widget', 'revision', 'nav_menu_item', 'wp_navigation' );
		if ( ! $pt_obj || empty( $pt_obj->public ) || in_array( $post->post_type, $excluded_types, true ) || ! is_post_type_viewable( $pt_obj ) ) {
			return;
		}
		if ( get_current_user_id() <= 0 ) {
			return;
		}

		$permalink = get_permalink( $post_id );
		if ( ! $permalink ) {
			return;
		}
		$rel_path = '/' . ltrim( (string) wp_parse_url( $permalink, PHP_URL_PATH ), '/' );

		// Smart default target: primary category URL or homepage
		$suggested = home_url( '/' );
		if ( 'post' === $post->post_type ) {
			$cats = get_the_category( $post_id );
			if ( ! empty( $cats ) && ! is_wp_error( $cats ) ) {
				$cat_link = get_category_link( $cats[0]->term_id );
				if ( ! is_wp_error( $cat_link ) ) {
					$suggested = $cat_link;
				}
			}
		}

		$user_id = get_current_user_id();
		$items   = get_transient( 'seo_core_trashed_notice_' . $user_id );
		if ( ! is_array( $items ) ) {
			$items = array();
		}
		$items[ $post_id ] = array(
			'id'        => $post_id,
			'title'     => get_the_title( $post_id ),
			'url'       => $rel_path,
			'suggested' => $suggested,
		);
		set_transient( 'seo_core_trashed_notice_' . $user_id, $items, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Auto-create 301 redirect when published post slug changes
	 *
	 * @param int     $post_id
	 * @param WP_Post $post_after
	 * @param WP_Post $post_before
	 */
	public function on_slug_changed( $post_id, $post_after, $post_before ) {
		if ( ! Seo_Core_Options::get( 'enable_redirects', 1 ) ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( 'publish' !== $post_before->post_status || 'publish' !== $post_after->post_status ) {
			return;
		}
		if ( empty( $post_before->post_name ) || empty( $post_after->post_name ) || $post_before->post_name === $post_after->post_name ) {
			return;
		}
		$pt_obj = get_post_type_object( $post_after->post_type );
		$excluded_types = array( 'attachment', 'dwqa-answer', 'ali_widget', 'revision', 'nav_menu_item', 'wp_navigation' );
		if ( ! $pt_obj || empty( $pt_obj->public ) || in_array( $post_after->post_type, $excluded_types, true ) || ! is_post_type_viewable( $pt_obj ) ) {
			return;
		}

		$new_url  = get_permalink( $post_id );
		$new_path = '/' . ltrim( (string) wp_parse_url( $new_url, PHP_URL_PATH ), '/' );
		$old_path = str_replace( $post_after->post_name, $post_before->post_name, $new_path );

		if ( $old_path !== $new_path && false !== strpos( $old_path, $post_before->post_name ) ) {
			self::add( $old_path, $new_url, 301, 'exact' );
			set_transient(
				'seo_core_slug_redirect_notice_' . get_current_user_id(),
				array(
					'from' => $old_path,
					'to'   => $new_path,
				),
				2 * MINUTE_IN_SECONDS
			);
		}
	}

	/**
	 * Render admin notice offering 1-click redirect after trashing posts or confirming auto-redirect on slug change
	 */
	public function render_trash_redirect_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$user_id = get_current_user_id();

		// 1. Auto-redirect notice after slug change
		$slug_notice = get_transient( 'seo_core_slug_redirect_notice_' . $user_id );
		if ( ! empty( $slug_notice['from'] ) && ! empty( $slug_notice['to'] ) ) {
			delete_transient( 'seo_core_slug_redirect_notice_' . $user_id );
			?>
			<div class="notice notice-success is-dismissible">
				<p>
					🔀 <strong>SEO Core Best:</strong> URL записи изменён — автоматически создан <strong>301-редирект</strong>:
					<code><?php echo esc_html( $slug_notice['from'] ); ?></code> &rarr; <code><?php echo esc_html( $slug_notice['to'] ); ?></code>
				</p>
			</div>
			<?php
		}

		// 2. Offer redirect after trashing post(s)
		$trashed = get_transient( 'seo_core_trashed_notice_' . $user_id );
		if ( empty( $trashed ) || ! is_array( $trashed ) ) {
			return;
		}

		$nonce = wp_create_nonce( 'seo_core_trash_redirect_nonce' );
		$seen_urls = array();
		?>
		<div class="notice notice-warning" id="seo-core-trash-redirect-notice" style="padding: 14px 18px; border-left: 4px solid #f59e0b; background: #fffbeb; color: #1e293b !important; box-shadow: 0 2px 6px rgba(0,0,0,0.06);">
			<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
				<strong style="font-size:14px; color:#1e293b !important;">🔀 Сохраните ссылочный вес удалённой страницы!</strong>
				<button type="button" class="button button-small button-link" id="seo-trash-dismiss-all" style="color:#64748b !important; text-decoration:underline;">Не нужно (скрыть)</button>
			</div>
			<?php foreach ( $trashed as $pid => $item ) :
				$item_url = isset( $item['url'] ) ? (string) $item['url'] : '';
				if ( '' !== $item_url && isset( $seen_urls[ $item_url ] ) ) {
					continue;
				}
				if ( '' !== $item_url ) {
					$seen_urls[ $item_url ] = true;
				}
			?>
				<div class="seo-trash-redirect-row" data-post-id="<?php echo intval( $pid ); ?>" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:8px 0;border-top:1px solid #fde68a;color:#1e293b !important;">
					<span style="min-width:220px; color:#1e293b !important;">
						<strong style="color:#0f172a !important;"><?php echo esc_html( $item['title'] ); ?></strong>
						<a href="<?php echo esc_url( home_url( $item_url ) ); ?>" target="_blank" title="Открыть URL в новой вкладке" style="font-size:11px; color:#1d4ed8 !important; background:#fef3c7 !important; padding:2px 6px; border-radius:4px; text-decoration:underline; font-family:monospace;"><?php echo esc_html( $item_url ); ?> ↗</a>
					</span>
					<span style="color:#475569 !important;">&rarr;</span>
					<input type="text" class="regular-text seo-trash-target-input" value="<?php echo esc_attr( $item['suggested'] ); ?>" placeholder="Куда перенаправить (URL или /путь/)" style="width:280px; color:#0f172a !important; background:#fff !important;" />
					<select class="seo-trash-code-select" style="color:#0f172a !important; background:#fff !important;">
						<option value="301" selected>301</option>
						<option value="302">302</option>
					</select>
					<button type="button" class="button button-primary button-small seo-trash-create-btn" data-from="<?php echo esc_attr( $item_url ); ?>" data-id="<?php echo intval( $pid ); ?>">Создать редирект</button>
					<span class="seo-trash-row-status" style="font-size:12px;"></span>
				</div>
			<?php endforeach; ?>
		</div>
		<script>
		jQuery(function($){
			function placeRedirectNotice() {
				var $notice = $('#seo-core-trash-redirect-notice');
				var $banner = $notice.closest('.seo-core-header-banner');
				if ($banner.length) {
					$notice.insertAfter($banner);
				}
			}
			placeRedirectNotice();
			setTimeout(placeRedirectNotice, 50);
			$(window).on('load', placeRedirectNotice);
			var tNonce = '<?php echo esc_js( $nonce ); ?>';

			$(document).on('click', '.seo-trash-create-btn', function(){
				var btn = $(this);
				var row = btn.closest('.seo-trash-redirect-row');
				var toVal = $.trim(row.find('.seo-trash-target-input').val());
				if (!toVal) { row.find('.seo-trash-target-input').focus(); return; }

				btn.prop('disabled', true).text('Сохранение...');
				$.post(ajaxurl, {
					action: 'seo_core_trash_redirect_create',
					nonce: tNonce,
					post_id: btn.data('id'),
					from: btn.data('from'),
					to: toVal,
					code: row.find('.seo-trash-code-select').val()
				}, function(res){
					if (res.success) {
						row.find('.seo-trash-row-status').html('<span style="color:#16a34a;font-weight:600;">✅ 301-редирект создан!</span>');
						btn.hide();
					} else {
						btn.prop('disabled', false).text('Создать редирект');
						row.find('.seo-trash-row-status').html('<span style="color:#dc2626;">❌ ' + (res.data || 'Ошибка') + '</span>');
					}
				});
			});

			$('#seo-trash-dismiss-all').on('click', function(){
				$('#seo-core-trash-redirect-notice').fadeOut(200);
				$.post(ajaxurl, { action: 'seo_core_trash_redirect_dismiss', nonce: tNonce });
			});
		});
		</script>
		<?php
	}

	/**
	 * AJAX: Create redirect from trash notice
	 */
	public function ajax_trash_redirect_create() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_trash_redirect_nonce', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}
		$post_id = intval( $_POST['post_id'] ?? 0 );
		$from    = sanitize_text_field( wp_unslash( $_POST['from'] ?? '' ) );
		$to      = sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) );
		$code    = intval( $_POST['code'] ?? 301 );

		if ( empty( $from ) || empty( $to ) ) {
			wp_send_json_error( 'Укажите целевой URL.' );
		}

		$id = self::add( $from, $to, $code, 'exact' );
		if ( ! $id ) {
			wp_send_json_error( 'Не удалось сохранить редирект.' );
		}

		$user_id = get_current_user_id();
		$items   = get_transient( 'seo_core_trashed_notice_' . $user_id );
		if ( is_array( $items ) && isset( $items[ $post_id ] ) ) {
			unset( $items[ $post_id ] );
			if ( empty( $items ) ) {
				delete_transient( 'seo_core_trashed_notice_' . $user_id );
			} else {
				set_transient( 'seo_core_trashed_notice_' . $user_id, $items, 10 * MINUTE_IN_SECONDS );
			}
		}

		wp_send_json_success( array( 'id' => $id ) );
	}

	/**
	 * AJAX: Dismiss trash redirect notice
	 */
	public function ajax_trash_redirect_dismiss() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_trash_redirect_nonce', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}
		delete_transient( 'seo_core_trashed_notice_' . get_current_user_id() );
		wp_send_json_success();
	}
}
