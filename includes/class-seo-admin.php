<?php
/**
 * Admin Dashboard & Settings Page
 *
 * @package SeoCoreBest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seo_Core_Admin {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// Analytics & API Test AJAX handlers
		add_action( 'wp_ajax_seo_core_test_gsc',          array( $this, 'ajax_dispatch_analytics' ) );
		add_action( 'wp_ajax_seo_core_get_gsc_sites',     array( $this, 'ajax_dispatch_analytics' ) );
		add_action( 'wp_ajax_seo_core_upload_gsc_json',   array( $this, 'ajax_dispatch_analytics' ) );
		add_action( 'wp_ajax_seo_core_upload_ga4_json',   array( $this, 'ajax_dispatch_analytics' ) );
		add_action( 'wp_ajax_seo_core_test_ga4',          array( $this, 'ajax_dispatch_analytics' ) );
		add_action( 'wp_ajax_seo_core_test_yandex',       array( $this, 'ajax_dispatch_analytics' ) );
		add_action( 'wp_ajax_seo_core_ya_exchange_code',  array( $this, 'ajax_dispatch_analytics' ) );
		add_action( 'wp_ajax_seo_core_ya_reset_token',    array( $this, 'ajax_dispatch_analytics' ) );
		add_action( 'wp_ajax_seo_core_test_metrika',      array( $this, 'ajax_dispatch_analytics' ) );
		add_action( 'wp_ajax_seo_core_test_bukvarix',     array( $this, 'ajax_dispatch_analytics' ) );
		add_action( 'wp_ajax_seo_core_verify_counters',   array( $this, 'ajax_verify_counters' ) );
	}

	/**
	 * AJAX: Verify Yandex.Metrika counter & GA4 tag (API + live homepage HTML check)
	 */
	public function ajax_verify_counters() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_admin_nonce', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}

		$mode       = sanitize_key( $_POST['mode'] ?? 'html' );
		$metrika_id = sanitize_text_field( trim( $_POST['metrika_id'] ?? Seo_Core_Options::get( 'tracking_metrika_id', '' ) ) );
		$ga4_id     = sanitize_text_field( trim( $_POST['ga4_id'] ?? Seo_Core_Options::get( 'tracking_ga4_id', '' ) ) );
		$site_host  = strtolower( preg_replace( '/^www\./', '', (string) parse_url( home_url(), PHP_URL_HOST ) ) );

		if ( 'metrika' === $mode ) {
			if ( empty( $metrika_id ) || ! is_numeric( $metrika_id ) ) {
				wp_send_json_error( 'Укажите корректный числовой ID счётчика Яндекс.Метрики.' );
			}
			$token = Seo_Core_Options::get( 'ya_token', '' ) ?: Seo_Core_Options::get( 'metrika_api_token', '' );
			if ( empty( $token ) ) {
				wp_send_json_error( 'OAuth-токен Яндекса не настроен (подключите во вкладке «Подключение API»). Формат ID счётчика корректен, проверьте вывод кнопкой «Проверить код на главной».' );
			}
			$resp = wp_remote_get( 'https://api-metrika.yandex.net/management/v1/counter/' . intval( $metrika_id ), array(
				'timeout' => 15,
				'headers' => array( 'Authorization' => 'OAuth ' . trim( $token ) ),
			) );
			if ( is_wp_error( $resp ) ) {
				wp_send_json_error( $resp->get_error_message() );
			}
			$code = wp_remote_retrieve_response_code( $resp );
			$data = json_decode( wp_remote_retrieve_body( $resp ), true );
			if ( 200 !== $code || empty( $data['counter'] ) ) {
				$err = $data['message'] ?? ( 'HTTP ' . $code );
				wp_send_json_error( "Счётчик #{$metrika_id} не найден или нет доступа: {$err}" );
			}
			$c          = $data['counter'];
			$c_name     = $c['name'] ?? '—';
			$c_site     = strtolower( preg_replace( '/^www\./', '', (string) ( $c['site2']['site'] ?? ( $c['site'] ?? '' ) ) ) );
			$c_status   = $c['code_status'] ?? 'unknown';
			$domain_ok  = ( ! empty( $c_site ) && false !== strpos( $c_site, $site_host ) );
			$domain_msg = $domain_ok
				? "<span style='color:#16a34a;'>домен совпадает ({$c_site})</span>"
				: "<span style='color:#d97706;'>внимание: в Метрике указан домен «{$c_site}», а текущий сайт «{$site_host}»</span>";

			wp_send_json_success( "Счётчик <b>#{$metrika_id}</b> («{$c_name}») найден! Статус кода в Метрике: <b>{$c_status}</b>, {$domain_msg}." );
		}

		if ( 'ga4' === $mode ) {
			if ( empty( $ga4_id ) || ! preg_match( '/^G-[A-Z0-9]+$/i', $ga4_id ) ) {
				wp_send_json_error( 'Неверный формат GA4 Measurement ID. Должен начинаться с G- (например, G-ABC123DEF4).' );
			}
			$prop_id = Seo_Core_Options::get( 'ga4_property_id', '' );
			$api_msg = '';
			if ( ! empty( $prop_id ) && class_exists( 'Seo_Core_GA4' ) ) {
				$ga4   = new Seo_Core_GA4();
				$token = $ga4->get_access_token();
				if ( ! is_wp_error( $token ) ) {
					$rep = $ga4->run_report( $token, $prop_id, array( 'screenPageViews', 'sessions' ), array(), 7 );
					if ( ! is_wp_error( $rep ) && ! empty( $rep['rows'] ) ) {
						$views   = $rep['rows'][0]['metricValues'][0]['value'] ?? 0;
						$sess    = $rep['rows'][0]['metricValues'][1]['value'] ?? 0;
						$api_msg = " Данные GA4 API за 7 дн.: <b>{$views} просм., {$sess} сессий</b>.";
					}
				}
			}
			wp_send_json_success( "Формат ID <b>{$ga4_id}</b> корректен.{$api_msg} Нажмите «Проверить код на главной», чтобы убедиться, что тег выводится в HTML." );
		}

		// Mode: live homepage HTML check
		$resp = wp_remote_get( add_query_arg( 'seo_core_check', time(), home_url( '/' ) ), array(
			'timeout'   => 15,
			'sslverify' => false,
		) );
		if ( is_wp_error( $resp ) ) {
			wp_send_json_error( 'Не удалось загрузить главную страницу: ' . $resp->get_error_message() );
		}
		$html = wp_remote_retrieve_body( $resp );
		$out  = array();

		if ( ! empty( $metrika_id ) ) {
			$has_ym = ( false !== strpos( $html, 'ym(' . intval( $metrika_id ) ) || false !== strpos( $html, 'mc.yandex.ru/watch/' . intval( $metrika_id ) ) );
			$out[]  = $has_ym
				? "✅ Яндекс.Метрика <b>#{$metrika_id}</b> найдена в HTML главной страницы"
				: "❌ Яндекс.Метрика <b>#{$metrika_id}</b> НЕ найдена в HTML (возможно, вы не сохранили настройки или активен кэш-плагин — сбросьте кэш!)";
		}
		if ( ! empty( $ga4_id ) ) {
			$has_ga = ( false !== strpos( $html, $ga4_id ) );
			$out[]  = $has_ga
				? "✅ Google Analytics 4 (<b>{$ga4_id}</b>) найден в HTML главной страницы"
				: "❌ Google Analytics 4 (<b>{$ga4_id}</b>) НЕ найден в HTML (сохраните настройки и очистите кэш сайта!)";
		}
		if ( empty( $out ) ) {
			wp_send_json_error( 'Ни один счётчик не задан.' );
		}

		$is_lazy = ( false !== strpos( $html, 'SEO Core Best: Lazy Tracking Counters' ) );
		$out[]   = $is_lazy ? '⚡ Режим: <b>Lazy Load (отложенная загрузка активна)</b>' : '⚡ Режим: стандартная загрузка';

		wp_send_json_success( implode( '<br>', $out ) );
	}

	/**
	 * Dispatch Analytics API AJAX requests to respective classes
	 */
	public function ajax_dispatch_analytics() {
		$action = sanitize_key( $_REQUEST['action'] ?? '' );
		switch ( $action ) {
			case 'seo_core_test_gsc':
				( new Seo_Core_GSC() )->ajax_test();
				break;
			case 'seo_core_get_gsc_sites':
				( new Seo_Core_GSC() )->ajax_get_sites();
				break;
			case 'seo_core_upload_gsc_json':
				( new Seo_Core_GSC() )->ajax_upload_json();
				break;
			case 'seo_core_upload_ga4_json':
				( new Seo_Core_GA4() )->ajax_upload_json();
				break;
			case 'seo_core_test_ga4':
				( new Seo_Core_GA4() )->ajax_test();
				break;
			case 'seo_core_test_yandex':
				( new Seo_Core_Yandex() )->ajax_test();
				break;
			case 'seo_core_ya_exchange_code':
				( new Seo_Core_Yandex() )->ajax_exchange_code();
				break;
			case 'seo_core_ya_reset_token':
				( new Seo_Core_Yandex() )->ajax_reset_token();
				break;
			case 'seo_core_test_metrika':
				( new Seo_Core_Metrika() )->ajax_test();
				break;
			case 'seo_core_test_bukvarix':
				( new Seo_Core_Bukvarix() )->ajax_test();
				break;
		}
		wp_die();
	}

	/**
	 * Register main menu and organized submenu pages
	 */
	public function add_admin_menu() {
		add_menu_page(
			__( 'SEO Core Best', 'seo-core-best' ),
			__( 'SEO Core', 'seo-core-best' ),
			'manage_options',
			'seo-core-best',
			array( $this, 'render_admin_page' ),
			'dashicons-chart-line',
			99
		);

		add_submenu_page(
			'seo-core-best',
			__( 'Общие и Миграция', 'seo-core-best' ),
			__( '⚙️ Общие и Миграция', 'seo-core-best' ),
			'manage_options',
			'seo-core-best',
			array( $this, 'render_admin_page' )
		);

		add_submenu_page(
			'seo-core-best',
			__( 'Заголовки и Соцсети', 'seo-core-best' ),
			__( '🏷️ Заголовки и Соцсети', 'seo-core-best' ),
			'manage_options',
			'seo-core-best-titles',
			array( $this, 'render_admin_page' )
		);

		add_submenu_page(
			'seo-core-best',
			__( 'Индексация и Карта', 'seo-core-best' ),
			__( '🗺️ Индексация и Карта', 'seo-core-best' ),
			'manage_options',
			'seo-core-best-indexing',
			array( $this, 'render_admin_page' )
		);

		add_submenu_page(
			'seo-core-best',
			__( 'Редиректы и 404', 'seo-core-best' ),
			__( '🔀 Редиректы и 404', 'seo-core-best' ),
			'manage_options',
			'seo-core-best-redirects',
			array( $this, 'render_admin_page' )
		);

		add_submenu_page(
			'seo-core-best',
			__( 'On-Page Анализатор', 'seo-core-best' ),
			__( '🎯 On-Page Анализатор', 'seo-core-best' ),
			'manage_options',
			'seo-core-best-analyzer',
			array( $this, 'render_admin_page' )
		);

		add_submenu_page(
			'seo-core-best',
			__( 'Счётчики и Аналитика', 'seo-core-best' ),
			__( '📊 Счётчики и Аналитика', 'seo-core-best' ),
			'manage_options',
			'seo-core-best-analytics',
			array( $this, 'render_admin_page' )
		);

		add_submenu_page(
			'seo-core-best',
			__( 'Control Center (Сводка)', 'seo-core-best' ),
			__( '📈 Control Center (Сводка)', 'seo-core-best' ),
			'manage_options',
			'seo-core-best-dashboard',
			array( $this, 'render_admin_page' )
		);

		add_submenu_page(
			'seo-core-best',
			__( 'Каталог страниц & E-E-A-T', 'seo-core-best' ),
			__( '📑 Каталог страниц & E-E-A-T', 'seo-core-best' ),
			'manage_options',
			'seo-core-best-hub',
			array( $this, 'render_admin_page' )
		);

		add_submenu_page(
			'seo-core-best',
			__( 'E-E-A-T Плашка', 'seo-core-best' ),
			__( '🛡️ E-E-A-T Плашка', 'seo-core-best' ),
			'manage_options',
			'seo-core-best-eeat',
			array( $this, 'render_admin_page' )
		);

		add_submenu_page(
			'seo-core-best',
			__( 'AI Ассистент и Чат', 'seo-core-best' ),
			__( '🤖 AI Ассистент и Чат', 'seo-core-best' ),
			'manage_options',
			'seo-core-best-ai',
			array( $this, 'render_admin_page' )
		);
	}

	/**
	 * Enqueue assets for all SEO Core Best admin pages
	 *
	 * @param string $hook
	 */
	public function enqueue_assets( $hook ) {
		if ( false === strpos( $hook, 'seo-core-best' ) ) {
			return;
		}

		wp_enqueue_media();

		wp_enqueue_style(
			'seo-core-admin',
			plugins_url( 'assets/css/admin.css', dirname( __FILE__ ) ),
			array(),
			'1.0.0'
		);

		wp_enqueue_script(
			'seo-core-admin',
			plugins_url( 'assets/js/admin.js', dirname( __FILE__ ) ),
			array( 'jquery' ),
			'1.0.0',
			true
		);
	}

	/**
	 * Handle admin post actions (Save settings, Run Migration, Import JSON, Add/Delete Redirect)
	 */
	public function handle_actions() {
		if ( ! isset( $_POST['seo_core_action'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( 'seo_core_admin_action', 'seo_core_admin_nonce' );

		$action = sanitize_text_field( $_POST['seo_core_action'] );

		// 1. Save Settings
		if ( 'save_settings' === $action ) {
			$options = Seo_Core_Options::get_all();
			$tab     = ! empty( $_POST['seo_core_tab'] ) ? sanitize_key( $_POST['seo_core_tab'] ) : '';

			// General Settings Tab
			if ( 'general' === $tab || ( empty( $tab ) && isset( $_POST['title_separator'] ) ) ) {
				$old_strip_cat                      = ! empty( $options['strip_category_base'] ) ? 1 : 0;
				$old_custom_cat                     = isset( $options['custom_category_base'] ) ? (string) $options['custom_category_base'] : '';
				$old_strip_tag                      = ! empty( $options['strip_tag_base'] ) ? 1 : 0;
				$old_custom_tag                     = isset( $options['custom_tag_base'] ) ? (string) $options['custom_tag_base'] : '';

				$new_strip_cat                      = ! empty( $_POST['strip_category_base'] ) ? 1 : 0;
				$new_custom_cat                     = isset( $_POST['custom_category_base'] ) ? trim( preg_replace( '#/+#', '/', sanitize_text_field( wp_unslash( $_POST['custom_category_base'] ) ) ), '/' ) : '';
				$new_strip_tag                      = ! empty( $_POST['strip_tag_base'] ) ? 1 : 0;
				$new_custom_tag                     = isset( $_POST['custom_tag_base'] ) ? trim( preg_replace( '#/+#', '/', sanitize_text_field( wp_unslash( $_POST['custom_tag_base'] ) ) ), '/' ) : '';

				$options['strip_category_base']     = $new_strip_cat;
				$options['custom_category_base']    = $new_custom_cat;
				$options['strip_tag_base']          = $new_strip_tag;
				$options['custom_tag_base']         = $new_custom_tag;

				$options['title_separator']         = sanitize_text_field( $_POST['title_separator'] );
				$options['org_name']                = sanitize_text_field( $_POST['org_name'] );
				$options['org_logo']                = esc_url_raw( $_POST['org_logo'] );
				$options['org_url']                 = esc_url_raw( $_POST['org_url'] );
				$options['nofollow_external_links'] = ! empty( $_POST['nofollow_external_links'] ) ? 1 : 0;
				$options['open_external_blank']     = ! empty( $_POST['open_external_blank'] ) ? 1 : 0;
				$options['enable_breadcrumbs']      = ! empty( $_POST['enable_breadcrumbs'] ) ? 1 : 0;
				$options['breadcrumbs_separator']   = sanitize_text_field( $_POST['breadcrumbs_separator'] );

				if ( $old_strip_cat !== $new_strip_cat || $old_custom_cat !== $new_custom_cat || $old_strip_tag !== $new_strip_tag || $old_custom_tag !== $new_custom_tag ) {
					update_option( 'seo_core_flush_rewrite_rules', 1 );
				}
			}

			// Titles & Meta Tab
			if ( 'titles' === $tab || ( empty( $tab ) && isset( $_POST['homepage_title'] ) ) ) {
				$options['homepage_title']          = sanitize_text_field( $_POST['homepage_title'] );
				$options['homepage_description']    = sanitize_textarea_field( $_POST['homepage_description'] );
				$options['post_title_template']     = sanitize_text_field( $_POST['post_title_template'] );
				$options['post_desc_template']      = sanitize_textarea_field( $_POST['post_desc_template'] );
				$options['post_robots']             = sanitize_text_field( $_POST['post_robots'] ?? '' );
				$options['page_title_template']     = sanitize_text_field( $_POST['page_title_template'] );
				$options['page_desc_template']      = sanitize_textarea_field( $_POST['page_desc_template'] );
				$options['page_robots']             = sanitize_text_field( $_POST['page_robots'] ?? '' );
				$options['category_title_template'] = sanitize_text_field( $_POST['category_title_template'] );
				$options['category_desc_template']  = sanitize_textarea_field( $_POST['category_desc_template'] );
				$options['category_robots']         = sanitize_text_field( $_POST['category_robots'] ?? '' );
				$options['tag_title_template']      = sanitize_text_field( $_POST['tag_title_template'] );
				$options['tag_desc_template']       = sanitize_textarea_field( $_POST['tag_desc_template'] );
				$options['tag_robots']              = sanitize_text_field( $_POST['tag_robots'] ?? '' );

				// Custom Post Types Templates
				if ( ! empty( $_POST['cpt_templates'] ) && is_array( $_POST['cpt_templates'] ) ) {
					foreach ( $_POST['cpt_templates'] as $cpt_key => $tpl_data ) {
						$cpt_key = sanitize_key( $cpt_key );
						if ( isset( $tpl_data['title'] ) ) {
							$options['cpt_templates'][ $cpt_key ]['title'] = sanitize_text_field( $tpl_data['title'] );
						}
						if ( isset( $tpl_data['desc'] ) ) {
							$options['cpt_templates'][ $cpt_key ]['desc'] = sanitize_textarea_field( $tpl_data['desc'] );
						}
						if ( isset( $tpl_data['robots'] ) ) {
							$options['cpt_templates'][ $cpt_key ]['robots'] = sanitize_text_field( $tpl_data['robots'] );
						}
					}
				}

				// Custom Taxonomies Templates
				if ( ! empty( $_POST['tax_templates'] ) && is_array( $_POST['tax_templates'] ) ) {
					foreach ( $_POST['tax_templates'] as $tax_key => $tpl_data ) {
						$tax_key = sanitize_key( $tax_key );
						if ( isset( $tpl_data['title'] ) ) {
							$options['tax_templates'][ $tax_key ]['title'] = sanitize_text_field( $tpl_data['title'] );
						}
						if ( isset( $tpl_data['desc'] ) ) {
							$options['tax_templates'][ $tax_key ]['desc'] = sanitize_textarea_field( $tpl_data['desc'] );
						}
						if ( isset( $tpl_data['robots'] ) ) {
							$options['tax_templates'][ $tax_key ]['robots'] = sanitize_text_field( $tpl_data['robots'] );
						}
					}
				}
			}

			// Social & OpenGraph Tab
			if ( 'social' === $tab || isset( $_POST['enable_opengraph'] ) || isset( $_POST['social_telegram'] ) ) {
				$options['enable_opengraph']     = ! empty( $_POST['enable_opengraph'] ) ? 1 : 0;
				$options['enable_twitter_cards'] = ! empty( $_POST['enable_twitter_cards'] ) ? 1 : 0;
				$options['twitter_card_type']    = ! empty( $_POST['twitter_card_type'] ) ? sanitize_text_field( $_POST['twitter_card_type'] ) : 'summary_large_image';
				$options['default_og_image']     = ! empty( $_POST['default_og_image'] ) ? esc_url_raw( $_POST['default_og_image'] ) : '';
				$options['social_telegram']      = ! empty( $_POST['social_telegram'] ) ? sanitize_text_field( trim( $_POST['social_telegram'] ) ) : '';
				$options['social_vk']            = ! empty( $_POST['social_vk'] ) ? esc_url_raw( trim( $_POST['social_vk'] ) ) : '';
				$options['social_youtube']       = ! empty( $_POST['social_youtube'] ) ? esc_url_raw( trim( $_POST['social_youtube'] ) ) : '';
				$options['social_twitter']       = ! empty( $_POST['social_twitter'] ) ? sanitize_text_field( trim( $_POST['social_twitter'] ) ) : '';
				$options['social_facebook']      = ! empty( $_POST['social_facebook'] ) ? esc_url_raw( trim( $_POST['social_facebook'] ) ) : '';
			}

			// Sitemap Tab
			if ( 'sitemap' === $tab || ( empty( $tab ) && isset( $_POST['enable_sitemap'] ) ) ) {
				$options['enable_sitemap']          = ! empty( $_POST['enable_sitemap'] ) ? 1 : 0;
				$options['sitemap_items_per_page']  = max( 50, intval( $_POST['sitemap_items_per_page'] ) );
				$options['sitemap_include_images']  = ! empty( $_POST['sitemap_include_images'] ) ? 1 : 0;
				$options['sitemap_post_types']      = ! empty( $_POST['sitemap_post_types'] ) && is_array( $_POST['sitemap_post_types'] ) ? array_map( 'sanitize_text_field', $_POST['sitemap_post_types'] ) : array( 'post', 'page' );
				$options['sitemap_taxonomies']      = ! empty( $_POST['sitemap_taxonomies'] ) && is_array( $_POST['sitemap_taxonomies'] ) ? array_map( 'sanitize_text_field', $_POST['sitemap_taxonomies'] ) : array( 'category' );

				// HTML Sitemap
				$allowed_sorts                      = array( 'published', 'modified', 'alphabetical', 'post_id' );
				$sort_raw                           = isset( $_POST['html_sitemap_sort'] ) ? sanitize_key( $_POST['html_sitemap_sort'] ) : 'published';
				$options['enable_html_sitemap']     = ! empty( $_POST['enable_html_sitemap'] ) ? 1 : 0;
				$options['html_sitemap_sort']       = in_array( $sort_raw, $allowed_sorts, true ) ? $sort_raw : 'published';
				$options['html_sitemap_show_dates'] = ! empty( $_POST['html_sitemap_show_dates'] ) ? 1 : 0;
				$options['html_sitemap_post_types'] = ! empty( $_POST['html_sitemap_post_types'] ) && is_array( $_POST['html_sitemap_post_types'] ) ? array_map( 'sanitize_text_field', $_POST['html_sitemap_post_types'] ) : array();
				$options['html_sitemap_taxonomies'] = ! empty( $_POST['html_sitemap_taxonomies'] ) && is_array( $_POST['html_sitemap_taxonomies'] ) ? array_map( 'sanitize_text_field', $_POST['html_sitemap_taxonomies'] ) : array();
				$options['html_sitemap_exclude_posts'] = isset( $_POST['html_sitemap_exclude_posts'] ) ? sanitize_text_field( wp_unslash( $_POST['html_sitemap_exclude_posts'] ) ) : '';
				$options['html_sitemap_exclude_terms'] = isset( $_POST['html_sitemap_exclude_terms'] ) ? sanitize_text_field( wp_unslash( $_POST['html_sitemap_exclude_terms'] ) ) : '';
				$options['html_sitemap_limit']         = isset( $_POST['html_sitemap_limit'] ) ? max( 0, intval( $_POST['html_sitemap_limit'] ) ) : 500;

				// Google News Sitemap
				$options['enable_news_sitemap']        = ! empty( $_POST['enable_news_sitemap'] ) ? 1 : 0;
				$options['news_sitemap_name']          = isset( $_POST['news_sitemap_name'] ) ? sanitize_text_field( wp_unslash( $_POST['news_sitemap_name'] ) ) : '';
				$options['news_sitemap_hours']         = isset( $_POST['news_sitemap_hours'] ) ? max( 0, intval( $_POST['news_sitemap_hours'] ) ) : 48;
				$options['news_sitemap_post_types']    = ! empty( $_POST['news_sitemap_post_types'] ) && is_array( $_POST['news_sitemap_post_types'] ) ? array_map( 'sanitize_text_field', $_POST['news_sitemap_post_types'] ) : array();

				// Video Sitemap
				$options['enable_video_sitemap']       = ! empty( $_POST['enable_video_sitemap'] ) ? 1 : 0;
				$options['video_sitemap_ali_sale']     = ! empty( $_POST['video_sitemap_ali_sale'] ) ? 1 : 0;
				$options['video_sitemap_content']      = ! empty( $_POST['video_sitemap_content'] ) ? 1 : 0;
				$options['video_sitemap_post_types']   = ! empty( $_POST['video_sitemap_post_types'] ) && is_array( $_POST['video_sitemap_post_types'] ) ? array_map( 'sanitize_text_field', $_POST['video_sitemap_post_types'] ) : array();
				$options['enable_catalog_sitemap']     = ! empty( $_POST['enable_catalog_sitemap'] ) ? 1 : 0;
				delete_transient( 'seo_core_video_sitemap_items' );
			}

			// 404 Monitor Settings Tab
			if ( 'monitor404' === $tab || isset( $_POST['enable_404_monitor'] ) ) {
				$options['enable_404_monitor']      = ! empty( $_POST['enable_404_monitor'] ) ? 1 : 0;
				$options['log_404_images']          = ! empty( $_POST['log_404_images'] ) ? 1 : 0;
			}

			// Image SEO (Auto Alt & Title) Tab
			if ( 'images' === $tab || isset( $_POST['enable_auto_image_alt'] ) || isset( $_POST['auto_image_alt_template'] ) ) {
				$options['enable_auto_image_alt']     = ! empty( $_POST['enable_auto_image_alt'] ) ? 1 : 0;
				$options['auto_image_alt_template']   = ! empty( $_POST['auto_image_alt_template'] ) ? sanitize_text_field( $_POST['auto_image_alt_template'] ) : '%title%';
				$options['enable_auto_image_title']   = ! empty( $_POST['enable_auto_image_title'] ) ? 1 : 0;
				$options['auto_image_title_template'] = ! empty( $_POST['auto_image_title_template'] ) ? sanitize_text_field( $_POST['auto_image_title_template'] ) : '%title%';
			}

			// AI Assistant (DeepSeek & Mistral) Tab
			if ( 'ai' === $tab || isset( $_POST['ai_provider'] ) ) {
				if ( isset( $_POST['ai_provider'] ) ) {
					$options['ai_provider'] = sanitize_text_field( $_POST['ai_provider'] );
				}
				if ( isset( $_POST['deepseek_api_key'] ) ) {
					$options['deepseek_api_key'] = sanitize_text_field( trim( $_POST['deepseek_api_key'] ) );
				}
				if ( isset( $_POST['mistral_api_key'] ) ) {
					$options['mistral_api_key'] = sanitize_text_field( trim( $_POST['mistral_api_key'] ) );
				}
			}

			// Compat / Migration Tab
			if ( 'migration' === $tab || isset( $_POST['rank_math_compat_read'] ) || isset( $_POST['rank_math_compat_write'] ) ) {
				$options['rank_math_compat_read']   = ! empty( $_POST['rank_math_compat_read'] ) ? 1 : 0;
				$options['rank_math_compat_write']  = ! empty( $_POST['rank_math_compat_write'] ) ? 1 : 0;
			}

			// Tracking Counters Tab (GA4 & Yandex.Metrika Lazy Load)
			if ( 'counters' === $tab ) {
				$options['tracking_ga4_id']         = sanitize_text_field( trim( $_POST['tracking_ga4_id'] ?? '' ) );
				$options['tracking_metrika_id']     = sanitize_text_field( trim( $_POST['tracking_metrika_id'] ?? '' ) );
				$options['tracking_lazy_load']      = ! empty( $_POST['tracking_lazy_load'] ) ? 1 : 0;
				$options['tracking_lazy_delay']     = max( 0, intval( $_POST['tracking_lazy_delay'] ?? 3500 ) );
				$options['tracking_exclude_admins'] = ! empty( $_POST['tracking_exclude_admins'] ) ? 1 : 0;
				$options['metrika_webvisor']        = ! empty( $_POST['metrika_webvisor'] ) ? 1 : 0;
				$options['metrika_clickmap']        = ! empty( $_POST['metrika_clickmap'] ) ? 1 : 0;
				$options['metrika_track_links']     = ! empty( $_POST['metrika_track_links'] ) ? 1 : 0;
			}

			// Analytics API Tab
			if ( 'api' === $tab ) {
				$options['enable_analytics_bar'] = ! empty( $_POST['enable_analytics_bar'] ) ? 1 : 0;
				$options['gsc_site_url']         = sanitize_text_field( trim( $_POST['gsc_site_url'] ?? '' ) );
				$options['ga4_property_id']      = sanitize_text_field( trim( $_POST['ga4_property_id'] ?? '' ) );
				$options['ya_client_id']         = sanitize_text_field( trim( $_POST['ya_client_id'] ?? '' ) );
				$options['ya_client_secret']     = sanitize_text_field( trim( $_POST['ya_client_secret'] ?? '' ) );
				$options['ya_host']              = sanitize_text_field( trim( $_POST['ya_host'] ?? '' ) );
				$options['metrika_api_token']    = sanitize_text_field( trim( $_POST['metrika_api_token'] ?? '' ) );
				$options['bukvarix_api_key']     = sanitize_text_field( trim( $_POST['bukvarix_api_key'] ?? '' ) );
				$options['analytics_api_key']    = sanitize_text_field( trim( $_POST['analytics_api_key'] ?? '' ) );
			}

			// E-E-A-T Badge Tab
			if ( 'eeat' === $tab ) {
				$options['enable_eeat_badge']  = ! empty( $_POST['enable_eeat_badge'] ) ? 1 : 0;
				$options['eeat_reviewer_name'] = sanitize_text_field( trim( $_POST['eeat_reviewer_name'] ?? '' ) );
				$options['eeat_accent_color']  = sanitize_hex_color( $_POST['eeat_accent_color'] ?? '#ff6a00' ) ?: '#ff6a00';
				$options['eeat_post_types']    = ! empty( $_POST['eeat_post_types'] ) && is_array( $_POST['eeat_post_types'] )
					? array_map( 'sanitize_key', $_POST['eeat_post_types'] )
					: array( 'post', 'page' );
			}

			Seo_Core_Options::update_all( $options );
			add_settings_error( 'seo_core_messages', 'seo_core_saved', __( 'Настройки успешно сохранены!', 'seo-core-best' ), 'updated' );
		}

		// 2. Import from DB
		if ( 'import_rank_math_db' === $action ) {
			$res = Seo_Core_Importer::import_from_db();
			add_settings_error( 'seo_core_messages', 'seo_core_imported', $res['message'], 'updated' );
		}

		// 3. Import from JSON File
		if ( 'import_rank_math_json' === $action ) {
			if ( ! empty( $_FILES['rank_math_json_file']['tmp_name'] ) ) {
				$json_content = file_get_contents( $_FILES['rank_math_json_file']['tmp_name'] );
				$res = Seo_Core_Importer::import_from_json( $json_content );
				if ( $res['success'] ) {
					add_settings_error( 'seo_core_messages', 'seo_core_imported', $res['message'], 'updated' );
				} else {
					add_settings_error( 'seo_core_messages', 'seo_core_error', $res['message'], 'error' );
				}
			} else {
				add_settings_error( 'seo_core_messages', 'seo_core_error', __( 'Пожалуйста, выберите файл .json для загрузки.', 'seo-core-best' ), 'error' );
			}
		}

		// 4. Add Redirection
		if ( 'add_redirect' === $action ) {
			$from = sanitize_text_field( $_POST['redirect_from'] );
			$to   = sanitize_text_field( $_POST['redirect_to'] );
			$code = intval( $_POST['redirect_code'] );
			$type = sanitize_text_field( $_POST['redirect_match_type'] );

			if ( Seo_Core_Redirects::add( $from, $to, $code, $type ) ) {
				add_settings_error( 'seo_core_messages', 'seo_core_redirect_added', __( '301-редирект успешно добавлен!', 'seo-core-best' ), 'updated' );
			} else {
				add_settings_error( 'seo_core_messages', 'seo_core_redirect_err', __( 'Ошибка при добавлении редиректа. Проверьте поля.', 'seo-core-best' ), 'error' );
			}
		}

		// 5. Delete Redirection
		if ( 'delete_redirect' === $action && ! empty( $_POST['redirect_id'] ) ) {
			$del_id = intval( $_POST['redirect_id'] );
			Seo_Core_Redirects::delete( $del_id );
			add_settings_error( 'seo_core_messages', 'seo_core_redirect_deleted', __( 'Редирект удален.', 'seo-core-best' ), 'updated' );
		}

		// 5b. Bulk Delete Redirections
		if ( 'bulk_delete_redirects' === $action && ! empty( $_POST['redirect_ids'] ) && is_array( $_POST['redirect_ids'] ) ) {
			$cnt = Seo_Core_Redirects::bulk_delete( $_POST['redirect_ids'] );
			add_settings_error( 'seo_core_messages', 'seo_core_redirects_bulk_del', sprintf( 'Удалено правил редиректов: %d.', $cnt ), 'updated' );
		}

		// 5c. Save Redirect Normalization Settings
		if ( 'save_redirect_settings' === $action ) {
			$raw_params = sanitize_textarea_field( wp_unslash( $_POST['redirect_ignore_query_params'] ?? '' ) );
			Seo_Core_Options::update_all( array( 'redirect_ignore_query_params' => $raw_params ) );
			add_settings_error( 'seo_core_messages', 'seo_core_redir_cfg', 'Настройки нормализации параметров сохранены.', 'updated' );
		}

		// 6b. Save 404 Ignore Patterns & Bot Protection
		if ( 'save_404_settings' === $action ) {
			$raw_patterns = sanitize_textarea_field( wp_unslash( $_POST['ignore_404_patterns'] ?? '' ) );
			Seo_Core_Options::update_all( array(
				'ignore_404_patterns'      => $raw_patterns,
				'hide_bots_from_404'       => ! empty( $_POST['hide_bots_from_404'] ) ? 1 : 0,
				'autoban_scanners_instant' => ! empty( $_POST['autoban_scanners_instant'] ) ? 1 : 0,
			) );
			add_settings_error( 'seo_core_messages', 'seo_core_404_cfg', 'Настройки фильтрации и защиты 404 сохранены.', 'updated' );
		}

		// 7e. Save Auto-Ban Settings
		if ( 'save_autoban_settings' === $action ) {
			$feed_url = esc_url_raw( trim( $_POST['autoban_feed_url'] ?? '' ) );
			Seo_Core_Options::update_all( array(
				'autoban_enabled'         => ! empty( $_POST['autoban_enabled'] ) ? 1 : 0,
				'autoban_404_threshold'   => max( 3, intval( $_POST['autoban_404_threshold'] ?? 15 ) ),
				'autoban_scanner_paths'   => ! empty( $_POST['autoban_scanner_paths'] ) ? 1 : 0,
				'autoban_duration'        => sanitize_key( $_POST['autoban_duration'] ?? '24h' ),
				'autoban_whitelist_ips'   => sanitize_textarea_field( wp_unslash( $_POST['autoban_whitelist_ips'] ?? '' ) ),
				'autoban_trusted_proxies' => sanitize_textarea_field( wp_unslash( $_POST['autoban_trusted_proxies'] ?? '' ) ),
				'autoban_feed_url'        => $feed_url,
				'autoban_check_endpoint'  => esc_url_raw( trim( $_POST['autoban_check_endpoint'] ?? '' ) ),
			) );
			if ( ! empty( $feed_url ) && ! wp_next_scheduled( Seo_Core_404_Monitor::CRON_HOOK ) ) {
				wp_schedule_event( time() + 60, 'twicedaily', Seo_Core_404_Monitor::CRON_HOOK );
			}
			add_settings_error( 'seo_core_messages', 'seo_core_autoban_cfg', 'Настройки автозащиты и бан-листа сохранены.', 'updated' );
		}

		// 6. Delete 404 Log Item
		if ( 'delete_404_log' === $action && ! empty( $_POST['log_id'] ) ) {
			$log_id = intval( $_POST['log_id'] );
			Seo_Core_404_Monitor::delete( $log_id );
			add_settings_error( 'seo_core_messages', 'seo_core_404_deleted', __( 'Запись из лога 404 удалена.', 'seo-core-best' ), 'updated' );
		}

		// 7. Clear All 404 Logs
		if ( 'clear_all_404_logs' === $action ) {
			Seo_Core_404_Monitor::clear_all();
			add_settings_error( 'seo_core_messages', 'seo_core_404_cleared', __( 'Все логи 404 успешно очищены!', 'seo-core-best' ), 'updated' );
		}

		// 7a. Purge Bot & Scanner 404 Logs (keep human / internal 404s)
		if ( 'purge_bot_404_logs' === $action ) {
			$deleted_cnt = Seo_Core_404_Monitor::purge_bots_and_scanners();
			add_settings_error(
				'seo_core_messages',
				'seo_core_404_purged',
				sprintf( 'Очищено мусорных записей (боты и сканеры): %d. Реальные битые ссылки сохранены.', intval( $deleted_cnt ) ),
				'updated'
			);
		}

		// 7b. Ban IP from 404 Monitor
		if ( 'ban_404_ip' === $action && ! empty( $_POST['ban_ip'] ) ) {
			$ban_ip     = sanitize_text_field( wp_unslash( $_POST['ban_ip'] ) );
			$ban_reason = sanitize_text_field( wp_unslash( $_POST['ban_reason'] ?? '' ) );
			$res        = Seo_Core_404_Monitor::ban_ip( $ban_ip, $ban_reason );
			if ( is_wp_error( $res ) ) {
				add_settings_error( 'seo_core_messages', 'seo_core_ip_ban_err', $res->get_error_message(), 'error' );
			} else {
				add_settings_error( 'seo_core_messages', 'seo_core_ip_banned', sprintf( 'IP %s заблокирован (403 Forbidden).', esc_html( $ban_ip ) ), 'updated' );
			}
		}

		// 7c. Unban IP
		if ( 'unban_404_ip' === $action && ! empty( $_POST['unban_ip'] ) ) {
			$unban_ip = sanitize_text_field( wp_unslash( $_POST['unban_ip'] ) );
			Seo_Core_404_Monitor::unban_ip( $unban_ip );
			add_settings_error( 'seo_core_messages', 'seo_core_ip_unbanned', sprintf( 'IP %s разблокирован.', esc_html( $unban_ip ) ), 'updated' );
		}

		// 7d. Clear all banned IPs
		if ( 'clear_blocked_ips' === $action ) {
			Seo_Core_404_Monitor::clear_blocked_ips();
			add_settings_error( 'seo_core_messages', 'seo_core_ips_cleared', 'Чёрный список IP полностью очищен.', 'updated' );
		}

		// 8. Save Google Indexing Settings
		if ( 'save_google_indexing' === $action ) {
			$options = Seo_Core_Options::get_all();

			// Key from uploaded file or textarea
			if ( ! empty( $_FILES['google_json_file']['tmp_name'] ) ) {
				$file_contents = file_get_contents( $_FILES['google_json_file']['tmp_name'] );
				$options['google_json_key'] = trim( $file_contents );
			} elseif ( isset( $_POST['google_json_key'] ) ) {
				$options['google_json_key'] = trim( wp_unslash( $_POST['google_json_key'] ) );
			}

			// Post types
			$options['google_index_post_types'] = ! empty( $_POST['google_index_post_types'] ) && is_array( $_POST['google_index_post_types'] ) 
				? array_map( 'sanitize_text_field', $_POST['google_index_post_types'] ) 
				: array();

			Seo_Core_Options::update_all( $options );
			add_settings_error( 'seo_core_messages', 'seo_core_google_saved', __( 'Настройки Google Indexing API успешно сохранены!', 'seo-core-best' ), 'updated' );
		}

		// 9. Save IndexNow Settings
		if ( 'save_indexnow_settings' === $action ) {
			$options = Seo_Core_Options::get_all();

			if ( ! empty( $_POST['indexnow_api_key'] ) ) {
				$options['indexnow_api_key'] = sanitize_text_field( trim( $_POST['indexnow_api_key'] ) );
			}

			$options['indexnow_post_types'] = ! empty( $_POST['indexnow_post_types'] ) && is_array( $_POST['indexnow_post_types'] ) 
				? array_map( 'sanitize_text_field', $_POST['indexnow_post_types'] ) 
				: array();

			Seo_Core_Options::update_all( $options );
			add_settings_error( 'seo_core_messages', 'seo_core_indexnow_saved', __( 'Настройки IndexNow API успешно сохранены!', 'seo-core-best' ), 'updated' );
		}

		// 10. Manual URL submission from Console
		if ( 'submit_manual_indexing' === $action ) {
			$raw_urls = isset( $_POST['manual_urls'] ) ? wp_unslash( $_POST['manual_urls'] ) : '';
			$target   = isset( $_POST['indexing_target'] ) ? sanitize_text_field( $_POST['indexing_target'] ) : 'both';

			$urls = array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", '', $raw_urls ) ) ) );

			if ( empty( $urls ) ) {
				add_settings_error( 'seo_core_messages', 'seo_core_idx_err', __( 'Пожалуйста, введите хотя бы один URL.', 'seo-core-best' ), 'error' );
			} else {
				$msgs = array();

				if ( 'google' === $target || 'both' === $target ) {
					$g_res = Seo_Core_Instant_Indexing::submit_to_google( $urls, 'URL_UPDATED' );
					$msgs[] = $g_res['message'];
				}

				if ( 'indexnow' === $target || 'both' === $target ) {
					$in_res = Seo_Core_Instant_Indexing::submit_to_indexnow( $urls );
					$msgs[] = $in_res['message'];
				}

				add_settings_error( 'seo_core_messages', 'seo_core_idx_res', implode( ' | ', $msgs ), 'updated' );
			}
		}

		// 11. Clear Indexing History
		if ( 'clear_indexing_history' === $action ) {
			Seo_Core_Instant_Indexing::clear_history();
			add_settings_error( 'seo_core_messages', 'seo_core_hist_cleared', __( 'История отправки в поисковые системы очищена.', 'seo-core-best' ), 'updated' );
		}
	}

	/**
	 * Render settings page with submenu-scoped tabs
	 */
	public function render_admin_page() {
		$current_page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : 'seo-core-best';

		$page_groups = array(
			'seo-core-best'           => array(
				'default' => 'general',
				'tabs'    => array(
					'general'   => '⚙️ Общие настройки',
					'migration' => '📦 Миграция из Rank Math',
				),
			),
			'seo-core-best-titles'    => array(
				'default' => 'titles',
				'tabs'    => array(
					'titles' => '🏷️ Заголовки и Мета (Titles)',
					'social' => '🌐 Соцсети и OpenGraph',
					'images' => '🖼️ SEO Картинок (Auto-Alt)',
				),
			),
			'seo-core-best-indexing'  => array(
				'default' => 'sitemap',
				'tabs'    => array(
					'sitemap'  => '🗺️ Карта сайта (Sitemap)',
					'indexing' => '🚀 Мгновенная индексация API',
				),
			),
			'seo-core-best-redirects' => array(
				'default' => 'redirects',
				'tabs'    => array(
					'redirects'  => '🔀 301 Редиректы',
					'monitor404' => '🔍 Монитор 404',
					'banned'     => '⛔ Бан-лист IP (' . count( Seo_Core_404_Monitor::get_blocked_ips() ) . ')',
				),
			),
			'seo-core-best-analyzer'  => array(
				'default' => 'analyzer',
				'tabs'    => array(
					'analyzer' => '🎯 On-Page Анализатор',
				),
			),
			'seo-core-best-analytics' => array(
				'default' => 'counters',
				'tabs'    => array(
					'counters' => '📈 Счётчики GA4 и Метрика (Lazy Load)',
					'api'      => '🔌 Подключение API (GSC / Яндекс / Букварикс)',
				),
			),
			'seo-core-best-dashboard' => array(
				'default' => 'dashboard',
				'tabs'    => array(
					'dashboard' => '📈 SEO Control Center',
				),
			),
			'seo-core-best-hub'       => array(
				'default' => 'hub',
				'tabs'    => array(
					'hub'             => '📑 Каталог всех страниц, E-E-A-T & Трафик',
					'cannibalization' => '⚔️ Каннибализация (GSC)',
				),
			),
			'seo-core-best-eeat'      => array(
				'default' => 'eeat',
				'tabs'    => array(
					'eeat' => '🛡️ Настройки E-E-A-T плашки',
				),
			),
			'seo-core-best-ai'        => array(
				'default' => 'chat',
				'tabs'    => array(
					'chat' => '💬 SEO AI Чат',
					'ai'   => '🤖 Настройки AI (DeepSeek / Mistral)',
				),
			),
		);

		$group       = $page_groups[ $current_page ] ?? $page_groups['seo-core-best'];
		$active_tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : $group['default'];
		$options     = Seo_Core_Options::get_all();
		$db_detect   = Seo_Core_Importer::detect_rank_math_in_db();
		$redir_count = Seo_Core_Redirects::get_count();
		$stat404     = Seo_Core_404_Monitor::get_stats();
		?>
		<div class="wrap seo-core-wrap">
			<div class="seo-core-header-banner">
				<div class="seo-core-header-title">
					<h1>🚀 SEO Core Best <span class="seo-core-version">v<?php echo esc_html( SEO_CORE_BEST_VERSION ); ?></span></h1>
					<p class="seo-core-tagline">Единый автономный SEO-комбайн: On-Page SEO (замена Rank Math), отложенные счётчики, аналитика GSC/Яндекс, E-E-A-T и AI.</p>
				</div>
				<div class="seo-core-header-stats">
					<div class="seo-stat-pill">
						<span class="stat-num"><?php echo esc_html( $redir_count ); ?></span>
						<span class="stat-label">301 Редиректов</span>
					</div>
					<div class="seo-stat-pill">
						<span class="stat-num" style="<?php echo ( $stat404['total_urls'] > 0 ? 'color: #f59e0b;' : '' ); ?>"><?php echo esc_html( $stat404['total_urls'] ); ?></span>
						<span class="stat-label">Ошибок 404</span>
					</div>
					<div class="seo-stat-pill">
						<span class="stat-num"><?php echo ( $options['enable_sitemap'] ? 'XML OK' : 'Откл' ); ?></span>
						<span class="stat-label">Карта сайта</span>
					</div>
				</div>
			</div>

			<?php settings_errors( 'seo_core_messages' ); ?>

			<?php if ( count( $group['tabs'] ) > 1 ) : ?>
			<h2 class="nav-tab-wrapper seo-core-tabs">
				<?php foreach ( $group['tabs'] as $tab_slug => $tab_label ) : ?>
					<a href="?page=<?php echo esc_attr( $current_page ); ?>&tab=<?php echo esc_attr( $tab_slug ); ?>" class="nav-tab <?php echo ( $tab_slug === $active_tab ? 'nav-tab-active' : '' ); ?>">
						<?php echo esc_html( $tab_label ); ?>
					</a>
				<?php endforeach; ?>
			</h2>
			<?php endif; ?>

			<div class="seo-core-tab-content">
				<?php
				switch ( $active_tab ) {
					case 'titles':
						$this->render_tab_titles( $options );
						break;
					case 'social':
						$this->render_tab_social( $options );
						break;
					case 'sitemap':
						$this->render_tab_sitemap( $options );
						break;
					case 'redirects':
						$this->render_tab_redirects();
						break;
					case 'monitor404':
						$this->render_tab_404_monitor();
						break;
					case 'banned':
						$this->render_tab_banned_ips();
						break;
					case 'indexing':
						$this->render_tab_indexing( $options );
						break;
					case 'analyzer':
						$this->render_tab_analyzer();
						break;
					case 'images':
						$this->render_tab_images( $options );
						break;
					case 'ai':
						$this->render_tab_ai( $options );
						break;
					case 'chat':
						Seo_Core_Chat::render_page();
						break;
					case 'counters':
						$this->render_tab_counters( $options );
						break;
					case 'api':
						$this->render_tab_analytics_api( $options );
						break;
					case 'dashboard':
						( new Seo_Core_Dashboard() )->render();
						break;
					case 'hub':
						Seo_Core_Pages_Hub::render();
						break;
					case 'cannibalization':
						Seo_Core_Cannibalization::render();
						break;
					case 'eeat':
						$this->render_tab_eeat( $options );
						break;
					case 'migration':
						$this->render_tab_migration( $db_detect );
						break;
					case 'general':
					default:
						$this->render_tab_general( $options );
						break;
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Tab 1: General
	 */
	protected function render_tab_general( $options ) {
		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
			<input type="hidden" name="seo_core_action" value="save_settings" />
			<input type="hidden" name="seo_core_tab" value="general" />

			<table class="form-table seo-table">
				<tr>
					<th scope="row"><label for="title_separator">Разделитель заголовка (Separator)</label></th>
					<td>
						<input type="text" name="title_separator" id="title_separator" value="<?php echo esc_attr( $options['title_separator'] ); ?>" class="regular-text" style="width: 80px; text-align: center; font-size: 18px;" />
						<p class="description">Символ между названием статьи и названием сайта (например: <code>—</code>, <code>|</code>, <code>-</code>). Переменная <code>%sep%</code>.</p>
					</td>
				</tr>
				<tr>
					<th colspan="2" class="seo-section-title">🏢 Данные организации и бренда (%org_name%)</th>
				</tr>
				<tr>
					<th scope="row"><label for="org_name">Название бренда / Организации</label></th>
					<td>
						<input type="text" name="org_name" id="org_name" value="<?php echo esc_attr( isset( $options['org_name'] ) ? $options['org_name'] : get_bloginfo( 'name' ) ); ?>" class="regular-text" />
						<p class="description">Доступно в шаблонах через переменную <code>%org_name%</code> (как в Rank Math Knowledge Graph).</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="org_url">URL организации</label></th>
					<td>
						<input type="url" name="org_url" id="org_url" value="<?php echo esc_attr( isset( $options['org_url'] ) ? $options['org_url'] : home_url() ); ?>" class="regular-text" />
						<p class="description">Доступно в шаблонах через переменную <code>%org_url%</code>.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="org_logo">URL логотипа</label></th>
					<td>
						<input type="url" name="org_logo" id="org_logo" value="<?php echo esc_attr( isset( $options['org_logo'] ) ? $options['org_logo'] : '' ); ?>" class="large-text" placeholder="https://site.ru/wp-content/uploads/logo.png" />
						<p class="description">Доступно в шаблонах через переменную <code>%org_logo%</code>.</p>
					</td>
				</tr>
				<tr>
					<th colspan="2" class="seo-section-title">⚙️ Дополнительные опции</th>
				</tr>
				<tr>
					<th scope="row">Хлебные крошки (Breadcrumbs)</th>
					<td>
						<label>
							<input type="checkbox" name="enable_breadcrumbs" value="1" <?php checked( $options['enable_breadcrumbs'], 1 ); ?> />
							Включить поддержку хлебных крошек
						</label>
						<br /><br />
						<label for="breadcrumbs_separator">Разделитель в крошках:</label>
						<input type="text" name="breadcrumbs_separator" id="breadcrumbs_separator" value="<?php echo esc_attr( $options['breadcrumbs_separator'] ); ?>" style="width: 50px; text-align: center;" />
					</td>
				</tr>
				<tr>
					<th scope="row">Оптимизация внешних ссылок</th>
					<td>
						<label>
							<input type="checkbox" name="nofollow_external_links" value="1" <?php checked( $options['nofollow_external_links'], 1 ); ?> />
							Автоматически добавлять <code>rel="nofollow noopener"</code> ко всем внешним ссылкам в контенте
						</label>
						<br /><br />
						<label>
							<input type="checkbox" name="open_external_blank" value="1" <?php checked( $options['open_external_blank'], 1 ); ?> />
							Открывать внешние ссылки в новом окне (<code>target="_blank"</code>)
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row">База URL рубрик и меток</th>
					<td>
						<fieldset>
							<label>
								<input type="checkbox" name="strip_category_base" value="1" <?php checked( ! empty( $options['strip_category_base'] ), true ); ?> />
								Удалить <code>/category/</code> из ссылок рубрик (Strip category base)
							</label>
							<div style="margin: 8px 0 16px 24px;">
								<label for="custom_category_base">Или свой префикс вместо <code>/category/</code>:</label><br />
								<input type="text" name="custom_category_base" id="custom_category_base" value="<?php echo esc_attr( isset( $options['custom_category_base'] ) ? $options['custom_category_base'] : '' ); ?>" class="regular-text" placeholder="например: rubrika" />
								<p class="description">Оставьте пустым для стандартного <code>/category/</code>. Игнорируется, если включено полное удаление <code>/category/</code> выше.</p>
							</div>

							<label>
								<input type="checkbox" name="strip_tag_base" value="1" <?php checked( ! empty( $options['strip_tag_base'] ), true ); ?> />
								Удалить <code>/tag/</code> из ссылок меток (Strip tag base)
							</label>
							<div style="margin: 8px 0 0 24px;">
								<label for="custom_tag_base">Или свой префикс вместо <code>/tag/</code>:</label><br />
								<input type="text" name="custom_tag_base" id="custom_tag_base" value="<?php echo esc_attr( isset( $options['custom_tag_base'] ) ? $options['custom_tag_base'] : '' ); ?>" class="regular-text" placeholder="например: metka" />
								<p class="description">Оставьте пустым для стандартного <code>/tag/</code>. Игнорируется, если включено полное удаление <code>/tag/</code> выше.</p>
							</div>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th colspan="2" class="seo-section-title">🔍 Монитор 404 ошибок</th>
				</tr>
				<tr>
					<th scope="row">Логирование 404</th>
					<td>
						<label>
							<input type="checkbox" name="enable_404_monitor" value="1" <?php checked( isset( $options['enable_404_monitor'] ) ? $options['enable_404_monitor'] : 1, 1 ); ?> />
							<strong>Включить отслеживание 404 ошибок</strong> (логировать битые URL, IP посетителей, источники-Referer и User-Agent)
						</label>
						<br /><br />
						<label>
							<input type="checkbox" name="log_404_images" value="1" <?php checked( isset( $options['log_404_images'] ) ? $options['log_404_images'] : 1, 1 ); ?> />
							Отслеживать 404 для изображений (<code>.jpg, .png, .webp, .svg</code> и др.)
						</label>
						<p class="description">Позволяет находить битые картинки в статьях или отключить их сбор, если они не нужны.</p>
					</td>
				</tr>
				<tr>
					<th colspan="2" class="seo-section-title">🛡️ Совместимость</th>
				</tr>
				<tr>
					<th scope="row">Совместимость с Rank Math</th>
					<td>
						<label>
							<input type="checkbox" name="rank_math_compat_read" value="1" <?php checked( $options['rank_math_compat_read'], 1 ); ?> />
							<strong>Авто-чтение метаданных Rank Math</strong> (если <code>_seo_title</code> пуст, брать из <code>rank_math_title</code>)
						</label>
						<p class="description">Позволяет мгновенно отключить Rank Math без единого изменения в 10 000+ существующих постов!</p>
						<br />
						<label>
							<input type="checkbox" name="rank_math_compat_write" value="1" <?php checked( $options['rank_math_compat_write'], 1 ); ?> />
							<strong>Двойная запись</strong> (при сохранении статьи обновлять как <code>_seo_*</code>, так и <code>rank_math_*</code>)
						</label>
						<p class="description">Гарантирует, что любые внешние Python скрипты и плагины будут продолжать работать без правок кода.</p>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Сохранить общие настройки', 'seo-core-best' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Helper: render Robots <select> for post types and taxonomies
	 */
	protected function render_robots_select( $name, $current = '' ) {
		?>
		<select name="<?php echo esc_attr( $name ); ?>">
			<option value="" <?php selected( $current, '' ); ?>>По умолчанию (index, follow)</option>
			<option value="noindex, follow" <?php selected( $current, 'noindex, follow' ); ?>>noindex, follow (скрыть из поиска)</option>
			<option value="noindex, nofollow" <?php selected( $current, 'noindex, nofollow' ); ?>>noindex, nofollow (скрыть из поиска + не передавать вес)</option>
		</select>
		<?php
	}

	/**
	 * Tab 2: Titles & Meta
	 */
	protected function render_tab_titles( $options ) {
		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
			<input type="hidden" name="seo_core_action" value="save_settings" />
			<input type="hidden" name="seo_core_tab" value="titles" />

			<div class="seo-callout">
				<h4>💡 Справочник поддерживаемых переменных Rank Math:</h4>
				<ul style="margin: 8px 0 0 18px; line-height: 1.8; font-size: 13px;">
					<li><strong>Основные:</strong> <code>%title%</code> (заголовок), <code>%sitename%</code> (сайт), <code>%sep%</code> (разделитель), <code>%org_name%</code> (бренд/организация), <code>%sitedesc%</code> (описание сайта), <code>%excerpt%</code> (отрывок), <code>%url%</code></li>
					<li><strong>Рубрики и Метки:</strong> <code>%category%</code> (рубрика статьи или архива), <code>%categories%</code> (список рубрик), <code>%tag%</code> (метка статьи или архива), <code>%tags%</code> (список меток), <code>%term%</code>, <code>%term_description%</code></li>
					<li><strong>Даты и Время:</strong> <code>%currentyear%</code>, <code>%currentmonth%</code>, <code>%currentday%</code>, <code>%currentdate%</code>, <code>%date%</code> (дата статьи), <code>%modified%</code> (дата обновления), форматы: <code>%date(Y)%</code>, <code>%currentdate(d.m.Y)%</code></li>
					<li><strong>Умные шорткоды:</strong> <code>[currentyear]</code> (динамический текущий год), <code>[upcomingmonth]</code> (умный месяц для акций), <code>[currentmonth]</code> (текущий месяц прописью)</li>
					<li><strong>Продвинутые:</strong> <code>%author%</code>, <code>%name%</code>, <code>%id%</code>, <code>%focuskw%</code> (фокусное слово), <code>%page%</code> (номер страницы), <code>%customfield(meta_key)%</code> (произвольное поле)</li>
				</ul>
			</div>

			<table class="form-table seo-table">
				<!-- Homepage -->
				<tr>
					<th colspan="2" class="seo-section-title">🏠 Главная страница</th>
				</tr>
				<tr>
					<th scope="row">Title главной</th>
					<td>
						<input type="text" name="homepage_title" value="<?php echo esc_attr( $options['homepage_title'] ); ?>" class="large-text" />
					</td>
				</tr>
				<tr>
					<th scope="row">Description главной</th>
					<td>
						<textarea name="homepage_description" rows="2" class="large-text"><?php echo esc_textarea( $options['homepage_description'] ); ?></textarea>
					</td>
				</tr>

				<!-- Posts -->
				<tr>
					<th colspan="2" class="seo-section-title">📝 Записи (Посты)</th>
				</tr>
				<tr>
					<th scope="row">Шаблон Title</th>
					<td>
						<input type="text" name="post_title_template" value="<?php echo esc_attr( $options['post_title_template'] ); ?>" class="large-text" />
					</td>
				</tr>
				<tr>
					<th scope="row">Шаблон Description</th>
					<td>
						<textarea name="post_desc_template" rows="2" class="large-text"><?php echo esc_textarea( $options['post_desc_template'] ); ?></textarea>
					</td>
				</tr>
				<tr>
					<th scope="row">Индексация (Robots)</th>
					<td>
						<?php $this->render_robots_select( 'post_robots', $options['post_robots'] ?? '' ); ?>
					</td>
				</tr>

				<!-- Pages -->
				<tr>
					<th colspan="2" class="seo-section-title">📄 Страницы</th>
				</tr>
				<tr>
					<th scope="row">Шаблон Title</th>
					<td>
						<input type="text" name="page_title_template" value="<?php echo esc_attr( $options['page_title_template'] ); ?>" class="large-text" />
					</td>
				</tr>
				<tr>
					<th scope="row">Шаблон Description</th>
					<td>
						<textarea name="page_desc_template" rows="2" class="large-text"><?php echo esc_textarea( $options['page_desc_template'] ); ?></textarea>
					</td>
				</tr>
				<tr>
					<th scope="row">Индексация (Robots)</th>
					<td>
						<?php $this->render_robots_select( 'page_robots', $options['page_robots'] ?? '' ); ?>
					</td>
				</tr>

				<!-- Categories -->
				<tr>
					<th colspan="2" class="seo-section-title">📁 Рубрики (Категории)</th>
				</tr>
				<tr>
					<th scope="row">Шаблон Title</th>
					<td>
						<input type="text" name="category_title_template" value="<?php echo esc_attr( $options['category_title_template'] ); ?>" class="large-text" />
					</td>
				</tr>
				<tr>
					<th scope="row">Шаблон Description</th>
					<td>
						<textarea name="category_desc_template" rows="2" class="large-text"><?php echo esc_textarea( $options['category_desc_template'] ); ?></textarea>
					</td>
				</tr>
				<tr>
					<th scope="row">Индексация (Robots)</th>
					<td>
						<?php $this->render_robots_select( 'category_robots', $options['category_robots'] ?? '' ); ?>
					</td>
				</tr>

				<!-- Tags -->
				<tr>
					<th colspan="2" class="seo-section-title">🏷️ Метки (Теги)</th>
				</tr>
				<tr>
					<th scope="row">Шаблон Title</th>
					<td>
						<input type="text" name="tag_title_template" value="<?php echo esc_attr( $options['tag_title_template'] ); ?>" class="large-text" />
					</td>
				</tr>
				<tr>
					<th scope="row">Шаблон Description</th>
					<td>
						<textarea name="tag_desc_template" rows="2" class="large-text"><?php echo esc_textarea( $options['tag_desc_template'] ); ?></textarea>
					</td>
				</tr>
				<tr>
					<th scope="row">Индексация (Robots)</th>
					<td>
						<?php $this->render_robots_select( 'tag_robots', $options['tag_robots'] ?? '' ); ?>
					</td>
				</tr>

				<!-- Dynamic Custom Post Types registered by any plugin -->
				<?php
				$all_public_cpts = get_post_types( array( 'public' => true ), 'objects' );
				$cpt_tpls        = isset( $options['cpt_templates'] ) && is_array( $options['cpt_templates'] ) ? $options['cpt_templates'] : array();
				$has_custom_cpts = false;

				foreach ( $all_public_cpts as $cpt_slug => $cpt_obj ) {
					if ( in_array( $cpt_slug, array( 'post', 'page', 'attachment' ), true ) ) {
						continue;
					}
					$has_custom_cpts = true;
					$saved_title  = isset( $cpt_tpls[ $cpt_slug ]['title'] ) ? $cpt_tpls[ $cpt_slug ]['title'] : '%title% %sep% %sitename%';
					$saved_desc   = isset( $cpt_tpls[ $cpt_slug ]['desc'] ) ? $cpt_tpls[ $cpt_slug ]['desc'] : '%excerpt%';
					$saved_robots = isset( $cpt_tpls[ $cpt_slug ]['robots'] ) ? $cpt_tpls[ $cpt_slug ]['robots'] : '';
					?>
					<tr>
						<th colspan="2" class="seo-section-title" style="background: #f1f5f9; color: #1e293b;">
							📦 Тип записи: <strong><?php echo esc_html( $cpt_obj->labels->name ); ?></strong> (код: <code><?php echo esc_html( $cpt_slug ); ?></code>)
						</th>
					</tr>
					<tr>
						<th scope="row">Шаблон Title</th>
						<td>
							<input type="text" name="cpt_templates[<?php echo esc_attr( $cpt_slug ); ?>][title]" value="<?php echo esc_attr( $saved_title ); ?>" class="large-text" />
						</td>
					</tr>
					<tr>
						<th scope="row">Шаблон Description</th>
						<td>
							<textarea name="cpt_templates[<?php echo esc_attr( $cpt_slug ); ?>][desc]" rows="2" class="large-text"><?php echo esc_textarea( $saved_desc ); ?></textarea>
						</td>
					</tr>
					<tr>
						<th scope="row">Индексация (Robots)</th>
						<td>
							<?php $this->render_robots_select( 'cpt_templates[' . $cpt_slug . '][robots]', $saved_robots ); ?>
						</td>
					</tr>
					<?php
				}

				// Dynamic Custom Taxonomies registered by any plugin
				$all_public_taxes = get_taxonomies( array( 'public' => true ), 'objects' );
				$tax_tpls         = isset( $options['tax_templates'] ) && is_array( $options['tax_templates'] ) ? $options['tax_templates'] : array();

				foreach ( $all_public_taxes as $tax_slug => $tax_obj ) {
					if ( in_array( $tax_slug, array( 'category', 'post_tag', 'post_format' ), true ) ) {
						continue;
					}
					$saved_tax_title  = isset( $tax_tpls[ $tax_slug ]['title'] ) ? $tax_tpls[ $tax_slug ]['title'] : '%term% %sep% %sitename%';
					$saved_tax_desc   = isset( $tax_tpls[ $tax_slug ]['desc'] ) ? $tax_tpls[ $tax_slug ]['desc'] : '%term_description%';
					$saved_tax_robots = isset( $tax_tpls[ $tax_slug ]['robots'] ) ? $tax_tpls[ $tax_slug ]['robots'] : '';
					?>
					<tr>
						<th colspan="2" class="seo-section-title" style="background: #f8fafc; color: #334155;">
							🏷️ Таксономия: <strong><?php echo esc_html( $tax_obj->labels->name ); ?></strong> (код: <code><?php echo esc_html( $tax_slug ); ?></code>)
						</th>
					</tr>
					<tr>
						<th scope="row">Шаблон Title</th>
						<td>
							<input type="text" name="tax_templates[<?php echo esc_attr( $tax_slug ); ?>][title]" value="<?php echo esc_attr( $saved_tax_title ); ?>" class="large-text" />
						</td>
					</tr>
					<tr>
						<th scope="row">Шаблон Description</th>
						<td>
							<textarea name="tax_templates[<?php echo esc_attr( $tax_slug ); ?>][desc]" rows="2" class="large-text"><?php echo esc_textarea( $saved_tax_desc ); ?></textarea>
						</td>
					</tr>
					<tr>
						<th scope="row">Индексация (Robots)</th>
						<td>
							<?php $this->render_robots_select( 'tax_templates[' . $tax_slug . '][robots]', $saved_tax_robots ); ?>
						</td>
					</tr>
					<?php
				}
				?>
			</table>

			<?php submit_button( __( 'Сохранить шаблоны Title и Meta', 'seo-core-best' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Tab: Social Networks & OpenGraph
	 */
	protected function render_tab_social( $options ) {
		$enable_og      = isset( $options['enable_opengraph'] ) ? $options['enable_opengraph'] : 1;
		$enable_tw      = isset( $options['enable_twitter_cards'] ) ? $options['enable_twitter_cards'] : 1;
		$tw_type        = isset( $options['twitter_card_type'] ) ? $options['twitter_card_type'] : 'summary_large_image';
		$default_og_img = isset( $options['default_og_image'] ) ? $options['default_og_image'] : '';
		$social_tg      = isset( $options['social_telegram'] ) ? $options['social_telegram'] : '';
		$social_vk      = isset( $options['social_vk'] ) ? $options['social_vk'] : '';
		$social_yt      = isset( $options['social_youtube'] ) ? $options['social_youtube'] : '';
		$social_tw      = isset( $options['social_twitter'] ) ? $options['social_twitter'] : '';
		$social_fb      = isset( $options['social_facebook'] ) ? $options['social_facebook'] : '';
		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
			<input type="hidden" name="seo_core_action" value="save_settings" />
			<input type="hidden" name="seo_core_tab" value="social" />

			<!-- Card 1: OpenGraph & Facebook / VK / Telegram -->
			<div class="seo-migration-card">
				<div class="migration-card-header">
					<h3>🌐 Разметка OpenGraph (Facebook, ВКонтакте, Telegram, WhatsApp)</h3>
					<span class="seo-status-tag tag-ready">Стандарт соцсетей</span>
				</div>
				<p>Теги OpenGraph (<code>og:title</code>, <code>og:description</code>, <code>og:image</code>, <code>og:url</code>, <code>og:site_name</code>) обеспечивают привлекательный и кликабельный вид ссылок вашего сайта при отправке в мессенджеры (Telegram, WhatsApp) и публикации в социальных сетях.</p>

				<table class="form-table seo-table">
					<tr>
						<th scope="row">Включить OpenGraph</th>
						<td>
							<label>
								<input type="checkbox" name="enable_opengraph" value="1" <?php checked( $enable_og, 1 ); ?> />
								<strong>Генерировать метатеги OpenGraph в шапке сайта (&lt;head&gt;)</strong>
							</label>
							<p class="description">Критически важно для правильного отображения превью страниц в Telegram, VK и WhatsApp.</p>
						</td>
					</tr>
				</table>
			</div>

			<!-- Card 2: Twitter / X Cards -->
			<div class="seo-migration-card">
				<div class="migration-card-header">
					<h3>🐦 Карточки Twitter / X Cards</h3>
					<span class="seo-status-tag tag-ready">Twitter / X</span>
				</div>
				<p>Специальная разметка для платформы X (бывший Twitter), формирующая интерактивную карточку со ссылкой и иллюстрацией.</p>

				<table class="form-table seo-table">
					<tr>
						<th scope="row">Включить Twitter Cards</th>
						<td>
							<label>
								<input type="checkbox" name="enable_twitter_cards" value="1" <?php checked( $enable_tw, 1 ); ?> />
								<strong>Выводить теги twitter:card, twitter:title, twitter:image, twitter:site</strong>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="twitter_card_type">Формат карточки Twitter</label></th>
						<td>
							<select name="twitter_card_type" id="twitter_card_type">
								<option value="summary_large_image" <?php selected( $tw_type, 'summary_large_image' ); ?>>Большое изображение (summary_large_image) — Рекомендуется</option>
								<option value="summary" <?php selected( $tw_type, 'summary' ); ?>>Компактная карточка (summary)</option>
							</select>
						</td>
					</tr>
				</table>
			</div>

			<!-- Card 3: Default Share Image -->
			<div class="seo-migration-card">
				<div class="migration-card-header">
					<h3>🖼️ Изображение для соцсетей по умолчанию (Default Share Image)</h3>
					<span class="seo-status-tag tag-info">Запасное изображение</span>
				</div>
				<p>Это изображение автоматически используется при публикации главной страницы, рубрик или записей, у которых <strong>не установлена собственная миниатюра (Featured Image)</strong>.</p>

				<table class="form-table seo-table">
					<tr>
						<th scope="row"><label for="default_og_image">URL изображения</label></th>
						<td>
							<div style="display: flex; gap: 10px; align-items: center; max-width: 650px;">
								<input type="url" name="default_og_image" id="default_og_image" value="<?php echo esc_url( $default_og_img ); ?>" class="regular-text" style="flex: 1;" placeholder="https://aliprofi.ru/wp-content/uploads/og-image.jpg" />
								<button type="button" class="button button-secondary seo-media-upload-btn" data-target="#default_og_image" data-preview="#og_image_preview" data-title="Выберите изображение для соцсетей">
									📁 Выбрать / Загрузить
								</button>
								<button type="button" class="button button-link-delete seo-media-clear-btn" data-target="#default_og_image" data-preview="#og_image_preview">
									✕
								</button>
							</div>
							<p class="description">Рекомендуемый размер: <strong>1200 × 630 пикселей</strong> (соотношение 1.91:1, форматы JPG или PNG).</p>
							<div id="og_image_preview">
								<?php if ( ! empty( $default_og_img ) ) : ?>
									<img src="<?php echo esc_url( $default_og_img ); ?>" style="max-width: 280px; max-height: 160px; object-fit: cover; border-radius: 6px; margin-top: 10px; border: 1px solid #cbd5e1; display: block;" />
								<?php endif; ?>
							</div>
						</td>
					</tr>
				</table>
			</div>

			<!-- Card 4: Social Accounts / Profiles -->
			<div class="seo-migration-card">
				<div class="migration-card-header">
					<h3>📱 Профили и каналы сайта в социальных сетях</h3>
					<span class="seo-status-tag tag-success">Schema.org Knowledge Graph</span>
				</div>
				<p>Укажите ссылки на ваши официальные сообщества и каналы. Плагин свяжет их с сайтом в микроразметке <strong>Schema.org Organization (sameAs)</strong> для поисковиков Google и Яндекс, а также для атрибуции авторства карточек.</p>

				<table class="form-table seo-table">
					<tr>
						<th scope="row"><label for="social_telegram">✈️ Telegram (Канал или Чат)</label></th>
						<td>
							<input type="text" name="social_telegram" id="social_telegram" value="<?php echo esc_attr( $social_tg ); ?>" class="regular-text" placeholder="https://t.me/aliprofi или @aliprofi" />
							<p class="description">Ссылка на ваш Telegram-канал или группу проекта.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="social_vk">🔵 ВКонтакте (Сообщество или Профиль)</label></th>
						<td>
							<input type="url" name="social_vk" id="social_vk" value="<?php echo esc_url( $social_vk ); ?>" class="regular-text" placeholder="https://vk.com/aliprofi" />
							<p class="description">Ссылка на группу или паблик ВКонтакте.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="social_youtube">▶️ YouTube (Канал)</label></th>
						<td>
							<input type="url" name="social_youtube" id="social_youtube" value="<?php echo esc_url( $social_yt ); ?>" class="regular-text" placeholder="https://youtube.com/@aliprofi" />
							<p class="description">Ссылка на YouTube-канал проекта.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="social_twitter">🐦 Twitter / X (Имя пользователя)</label></th>
						<td>
							<input type="text" name="social_twitter" id="social_twitter" value="<?php echo esc_attr( $social_tw ); ?>" class="regular-text" placeholder="@aliprofi" />
							<p class="description">Имя пользователя Twitter/X (например, <code>@aliprofi</code>). Используется в тегах <code>twitter:site</code> и <code>twitter:creator</code>.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="social_facebook">👥 Facebook (Страница)</label></th>
						<td>
							<input type="url" name="social_facebook" id="social_facebook" value="<?php echo esc_url( $social_fb ); ?>" class="regular-text" placeholder="https://facebook.com/aliprofi" />
							<p class="description">Ссылка на страницу Facebook.</p>
						</td>
					</tr>
				</table>
			</div>

			<p class="submit">
				<button type="submit" class="button button-primary seo-btn-red">
					<?php esc_html_e( 'Сохранить настройки соцсетей', 'seo-core-best' ); ?>
				</button>
			</p>
		</form>
		<?php
	}

	/**
	 * Tab 3: Sitemap
	 */
	protected function render_tab_sitemap( $options ) {
		$pts = get_post_types( array( 'public' => true ), 'objects' );
		$taxes = get_taxonomies( array( 'public' => true ), 'objects' );
		$sitemap_url = home_url( '/sitemap_index.xml' );
		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
			<input type="hidden" name="seo_core_action" value="save_settings" />
			<input type="hidden" name="seo_core_tab" value="sitemap" />

			<div class="seo-callout seo-callout-info">
				<h4>🗺️ Ссылки на карты сайта:</h4>
				<p style="margin-bottom: 6px;">XML-индекс: <a href="<?php echo esc_url( $sitemap_url ); ?>" target="_blank" class="seo-link-sitemap"><strong><?php echo esc_html( $sitemap_url ); ?> ↗</strong></a></p>
				<p style="margin-bottom: 6px;">Google News: <a href="<?php echo esc_url( home_url( '/news-sitemap.xml' ) ); ?>" target="_blank" class="seo-link-sitemap"><strong><?php echo esc_html( home_url( '/news-sitemap.xml' ) ); ?> ↗</strong></a></p>
				<p style="margin-bottom: 6px;">Video Sitemap: <a href="<?php echo esc_url( home_url( '/video-sitemap.xml' ) ); ?>" target="_blank" class="seo-link-sitemap"><strong><?php echo esc_html( home_url( '/video-sitemap.xml' ) ); ?> ↗</strong></a></p>
				<p style="margin: 0;">Catalog Sitemap: <a href="<?php echo esc_url( home_url( '/catalog-sitemap.xml' ) ); ?>" target="_blank" class="seo-link-sitemap"><strong><?php echo esc_html( home_url( '/catalog-sitemap.xml' ) ); ?> ↗</strong></a></p>
			</div>

			<table class="form-table seo-table">
				<tr>
					<th scope="row">Включить XML Карту сайта</th>
					<td>
						<label>
							<input type="checkbox" name="enable_sitemap" value="1" <?php checked( $options['enable_sitemap'], 1 ); ?> />
							Генерировать чистую, быструю XML Карту сайта без тормозов
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row">Количество ссылок на 1 карту</th>
					<td>
						<input type="number" name="sitemap_items_per_page" value="<?php echo esc_attr( $options['sitemap_items_per_page'] ); ?>" min="50" max="50000" step="50" style="width: 120px;" />
						<p class="description">По умолчанию в Rank Math: <code>1000</code>. При превышении автоматически создаются страницы <code>post-sitemap2.xml</code> и т.д.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Включать изображения</th>
					<td>
						<label>
							<input type="checkbox" name="sitemap_include_images" value="1" <?php checked( $options['sitemap_include_images'], 1 ); ?> />
							Добавлять тег <code>&lt;image:image&gt;</code> для главных изображений постов
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row">Типы записей в карте сайта</th>
					<td>
						<?php foreach ( $pts as $pt ) : ?>
							<?php if ( 'attachment' === $pt->name ) continue; ?>
							<label style="display: block; margin-bottom: 6px;">
								<input type="checkbox" name="sitemap_post_types[]" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( in_array( $pt->name, (array) $options['sitemap_post_types'], true ) ); ?> />
								<strong><?php echo esc_html( $pt->labels->name ); ?></strong> (<code><?php echo esc_html( $pt->name ); ?></code>)
							</label>
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<th scope="row">Таксономии в карте сайта</th>
					<td>
						<?php foreach ( $taxes as $tax ) : ?>
							<label style="display: block; margin-bottom: 6px;">
								<input type="checkbox" name="sitemap_taxonomies[]" value="<?php echo esc_attr( $tax->name ); ?>" <?php checked( in_array( $tax->name, (array) $options['sitemap_taxonomies'], true ) ); ?> />
								<strong><?php echo esc_html( $tax->labels->name ); ?></strong> (<code><?php echo esc_html( $tax->name ); ?></code>)
							</label>
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<th colspan="2" class="seo-section-title">📄 HTML Карта сайта (для пользователей)</th>
				</tr>
				<tr>
					<th scope="row">Включить HTML Карту сайта</th>
					<td>
						<label>
							<input type="checkbox" name="enable_html_sitemap" value="1" <?php checked( ! empty( $options['enable_html_sitemap'] ), true ); ?> />
							Выводить красивую HTML-карту сайта по шорткодам <code>[rank_math_html_sitemap]</code> и <code>[seo_html_sitemap]</code>
						</label>
						<p class="description">Полная совместимость со старым шорткодом <code>[rank_math_html_sitemap]</code> из Rank Math. Можно передавать атрибуты: <code>post_types="post,page"</code>, <code>taxonomies="category"</code>, <code>show_dates="false"</code>, <code>sort="alphabetical"</code>.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="html_sitemap_sort">Сортировка записей</label></th>
					<td>
						<?php $html_sort = isset( $options['html_sitemap_sort'] ) ? $options['html_sitemap_sort'] : 'published'; ?>
						<select name="html_sitemap_sort" id="html_sitemap_sort">
							<option value="published" <?php selected( $html_sort, 'published' ); ?>>По дате публикации (сначала новые)</option>
							<option value="modified" <?php selected( $html_sort, 'modified' ); ?>>По дате обновления</option>
							<option value="alphabetical" <?php selected( $html_sort, 'alphabetical' ); ?>>По алфавиту (А–Я)</option>
							<option value="post_id" <?php selected( $html_sort, 'post_id' ); ?>>По ID записи</option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row">Показывать даты</th>
					<td>
						<label>
							<input type="checkbox" name="html_sitemap_show_dates" value="1" <?php checked( ! empty( $options['html_sitemap_show_dates'] ), true ); ?> />
							Отображать дату публикации рядом с каждой записью и страницей
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row">Типы записей в HTML-карте</th>
					<td>
						<?php $html_pts = isset( $options['html_sitemap_post_types'] ) ? (array) $options['html_sitemap_post_types'] : array( 'post', 'page' ); ?>
						<?php foreach ( $pts as $pt ) : ?>
							<?php if ( 'attachment' === $pt->name ) continue; ?>
							<label style="display: block; margin-bottom: 6px;">
								<input type="checkbox" name="html_sitemap_post_types[]" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( in_array( $pt->name, $html_pts, true ) ); ?> />
								<strong><?php echo esc_html( $pt->labels->name ); ?></strong> (<code><?php echo esc_html( $pt->name ); ?></code>)
							</label>
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<th scope="row">Таксономии в HTML-карте</th>
					<td>
						<?php $html_taxes = isset( $options['html_sitemap_taxonomies'] ) ? (array) $options['html_sitemap_taxonomies'] : array( 'category' ); ?>
						<?php foreach ( $taxes as $tax ) : ?>
							<label style="display: block; margin-bottom: 6px;">
								<input type="checkbox" name="html_sitemap_taxonomies[]" value="<?php echo esc_attr( $tax->name ); ?>" <?php checked( in_array( $tax->name, $html_taxes, true ) ); ?> />
								<strong><?php echo esc_html( $tax->labels->name ); ?></strong> (<code><?php echo esc_html( $tax->name ); ?></code>)
							</label>
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="html_sitemap_limit">Лимит записей на секцию</label></th>
					<td>
						<input type="number" name="html_sitemap_limit" id="html_sitemap_limit" value="<?php echo esc_attr( isset( $options['html_sitemap_limit'] ) ? $options['html_sitemap_limit'] : 500 ); ?>" min="0" max="10000" step="50" style="width: 120px;" />
						<p class="description">Укажите <code>0</code>, чтобы выводить все записи без ограничения.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="html_sitemap_exclude_posts">Исключить записи (ID)</label></th>
					<td>
						<input type="text" name="html_sitemap_exclude_posts" id="html_sitemap_exclude_posts" value="<?php echo esc_attr( isset( $options['html_sitemap_exclude_posts'] ) ? $options['html_sitemap_exclude_posts'] : '' ); ?>" class="regular-text" placeholder="например: 12, 45, 108" />
						<p class="description">ID записей или страниц через запятую. Записи со статусом <code>noindex</code> исключаются автоматически.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="html_sitemap_exclude_terms">Исключить рубрики/метки (ID)</label></th>
					<td>
						<input type="text" name="html_sitemap_exclude_terms" id="html_sitemap_exclude_terms" value="<?php echo esc_attr( isset( $options['html_sitemap_exclude_terms'] ) ? $options['html_sitemap_exclude_terms'] : '' ); ?>" class="regular-text" placeholder="например: 1, 7" />
					</td>
				</tr>
				<tr>
					<th colspan="2" class="seo-section-title">📰 Google News Sitemap (Новостная карта сайта)</th>
				</tr>
				<tr>
					<th scope="row">Включить News Sitemap</th>
					<td>
						<label>
							<input type="checkbox" name="enable_news_sitemap" value="1" <?php checked( ! empty( $options['enable_news_sitemap'] ), true ); ?> />
							Генерировать новостную карту <code>/news-sitemap.xml</code> в формате Google News (<code>xmlns:news</code>)
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="news_sitemap_name">Название издания (Publication Name)</label></th>
					<td>
						<input type="text" name="news_sitemap_name" id="news_sitemap_name" value="<?php echo esc_attr( isset( $options['news_sitemap_name'] ) ? $options['news_sitemap_name'] : '' ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" />
						<p class="description">Должно точно совпадать с названием вашего сайта в Google Publisher Center. Если пусто — берётся название сайта/организации.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="news_sitemap_hours">Период публикаций</label></th>
					<td>
						<?php $news_hours = isset( $options['news_sitemap_hours'] ) ? intval( $options['news_sitemap_hours'] ) : 48; ?>
						<select name="news_sitemap_hours" id="news_sitemap_hours">
							<option value="48" <?php selected( $news_hours, 48 ); ?>>Последние 48 часов (стандарт Google News)</option>
							<option value="168" <?php selected( $news_hours, 168 ); ?>>Последние 7 дней</option>
							<option value="720" <?php selected( $news_hours, 720 ); ?>>Последние 30 дней</option>
							<option value="0" <?php selected( $news_hours, 0 ); ?>>Все публикации (без ограничения, до 1000)</option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row">Типы записей для News Sitemap</th>
					<td>
						<?php $news_pts = isset( $options['news_sitemap_post_types'] ) ? (array) $options['news_sitemap_post_types'] : array( 'ali_news', 'post' ); ?>
						<?php foreach ( $pts as $pt ) : ?>
							<?php if ( 'attachment' === $pt->name ) continue; ?>
							<label style="display: block; margin-bottom: 6px;">
								<input type="checkbox" name="news_sitemap_post_types[]" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( in_array( $pt->name, $news_pts, true ) ); ?> />
								<strong><?php echo esc_html( $pt->labels->name ); ?></strong> (<code><?php echo esc_html( $pt->name ); ?></code>)
							</label>
						<?php endforeach; ?>
						<p class="description">Поддерживается плагин новостей <code>ali_news</code> («Новости AliExpress»), обычные записи <code>post</code> и другие типы.</p>
					</td>
				</tr>
			</table>

			<hr style="margin: 28px 0; border: 0; border-top: 1px solid #e2e8f0;" />
			<h3>🎬 Video Sitemap (карта видео для Google / Яндекс)</h3>
			<p class="description" style="margin-bottom: 12px;">Отдельная XML-карта <code>/video-sitemap.xml</code> (схема <code>xmlns:video</code>) для видеообзоров <code>ali-sale</code> (страницы <code>/ali-sale/.../video/</code>) и встроенных видео в статьях.</p>
			<table class="form-table seo-table">
				<tr>
					<th scope="row">Включить Video Sitemap</th>
					<td>
						<label>
							<input type="checkbox" name="enable_video_sitemap" value="1" <?php checked( ! empty( $options['enable_video_sitemap'] ), true ); ?> />
							Генерировать карту видео <code>/video-sitemap.xml</code> и добавлять её в <code>sitemap_index.xml</code>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row">Видео-страницы Ali-Sale</th>
					<td>
						<label>
							<input type="checkbox" name="video_sitemap_ali_sale" value="1" <?php checked( ! empty( $options['video_sitemap_ali_sale'] ), true ); ?> />
							Включать отдельные видео-страницы товаров <code>/ali-sale/{slug}/video/</code> (из метаполей <code>_ali_video_url</code> / <code>_ru_video_data</code>)
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row">Видео в тексте записей</th>
					<td>
						<label>
							<input type="checkbox" name="video_sitemap_content" value="1" <?php checked( ! empty( $options['video_sitemap_content'] ), true ); ?> />
							Искать встроенные видео (YouTube, Rutube, VK Видео, <code>&lt;video&gt;</code>) внутри контента выбранных типов записей
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row">Типы записей для поиска видео</th>
					<td>
						<?php $video_pts = isset( $options['video_sitemap_post_types'] ) ? (array) $options['video_sitemap_post_types'] : array( 'post', 'ali_sale' ); ?>
						<?php foreach ( $pts as $pt ) : ?>
							<?php if ( 'attachment' === $pt->name ) continue; ?>
							<label style="display: block; margin-bottom: 6px;">
								<input type="checkbox" name="video_sitemap_post_types[]" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( in_array( $pt->name, $video_pts, true ) ); ?> />
								<strong><?php echo esc_html( $pt->labels->name ); ?></strong> (<code><?php echo esc_html( $pt->name ); ?></code>)
							</label>
						<?php endforeach; ?>
						<p class="description">Для записей <code>ali_sale</code>, у которых уже есть своя страница <code>/video/</code>, дубль на основной карточке не создаётся.</p>
					</td>
				</tr>
			</table>

			<hr style="margin: 28px 0; border: 0; border-top: 1px solid #e2e8f0;" />
			<h3>🛍️ Catalog Sitemap (категории витрины Ali-Sale)</h3>
			<p class="description" style="margin-bottom: 12px;">Карта <code>/catalog-sitemap.xml</code> для виртуальных посадочных категорий витрины <code>/catalog-aliexpress/{slug}/</code> (без дублей пагинации <code>/page/N/</code>).</p>
			<table class="form-table seo-table">
				<tr>
					<th scope="row">Включить Catalog Sitemap</th>
					<td>
						<label>
							<input type="checkbox" name="enable_catalog_sitemap" value="1" <?php checked( ! empty( $options['enable_catalog_sitemap'] ), true ); ?> />
							Генерировать карту категорий витрины <code>/catalog-sitemap.xml</code> и добавлять её в <code>sitemap_index.xml</code>
						</label>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Сохранить настройки карты сайта', 'seo-core-best' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Tab 4: Redirections
	 */
	protected function render_tab_redirects() {
		global $wpdb;
		$table = Seo_Core_Redirects::get_table_name();
		Seo_Core_Redirects::install_table();

		// Add new redirect form
		$prefill_from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		?>
		<div class="seo-box" <?php echo ( $prefill_from ? 'style="border-color: #3b82f6; background: #eff6ff;"' : '' ); ?>>
			<h3>➕ <?php echo ( $prefill_from ? 'Создать редирект для ' . esc_html( $prefill_from ) : 'Добавить новый 301/302 Редирект' ); ?></h3>
			<form method="post" action="">
				<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
				<input type="hidden" name="seo_core_action" value="add_redirect" />

				<div class="seo-redirect-add-grid">
					<div>
						<label><strong>Откуда (Исходный URL / Путь):</strong></label>
						<input type="text" name="redirect_from" value="<?php echo esc_attr( $prefill_from ); ?>" placeholder="old-page/ или /help/kak-zakazat/" required class="widefat" />
					</div>
					<div>
						<label><strong>Куда (Целевой URL):</strong></label>
						<input type="text" name="redirect_to" placeholder="https://aliprofi.ru/new-page/ или /new-page/" required class="widefat" <?php echo ( $prefill_from ? 'autofocus' : '' ); ?> />
					</div>
					<div style="width: 120px;">
						<label><strong>Код:</strong></label>
						<select name="redirect_code" class="widefat">
							<option value="301">301 (Permanent)</option>
							<option value="302">302 (Temporary)</option>
							<option value="307">307 (Temporary)</option>
						</select>
					</div>
					<div style="width: 140px;">
						<label><strong>Тип совпадения:</strong></label>
						<select name="redirect_match_type" class="widefat">
							<option value="exact">Exact (Точное)</option>
							<option value="contains">Contains (Часть)</option>
							<option value="regex">Regex (Регулярка)</option>
						</select>
					</div>
					<div style="align-self: flex-end;">
						<button type="submit" class="button button-primary">Добавить редирект</button>
					</div>
				</div>
			</form>
		</div>

		<?php
		// Fetch redirects with search, filters & sorting
		$search      = isset( $_GET['s_redir'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s_redir'] ) ) ) : '';
		$hits_filter = isset( $_GET['hits_f'] ) ? sanitize_key( $_GET['hits_f'] ) : 'all';
		$code_filter = isset( $_GET['code_f'] ) ? sanitize_key( $_GET['code_f'] ) : 'all';
		$type_filter = isset( $_GET['type_f'] ) ? sanitize_key( $_GET['type_f'] ) : 'all';
		$orderby     = isset( $_GET['orderby'] ) && 'hits' === $_GET['orderby'] ? 'hits' : 'id';
		$order       = isset( $_GET['order'] ) && 'ASC' === strtoupper( $_GET['order'] ) ? 'ASC' : 'DESC';

		$paged    = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
		$per_page = 50;
		$offset   = ( $paged - 1 ) * $per_page;

		$where_parts = array( '1=1' );
		$params      = array();
		if ( ! empty( $search ) ) {
			$like          = '%' . $wpdb->esc_like( $search ) . '%';
			$where_parts[] = '(url_from LIKE %s OR url_to LIKE %s)';
			$params[]      = $like;
			$params[]      = $like;
		}
		if ( 'zero' === $hits_filter ) {
			$where_parts[] = 'hits = 0';
		} elseif ( 'le5' === $hits_filter ) {
			$where_parts[] = 'hits <= 5';
		} elseif ( 'gt0' === $hits_filter ) {
			$where_parts[] = 'hits > 0';
		}
		if ( in_array( $code_filter, array( '301', '302', '307' ), true ) ) {
			$where_parts[] = 'redirect_code = %d';
			$params[]      = intval( $code_filter );
		}
		if ( in_array( $type_filter, array( 'exact', 'contains', 'regex' ), true ) ) {
			$where_parts[] = 'match_type = %s';
			$params[]      = $type_filter;
		}

		$where_sql   = implode( ' AND ', $where_parts );
		$total_items = ! empty( $params )
			? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM {$table} WHERE {$where_sql}", $params ) )
			: (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table}" );

		$total_pages  = ceil( $total_items / $per_page );
		$query_params = array_merge( $params, array( $per_page, $offset ) );
		$redirects    = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d", $query_params ),
			ARRAY_A
		);

		$zero_count  = Seo_Core_Redirects::count_zero_hits();
		$batch_nonce = wp_create_nonce( 'seo_core_redirects_batch' );
		$next_hits_order = ( 'hits' === $orderby && 'DESC' === $order ) ? 'ASC' : 'DESC';
		$sort_hits_url   = add_query_arg( array(
			'page'    => 'seo-core-best-redirects',
			'tab'     => 'redirects',
			's_redir' => $search ?: false,
			'hits_f'  => $hits_filter,
			'code_f'  => $code_filter,
			'type_f'  => $type_filter,
			'orderby' => 'hits',
			'order'   => $next_hits_order,
		), admin_url( 'admin.php' ) );
		?>

		<!-- Query Params Normalization Settings -->
		<details style="background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:12px 16px;margin-top:16px;">
			<summary style="cursor:pointer;font-weight:600;color:#1e293b;">⚙️ Настройка нормализации query-параметров (игнорировать метки при редиректах)</summary>
			<form method="post" action="" style="margin-top:12px;">
				<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
				<input type="hidden" name="seo_core_action" value="save_redirect_settings" />
				<p class="description">Параметры, которые удаляются из URL перед проверкой exact-редиректов (по одному в строке или через запятую), чтобы не плодить дубли правил для <code>?utm_source=...</code>, <code>?srsltid=...</code>:</p>
				<textarea name="redirect_ignore_query_params" rows="3" class="large-text" style="margin-top:6px;font-family:monospace;"><?php echo esc_textarea( Seo_Core_Options::get( 'redirect_ignore_query_params', '' ) ); ?></textarea>
				<?php submit_button( 'Сохранить параметры', 'secondary', 'submit', false, array( 'style' => 'margin-top:8px;' ) ); ?>
			</form>
		</details>

		<div class="seo-box" style="margin-top: 16px;">
			<div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 14px;">
				<h3 style="margin: 0;">📋 Активные правила (<?php echo ! empty( $search ) ? 'Найдено: ' : 'Всего: '; ?><?php echo esc_html( $total_items ); ?>)</h3>

				<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
					<button type="button" id="seo-btn-check-chains" class="button button-secondary">🔍 Проверить правила (цепочки / циклы)</button>
					<button type="button" id="seo-btn-open-zero-modal" class="button" style="color:#b91c1c;border-color:#fca5a5;">🧹 Очистить с 0 / мало хитов<?php echo $zero_count > 0 ? ' (0: ' . intval( $zero_count ) . ')' : ''; ?></button>
				</div>
			</div>

			<!-- Filters & Search Bar -->
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-bottom: 14px; background:#f8fafc; padding:10px 12px; border-radius:6px; border:1px solid #e2e8f0;">
				<input type="hidden" name="page" value="seo-core-best-redirects" />
				<input type="hidden" name="tab" value="redirects" />
				<select name="hits_f">
					<option value="all" <?php selected( $hits_filter, 'all' ); ?>>Хиты: Все</option>
					<option value="zero" <?php selected( $hits_filter, 'zero' ); ?>>0 хитов</option>
					<option value="le5" <?php selected( $hits_filter, 'le5' ); ?>>&le; 5 хитов</option>
					<option value="gt0" <?php selected( $hits_filter, 'gt0' ); ?>>&gt; 0 хитов</option>
				</select>
				<select name="code_f">
					<option value="all" <?php selected( $code_filter, 'all' ); ?>>Код: Все</option>
					<option value="301" <?php selected( $code_filter, '301' ); ?>>301</option>
					<option value="302" <?php selected( $code_filter, '302' ); ?>>302</option>
					<option value="307" <?php selected( $code_filter, '307' ); ?>>307</option>
				</select>
				<select name="type_f">
					<option value="all" <?php selected( $type_filter, 'all' ); ?>>Тип: Все</option>
					<option value="exact" <?php selected( $type_filter, 'exact' ); ?>>exact</option>
					<option value="contains" <?php selected( $type_filter, 'contains' ); ?>>contains</option>
					<option value="regex" <?php selected( $type_filter, 'regex' ); ?>>regex</option>
				</select>
				<input type="search" name="s_redir" value="<?php echo esc_attr( $search ); ?>" placeholder="Поиск по Откуда / Куда..." class="regular-text" style="width: 210px;" />
				<button type="submit" class="button button-primary">Применить</button>
				<?php if ( ! empty( $search ) || 'all' !== $hits_filter || 'all' !== $code_filter || 'all' !== $type_filter ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=seo-core-best-redirects&tab=redirects' ) ); ?>" class="button button-link-delete">Сбросить</a>
				<?php endif; ?>
			</form>

			<!-- Chain & Issues Check Results Container -->
			<div id="seo-chains-panel" style="display:none;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:14px;margin-bottom:16px;">
				<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px;">
					<strong id="seo-chains-status">Проверка правил...</strong>
					<div style="display:flex;gap:8px;align-items:center;">
						<button type="button" id="seo-btn-collapse-all-chains" class="button button-primary button-small" style="display:none;">⚡ Схлопнуть все цепочки</button>
						<button type="button" class="button button-small" onclick="document.getElementById('seo-chains-panel').style.display='none';">Закрыть</button>
					</div>
				</div>
				<div style="height:8px;background:#fef3c7;border-radius:4px;overflow:hidden;margin-bottom:10px;">
					<div id="seo-chains-progress" style="height:100%;width:0%;background:#d97706;transition:width 0.2s;"></div>
				</div>
				<div id="seo-chains-list"></div>
			</div>

			<form method="post" action="" id="seo-redirects-bulk-form">
				<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
				<input type="hidden" name="seo_core_action" value="bulk_delete_redirects" />

				<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;flex-wrap:wrap;gap:8px;">
					<button type="submit" class="button button-secondary" onclick="return confirm('Удалить выбранные правила редиректов?');">🗑️ Удалить выбранные</button>
					<?php if ( $total_pages > 1 ) : ?>
						<div class="tablenav-pages">
							<span class="displaying-num"><?php printf( 'Стр. %d из %d', $paged, $total_pages ); ?></span>
							<?php for ( $i = 1; $i <= min( 10, $total_pages ); $i++ ) : ?>
								<?php
								$p_url = add_query_arg( array(
									'page'    => 'seo-core-best-redirects',
									'tab'     => 'redirects',
									's_redir' => $search ?: false,
									'hits_f'  => $hits_filter,
									'code_f'  => $code_filter,
									'type_f'  => $type_filter,
									'orderby' => $orderby,
									'order'   => $order,
									'paged'   => $i,
								), admin_url( 'admin.php' ) );
								?>
								<a href="<?php echo esc_url( $p_url ); ?>" class="button button-small <?php echo ( $paged === $i ? 'button-primary' : '' ); ?>"><?php echo $i; ?></a>
							<?php endfor; ?>
						</div>
					<?php endif; ?>
				</div>

				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th style="width: 32px;"><input type="checkbox" id="seo-redir-select-all" /></th>
							<th style="width: 28%;">Исходный URL (Откуда)</th>
							<th style="width: 34%;">Целевой URL (Куда)</th>
							<th style="width: 65px;">Код</th>
							<th style="width: 75px;">Тип</th>
							<th style="width: 85px;">
								<a href="<?php echo esc_url( $sort_hits_url ); ?>">
									Хиты <?php echo ( 'hits' === $orderby ) ? ( 'ASC' === $order ? '▲' : '▼' ) : '↕'; ?>
								</a>
							</th>
							<th style="width: 80px;">Действие</th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $redirects ) ) : ?>
							<tr>
								<td colspan="7" style="text-align: center; padding: 20px;">
									<?php echo ! empty( $search ) ? 'По вашему запросу редиректов не найдено.' : 'Редиректы еще не добавлены.'; ?>
								</td>
							</tr>
						<?php else : ?>
							<?php foreach ( $redirects as $r ) : ?>
								<tr>
									<td><input type="checkbox" name="redirect_ids[]" value="<?php echo intval( $r['id'] ); ?>" class="seo-redir-cb" /></td>
									<td style="word-break: break-all;"><code><?php echo esc_html( $r['url_from'] ); ?></code></td>
									<td style="word-break: break-all;"><a href="<?php echo esc_url( $r['url_to'] ); ?>" target="_blank"><?php echo esc_html( $r['url_to'] ); ?> ↗</a></td>
									<td><span class="badge-code"><?php echo esc_html( $r['redirect_code'] ); ?></span></td>
									<td><?php echo esc_html( $r['match_type'] ); ?></td>
									<td><strong><?php echo esc_html( $r['hits'] ); ?></strong></td>
									<td>
										<button type="button" class="button button-small button-link-delete seo-single-del-redir" data-id="<?php echo esc_attr( $r['id'] ); ?>">Удалить</button>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</form>
		</div>

		<!-- Low-Hits Cleanup Modal -->
		<div id="seo-zero-modal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.7);z-index:99999;align-items:center;justify-content:center;">
			<div style="background:#fff;border-radius:10px;max-width:520px;width:92%;padding:22px;box-shadow:0 20px 25px -5px rgba(0,0,0,0.2);">
				<h3 style="margin-top:0;">🧹 Массовая очистка неиспользуемых редиректов</h3>
				<div style="margin-bottom:12px;">
					<label for="seo-low-hits-max" style="font-weight:600;">Удалить правила, у которых хитов &le; </label>
					<input type="number" id="seo-low-hits-max" value="0" min="0" max="1000" style="width:80px;margin-left:6px;" />
					<div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap;">
						<button type="button" class="button button-small seo-hit-preset" data-val="0">0 хитов</button>
						<button type="button" class="button button-small seo-hit-preset" data-val="1">&le; 1</button>
						<button type="button" class="button button-small seo-hit-preset" data-val="3">&le; 3</button>
						<button type="button" class="button button-small seo-hit-preset" data-val="5">&le; 5</button>
						<button type="button" class="button button-small seo-hit-preset" data-val="10">&le; 10</button>
					</div>
				</div>
				<p>Будет удалено правил: <strong id="seo-low-hits-count"><?php echo intval( $zero_count ); ?></strong> шт.</p>
				<p style="font-size:13px;color:#475569;">Рекомендуем сначала скачать резервную копию (удаление пройдёт пачками по 300 записей без таймаутов):</p>
				<div style="display:flex;gap:8px;margin-bottom:16px;">
					<a href="<?php echo esc_url( admin_url( 'admin-ajax.php?action=seo_core_redirects_export_zero&format=json&max_hits=0&nonce=' . $batch_nonce ) ); ?>" id="seo-export-low-json" class="button">⬇️ Скачать JSON бэкап</a>
					<a href="<?php echo esc_url( admin_url( 'admin-ajax.php?action=seo_core_redirects_export_zero&format=csv&max_hits=0&nonce=' . $batch_nonce ) ); ?>" id="seo-export-low-csv" class="button">⬇️ Скачать CSV бэкап</a>
				</div>
				<div id="seo-zero-progress-wrap" style="display:none;margin-bottom:14px;">
					<div style="height:10px;background:#f1f5f9;border-radius:5px;overflow:hidden;margin-bottom:6px;">
						<div id="seo-zero-progress-bar" style="height:100%;width:0%;background:#dc2626;transition:width 0.2s;"></div>
					</div>
					<div id="seo-zero-progress-text" style="font-size:12px;color:#334155;">Удаление...</div>
				</div>
				<div style="display:flex;justify-content:flex-end;gap:8px;">
					<button type="button" class="button" onclick="document.getElementById('seo-zero-modal').style.display='none';">Отмена</button>
					<button type="button" id="seo-btn-start-zero-del" class="button button-primary" style="background:#dc2626;border-color:#dc2626;">Удалить выбранные правила</button>
				</div>
			</div>
		</div>

		<form method="post" action="" id="seo-single-del-form" style="display:none;">
			<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
			<input type="hidden" name="seo_core_action" value="delete_redirect" />
			<input type="hidden" name="redirect_id" id="seo-single-del-id" value="" />
		</form>

		<script>
		jQuery(function($){
			var batchNonce = '<?php echo esc_js( $batch_nonce ); ?>';

			$('#seo-redir-select-all').on('change', function(){
				$('.seo-redir-cb').prop('checked', this.checked);
			});

			$(document).on('click', '.seo-single-del-redir', function(){
				if (!confirm('Удалить этот редирект?')) return;
				$('#seo-single-del-id').val($(this).data('id'));
				$('#seo-single-del-form').submit();
			});

			// Low-hits modal, dynamic counter & batch delete
			var currentLowHitsTotal = <?php echo intval( $zero_count ); ?>;

			function updateLowHitsUI(val) {
				val = Math.max(0, parseInt(val, 10) || 0);
				$('#seo-low-hits-max').val(val);
				$('#seo-low-hits-count').text('...');
				var baseExport = '<?php echo esc_js( admin_url( 'admin-ajax.php?action=seo_core_redirects_export_zero&nonce=' . $batch_nonce ) ); ?>';
				$('#seo-export-low-json').attr('href', baseExport + '&format=json&max_hits=' + val);
				$('#seo-export-low-csv').attr('href', baseExport + '&format=csv&max_hits=' + val);

				$.post(ajaxurl, { action: 'seo_core_redirects_count_low_hits', nonce: batchNonce, max_hits: val }, function(res){
					if (res.success) {
						currentLowHitsTotal = res.data.count;
						$('#seo-low-hits-count').text(currentLowHitsTotal);
						$('#seo-btn-start-zero-del').prop('disabled', currentLowHitsTotal === 0);
					}
				});
			}

			$('#seo-btn-open-zero-modal').on('click', function(){
				$('#seo-zero-modal').css('display', 'flex');
				updateLowHitsUI($('#seo-low-hits-max').val());
			});

			$(document).on('click', '.seo-hit-preset', function(){
				updateLowHitsUI($(this).data('val'));
			});

			$('#seo-low-hits-max').on('change input', function(){
				updateLowHitsUI($(this).val());
			});

			$('#seo-btn-start-zero-del').on('click', function(){
				var maxHits = Math.max(0, parseInt($('#seo-low-hits-max').val(), 10) || 0);
				if (currentLowHitsTotal <= 0) return;
				if (!confirm('Точно удалить все правила с хитами <= ' + maxHits + ' (' + currentLowHitsTotal + ' шт.)?')) return;

				var btn = $(this);
				btn.prop('disabled', true);
				$('#seo-zero-progress-wrap').show();
				var totalTarget = currentLowHitsTotal;
				var deletedTotal = 0;

				function nextBatch() {
					$.post(ajaxurl, { action: 'seo_core_redirects_delete_zero_batch', nonce: batchNonce, max_hits: maxHits }, function(res){
						if (!res.success) {
							$('#seo-zero-progress-text').text('Ошибка: ' + (res.data || 'сбой'));
							return;
						}
						deletedTotal += res.data.deleted;
						var pct = totalTarget > 0 ? Math.min(100, Math.round((deletedTotal / totalTarget) * 100)) : 100;
						$('#seo-zero-progress-bar').css('width', pct + '%');
						$('#seo-zero-progress-text').text('Удалено: ' + deletedTotal + ' (осталось: ' + res.data.remaining + ')');

						if (res.data.remaining > 0 && res.data.deleted > 0) {
							nextBatch();
						} else {
							$('#seo-zero-progress-text').text('Готово! Перезагрузка...');
							setTimeout(function(){ location.reload(); }, 800);
						}
					});
				}
				nextBatch();
			});

			// Batch check chains & broken/noindex targets
			var detectedChains = [];
			$('#seo-btn-check-chains').on('click', function(){
				var btn = $(this);
				btn.prop('disabled', true);
				$('#seo-chains-panel').show();
				$('#seo-chains-list').empty();
				$('#seo-btn-collapse-all-chains').hide().prop('disabled', false);
				var allIssues = [];
				detectedChains = [];
				var offset = 0;

				function checkBatch() {
					$.post(ajaxurl, { action: 'seo_core_redirects_check_batch', nonce: batchNonce, offset: offset, limit: 100 }, function(res){
						if (!res.success) {
							$('#seo-chains-status').text('Ошибка: ' + res.data);
							btn.prop('disabled', false);
							return;
						}
						var d = res.data;
						var pct = d.total > 0 ? Math.min(100, Math.round((d.checked / d.total) * 100)) : 100;
						$('#seo-chains-progress').css('width', pct + '%');
						$('#seo-chains-status').text('Проверено: ' + d.checked + ' из ' + d.total + ' (проблем: ' + (allIssues.length + d.issues.length) + ')');

						if (d.issues && d.issues.length) {
							allIssues = allIssues.concat(d.issues);
							d.issues.forEach(function(it){
								var extraBtn = '';
								if (it.type === 'chain' && it.chain_target) {
									detectedChains.push({ id: it.id, target: it.chain_target });
									extraBtn = ' <button type="button" class="button button-small seo-collapse-chain-btn" data-id="' + it.id + '" data-target="' + $('<div>').text(it.chain_target).html() + '">⚡ Схлопнуть в → ' + $('<div>').text(it.chain_target).html() + '</button>';
								}
								$('#seo-chains-list').append(
									'<div style="padding:6px 0;border-bottom:1px dashed #fde68a;font-size:12px;">' +
									'<strong>' + it.label + '</strong>: <code>' + $('<div>').text(it.url_from).html() + '</code> → <code>' + $('<div>').text(it.url_to).html() + '</code>' +
									extraBtn + '</div>'
								);
							});
						}

						if (!d.done) {
							offset = d.checked;
							checkBatch();
						} else {
							btn.prop('disabled', false);
							if (detectedChains.length > 0) {
								$('#seo-btn-collapse-all-chains').text('⚡ Схлопнуть все цепочки (' + detectedChains.length + ')').show();
							}
							if (allIssues.length === 0) {
								$('#seo-chains-list').html('<div style="color:#16a34a;font-weight:600;">✅ Цепочек, циклов и битых целей не найдено!</div>');
							}
						}
					});
				}
				checkBatch();
			});

			// Collapse ALL detected chains in batches of 50
			$('#seo-btn-collapse-all-chains').on('click', function(){
				if (!detectedChains.length) return;
				if (!confirm('Схлопнуть все найденные цепочки (' + detectedChains.length + ' шт.) в прямые редиректы?')) return;

				var btn = $(this);
				btn.prop('disabled', true);
				var total = detectedChains.length;
				var doneCount = 0;
				var batchSize = 50;

				function nextCollapseBatch() {
					var slice = detectedChains.slice(doneCount, doneCount + batchSize);
					if (!slice.length) {
						$('#seo-chains-progress').css('width', '100%');
						$('#seo-chains-status').html('<span style="color:#16a34a;">✅ Все цепочки (' + doneCount + ' шт.) успешно схлопнуты!</span>');
						$('.seo-collapse-chain-btn').replaceWith('<span style="color:#16a34a;font-weight:600;"> ✅ Схлопнуто!</span>');
						btn.hide();
						return;
					}

					$.post(ajaxurl, {
						action: 'seo_core_redirects_collapse_all_chains',
						nonce: batchNonce,
						chains: JSON.stringify(slice)
					}, function(res){
						if (res.success) {
							doneCount += slice.length;
							var pct = Math.min(100, Math.round((doneCount / total) * 100));
							$('#seo-chains-progress').css('width', pct + '%');
							$('#seo-chains-status').text('Схлопывание цепочек: ' + doneCount + ' из ' + total + '...');
							nextCollapseBatch();
						} else {
							btn.prop('disabled', false);
							alert('Ошибка при схлопывании: ' + (res.data || 'сбой'));
						}
					}).fail(function(){
						btn.prop('disabled', false);
						alert('Сетевая ошибка при пакетном схлопывании.');
					});
				}

				nextCollapseBatch();
			});

			$(document).on('click', '.seo-collapse-chain-btn', function(){
				var btn = $(this);
				btn.prop('disabled', true).text('Схлопывание...');
				$.post(ajaxurl, {
					action: 'seo_core_redirects_collapse_chain',
					nonce: batchNonce,
					id: btn.data('id'),
					target: btn.data('target')
				}, function(res){
					if (res.success) {
						btn.replaceWith('<span style="color:#16a34a;font-weight:600;"> ✅ Схлопнуто!</span>');
					} else {
						btn.prop('disabled', false).text('Ошибка');
					}
				});
			});
		});
		</script>
		<?php
	}

	/**
	 * Tab: 404 Error Monitor
	 */
	protected function render_tab_404_monitor() {
		Seo_Core_404_Monitor::install_table();

		$stats = Seo_Core_404_Monitor::get_stats();

		$current_filter = isset( $_GET['file_type'] ) ? sanitize_text_field( $_GET['file_type'] ) : 'all';
		$ref_filter     = isset( $_GET['ref_type'] ) ? sanitize_key( $_GET['ref_type'] ) : '';
		$ua_filter      = isset( $_GET['ua_type'] ) ? sanitize_key( $_GET['ua_type'] ) : '';
		$search_query   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$orderby        = isset( $_GET['orderby'] ) ? sanitize_text_field( $_GET['orderby'] ) : 'last_accessed';
		$order          = isset( $_GET['order'] ) ? sanitize_text_field( $_GET['order'] ) : 'DESC';
		$paged          = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
		$per_page       = 50;

		$log_data = Seo_Core_404_Monitor::get_logs( array(
			'paged'        => $paged,
			'per_page'     => $per_page,
			'file_type'    => $current_filter,
			'referer_type' => $ref_filter,
			'ua_type'      => $ua_filter,
			'search'       => $search_query,
			'orderby'      => $orderby,
			'order'        => $order,
		) );

		$items       = $log_data['items'];
		$total_items = $log_data['total'];
		$total_pages = $log_data['total_pages'];
		?>
		<!-- 404 Stats Banner -->
		<div class="seo-404-stats-grid">
			<div class="seo-404-stat-card card-danger">
				<span class="stat-title">Всего 404 переходов</span>
				<span class="stat-value"><?php echo number_format_i18n( $stats['total_hits'] ); ?></span>
				<span class="stat-sub">суммарно запросов</span>
			</div>
			<div class="seo-404-stat-card card-warning">
				<span class="stat-title">Уникальных битых URL</span>
				<span class="stat-value"><?php echo number_format_i18n( $stats['total_urls'] ); ?></span>
				<span class="stat-sub">адресов в базе</span>
			</div>
			<div class="seo-404-stat-card card-blue">
				<span class="stat-title">📄 Страницы (HTML)</span>
				<span class="stat-value"><?php echo number_format_i18n( $stats['pages_count'] ); ?></span>
				<span class="stat-sub">битых страниц сайта</span>
			</div>
			<div class="seo-404-stat-card card-orange">
				<span class="stat-title">🖼️ Картинки (Images)</span>
				<span class="stat-value"><?php echo number_format_i18n( $stats['images_count'] ); ?></span>
				<span class="stat-sub">ненайденных картинок</span>
			</div>
			<div class="seo-404-stat-card card-gray">
				<span class="stat-title">⚙️ Скрипты и Ассеты</span>
				<span class="stat-value"><?php echo number_format_i18n( $stats['assets_count'] ); ?></span>
				<span class="stat-sub">.css, .js, шрифты</span>
			</div>
		</div>

		<!-- Ignore 404 Noise & Bot Auto-Ban Settings -->
		<details style="background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:12px 16px;margin-bottom:14px;">
			<summary style="cursor:pointer;font-weight:600;color:#1e293b;">
				🛡️ Защита от сканеров и фильтрация ботов в 404
				<span style="font-size:12px;font-weight:500;margin-left:8px;color:<?php echo Seo_Core_Options::get( 'autoban_scanners_instant', 1 ) ? '#16a34a' : '#64748b'; ?>;">
					(Автобан сканеров: <?php echo Seo_Core_Options::get( 'autoban_scanners_instant', 1 ) ? 'ВКЛ' : 'ВЫКЛ'; ?> • Боты скрыты: <?php echo Seo_Core_Options::get( 'hide_bots_from_404', 1 ) ? 'ДА' : 'НЕТ'; ?>)
				</span>
			</summary>
			<form method="post" action="" style="margin-top:12px;">
				<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
				<input type="hidden" name="seo_core_action" value="save_404_settings" />
				<div style="display:flex;flex-direction:column;gap:8px;margin-bottom:12px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;">
					<label style="font-weight:600;color:#0f172a;">
						<input type="checkbox" name="autoban_scanners_instant" value="1" <?php checked( Seo_Core_Options::get( 'autoban_scanners_instant', 1 ), 1 ); ?> />
						⚡ Мгновенно банить по IP и отдавать <code>403</code> сканерам уязвимостей и не-WordPress файлов (<code>.php</code>, <code>.env</code>, <code>.git</code>, <code>.sql</code>, <code>.bak</code>, <code>wp-config</code>, <code>xmlrpc</code>, <code>sqlmap/python/curl</code>)
					</label>
					<label style="font-weight:600;color:#0f172a;">
						<input type="checkbox" name="hide_bots_from_404" value="1" <?php checked( Seo_Core_Options::get( 'hide_bots_from_404', 1 ), 1 ); ?> />
						🤖 Не записывать ботов, краулеров и запросы без User-Agent в лог 404 (оставлять только живых людей и внутренние битые ссылки)
					</label>
				</div>
				<p class="description">Дополнительные маски путей для игнорирования (по одному на строку, поддерживается <code>*</code>):</p>
				<div style="display:flex;gap:8px;margin:8px 0;flex-wrap:wrap;">
					<button type="button" class="button button-small" id="seo-preset-scanners">+ Пресет: Сканеры конфигов и бэкапов (.env, .git, .sqlite...)</button>
					<button type="button" class="button button-small" id="seo-preset-system">+ Пресет: Системные (.well-known/traffic-advice)</button>
				</div>
				<textarea name="ignore_404_patterns" id="seo_ignore_404_patterns" rows="4" class="large-text" style="font-family:monospace;"><?php echo esc_textarea( Seo_Core_Options::get( 'ignore_404_patterns', '' ) ); ?></textarea>
				<?php submit_button( 'Сохранить правила игнорирования', 'secondary', 'submit', false, array( 'style' => 'margin-top:8px;' ) ); ?>
			</form>
			<script>
			(function(){
				function appendLines(lines) {
					var ta = document.getElementById('seo_ignore_404_patterns');
					var existing = ta.value.split(/\r?\n/).map(function(s){ return s.trim(); }).filter(Boolean);
					lines.forEach(function(l){ if (existing.indexOf(l) === -1) existing.push(l); });
					ta.value = existing.join("\n");
				}
				document.getElementById('seo-preset-scanners')?.addEventListener('click', function(){
					appendLines(['.env', '.git', '.sqlite', 'wp-config.backup.php', 'aws-credentials.json', 'firebase-credentials.json', 'claude_desktop_config.json', 'terraform.tfstate']);
				});
				document.getElementById('seo-preset-system')?.addEventListener('click', function(){
					appendLines(['.well-known/traffic-advice']);
				});
			})();
			</script>
		</details>

		<!-- Filter & Search Toolbar -->
		<div class="seo-404-toolbar">
			<div class="seo-404-filter-pills">
				<a href="?page=seo-core-best-redirects&tab=monitor404&file_type=all<?php echo ( $search_query ? '&s=' . urlencode( $search_query ) : '' ); ?>" class="seo-pill <?php echo ( 'all' === $current_filter && ! $ref_filter && ! $ua_filter ? 'pill-active' : '' ); ?>">
					Все типы (<?php echo esc_html( $stats['total_urls'] ); ?>)
				</a>
				<a href="?page=seo-core-best-redirects&tab=monitor404&file_type=page<?php echo ( $search_query ? '&s=' . urlencode( $search_query ) : '' ); ?>" class="seo-pill <?php echo ( 'page' === $current_filter ? 'pill-active' : '' ); ?>">
					📄 Страницы (<?php echo esc_html( $stats['pages_count'] ); ?>)
				</a>
				<a href="?page=seo-core-best-redirects&tab=monitor404&file_type=image<?php echo ( $search_query ? '&s=' . urlencode( $search_query ) : '' ); ?>" class="seo-pill <?php echo ( 'image' === $current_filter ? 'pill-active' : '' ); ?>">
					🖼️ Картинки (<?php echo esc_html( $stats['images_count'] ); ?>)
				</a>
				<a href="?page=seo-core-best-redirects&tab=monitor404&file_type=asset<?php echo ( $search_query ? '&s=' . urlencode( $search_query ) : '' ); ?>" class="seo-pill <?php echo ( 'asset' === $current_filter ? 'pill-active' : '' ); ?>">
					⚙️ Ассеты (<?php echo esc_html( $stats['assets_count'] ); ?>)
				</a>
				<a href="?page=seo-core-best-redirects&tab=monitor404&file_type=<?php echo esc_attr( $current_filter ); ?>&ref_type=<?php echo ( 'internal' === $ref_filter ? '' : 'internal' ); ?>" class="seo-pill <?php echo ( 'internal' === $ref_filter ? 'pill-active' : '' ); ?>">
					🔗 Внутренние рефереры
				</a>
				<a href="?page=seo-core-best-redirects&tab=monitor404&file_type=<?php echo esc_attr( $current_filter ); ?>&ua_type=<?php echo ( 'bots' === $ua_filter ? '' : 'bots' ); ?>" class="seo-pill <?php echo ( 'bots' === $ua_filter ? 'pill-active' : '' ); ?>">
					🤖 Только боты
				</a>
			</div>

			<div class="seo-404-actions-bar" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
				<!-- Search -->
				<form method="get" action="" class="seo-404-search-form">
					<input type="hidden" name="page" value="seo-core-best-redirects" />
					<input type="hidden" name="tab" value="monitor404" />
					<input type="hidden" name="file_type" value="<?php echo esc_attr( $current_filter ); ?>" />
					<input type="search" name="s" value="<?php echo esc_attr( $search_query ); ?>" placeholder="Поиск по URL, IP или источнику..." class="seo-search-input" />
					<button type="submit" class="button">Найти</button>
					<?php if ( ! empty( $search_query ) ) : ?>
						<a href="?page=seo-core-best-redirects&tab=monitor404&file_type=<?php echo esc_attr( $current_filter ); ?>" class="button button-link">Сбросить</a>
					<?php endif; ?>
				</form>

				<!-- Purge Bots & Clear All Buttons -->
				<?php if ( $stats['total_urls'] > 0 ) : ?>
					<form method="post" action="" onsubmit="return confirm('Удалить из лога 404 всех ботов, сканеры (.php, .env, .git и т.д.), оставив только реальные битые ссылки?');" style="margin: 0;">
						<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
						<input type="hidden" name="seo_core_action" value="purge_bot_404_logs" />
						<button type="submit" class="button button-secondary" style="color: #b45309; border-color: #fcd34d; background: #fffbeb;">
							🧹 Очистить ботов и сканеры
						</button>
					</form>
					<form method="post" action="" onsubmit="return confirm('Вы уверены, что хотите полностью очистить весь лог 404 ошибок?');" style="margin: 0;">
						<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
						<input type="hidden" name="seo_core_action" value="clear_all_404_logs" />
						<button type="submit" class="button button-secondary" style="color: #b91c1c; border-color: #fca5a5;">
							🗑️ Очистить весь лог 404
						</button>
					</form>
				<?php endif; ?>
			</div>
		</div>

		<!-- 404 Table -->
		<div class="seo-box" style="margin-top: 15px; padding: 0; overflow: hidden;">
			<div style="padding: 12px 18px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
				<span style="font-weight: 600; font-size: 14px;">
					Найдено записей: <?php echo esc_html( $total_items ); ?>
					<?php if ( 'last_accessed' === $orderby ) : ?>
						<span style="font-size: 12px; font-weight: normal; color: #64748b;">(Сортировка: по свежести | <a href="?page=seo-core-best&tab=monitor404&file_type=<?php echo esc_attr( $current_filter ); ?>&orderby=hits&order=DESC">Сортировать по частым хитам</a>)</span>
					<?php else : ?>
						<span style="font-size: 12px; font-weight: normal; color: #64748b;">(Сортировка: по хитам | <a href="?page=seo-core-best&tab=monitor404&file_type=<?php echo esc_attr( $current_filter ); ?>&orderby=last_accessed&order=DESC">Сортировать по свежести</a>)</span>
					<?php endif; ?>
				</span>

				<?php if ( $total_pages > 1 ) : ?>
					<div class="tablenav-pages">
						<span class="displaying-num"><?php printf( 'Стр. %d из %d', $paged, $total_pages ); ?></span>
						<?php for ( $i = 1; $i <= min( 10, $total_pages ); $i++ ) : ?>
							<a href="?page=seo-core-best&tab=monitor404&file_type=<?php echo esc_attr( $current_filter ); ?>&orderby=<?php echo esc_attr( $orderby ); ?>&paged=<?php echo $i; ?><?php echo ( $search_query ? '&s=' . urlencode( $search_query ) : '' ); ?>" class="button button-small <?php echo ( $paged === $i ? 'button-primary' : '' ); ?>"><?php echo $i; ?></a>
						<?php endfor; ?>
					</div>
				<?php endif; ?>
			</div>

			<div class="seo-404-table-responsive">
				<table class="wp-list-table widefat striped seo-404-table">
					<thead>
						<tr>
							<th class="col-uri">Битый URL (Куда стучались)</th>
							<th class="col-type">Тип</th>
							<th class="col-hits">Хиты</th>
							<th class="col-ip">IP-адрес</th>
							<th class="col-referer">Источник (Referer)</th>
							<th class="col-ua">Бот / Браузер</th>
							<th class="col-date">Дата</th>
							<th class="col-actions">Действия</th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $items ) ) : ?>
							<tr>
								<td colspan="8" style="text-align: center; padding: 30px; color: #64748b;">
									<?php if ( ! empty( $search_query ) ) : ?>
										По запросу «<?php echo esc_html( $search_query ); ?>» 404 ошибок не найдено.
									<?php else : ?>
										Лог 404 ошибок пуст! На вашем сайте пока не зафиксировано битых ссылок. 🎉
									<?php endif; ?>
								</td>
							</tr>
						<?php else : ?>
							<?php foreach ( $items as $row ) : 
								$clean_uri = ltrim( $row['uri'], '/' );
								$redirect_link = admin_url( 'admin.php?page=seo-core-best&tab=redirects&from=' . urlencode( $clean_uri ) );
								$ip = $row['ip_address'];
								$abuse_link = ! empty( $ip ) && '127.0.0.1' !== $ip ? 'https://www.abuseipdb.com/check/' . urlencode( $ip ) : '';
							?>
								<tr>
									<!-- URI -->
									<td class="col-uri">
										<div class="seo-404-uri-wrap" title="<?php echo esc_attr( $row['uri'] ); ?>">
											<span class="seo-404-uri-text"><?php echo esc_html( $row['uri'] ); ?></span>
										</div>
									</td>

									<!-- File Type Badge -->
									<td class="col-type">
										<?php if ( 'page' === $row['file_type'] ) : ?>
											<span class="seo-badge-type badge-page">📄 Страница</span>
										<?php elseif ( 'image' === $row['file_type'] ) : ?>
											<span class="seo-badge-type badge-image">🖼️ Картинка</span>
										<?php elseif ( 'asset' === $row['file_type'] ) : ?>
											<span class="seo-badge-type badge-asset">⚙️ Ассет</span>
										<?php else : ?>
											<span class="seo-badge-type badge-other">📦 Файл</span>
										<?php endif; ?>
									</td>

									<!-- Hits -->
									<td class="col-hits">
										<span class="seo-hits-pill <?php echo ( $row['hits'] > 5 ? 'hits-high' : '' ); ?>">
											<?php echo esc_html( $row['hits'] ); ?>
										</span>
									</td>

									<!-- IP Address -->
									<td class="col-ip">
										<div class="seo-ip-tag">
											<span class="seo-ip-code"><?php echo esc_html( $ip ? $ip : '—' ); ?></span>
											<?php if ( $abuse_link ) : ?>
												<a href="<?php echo esc_url( $abuse_link ); ?>" target="_blank" title="Проверить репутацию IP на AbuseIPDB (бот/спам)" class="seo-ip-check-link">🔍</a>
											<?php endif; ?>
										</div>
									</td>

									<!-- Referer -->
									<td class="col-referer">
										<?php if ( ! empty( $row['referer'] ) ) : 
											$ref_host    = strtolower( preg_replace( '/^www\./i', '', (string) wp_parse_url( $row['referer'], PHP_URL_HOST ) ) );
											$site_host   = strtolower( preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
											$is_internal = ( '' !== $ref_host && $ref_host === $site_host );
											$ref_path    = wp_parse_url( $row['referer'], PHP_URL_PATH );
										?>
											<div class="seo-ref-block">
												<span class="seo-ref-badge <?php echo ( $is_internal ? 'ref-badge-internal' : 'ref-badge-external' ); ?>">
													<?php echo ( $is_internal ? 'Внутренняя' : 'Внешняя' ); ?>
												</span>
												<a href="<?php echo esc_url( $row['referer'] ); ?>" target="_blank" class="seo-ref-url" title="<?php echo esc_attr( $row['referer'] ); ?>">
													<?php echo esc_html( ( $ref_host ? $ref_host : '' ) . ( $ref_path ? $ref_path : '' ) ); ?> ↗
												</a>
											</div>
										<?php else : ?>
											<span class="seo-ref-direct">Прямой заход / бот</span>
										<?php endif; ?>
									</td>

									<!-- User Agent -->
									<td class="col-ua">
										<span class="seo-ua-box" title="<?php echo esc_attr( $row['user_agent'] ); ?>">
											<?php
											$ua = $row['user_agent'];
											if ( false !== stripos( $ua, 'Googlebot' ) ) {
												echo '🤖 Googlebot';
											} elseif ( false !== stripos( $ua, 'Yandex' ) ) {
												echo '🤖 YandexBot';
											} elseif ( false !== stripos( $ua, 'bingbot' ) ) {
												echo '🤖 Bingbot';
											} elseif ( false !== stripos( $ua, 'Ahrefs' ) ) {
												echo '🤖 AhrefsBot';
											} elseif ( false !== stripos( $ua, 'Mobile' ) ) {
												echo '📱 Мобильный';
											} elseif ( ! empty( $ua ) ) {
												echo '💻 Десктоп';
											} else {
												echo '—';
											}
											?>
										</span>
									</td>

									<!-- Date -->
									<td class="col-date">
										<span class="seo-date-day"><?php echo esc_html( date_i18n( 'd.m.Y', strtotime( $row['last_accessed'] ) ) ); ?></span>
										<span class="seo-date-time"><?php echo esc_html( date_i18n( 'H:i', strtotime( $row['last_accessed'] ) ) ); ?></span>
									</td>

									<!-- Actions -->
									<td class="col-actions">
										<div class="seo-actions-group">
											<a href="<?php echo esc_url( $redirect_link ); ?>" class="button button-small button-primary" title="Создать 301-редирект для этого битого адреса">🔀</a>

											<?php if ( ! empty( $ip ) ) : ?>
												<form method="post" action="" style="display: inline;" onsubmit="return confirm('Заблокировать IP <?php echo esc_js( $ip ); ?> и скрыть его записи в Бан-лист?');">
													<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
													<input type="hidden" name="seo_core_action" value="ban_404_ip" />
													<input type="hidden" name="ban_ip" value="<?php echo esc_attr( $ip ); ?>" />
													<input type="hidden" name="ban_reason" value="<?php echo esc_attr( '404: ' . $row['uri'] ); ?>" />
													<button type="submit" class="button button-small" style="color:#b91c1c;border-color:#fca5a5;" title="Забанить IP (403 Forbidden) и убрать из таблицы">🚫</button>
												</form>
											<?php endif; ?>

											<form method="post" action="" style="display: inline;" onsubmit="return confirm('Удалить эту запись из лога?');">
												<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
												<input type="hidden" name="seo_core_action" value="delete_404_log" />
												<input type="hidden" name="log_id" value="<?php echo esc_attr( $row['id'] ); ?>" />
												<button type="submit" class="button button-small button-link-delete" title="Удалить запись">✕</button>
											</form>
										</div>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * Tab: Banned IPs Archive (Unban & Manual Ban)
	 */
	protected function render_tab_banned_ips() {
		$blocked_ips  = Seo_Core_404_Monitor::get_blocked_ips();
		$export_nonce = wp_create_nonce( 'seo_core_admin_action' );
		$feed_updated = get_option( 'seo_core_bot_feed_updated', '' );
		$feed_ips     = get_option( Seo_Core_404_Monitor::BOT_FEED_OPTION, array() );
		$feed_cnt     = is_array( $feed_ips ) ? count( $feed_ips ) : 0;
		?>
		<div class="seo-card" style="margin-bottom:20px;">
			<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
				<div>
					<h2 style="margin:0;">⛔ Бан-лист IP-адресов (<?php echo count( $blocked_ips ); ?>)</h2>
					<p class="description" style="margin:4px 0 0;">Заблокированные IP получают <code>403 Forbidden</code> на раннем хуке WordPress, а их 404-логи скрываются из основной таблицы. Ваш текущий IP: <code><?php echo esc_html( Seo_Core_404_Monitor::get_client_ip() ); ?></code> (защищён от блокировки).</p>
				</div>
				<div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
					<a href="<?php echo esc_url( admin_url( 'admin-ajax.php?action=seo_core_export_banned_ips&format=txt&nonce=' . $export_nonce ) ); ?>" class="button button-small">📤 TXT</a>
					<a href="<?php echo esc_url( admin_url( 'admin-ajax.php?action=seo_core_export_banned_ips&format=json&nonce=' . $export_nonce ) ); ?>" class="button button-small">📤 JSON</a>
					<a href="<?php echo esc_url( admin_url( 'admin-ajax.php?action=seo_core_export_banned_ips&format=nginx&nonce=' . $export_nonce ) ); ?>" class="button button-small">📤 Nginx deny</a>
					<a href="<?php echo esc_url( admin_url( 'admin-ajax.php?action=seo_core_export_banned_ips&format=cloudflare&nonce=' . $export_nonce ) ); ?>" class="button button-small">📤 Cloudflare</a>
					<?php if ( ! empty( $blocked_ips ) ) : ?>
						<form method="post" action="" onsubmit="return confirm('Разблокировать ВСЕ IP-адреса?');" style="display:inline;">
							<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
							<input type="hidden" name="seo_core_action" value="clear_blocked_ips" />
							<button type="submit" class="button button-small button-link-delete">🗑 Очистить</button>
						</form>
					<?php endif; ?>
				</div>
			</div>

			<form method="post" action="" style="display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap;">
				<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
				<input type="hidden" name="seo_core_action" value="ban_404_ip" />
				<input type="text" name="ban_ip" placeholder="IP-адрес (например, 45.38.215.8)" class="regular-text" style="width:230px;" required />
				<input type="text" name="ban_reason" placeholder="Причина (необязательно)" class="regular-text" style="width:260px;" />
				<button type="submit" class="button button-primary">🚫 Забанить IP вручную</button>
			</form>

			<?php if ( ! empty( $blocked_ips ) ) : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th style="width:16%;">IP-адрес</th>
							<th style="width:32%;">Причина / URL</th>
							<th style="width:12%;">Отбито атак</th>
							<th style="width:15%;">Дата бана</th>
							<th style="width:13%;">Срок</th>
							<th style="width:12%;">Действие</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $blocked_ips as $b_ip => $b_info ) : ?>
							<?php
							$exp = intval( $b_info['expires_at'] ?? 0 );
							$exp_txt = ( $exp > 0 ) ? ( 'До ' . date_i18n( 'd.m H:i', $exp ) ) : 'Навсегда';
							?>
							<tr>
								<td><code><?php echo esc_html( $b_ip ); ?></code></td>
								<td style="word-break:break-all;"><?php echo esc_html( $b_info['reason'] ?: '—' ); ?></td>
								<td><strong><?php echo intval( $b_info['hits_blocked'] ?? 0 ); ?></strong></td>
								<td><?php echo esc_html( $b_info['date'] ?? '—' ); ?></td>
								<td><?php echo esc_html( $exp_txt ); ?></td>
								<td>
									<form method="post" action="" style="display:inline;">
										<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
										<input type="hidden" name="seo_core_action" value="unban_404_ip" />
										<input type="hidden" name="unban_ip" value="<?php echo esc_attr( $b_ip ); ?>" />
										<button type="submit" class="button button-small">Разбанить</button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<p style="color:#64748b;">Бан-лист пуст. Вы можете забанить подозрительный IP прямо из таблицы <strong>Монитор 404</strong> кнопкой <code>🚫</code>.</p>
			<?php endif; ?>
		</div>

		<!-- Auto-Ban & External Bot Feed Settings -->
		<div class="seo-card">
			<h2>🤖 Автобан вредоносных ботов и внешние базы</h2>
			<p class="description">Работает без синхронных HTTP-запросов на каждый хит: фид обновляется в фоне по WP-Cron, а точечный endpoint проверяет только IP, превысившие порог 404 (таймаут 1s, кэш 24ч).</p>
			<form method="post" action="">
				<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
				<input type="hidden" name="seo_core_action" value="save_autoban_settings" />
				<table class="form-table">
					<tr>
						<th scope="row">Включить автобан</th>
						<td>
							<label><input type="checkbox" name="autoban_enabled" value="1" <?php checked( Seo_Core_Options::get( 'autoban_enabled', 0 ), 1 ); ?> /> Автоматически блокировать агрессивных ботов и сканеров</label>
						</td>
					</tr>
					<tr>
						<th scope="row">Порог 404 за 5 минут</th>
						<td>
							<input type="number" name="autoban_404_threshold" value="<?php echo esc_attr( Seo_Core_Options::get( 'autoban_404_threshold', 15 ) ); ?>" class="small-text" min="3" /> ошибок 404 с одного IP
						</td>
					</tr>
					<tr>
						<th scope="row">Мгновенный бан сканеров</th>
						<td>
							<label><input type="checkbox" name="autoban_scanner_paths" value="1" <?php checked( Seo_Core_Options::get( 'autoban_scanner_paths', 1 ), 1 ); ?> /> Сразу банить при обращении к <code>.env</code>, <code>.git</code>, <code>.sqlite</code>, <code>wp-config.backup</code>, <code>aws-credentials.json</code> и т.п.</label>
						</td>
					</tr>
					<tr>
						<th scope="row">Срок автоблокировки</th>
						<td>
							<?php $dur = Seo_Core_Options::get( 'autoban_duration', '24h' ); ?>
							<select name="autoban_duration">
								<option value="24h" <?php selected( $dur, '24h' ); ?>>24 часа</option>
								<option value="7d" <?php selected( $dur, '7d' ); ?>>7 дней</option>
								<option value="forever" <?php selected( $dur, 'forever' ); ?>>Навсегда</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row">Белый список IP (Whitelist)</th>
						<td>
							<textarea name="autoban_whitelist_ips" rows="2" class="large-text" style="font-family:monospace;" placeholder="По одному IP в строке (Googlebot/YandexBot и админы защищены автоматически)"><?php echo esc_textarea( Seo_Core_Options::get( 'autoban_whitelist_ips', '' ) ); ?></textarea>
						</td>
					</tr>
					<tr>
						<th scope="row">Доверенные прокси</th>
						<td>
							<textarea name="autoban_trusted_proxies" rows="2" class="large-text" style="font-family:monospace;" placeholder="IP прокси-серверов, которым можно доверять заголовок X-Forwarded-For (оставьте пустым для стандартного Cloudflare/Nginx режима)"><?php echo esc_textarea( Seo_Core_Options::get( 'autoban_trusted_proxies', '' ) ); ?></textarea>
						</td>
					</tr>
					<tr>
						<th scope="row">URL кэшируемого фида IP</th>
						<td>
							<input type="url" name="autoban_feed_url" value="<?php echo esc_attr( Seo_Core_Options::get( 'autoban_feed_url', '' ) ); ?>" class="large-text" placeholder="https://example.com/bad-ips.txt или .json" />
							<div style="margin-top:6px;display:flex;gap:8px;align-items:center;">
								<button type="button" class="button button-small" id="seo-btn-refresh-feed">🔄 Обновить фид сейчас</button>
								<span id="seo-feed-status" style="font-size:12px;color:#475569;">В кэше IP: <strong><?php echo intval( $feed_cnt ); ?></strong><?php echo $feed_updated ? ' (обновлено: ' . esc_html( $feed_updated ) . ')' : ''; ?></span>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row">Точечный endpoint проверки</th>
						<td>
							<input type="url" name="autoban_check_endpoint" value="<?php echo esc_attr( Seo_Core_Options::get( 'autoban_check_endpoint', '' ) ); ?>" class="large-text" placeholder="https://example.com/api/check-ip (вызывается только при превышении порога 404, таймаут 1s)" />
						</td>
					</tr>
				</table>
				<?php submit_button( '💾 Сохранить настройки автозащиты' ); ?>
			</form>
			<script>
			document.getElementById('seo-btn-refresh-feed')?.addEventListener('click', function(){
				var btn = this, st = document.getElementById('seo-feed-status');
				btn.disabled = true;
				st.textContent = '⏳ Обновление фида...';
				var fd = new FormData();
				fd.append('action', 'seo_core_refresh_bot_feed');
				fd.append('nonce', '<?php echo esc_js( $export_nonce ); ?>');
				fetch(ajaxurl, { method: 'POST', body: fd })
					.then(function(r){ return r.json(); })
					.then(function(res){
						st.innerHTML = res.success ? '<span style="color:#16a34a;">✅ ' + res.data + '</span>' : '<span style="color:#dc2626;">❌ ' + res.data + '</span>';
					})
					.finally(function(){ btn.disabled = false; });
			});
			</script>
		</div>
		<?php
	}

	/**
	 * Tab 5: Migration from Rank Math
	 */
	protected function render_tab_migration( $db_detect ) {
		?>
		<div class="seo-migration-container">
			<!-- Option 1: Direct Database Migration -->
			<div class="seo-migration-card <?php echo ( $db_detect['has_data'] ? 'card-detected' : '' ); ?>">
				<div class="migration-card-header">
					<h3>1️⃣ Быстрый импорт из базы данных (1 клик)</h3>
					<?php if ( $db_detect['has_data'] ) : ?>
						<span class="seo-status-tag tag-success">✔ Данные Rank Math найдены в MySQL!</span>
					<?php else : ?>
						<span class="seo-status-tag tag-neutral">Таблицы Rank Math в БД не обнаружены</span>
					<?php endif; ?>
				</div>

				<p>Если на вашем сайте был установлен плагин Rank Math, все его шаблоны заголовков, настройки карты сайта и таблица 301-редиректов всё ещё находятся в базе данных сайта.</p>

				<?php if ( $db_detect['has_data'] ) : ?>
					<div class="seo-detection-list">
						<ul>
							<li>Шаблоны Titles & Meta: <strong><?php echo ( $db_detect['titles_found'] ? 'Обнаружены ✔' : 'Нет' ); ?></strong></li>
							<li>Настройки Sitemap: <strong><?php echo ( $db_detect['sitemap_found'] ? 'Обнаружены ✔' : 'Нет' ); ?></strong></li>
							<li>Таблица 301-редиректов: <strong><?php echo esc_html( $db_detect['redirect_count'] ); ?> правил найдено ✔</strong></li>
						</ul>
					</div>

					<form method="post" action="">
						<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
						<input type="hidden" name="seo_core_action" value="import_rank_math_db" />
						<button type="submit" class="button button-primary button-hero" onclick="return confirm('Запустить импорт всех настроек и редиректов из Rank Math прямо из базы данных?');">
							⚡ Импортировать всё из БД в 1 клик
						</button>
					</form>
				<?php else : ?>
					<p class="description">Если таблицы уже очищены, воспользуйтесь вариантом №2 ниже (импорт через JSON файл).</p>
				<?php endif; ?>
			</div>

			<!-- Option 2: JSON File Import -->
			<div class="seo-migration-card">
				<div class="migration-card-header">
					<h3>2️⃣ Импорт из файла экспорта JSON</h3>
					<span class="seo-status-tag tag-ready">Файл <code>rank-math-settings-*.json</code></span>
				</div>

				<p>Если вы экспортировали настройки из Rank Math в файл (например, <code>rank-math-settings-2026-11-24...json</code>), вы можете загрузить его сюда. Плагин мгновенно прочитает все глобальные шаблоны и импортирует все 999+ правил 301 редиректов!</p>

				<form method="post" action="" enctype="multipart/form-data" class="seo-upload-form">
					<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
					<input type="hidden" name="seo_core_action" value="import_rank_math_json" />

					<div class="seo-file-picker">
						<input type="file" name="rank_math_json_file" accept=".json" required />
					</div>

					<button type="submit" class="button button-secondary button-hero">
						📂 Загрузить и импортировать JSON
					</button>
				</form>
			</div>

			<!-- Explanation on Post Meta (Why posts are already 100% safe) -->
			<div class="seo-migration-card card-info">
				<div class="migration-card-header">
					<h3>🛡️ Что происходит со статьями и товарами при отключении Rank Math?</h3>
				</div>
				<p><strong>Важнейшее преимущество архитектуры SEO Core Best:</strong></p>
				<p>В WordPress при деактивации Rank Math таблица метаданных <code>wp_postmeta</code> <strong>НЕ удаляется</strong>. Все ваши SEO заголовки, описания и ключевые слова (поля <code>rank_math_title</code>, <code>rank_math_description</code>) продолжают бережно храниться в базе.</p>
				<p>Наш плагин <strong>нативно читает эти поля</strong>, поэтому вам <strong>НЕ нужно</strong> пересохранять или экспортировать десятки тысяч постов! Никакого риска потери позиций в Google и Яндекс.</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Tab: Instant Indexing (Google Indexing API + IndexNow)
	 */
	protected function render_tab_indexing( $options ) {
		$subtab = isset( $_GET['subtab'] ) ? sanitize_text_field( $_GET['subtab'] ) : 'google';
		$has_google_key = ! empty( $options['google_json_key'] );
		$has_indexnow_key = ! empty( $options['indexnow_api_key'] );

		// Fetch all post types with human-readable labels
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		if ( ! isset( $post_types['attachment'] ) ) {
			$post_types['attachment'] = get_post_type_object( 'attachment' );
		}

		$google_pts = isset( $options['google_index_post_types'] ) && is_array( $options['google_index_post_types'] )
			? $options['google_index_post_types']
			: array( 'post', 'page' );

		$indexnow_pts = isset( $options['indexnow_post_types'] ) && is_array( $options['indexnow_post_types'] )
			? $options['indexnow_post_types']
			: array( 'post', 'page' );

		$indexnow_key = Seo_Core_Instant_Indexing::get_indexnow_key();
		$verify_url   = home_url( '/' . $indexnow_key . '.txt' );
		?>
		<div class="seo-indexing-wrapper">
			<!-- Subtabs Navigation -->
			<div class="seo-subnav-bar">
				<a href="?page=seo-core-best&tab=indexing&subtab=console" class="seo-subnav-item <?php echo ( 'console' === $subtab ? 'is-active' : '' ); ?>">
					<?php esc_html_e( 'Консоль', 'seo-core-best' ); ?>
				</a>
				<a href="?page=seo-core-best&tab=indexing&subtab=google" class="seo-subnav-item <?php echo ( 'google' === $subtab ? 'is-active' : '' ); ?>">
					<?php if ( $has_google_key ) : ?><span class="seo-subnav-badge">✔</span><?php endif; ?>
					<?php esc_html_e( 'Настройки API Google', 'seo-core-best' ); ?>
				</a>
				<a href="?page=seo-core-best&tab=indexing&subtab=indexnow" class="seo-subnav-item <?php echo ( 'indexnow' === $subtab ? 'is-active' : '' ); ?>">
					<?php if ( $has_indexnow_key ) : ?><span class="seo-subnav-badge">✔</span><?php endif; ?>
					<?php esc_html_e( 'Настройки IndexNow API', 'seo-core-best' ); ?>
				</a>
				<a href="?page=seo-core-best&tab=indexing&subtab=history" class="seo-subnav-item <?php echo ( 'history' === $subtab ? 'is-active' : '' ); ?>">
					<?php esc_html_e( 'История IndexNow', 'seo-core-best' ); ?>
				</a>
			</div>

			<div class="seo-subtab-pane">
				<?php if ( 'console' === $subtab ) : ?>
					<!-- SUBTAB 1: CONSOLE -->
					<div class="seo-subtab-header">
						<h2><?php esc_html_e( 'Консоль мгновенной отправки URL', 'seo-core-best' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Введите один или несколько URL вашего сайта (по одному на строку), чтобы отправить их на обход в поисковые системы прямо сейчас.', 'seo-core-best' ); ?></p>
					</div>

					<form method="post" action="">
						<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
						<input type="hidden" name="seo_core_action" value="submit_manual_indexing" />

						<div class="seo-setting-row">
							<div class="seo-setting-col-label">
								<strong><?php esc_html_e( 'Список URL адресов:', 'seo-core-best' ); ?></strong>
								<p class="description"><?php esc_html_e( 'Каждый адрес с новой строки (до 100 URL за раз).', 'seo-core-best' ); ?></p>
							</div>
							<div class="seo-setting-col-field">
								<textarea name="manual_urls" rows="6" class="seo-code-textarea" placeholder="https://example.com/page-1&#10;https://example.com/page-2" required></textarea>
							</div>
						</div>

						<div class="seo-setting-row">
							<div class="seo-setting-col-label">
								<strong><?php esc_html_e( 'Куда отправить:', 'seo-core-best' ); ?></strong>
							</div>
							<div class="seo-setting-col-field">
								<div class="seo-radio-group">
									<label class="seo-radio-item">
										<input type="radio" name="indexing_target" value="both" checked />
										<span class="seo-radio-label">🌐 <strong><?php esc_html_e( 'Везде (Google + IndexNow Яндекс/Bing)', 'seo-core-best' ); ?></strong></span>
									</label>
									<label class="seo-radio-item">
										<input type="radio" name="indexing_target" value="google" />
										<span class="seo-radio-label">🔴 <strong><?php esc_html_e( 'Только Google', 'seo-core-best' ); ?></strong> (Google Indexing API)</span>
									</label>
									<label class="seo-radio-item">
										<input type="radio" name="indexing_target" value="indexnow" />
										<span class="seo-radio-label">🟡 <strong><?php esc_html_e( 'Только IndexNow', 'seo-core-best' ); ?></strong> (Яндекс, Bing)</span>
									</label>
								</div>
							</div>
						</div>

						<div class="seo-setting-row-submit">
							<button type="submit" class="seo-btn-red">
								⚡ <?php esc_html_e( 'Отправить в поисковые системы', 'seo-core-best' ); ?>
							</button>
						</div>
					</form>

					<div class="seo-callout-grid" style="margin-top: 30px;">
						<div class="seo-callout">
							<h4>ℹ️ Google Indexing API</h4>
							<p>Позволяет вебмастерам напрямую уведомлять Google об обновлении или удалении страниц. Лимит по умолчанию: 200 URL в день на проект Google Cloud.</p>
						</div>
						<div class="seo-callout seo-callout-info">
							<h4>ℹ️ IndexNow API (Яндекс и Bing)</h4>
							<p>Протокол совместной быстрой индексации от Яндекс и Microsoft Bing. Лимит: до 10 000 URL в день. Робот посещает страницу в течение нескольких минут.</p>
						</div>
					</div>

				<?php elseif ( 'google' === $subtab ) : ?>
					<!-- SUBTAB 2: GOOGLE SETTINGS -->
					<div class="seo-subtab-header">
						<h2><?php esc_html_e( 'Настройки API мгновенной индексации Google', 'seo-core-best' ); ?></h2>
					</div>

					<form method="post" action="" enctype="multipart/form-data">
						<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
						<input type="hidden" name="seo_core_action" value="save_google_indexing" />

						<!-- Setting 1: Google JSON Key -->
						<div class="seo-setting-row">
							<div class="seo-setting-col-label">
								<label for="google_json_key"><strong>Google JSON Key:</strong></label>
								<p class="description">Загрузите файл ключа JSON служебного аккаунта, полученный из консоли Google API, или вставьте его содержимое в это поле.</p>
								<div class="seo-doc-link-box">
									<a href="https://developers.google.com/search/apis/indexing-api/v3/prereqs" target="_blank" class="seo-doc-link">
										<span class="dashicons dashicons-editor-help"></span> Прочитайте наше руководство по установке
									</a>
								</div>
							</div>
							<div class="seo-setting-col-field">
								<textarea name="google_json_key" id="google_json_key" rows="9" class="seo-code-textarea" placeholder="{\n  &quot;type&quot;: &quot;service_account&quot;,\n  &quot;project_id&quot;: &quot;...&quot;,\n  &quot;private_key_id&quot;: &quot;...&quot;,\n  &quot;private_key&quot;: &quot;-----BEGIN PRIVATE KEY-----\n...\n-----END PRIVATE KEY-----\n&quot;,\n  &quot;client_email&quot;: &quot;...@...iam.gserviceaccount.com&quot;\n}"><?php echo esc_textarea( $options['google_json_key'] ); ?></textarea>
								
								<div class="seo-file-upload-row">
									<span class="seo-upload-caption">Или загрузите файл JSON:</span>
									<input type="file" name="google_json_file" accept=".json" class="seo-file-picker-input" />
								</div>
							</div>
						</div>

						<!-- Setting 2: Post types to submit -->
						<div class="seo-setting-row">
							<div class="seo-setting-col-label">
								<strong>Отправить записи в Google:</strong>
								<p class="description">Отправляйте записи из этих типов записей автоматически в API мгновенной индексации Google при публикации, редактировании или удалении записи.</p>
							</div>
							<div class="seo-setting-col-field">
								<div class="seo-checkbox-list">
									<?php foreach ( $post_types as $pt_slug => $pt_obj ) : 
										$label = ! empty( $pt_obj->labels->name ) ? $pt_obj->labels->name : $pt_slug;
										$checked = in_array( $pt_slug, $google_pts, true );
									?>
										<label class="seo-checkbox-item">
											<input type="checkbox" name="google_index_post_types[]" value="<?php echo esc_attr( $pt_slug ); ?>" <?php checked( $checked, true ); ?> />
											<span class="seo-checkbox-name"><?php echo esc_html( $label ); ?></span>
											<span class="seo-checkbox-slug">(<code><?php echo esc_html( $pt_slug ); ?></code>)</span>
										</label>
									<?php endforeach; ?>
								</div>
							</div>
						</div>

						<div class="seo-setting-row-submit">
							<button type="submit" class="seo-btn-red">
								<?php esc_html_e( 'Сохранить изменения', 'seo-core-best' ); ?>
							</button>
						</div>
					</form>

				<?php elseif ( 'indexnow' === $subtab ) : ?>
					<!-- SUBTAB 3: INDEXNOW SETTINGS -->
					<div class="seo-subtab-header">
						<h2><?php esc_html_e( 'Настройки IndexNow API (Яндекс и Bing)', 'seo-core-best' ); ?></h2>
					</div>

					<form method="post" action="">
						<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
						<input type="hidden" name="seo_core_action" value="save_indexnow_settings" />

						<!-- Setting 1: IndexNow Key -->
						<div class="seo-setting-row">
							<div class="seo-setting-col-label">
								<label for="indexnow_api_key"><strong>Ключ IndexNow API:</strong></label>
								<p class="description">Уникальный 32-значный ключ авторизации. Поисковые системы Яндекс и Bing проверяют наличие файла верификации на сервере.</p>
								<div class="seo-doc-link-box">
									<a href="https://yandex.ru/support/webmaster/indexing/instant-indexing/indexnow.html" target="_blank" class="seo-doc-link">
										<span class="dashicons dashicons-editor-help"></span> Справка Яндекс Вебмастер
									</a>
								</div>
							</div>
							<div class="seo-setting-col-field">
								<div class="seo-key-input-wrap">
									<input type="text" name="indexnow_api_key" id="indexnow_api_key" value="<?php echo esc_attr( $indexnow_key ); ?>" class="regular-text seo-key-input" required />
								</div>
								<div class="seo-verify-notice">
									<span class="seo-verify-icon">🌐</span>
									<span>Файл верификации ключа: </span>
									<a href="<?php echo esc_url( $verify_url ); ?>" target="_blank" class="seo-verify-link">
										<code><?php echo esc_html( $verify_url ); ?></code> ↗
									</a>
									<span class="tag-success" style="margin-left: 8px;">Генерируется на лету</span>
								</div>
							</div>
						</div>

						<!-- Setting 2: Post types for IndexNow -->
						<div class="seo-setting-row">
							<div class="seo-setting-col-label">
								<strong>Отправить записи в IndexNow:</strong>
								<p class="description">Отправляйте записи из этих типов записей автоматически в Яндекс и Bing при публикации или обновлении записи.</p>
							</div>
							<div class="seo-setting-col-field">
								<div class="seo-checkbox-list">
									<?php foreach ( $post_types as $pt_slug => $pt_obj ) : 
										$label = ! empty( $pt_obj->labels->name ) ? $pt_obj->labels->name : $pt_slug;
										$checked = in_array( $pt_slug, $indexnow_pts, true );
									?>
										<label class="seo-checkbox-item">
											<input type="checkbox" name="indexnow_post_types[]" value="<?php echo esc_attr( $pt_slug ); ?>" <?php checked( $checked, true ); ?> />
											<span class="seo-checkbox-name"><?php echo esc_html( $label ); ?></span>
											<span class="seo-checkbox-slug">(<code><?php echo esc_html( $pt_slug ); ?></code>)</span>
										</label>
									<?php endforeach; ?>
								</div>
							</div>
						</div>

						<div class="seo-setting-row-submit">
							<button type="submit" class="seo-btn-red">
								<?php esc_html_e( 'Сохранить изменения', 'seo-core-best' ); ?>
							</button>
						</div>
					</form>

				<?php elseif ( 'history' === $subtab ) : 
					$history = Seo_Core_Instant_Indexing::get_history( 50 );
				?>
					<!-- SUBTAB 4: HISTORY -->
					<div class="seo-subtab-header" style="display: flex; justify-content: space-between; align-items: center;">
						<div>
							<h2><?php esc_html_e( 'История отправки URL (Google & IndexNow)', 'seo-core-best' ); ?></h2>
							<p class="description"><?php esc_html_e( 'Последние 50 запросов отправки страниц в поисковые системы.', 'seo-core-best' ); ?></p>
						</div>
						<?php if ( ! empty( $history ) ) : ?>
							<form method="post" action="">
								<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
								<input type="hidden" name="seo_core_action" value="clear_indexing_history" />
								<button type="submit" class="button button-secondary" onclick="return confirm('Очистить всю историю отправки?');">
									🗑️ <?php esc_html_e( 'Очистить историю', 'seo-core-best' ); ?>
								</button>
							</form>
						<?php endif; ?>
					</div>

					<?php if ( empty( $history ) ) : ?>
						<div class="seo-box" style="margin-top: 20px; text-align: center; padding: 40px 20px;">
							<p style="font-size: 15px; color: #64748b; margin: 0 0 10px 0;">История отправки пока пуста.</p>
							<p class="description">Когда вы публикуете записи или отправляете URL из Консоли, результаты запросов к Google и Яндекс будут отображаться здесь.</p>
						</div>
					<?php else : ?>
						<table class="widefat striped seo-history-table" style="margin-top: 20px;">
							<thead>
								<tr>
									<th style="width: 140px;"><?php esc_html_e( 'Время', 'seo-core-best' ); ?></th>
									<th style="width: 130px;"><?php esc_html_e( 'Поисковик', 'seo-core-best' ); ?></th>
									<th style="width: 110px;"><?php esc_html_e( 'Действие', 'seo-core-best' ); ?></th>
									<th style="width: 110px;"><?php esc_html_e( 'Статус', 'seo-core-best' ); ?></th>
									<th><?php esc_html_e( 'URL страницы', 'seo-core-best' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $history as $row ) : 
									$is_ok = ( 200 === intval( $row->response_code ) || 202 === intval( $row->response_code ) );
								?>
									<tr>
										<td><span class="seo-history-time"><?php echo esc_html( date( 'd.m.Y H:i:s', strtotime( $row->created_at ) ) ); ?></span></td>
										<td>
											<?php if ( 'google' === $row->engine ) : ?>
												<span class="seo-badge-engine badge-google">Google API</span>
											<?php else : ?>
												<span class="seo-badge-engine badge-indexnow">IndexNow (Я/Bing)</span>
											<?php endif; ?>
										</td>
										<td>
											<span class="seo-badge-action"><?php echo esc_html( strtoupper( $row->action_type ) ); ?></span>
										</td>
										<td>
											<span class="seo-badge-status <?php echo ( $is_ok ? 'status-ok' : 'status-err' ); ?>">
												<?php echo esc_html( $row->response_code ); ?> <?php echo ( $is_ok ? 'OK' : 'ERR' ); ?>
											</span>
										</td>
										<td>
											<a href="<?php echo esc_url( $row->url ); ?>" target="_blank" class="seo-history-url">
												<?php echo esc_html( $row->url ); ?> ↗
											</a>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Tab: SEO Analyzer (Site-wide and single page on-page audit)
	 */
	protected function render_tab_analyzer() {
		$target_url = isset( $_GET['analyze_url'] ) ? esc_url_raw( trim( $_GET['analyze_url'] ) ) : home_url( '/' );
		$force      = ! empty( $_GET['force'] );
		$audit      = Seo_Core_Analyzer::run_audit( $target_url, $force );
		$audit_post_id = ! empty( $audit['post_id'] ) ? intval( $audit['post_id'] ) : 0;

		$restart_url = add_query_arg( array(
			'page'        => 'seo-core-best',
			'tab'         => 'analyzer',
			'analyze_url' => rawurlencode( $target_url ),
			'force'       => 1,
		), admin_url( 'admin.php' ) );
		?>
		<div class="seo-analyzer-wrapper">
			<!-- Header Bar -->
			<div class="seo-analyzer-header">
				<div class="seo-analyzer-title-box">
					<span class="seo-analyzer-label"><?php esc_html_e( 'SEO АНАЛИЗ ДЛЯ:', 'seo-core-best' ); ?></span>
					<h2 class="seo-analyzer-url">
						<a href="<?php echo esc_url( $target_url ); ?>" target="_blank" title="<?php esc_attr_e( 'Открыть страницу в новой вкладке', 'seo-core-best' ); ?>">
							<?php echo esc_html( $target_url ); ?> ↗
						</a>
					</h2>
				</div>
				<div class="seo-analyzer-actions">
					<a href="<?php echo esc_url( $restart_url ); ?>" class="button button-secondary">
						🔄 <?php esc_html_e( 'Повторить анализ', 'seo-core-best' ); ?>
					</a>
					<button type="button" class="button button-secondary" onclick="window.print();">
						🖨️ <?php esc_html_e( 'Печать', 'seo-core-best' ); ?>
					</button>
				</div>
			</div>

			<!-- URL Input Bar for analyzing any page -->
			<div class="seo-analyzer-search-bar">
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="seo-analyzer-url-form">
					<input type="hidden" name="page" value="seo-core-best" />
					<input type="hidden" name="tab" value="analyzer" />
					<input type="hidden" name="force" value="1" />
					
					<label for="analyze_url_input" class="screen-reader-text"><?php esc_html_e( 'URL для анализа', 'seo-core-best' ); ?></label>
					<div class="seo-analyzer-input-wrap">
						<span class="dashicons dashicons-admin-site-alt3 seo-input-icon"></span>
						<input type="url" name="analyze_url" id="analyze_url_input" value="<?php echo esc_attr( $target_url ); ?>" placeholder="https://aliprofi.ru/page-url/" required class="seo-analyzer-input" />
					</div>
					<button type="submit" class="seo-btn-red">
						⚡ <?php esc_html_e( 'Запустить SEO Анализ', 'seo-core-best' ); ?>
					</button>
				</form>
			</div>

			<?php if ( empty( $audit['success'] ) ) : ?>
				<div class="notice notice-error" style="margin-top: 20px; padding: 15px;">
					<p><strong><?php esc_html_e( 'Ошибка анализа:', 'seo-core-best' ); ?></strong> <?php echo esc_html( $audit['error'] ); ?></p>
					<p><a href="<?php echo esc_url( $restart_url ); ?>" class="button button-primary"><?php esc_html_e( 'Попробовать снова', 'seo-core-best' ); ?></a></p>
				</div>
			<?php else : 
				$score         = intval( $audit['score'] );
				$passed_count  = intval( $audit['passed_count'] );
				$warning_count = intval( $audit['warning_count'] );
				$failed_count  = intval( $audit['failed_count'] );
				$total_tests   = intval( $audit['total_tests'] );
				$serp          = $audit['serp_preview'];

				// Circle color
				if ( $score >= 80 ) {
					$score_color = '#10b981'; // Green
					$score_badge = 'score-high';
				} elseif ( $score >= 60 ) {
					$score_color = '#f59e0b'; // Orange
					$score_badge = 'score-med';
				} else {
					$score_color = '#ef4444'; // Red
					$score_badge = 'score-low';
				}

				// Dashoffset for SVG circle (circumference = 2 * PI * 50 = 314.16)
				$dashoffset = 314.16 - ( 314.16 * ( $score / 100 ) );
			?>

				<!-- Summary Card (Matches user screenshot) -->
				<div class="seo-analyzer-summary-card">
					<!-- Col 1: Circular Gauge -->
					<div class="summary-col-score">
						<div class="seo-gauge-wrap">
							<svg class="seo-gauge-svg" viewBox="0 0 120 120">
								<circle class="gauge-bg" cx="60" cy="60" r="50" fill="none" stroke="#e2e8f0" stroke-width="10" />
								<circle class="gauge-progress" cx="60" cy="60" r="50" fill="none" stroke="<?php echo esc_attr( $score_color ); ?>" stroke-width="10"
									stroke-linecap="round"
									stroke-dasharray="314.16"
									stroke-dashoffset="<?php echo esc_attr( $dashoffset ); ?>"
									transform="rotate(-90 60 60)" />
							</svg>
							<div class="seo-gauge-inner">
								<span class="seo-gauge-num" style="color: <?php echo esc_attr( $score_color ); ?>;"><?php echo esc_html( $score ); ?>/100</span>
								<span class="seo-gauge-text">SEO SCORE</span>
							</div>
						</div>
					</div>

					<!-- Col 2: Progress Bars -->
					<div class="summary-col-stats">
						<div class="seo-bar-stat">
							<div class="stat-labels">
								<span class="stat-name">Passed Tests</span>
								<span class="stat-fraction"><strong><?php echo esc_html( $passed_count ); ?></strong>/<?php echo esc_html( $total_tests ); ?></span>
							</div>
							<div class="seo-progress-track">
								<div class="seo-progress-fill fill-pass" style="width: <?php echo ( $total_tests > 0 ? round( ( $passed_count / $total_tests ) * 100 ) : 0 ); ?>%;"></div>
							</div>
						</div>

						<div class="seo-bar-stat">
							<div class="stat-labels">
								<span class="stat-name">Warnings</span>
								<span class="stat-fraction"><strong><?php echo esc_html( $warning_count ); ?></strong>/<?php echo esc_html( $total_tests ); ?></span>
							</div>
							<div class="seo-progress-track">
								<div class="seo-progress-fill fill-warning" style="width: <?php echo ( $total_tests > 0 ? round( ( $warning_count / $total_tests ) * 100 ) : 0 ); ?>%;"></div>
							</div>
						</div>

						<div class="seo-bar-stat">
							<div class="stat-labels">
								<span class="stat-name">Failed Tests</span>
								<span class="stat-fraction"><strong><?php echo esc_html( $failed_count ); ?></strong>/<?php echo esc_html( $total_tests ); ?></span>
							</div>
							<div class="seo-progress-track">
								<div class="seo-progress-fill fill-fail" style="width: <?php echo ( $total_tests > 0 ? round( ( $failed_count / $total_tests ) * 100 ) : 0 ); ?>%;"></div>
							</div>
						</div>
					</div>

					<!-- Col 3: Live SERP Snippet Preview -->
					<div class="summary-col-preview">
						<div class="serp-preview-box">
							<div class="serp-preview-url"><?php echo esc_html( $serp['url'] ); ?></div>
							<div class="serp-preview-title"><?php echo esc_html( $serp['title'] ); ?></div>
							<div class="serp-preview-desc"><?php echo esc_html( $serp['desc'] ); ?></div>
						</div>
						<div class="serp-meta-info">
							<span>🕒 Проверено: <?php echo esc_html( date( 'd.m.Y в H:i', strtotime( $audit['checked_at'] ) ) ); ?></span>
							<span>⚡ Ответ: <?php echo esc_html( $audit['load_time'] ); ?>с (<?php echo esc_html( $audit['html_size_kb'] ); ?> КБ)</span>
						</div>
					</div>
				</div>

				<!-- Interactive Filter Tabs (All / Passed / Warnings / Failed) -->
				<div class="seo-analyzer-filter-bar">
					<button type="button" class="analyzer-pill-btn is-active" data-filter="all">
						<?php esc_html_e( 'Все тесты', 'seo-core-best' ); ?> <span class="pill-badge badge-all"><?php echo esc_html( $total_tests ); ?></span>
					</button>
					<button type="button" class="analyzer-pill-btn" data-filter="pass">
						<?php esc_html_e( 'Успешно', 'seo-core-best' ); ?> <span class="pill-badge badge-pass"><?php echo esc_html( $passed_count ); ?></span>
					</button>
					<button type="button" class="analyzer-pill-btn" data-filter="warning">
						<?php esc_html_e( 'Предупреждения', 'seo-core-best' ); ?> <span class="pill-badge badge-warning"><?php echo esc_html( $warning_count ); ?></span>
					</button>
					<button type="button" class="analyzer-pill-btn" data-filter="fail">
						<?php esc_html_e( 'Ошибки', 'seo-core-best' ); ?> <span class="pill-badge badge-fail"><?php echo esc_html( $failed_count ); ?></span>
					</button>
				</div>

				<!-- Tests List Grouped by Categories -->
				<?php
				$categories_def = array(
					'basic'     => __( 'Базовое SEO (Titles, Meta, Заголовки)', 'seo-core-best' ),
					'content'   => __( 'Контент и качество текста', 'seo-core-best' ),
					'media'     => __( 'Изображения и перелинковка', 'seo-core-best' ),
					'technical' => __( 'Индексация, Безопасность и Скорость', 'seo-core-best' ),
					'social'    => __( 'Соцсети и микроразметка Schema.org', 'seo-core-best' ),
				);

				foreach ( $categories_def as $cat_slug => $cat_title ) :
					$cat_tests = array_filter( $audit['tests'], function( $t ) use ( $cat_slug ) {
						return ( $t['category'] === $cat_slug );
					} );

					if ( empty( $cat_tests ) ) {
						continue;
					}
				?>
					<div class="seo-audit-section" data-cat="<?php echo esc_attr( $cat_slug ); ?>">
						<h3 class="seo-audit-section-title"><?php echo esc_html( $cat_title ); ?></h3>
						
						<div class="seo-audit-cards-list">
							<?php foreach ( $cat_tests as $t_key => $test ) : 
								$status = $test['status']; // pass, warning, fail
							?>
								<div class="seo-audit-item status-<?php echo esc_attr( $status ); ?>" data-status="<?php echo esc_attr( $status ); ?>">
									<div class="audit-item-icon">
										<?php if ( 'pass' === $status ) : ?>
											<span class="icon-circle icon-pass">✓</span>
										<?php elseif ( 'warning' === $status ) : ?>
											<span class="icon-circle icon-warning">!</span>
										<?php else : ?>
											<span class="icon-circle icon-fail">✕</span>
										<?php endif; ?>
									</div>
									<div class="audit-item-body">
										<div class="audit-item-title-row">
											<h4 class="audit-item-title"><?php echo esc_html( $test['title'] ); ?></h4>
											<span class="audit-status-tag tag-<?php echo esc_attr( $status ); ?>">
												<?php
												if ( 'pass' === $status ) {
													esc_html_e( 'Пройдено', 'seo-core-best' );
												} elseif ( 'warning' === $status ) {
													esc_html_e( 'Внимание', 'seo-core-best' );
												} else {
													esc_html_e( 'Критично', 'seo-core-best' );
												}
												?>
											</span>
										</div>
										<p class="audit-item-desc"><?php echo wp_kses_post( $test['message'] ); ?></p>
										<?php if ( ! empty( $test['how_to'] ) ) : ?>
											<div class="audit-item-howto">
												<span class="dashicons dashicons-lightbulb"></span>
												<span><strong><?php esc_html_e( 'Как исправить:', 'seo-core-best' ); ?></strong> <?php echo esc_html( $test['how_to'] ); ?></span>
											</div>
										<?php endif; ?>

										<?php if ( 'pass' !== $status ) : ?>
											<?php if ( 'description' === $t_key ) : ?>
												<div class="audit-item-ai-action" style="margin-top: 12px; padding-top: 10px; border-top: 1px dashed #e2e8f0;">
													<button type="button" class="button button-primary seo-btn-ai-fix" data-type="description" data-url="<?php echo esc_url( $target_url ); ?>" data-post-id="<?php echo esc_attr( $audit_post_id ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'seo_core_ai_nonce' ) ); ?>">
														🤖 <?php esc_html_e( 'Исправить Description через AI', 'seo-core-best' ); ?>
													</button>
													<span class="seo-ai-fix-result" style="margin-left: 10px; font-weight: 500; font-size: 13px;"></span>
												</div>
											<?php elseif ( 'title' === $t_key ) : ?>
												<div class="audit-item-ai-action" style="margin-top: 12px; padding-top: 10px; border-top: 1px dashed #e2e8f0;">
													<button type="button" class="button button-primary seo-btn-ai-fix" data-type="title" data-url="<?php echo esc_url( $target_url ); ?>" data-post-id="<?php echo esc_attr( $audit_post_id ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'seo_core_ai_nonce' ) ); ?>">
														🤖 <?php esc_html_e( 'Исправить Title через AI', 'seo-core-best' ); ?>
													</button>
													<span class="seo-ai-fix-result" style="margin-left: 10px; font-weight: 500; font-size: 13px;"></span>
												</div>
											<?php elseif ( 'images' === $t_key ) : ?>
												<div class="audit-item-ai-action" style="margin-top: 12px; padding-top: 10px; border-top: 1px dashed #e2e8f0;">
													<button type="button" class="button button-primary seo-btn-ai-fix" data-type="alts" data-url="<?php echo esc_url( $target_url ); ?>" data-post-id="<?php echo esc_attr( $audit_post_id ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'seo_core_ai_nonce' ) ); ?>">
														🤖 <?php esc_html_e( 'Заполнить Alt картинок через AI', 'seo-core-best' ); ?>
													</button>
													<span class="seo-ai-fix-result" style="margin-left: 10px; font-weight: 500; font-size: 13px;"></span>
												</div>
											<?php elseif ( 'opengraph' === $t_key ) : ?>
												<div class="audit-item-ai-action" style="margin-top: 12px; padding-top: 10px; border-top: 1px dashed #e2e8f0;">
													<a href="?page=seo-core-best&tab=social" class="button button-primary" style="background: #2563eb; border-color: #1d4ed8;">
														🌐 <?php esc_html_e( 'Перейти в настройки «Соцсети и OpenGraph» ↗', 'seo-core-best' ); ?>
													</a>
												</div>
											<?php endif; ?>
										<?php endif; ?>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endforeach; ?>

				<!-- Fast Instant JS Filtering & AI Fixing -->
				<script>
				(function() {
					var buttons = document.querySelectorAll('.analyzer-pill-btn');
					var items   = document.querySelectorAll('.seo-audit-item');
					var sections = document.querySelectorAll('.seo-audit-section');

					buttons.forEach(function(btn) {
						btn.addEventListener('click', function() {
							buttons.forEach(function(b) { b.classList.remove('is-active'); });
							btn.classList.add('is-active');

							var filter = btn.getAttribute('data-filter');

							items.forEach(function(item) {
								if (filter === 'all' || item.getAttribute('data-status') === filter) {
									item.style.display = 'flex';
								} else {
									item.style.display = 'none';
								}
							});

							sections.forEach(function(sec) {
								var visibleItems = sec.querySelectorAll('.seo-audit-item[style*="display: flex"]');
								if (filter === 'all') {
									sec.style.display = 'block';
								} else {
									sec.style.display = (visibleItems.length > 0) ? 'block' : 'none';
								}
							});
						});
					});

					// Universal AI Fix Button in Analyzer
					document.addEventListener('click', function(e) {
						var btn = e.target.closest('.seo-btn-ai-fix');
						if (!btn) return;

						var type = btn.getAttribute('data-type');
						var url = btn.getAttribute('data-url');
						var postId = btn.getAttribute('data-post-id');
						var nonce = btn.getAttribute('data-nonce');
						var resultEl = btn.nextElementSibling;
						var origText = btn.textContent;

						btn.disabled = true;
						btn.textContent = '⏳ AI думает и исправляет...';
						resultEl.innerHTML = '<span style="color:#64748b;">Нейросеть генерирует и сохраняет исправление...</span>';

						var formData = new FormData();
						formData.append('action', 'seo_core_ai_fix_issue');
						formData.append('nonce', nonce);
						formData.append('fix_type', type);
						formData.append('url', url);
						if (postId) {
							formData.append('post_id', postId);
						}

						fetch(ajaxurl, {
							method: 'POST',
							body: formData
						})
						.then(function(r) { return r.json(); })
						.then(function(resp) {
							if (resp.success) {
								btn.textContent = '✔ Готово и сохранено!';
								btn.style.backgroundColor = '#16a34a';
								btn.style.borderColor = '#15803d';
								resultEl.innerHTML = '<span style="color:#166534; font-weight:600;">' + resp.data.message + ' <a href="?page=seo-core-best&tab=analyzer&analyze_url=' + encodeURIComponent(url) + '&force=1" class="button button-small" style="margin-left:8px; font-weight:700;">Обновить анализ 🔄</a></span>';
							} else {
								btn.disabled = false;
								btn.textContent = origText;
								resultEl.innerHTML = '<span style="color:#b91c1c;">✕ ' + (resp.data && resp.data.message ? resp.data.message : 'Ошибка исправления') + '</span>';
							}
						})
						.catch(function() {
							btn.disabled = false;
							btn.textContent = origText;
							resultEl.innerHTML = '<span style="color:#b91c1c;">✕ Ошибка запроса к серверу</span>';
						});
					});
				})();
				</script>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Tab: Image SEO (Autonomous on-the-fly Alt and Title)
	 */
	protected function render_tab_images( $options ) {
		$auto_alt   = Seo_Core_Options::get( 'enable_auto_image_alt', 1 );
		$alt_tpl    = Seo_Core_Options::get( 'auto_image_alt_template', '%title%' );
		$auto_title = Seo_Core_Options::get( 'enable_auto_image_title', 0 );
		$title_tpl  = Seo_Core_Options::get( 'auto_image_title_template', '%title%' );
		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
			<input type="hidden" name="seo_core_action" value="save_settings" />
			<input type="hidden" name="seo_core_tab" value="images" />

			<div class="seo-migration-card">
				<div class="migration-card-header">
					<h3>🖼️ Автоматический Image SEO (Подстановка на лету)</h3>
					<span class="seo-status-tag tag-ready">100% Автономно</span>
				</div>
				<p>Автоматически добавляет теги <code>alt</code> и <code>title</code> к изображениям в контенте статей и товарах при их отсутствии. Мгновенно решает проблему отсутствующих Alt для поисковых систем Google и Яндекс без изменения исходного контента в базе данных.</p>

				<table class="form-table seo-table">
					<tr>
						<th scope="row">
							<label for="enable_auto_image_alt">Авто-Alt для картинок</label>
						</th>
						<td>
							<label class="seo-checkbox-tile">
								<input type="checkbox" name="enable_auto_image_alt" id="enable_auto_image_alt" value="1" <?php checked( $auto_alt ); ?> />
								<span>Автоматически добавлять тег <code>alt</code> к изображениям, если он пуст</span>
							</label>
							<p class="description">Роботы Google и Яндекс будут видеть заполненные описания для всех картинок сайта.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="auto_image_alt_template">Шаблон для Alt</label>
						</th>
						<td>
							<input type="text" name="auto_image_alt_template" id="auto_image_alt_template" value="<?php echo esc_attr( $alt_tpl ); ?>" class="regular-text" />
							<p class="description">Доступные теги: <code>%title%</code> (заголовок статьи), <code>%filename%</code> (имя файла картинки без дефисов), <code>%count%</code> (порядковый номер фото в посте), <code>%sitename%</code></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="enable_auto_image_title">Авто-Title для картинок</label>
						</th>
						<td>
							<label class="seo-checkbox-tile">
								<input type="checkbox" name="enable_auto_image_title" id="enable_auto_image_title" value="1" <?php checked( $auto_title ); ?> />
								<span>Автоматически добавлять всплывающий атрибут <code>title</code> к изображениям</span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="auto_image_title_template">Шаблон для Title</label>
						</th>
						<td>
							<input type="text" name="auto_image_title_template" id="auto_image_title_template" value="<?php echo esc_attr( $title_tpl ); ?>" class="regular-text" />
							<p class="description">Доступные теги: <code>%title%</code>, <code>%filename%</code>, <code>%count%</code></p>
						</td>
					</tr>
				</table>
			</div>

			<div class="seo-setting-row-submit">
				<button type="submit" class="seo-btn-red">
					Сохранить настройки Image SEO
				</button>
			</div>
		</form>
		<?php
	}

	/**
	 * Tab: AI Assistant Settings (DeepSeek & Mistral)
	 */
	protected function render_tab_ai( $options ) {
		$ai_provider  = Seo_Core_Options::get( 'ai_provider', 'deepseek' );
		$deepseek_key = Seo_Core_Options::get( 'deepseek_api_key', '' );
		$mistral_key  = Seo_Core_Options::get( 'mistral_api_key', '' );
		$ai_nonce     = wp_create_nonce( 'seo_core_ai_nonce' );
		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
			<input type="hidden" name="seo_core_action" value="save_settings" />
			<input type="hidden" name="seo_core_tab" value="ai" />

			<div class="seo-migration-card card-info">
				<div class="migration-card-header">
					<h3>🤖 Настройки AI Ассистента (DeepSeek & Mistral AI)</h3>
					<span class="seo-status-tag tag-success">Прямой API доступ</span>
				</div>
				<p>Встроенный искусственный интеллект позволяет в 1 клик исправлять ошибки в <strong>SEO Анализаторе</strong> (сокращать и оптимизировать Description, переписывать Title, генерировать смысловые Alt для фото), а также создавать мета-теги в редакторе статей.</p>

				<table class="form-table seo-table">
					<tr>
						<th scope="row">Выбор AI Провайдера</th>
						<td>
							<div class="seo-radio-group">
								<label class="seo-radio-item">
									<input type="radio" name="ai_provider" value="deepseek" <?php checked( 'deepseek' === $ai_provider ); ?> />
									<span class="seo-radio-label">🚀 <strong>DeepSeek</strong> (Модель <code>deepseek-chat</code> — ультрабыстрая, экономичная и точная)</span>
								</label>
								<label class="seo-radio-item">
									<input type="radio" name="ai_provider" value="mistral" <?php checked( 'mistral' === $ai_provider ); ?> />
									<span class="seo-radio-label">🌪️ <strong>Mistral AI</strong> (Модель <code>mistral-small-latest</code> — европейская модель с отличным русским языком)</span>
								</label>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="deepseek_api_key">DeepSeek API Key</label>
						</th>
						<td>
							<input type="password" name="deepseek_api_key" id="deepseek_api_key" value="<?php echo esc_attr( $deepseek_key ); ?>" class="regular-text seo-code-input" placeholder="sk-..." autocomplete="off" />
							<p class="description">Получить ключ можно в консоли DeepSeek: <a href="https://platform.deepseek.com/api_keys" target="_blank">platform.deepseek.com/api_keys ↗</a></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="mistral_api_key">Mistral API Key</label>
						</th>
						<td>
							<input type="password" name="mistral_api_key" id="mistral_api_key" value="<?php echo esc_attr( $mistral_key ); ?>" class="regular-text seo-code-input" placeholder="..." autocomplete="off" />
							<p class="description">Получить ключ можно в консоли Mistral: <a href="https://console.mistral.ai/api-keys/" target="_blank">console.mistral.ai/api-keys ↗</a></p>
						</td>
					</tr>
					<tr>
						<th scope="row">Проверка соединения</th>
						<td>
							<button type="button" class="button button-secondary" id="btn-test-ai-conn">
								🔌 Проверить подключение к выбранному AI
							</button>
							<span id="ai-conn-result" style="margin-left: 12px; font-weight: 600; font-size: 13px;"></span>
						</td>
					</tr>
				</table>
			</div>

			<div class="seo-setting-row-submit">
				<button type="submit" class="seo-btn-red">
					Сохранить настройки AI
				</button>
			</div>
		</form>

		<script>
		document.getElementById('btn-test-ai-conn').addEventListener('click', function() {
			var resEl = document.getElementById('ai-conn-result');
			var provider = document.querySelector('input[name="ai_provider"]:checked').value;
			var key = (provider === 'mistral') 
				? document.getElementById('mistral_api_key').value 
				: document.getElementById('deepseek_api_key').value;

			resEl.innerHTML = '<span style="color:#64748b;">⏳ Проверка соединения...</span>';

			var formData = new FormData();
			formData.append('action', 'seo_core_ai_test_connection');
			formData.append('nonce', '<?php echo esc_js( $ai_nonce ); ?>');
			formData.append('provider', provider);
			formData.append('key', key);

			fetch(ajaxurl, {
				method: 'POST',
				body: formData
			})
			.then(function(r) { return r.json(); })
			.then(function(response) {
				if (response.success) {
					resEl.innerHTML = '<span style="color:#166534;">✔ ' + response.data.message + '</span>';
				} else {
					resEl.innerHTML = '<span style="color:#b91c1c;">✕ Ошибка: ' + (response.data.message || 'Не удалось подключиться') + '</span>';
				}
			})
			.catch(function() {
				resEl.innerHTML = '<span style="color:#b91c1c;">✕ Ошибка связи с сервером</span>';
			});
		});
		</script>
		<?php
	}

	/**
	 * Tab: Frontend Tracking Counters (GA4 & Yandex Metrika with Lazy Load)
	 */
	protected function render_tab_counters( $options ) {
		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
			<input type="hidden" name="seo_core_action" value="save_settings" />
			<input type="hidden" name="seo_core_tab" value="counters" />

			<div class="seo-card">
				<h2>📈 Счётчики статистики (Яндекс.Метрика и Google Analytics 4)</h2>
				<p class="description">Подключение кодов отслеживания прямо на сайт с поддержкой отложенной загрузки (Lazy Load) для 100/100 баллов Google PageSpeed.</p>

				<details style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px 16px;margin:12px 0 18px;">
					<summary style="cursor:pointer;font-weight:600;color:#1e293b;">📖 Подсказка: где взять ID счётчиков и как работает отложенная загрузка</summary>
					<ol style="margin:10px 0 0 18px;line-height:1.6;color:#475569;font-size:13px;">
						<li><strong>Яндекс.Метрика:</strong> зайдите в <a href="https://metrika.yandex.ru/" target="_blank">metrika.yandex.ru</a> → выберите ваш счётчик → скопируйте цифровой номер (например, <code>94452292</code>).</li>
						<li><strong>Google Analytics 4:</strong> зайдите в <a href="https://analytics.google.com/" target="_blank">analytics.google.com</a> → <em>Администратор → Потоки данных → Веб</em> → скопируйте <strong>Идентификатор показателя</strong> (формат <code>G-XXXXXXXXXX</code>).</li>
						<li><strong>Как работает Lazy Load:</strong> при открытии страницы внешние скрипты <code>tag.js</code> и <code>gtag.js</code> не грузятся сразу. Они подгружаются мгновенно в момент, когда пользователь начнёт скроллить страницу, двинет мышкой, кликнет или через резервный таймер (если указан > 0). Это полностью убирает штраф «Уменьшите влияние стороннего кода» в PageSpeed Insights.</li>
						<li><strong>Проверка:</strong> откройте сайт в режиме Инкогнито (без авторизации админа), откройте DevTools → Network → проскролльте страницу и убедитесь, что появились запросы к <code>mc.yandex.ru</code> и <code>googletagmanager.com</code>.</li>
					</ol>
				</details>

				<table class="form-table">
					<tr>
						<th scope="row"><label for="tracking_metrika_id">Яндекс.Метрика (ID счётчика)</label></th>
						<td>
							<input type="text" id="tracking_metrika_id" name="tracking_metrika_id" value="<?php echo esc_attr( $options['tracking_metrika_id'] ); ?>" class="regular-text" placeholder="94452292" />
							<p class="description">Только цифры номера счётчика.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Опции Яндекс.Метрики</th>
						<td>
							<label><input type="checkbox" name="metrika_webvisor" value="1" <?php checked( $options['metrika_webvisor'], 1 ); ?> /> Вебвизор (Webvisor)</label><br>
							<label><input type="checkbox" name="metrika_clickmap" value="1" <?php checked( $options['metrika_clickmap'], 1 ); ?> /> Карта кликов (Clickmap)</label><br>
							<label><input type="checkbox" name="metrika_track_links" value="1" <?php checked( $options['metrika_track_links'], 1 ); ?> /> Отслеживание внешних ссылок</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="tracking_ga4_id">Google Analytics 4 (Measurement ID)</label></th>
						<td>
							<input type="text" id="tracking_ga4_id" name="tracking_ga4_id" value="<?php echo esc_attr( $options['tracking_ga4_id'] ); ?>" class="regular-text" placeholder="G-XXXXXXXXXX" />
							<p class="description">Идентификатор потока данных GA4 (начинается с <code>G-</code>).</p>
						</td>
					</tr>
					<tr>
						<th scope="row">⚡ Отложенная загрузка (Lazy Load)</th>
						<td>
							<label>
								<input type="checkbox" name="tracking_lazy_load" value="1" <?php checked( $options['tracking_lazy_load'], 1 ); ?> />
								<strong>Включить отложенную загрузку счётчиков (Рекомендуется)</strong>
							</label>
							<p class="description">Скрипты запускаются при первом скролле, движении мыши, клике или касании экрана.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="tracking_lazy_delay">Резервная задержка (мс)</label></th>
						<td>
							<input type="number" id="tracking_lazy_delay" name="tracking_lazy_delay" value="<?php echo esc_attr( $options['tracking_lazy_delay'] ); ?>" class="small-text" min="0" step="500" /> мс
							<p class="description">Через сколько миллисекунд загрузить счётчики, если пользователь не скроллит (например, <code>3500</code>). Поставьте <code>0</code>, чтобы ждать строго первого скролла/действия.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Исключить администраторов</th>
						<td>
							<label><input type="checkbox" name="tracking_exclude_admins" value="1" <?php checked( $options['tracking_exclude_admins'], 1 ); ?> /> Не выводить счётчики для авторизованных редакторов и администраторов</label>
						</td>
					</tr>
					<tr>
						<th scope="row">🔍 Проверка подключения</th>
						<td>
							<div style="display:flex;gap:8px;flex-wrap:wrap;">
								<button type="button" class="button" id="seo-btn-verify-metrika">Проверить Метрику (сайт и API)</button>
								<button type="button" class="button" id="seo-btn-verify-ga4">Проверить GA4 (G-...)</button>
								<button type="button" class="button button-secondary" id="seo-btn-verify-html">🌐 Проверить код на главной странице</button>
							</div>
							<div id="seo-counters-verify-result" style="margin-top:10px;line-height:1.6;"></div>
						</td>
					</tr>
				</table>

				<?php submit_button( '💾 Сохранить настройки счётчиков' ); ?>
			</div>
		</form>
		<script>
		(function(){
			var ajaxUrl = '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';
			var nonce   = '<?php echo esc_js( wp_create_nonce( 'seo_core_admin_nonce' ) ); ?>';

			function verifyCounter(mode) {
				var resEl = document.getElementById('seo-counters-verify-result');
				resEl.innerHTML = '<span style="color:#64748b;">⏳ Проверка...</span>';
				var fd = new FormData();
				fd.append('action', 'seo_core_verify_counters');
				fd.append('nonce', nonce);
				fd.append('mode', mode);
				fd.append('metrika_id', document.getElementById('tracking_metrika_id').value.trim());
				fd.append('ga4_id', document.getElementById('tracking_ga4_id').value.trim());

				fetch(ajaxUrl, { method: 'POST', body: fd })
					.then(function(r){ return r.json(); })
					.then(function(res){
						resEl.innerHTML = res.success
							? '<div style="background:#f0fdf4;border:1px solid #bbf7d0;padding:10px 14px;border-radius:6px;color:#166534;">' + res.data + '</div>'
							: '<div style="background:#fef2f2;border:1px solid #fecaca;padding:10px 14px;border-radius:6px;color:#991b1b;">❌ ' + (res.data || 'Ошибка проверки') + '</div>';
					})
					.catch(function(){
						resEl.innerHTML = '<div style="color:#dc2626;">❌ Ошибка сети</div>';
					});
			}

			document.getElementById('seo-btn-verify-metrika')?.addEventListener('click', function(){ verifyCounter('metrika'); });
			document.getElementById('seo-btn-verify-ga4')?.addEventListener('click', function(){ verifyCounter('ga4'); });
			document.getElementById('seo-btn-verify-html')?.addEventListener('click', function(){ verifyCounter('html'); });
		})();
		</script>
		<?php
	}

	/**
	 * Tab: External Analytics APIs (GSC, GA4, Yandex Webmaster, Metrika, Bukvarix)
	 */
	protected function render_tab_analytics_api( $options ) {
		$ya_token      = Seo_Core_Options::get( 'ya_token', '' ) ?: get_option( 'ali_seo_yandex_token', '' );
		$ya_client_id  = $options['ya_client_id'] ?? '';
		$ya_client_sc  = $options['ya_client_secret'] ?? '';
		$gsc_json_path = Seo_Core_Options::get( 'gsc_json_path', '' ) ?: get_option( 'ali_seo_gsc_json_path', '' );
		$gsc_site_url  = $options['gsc_site_url'] ?? '';
		$ga4_property  = $options['ga4_property_id'] ?? '';
		$metrika_id    = $options['tracking_metrika_id'] ?? '';
		$ajax_nonce    = wp_create_nonce( 'seo_core_admin_nonce' );

		$gsc_email = '';
		if ( ! empty( $gsc_json_path ) && file_exists( $gsc_json_path ) ) {
			$sa_data   = json_decode( file_get_contents( $gsc_json_path ), true );
			$gsc_email = $sa_data['client_email'] ?? '';
		}
		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
			<input type="hidden" name="seo_core_action" value="save_settings" />
			<input type="hidden" name="seo_core_tab" value="api" />

			<!-- 1. YANDEX OAUTH (WEBMASTER + METRIKA) -->
			<div class="seo-card" style="margin-bottom:20px;">
				<h2>🔴 Яндекс (Вебмастер + Метрика API)</h2>
				<p class="description">Подключение к Яндекс.Вебмастеру (проверка индексации, запросы, ИКС) и Яндекс.Метрике (визиты, отказы) через OAuth-токен.</p>

				<details style="background:#fff8f6;border:1px solid #fed7d7;border-radius:8px;padding:12px 16px;margin:12px 0 18px;">
					<summary style="cursor:pointer;font-weight:600;color:#9b1c1c;">📖 Инструкция: как создать приложение и получить токен Яндекса</summary>
					<ol style="margin:10px 0 0 18px;line-height:1.6;color:#475569;font-size:13px;">
						<li>Перейдите в <a href="https://oauth.yandex.ru/client/new" target="_blank">oauth.yandex.ru/client/new</a> и авторизуйтесь под аккаунтом Яндекса, где добавлены сайты в Вебмастер и Метрику.</li>
						<li>Введите название приложения (например, <code>SEO Core <?php echo esc_html( get_bloginfo( 'name' ) ); ?></code>).</li>
						<li>В разделе <strong>Платформы</strong> выберите «Веб-сервисы», в поле <strong>Redirect URI</strong> нажмите «Подставить URL для разработки» (получится <code>https://oauth.yandex.ru/verification_code</code>).</li>
						<li>В разделе <strong>Доступы</strong> найдите и отметьте права:
							<ul style="list-style:disc;margin-left:20px;">
								<li><code>webmaster:verify</code> и <code>webmaster:hostinfo</code> (Яндекс.Вебмастер)</li>
								<li><code>metrika:read</code> (Яндекс.Метрика — чтение статистики)</li>
							</ul>
						</li>
						<li>Создайте приложение, скопируйте <strong>ClientID</strong> и <strong>Client secret</strong> в поля ниже и нажмите <strong>«Сохранить настройки API»</strong>.</li>
						<li>После сохранения появится кнопка <strong>«🔑 Получить код подтверждения Яндекс»</strong> — нажмите её, скопируйте код, вставьте в поле и нажмите <strong>«💾 Получить токен»</strong>.</li>
					</ol>
				</details>

				<table class="form-table">
					<tr>
						<th scope="row"><label for="ya_client_id">Client ID</label></th>
						<td><input type="text" id="ya_client_id" name="ya_client_id" value="<?php echo esc_attr( $ya_client_id ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="ya_client_secret">Client Secret</label></th>
						<td><input type="password" id="ya_client_secret" name="ya_client_secret" value="<?php echo esc_attr( $ya_client_sc ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="ya_host">Host (Яндекс.Вебмастер)</label></th>
						<td>
							<input type="text" id="ya_host" name="ya_host" value="<?php echo esc_attr( $options['ya_host'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( home_url() ); ?>" />
							<p class="description">Укажите URL сайта как в Вебмастере (например, <code><?php echo esc_html( home_url() ); ?></code>) или оставьте пустым для автоопределения.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="metrika_api_token">Отдельный OAuth токен Метрики (опционально)</label></th>
						<td>
							<input type="password" id="metrika_api_token" name="metrika_api_token" value="<?php echo esc_attr( $options['metrika_api_token'] ); ?>" class="regular-text" />
							<p class="description">Заполняйте только если Метрика находится на другом Яндекс-аккаунте, отличном от Вебмастера. Иначе используется общий токен выше. ID счётчика берётся из вкладки «Счётчики» (сейчас: <code><?php echo esc_html( $metrika_id ?: 'не задан' ); ?></code>).</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Статус авторизации</th>
						<td>
							<?php if ( ! empty( $ya_token ) ) : ?>
								<span style="color:#16a34a;font-weight:bold;">✅ Токен Яндекса получен</span>
								<button type="button" class="button" id="seo-btn-reset-yandex" style="margin-left:10px;color:#dc2626;">🗑 Сбросить токен</button>
							<?php else : ?>
								<span style="color:#dc2626;font-weight:bold;">❌ Токен Яндекса не установлен</span>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( empty( $ya_token ) && ! empty( $ya_client_id ) && ! empty( $ya_client_sc ) ) : ?>
						<tr>
							<th scope="row">Авторизация OAuth</th>
							<td>
								<a href="https://oauth.yandex.ru/authorize?response_type=code&client_id=<?php echo esc_attr( $ya_client_id ); ?>&force_confirm=yes" target="_blank" class="button button-primary">🔑 Получить код подтверждения Яндекс</a>
								<p class="description">Нажмите кнопку, разрешите доступ, скопируйте код с экрана Яндекса и вставьте ниже:</p>
								<div style="margin-top:10px;display:flex;gap:8px;align-items:center;">
									<input type="text" id="seo-ya-auth-code" placeholder="Введите код подтверждения" class="regular-text" style="width:220px;" />
									<button type="button" class="button button-secondary" id="seo-btn-confirm-yandex">💾 Получить токен</button>
								</div>
								<div id="seo-result-ya-auth" style="margin-top:6px;"></div>
							</td>
						</tr>
					<?php elseif ( empty( $ya_token ) ) : ?>
						<tr>
							<th scope="row">Авторизация OAuth</th>
							<td><span class="description">Укажите <strong>Client ID</strong> и <strong>Client Secret</strong> и нажмите «Сохранить настройки API» внизу страницы — после этого появится кнопка авторизации.</span></td>
						</tr>
					<?php endif; ?>
					<tr>
						<th scope="row">Проверка связи</th>
						<td>
							<button type="button" class="button" id="seo-btn-test-yandex">Проверить Вебмастер</button>
							<button type="button" class="button" id="seo-btn-test-metrika">Проверить Метрику</button>
							<div id="seo-result-yandex" style="margin-top:6px;"></div>
						</td>
					</tr>
				</table>
			</div>

			<!-- 2. GOOGLE SEARCH CONSOLE & GA4 -->
			<div class="seo-card" style="margin-bottom:20px;">
				<h2>🔵 Google (Search Console + Analytics 4 API)</h2>
				<p class="description">Авторизация через JSON-ключ сервисного аккаунта Google (Service Account) — работает бессрочно без повторных входов.</p>

				<details style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:12px 16px;margin:12px 0 18px;">
					<summary style="cursor:pointer;font-weight:600;color:#1e40af;">📖 Инструкция: как создать JSON-ключ в Google Cloud и дать доступ к GSC и GA4</summary>
					<ol style="margin:10px 0 0 18px;line-height:1.6;color:#475569;font-size:13px;">
						<li>Откройте <a href="https://console.cloud.google.com/" target="_blank">Google Cloud Console</a> и выберите/создайте проект.</li>
						<li>В разделе <strong>APIs &amp; Services → Library</strong> включите два API:
							<ul style="list-style:disc;margin-left:20px;">
								<li><code>Google Search Console API</code></li>
								<li><code>Google Analytics Data API</code> (для отчётов GA4)</li>
							</ul>
						</li>
						<li>Перейдите в <strong>IAM &amp; Admin → Service Accounts</strong> → создайте сервисный аккаунт → откройте вкладку <strong>Keys → Add Key → Create new key (JSON)</strong>. Скачается <code>.json</code> файл.</li>
						<li>Загрузите этот файл кнопкой <strong>«📂 Загрузить JSON файл»</strong> ниже.</li>
						<li>Скопируйте <code>client_email</code> сервисного аккаунта (он отобразится сразу после загрузки файла) и добавьте его как пользователя:
							<ul style="list-style:disc;margin-left:20px;">
								<li>В <a href="https://search.google.com/search-console" target="_blank">Google Search Console</a> → <em>Настройки → Пользователи и разрешения → Добавить пользователя</em> (право <strong>Полный</strong> или <strong>Владелец</strong> для URL Inspection).</li>
								<li>В <a href="https://analytics.google.com/" target="_blank">Google Analytics 4</a> → <em>Администратор → Управление доступом к ресурсу</em> (роль <strong>Читатель</strong>).</li>
							</ul>
						</li>
					</ol>
				</details>

				<table class="form-table">
					<tr>
						<th scope="row">Сервисный ключ Google (JSON)</th>
						<td>
							<?php if ( ! empty( $gsc_json_path ) && file_exists( $gsc_json_path ) ) : ?>
								<span style="color:#16a34a;font-weight:600;">✅ Файл загружен (<code><?php echo esc_html( basename( $gsc_json_path ) ); ?></code>)</span><br>
								<?php if ( $gsc_email ) : ?>
									<span style="font-size:12px;color:#475569;">Email сервисного аккаунта: <code style="user-select:all;background:#f1f5f9;padding:2px 6px;"><?php echo esc_html( $gsc_email ); ?></code></span><br>
								<?php endif; ?>
							<?php else : ?>
								<span style="color:#dc2626;font-weight:600;">❌ JSON-файл не загружен</span><br>
							<?php endif; ?>
							<input type="file" id="seo-gsc-json-file" accept=".json" style="display:none;" />
							<button type="button" class="button" id="seo-btn-upload-gsc" style="margin-top:6px;">📂 Загрузить / Обновить JSON файл</button>
							<span id="seo-gsc-upload-status" style="margin-left:8px;"></span>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gsc_site_url">Сайт в Google Search Console</label></th>
						<td>
							<select name="gsc_site_url" id="gsc_site_url" style="width:350px;">
								<?php if ( ! empty( $gsc_site_url ) ) : ?>
									<option value="<?php echo esc_attr( $gsc_site_url ); ?>" selected><?php echo esc_html( $gsc_site_url ); ?></option>
								<?php else : ?>
									<option value="">— Загрузите JSON и нажмите «Обновить список» —</option>
								<?php endif; ?>
							</select>
							<button type="button" class="button" id="seo-btn-fetch-gsc-sites">🔄 Обновить список</button>
							<p class="description">Выберите домен (<code>sc-domain:...</code>) или URL-префикс (<code>https://...</code>), затем сохраните настройки.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ga4_property_id">GA4 Property ID (числовой ID ресурса)</label></th>
						<td>
							<input type="text" id="ga4_property_id" name="ga4_property_id" value="<?php echo esc_attr( $ga4_property ); ?>" class="regular-text" placeholder="384910245" />
							<p class="description">Только цифры из настроек ресурса GA4 (<em>Администратор → Сведения о ресурсе → Идентификатор ресурса</em>). Не путать с <code>G-XXXX</code>.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Проверка связи</th>
						<td>
							<button type="button" class="button" id="seo-btn-test-gsc">Проверить GSC</button>
							<button type="button" class="button" id="seo-btn-test-ga4">Проверить GA4</button>
							<div id="seo-result-google" style="margin-top:6px;"></div>
						</td>
					</tr>
				</table>
			</div>

			<!-- 3. BUKVARIX, ANALYTICS BAR & REST API -->
			<div class="seo-card" style="margin-bottom:20px;">
				<h2>🔑 Букварикс, Analytics Bar и REST API</h2>
				<table class="form-table">
					<tr>
						<th scope="row">Плавающая панель (Analytics Bar)</th>
						<td>
							<label><input type="checkbox" name="enable_analytics_bar" value="1" <?php checked( $options['enable_analytics_bar'], 1 ); ?> /> Показывать верхнюю и плавающую панель SEO-аналитики администраторам на сайте</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="bukvarix_api_key">Ключ API Букварикс</label></th>
						<td>
							<input type="text" id="bukvarix_api_key" name="bukvarix_api_key" value="<?php echo esc_attr( $options['bukvarix_api_key'] ); ?>" class="regular-text" placeholder="free или платный ключ" />
							<button type="button" class="button" id="seo-btn-test-bukvarix">Проверить Букварикс</button>
							<span id="seo-result-bukvarix" style="margin-left:8px;"></span>
							<p class="description">Для бесплатного тестирования введите слово <code>free</code> (до 100 запросов в сутки).</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="analytics_api_key">Секретный ключ REST API (x-api-key)</label></th>
						<td>
							<input type="text" id="analytics_api_key" name="analytics_api_key" value="<?php echo esc_attr( $options['analytics_api_key'] ); ?>" class="regular-text" />
							<button type="button" class="button" id="seo-btn-gen-api-key">🎲 Сгенерировать</button>
							<p class="description">Используется для внешних MCP-подключений по адресу <code><?php echo esc_html( rest_url( 'seo-core/v1/stats' ) ); ?></code></p>
						</td>
					</tr>
				</table>

				<?php submit_button( '💾 Сохранить настройки API' ); ?>
			</div>
		</form>

		<script>
		(function() {
			var ajaxUrl = '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';
			var nonce   = '<?php echo esc_js( $ajax_nonce ); ?>';

			function runTest(action, resId, extra) {
				var el = document.getElementById(resId);
				el.innerHTML = '<span style="color:#64748b;">⏳ Проверка...</span>';
				var fd = new FormData();
				fd.append('action', action);
				fd.append('nonce', nonce);
				if (extra) {
					for (var k in extra) fd.append(k, extra[k]);
				}
				fetch(ajaxUrl, { method: 'POST', body: fd })
					.then(function(r){ return r.json(); })
					.then(function(res){
						el.innerHTML = res.success
							? '<span style="color:#16a34a;font-weight:600;">✅ ' + res.data + '</span>'
							: '<span style="color:#dc2626;font-weight:600;">❌ ' + (res.data || 'Ошибка') + '</span>';
					})
					.catch(function(){
						el.innerHTML = '<span style="color:#dc2626;">❌ Ошибка сети</span>';
					});
			}

			// Upload GSC JSON
			document.getElementById('seo-btn-upload-gsc')?.addEventListener('click', function(){
				document.getElementById('seo-gsc-json-file').click();
			});
			document.getElementById('seo-gsc-json-file')?.addEventListener('change', function(){
				if (!this.files.length) return;
				var statusEl = document.getElementById('seo-gsc-upload-status');
				statusEl.innerHTML = '⏳ Загрузка...';
				var fd = new FormData();
				fd.append('action', 'seo_core_upload_gsc_json');
				fd.append('nonce', nonce);
				fd.append('gsc_json', this.files[0]);
				fetch(ajaxUrl, { method: 'POST', body: fd })
					.then(function(r){ return r.json(); })
					.then(function(res){
						if (res.success) {
							statusEl.innerHTML = '<span style="color:#16a34a;">✅ Загружено! Перезагрузка...</span>';
							setTimeout(function(){ location.reload(); }, 800);
						} else {
							statusEl.innerHTML = '<span style="color:#dc2626;">❌ ' + res.data + '</span>';
						}
					});
			});

			// Fetch GSC sites
			document.getElementById('seo-btn-fetch-gsc-sites')?.addEventListener('click', function(){
				var btn = this;
				var sel = document.getElementById('gsc_site_url');
				var resEl = document.getElementById('seo-result-google');
				btn.disabled = true;
				btn.textContent = '⏳ Загрузка...';
				var fd = new FormData();
				fd.append('action', 'seo_core_get_gsc_sites');
				fd.append('nonce', nonce);
				fetch(ajaxUrl, { method: 'POST', body: fd })
					.then(function(r){ return r.json(); })
					.then(function(res){
						if (res.success && Array.isArray(res.data)) {
							var cur = sel.value;
							sel.innerHTML = '';
							res.data.forEach(function(site){
								var opt = document.createElement('option');
								opt.value = site.siteUrl;
								opt.text  = site.siteUrl;
								if (site.siteUrl === cur) opt.selected = true;
								sel.appendChild(opt);
							});
							resEl.innerHTML = '<span style="color:#16a34a;">✅ Найдено сайтов: ' + res.data.length + '. Не забудьте нажать «Сохранить настройки API».</span>';
						} else {
							resEl.innerHTML = '<span style="color:#dc2626;">❌ ' + (res.data || 'Ошибка') + '</span>';
						}
					})
					.catch(function(){ resEl.innerHTML = '<span style="color:#dc2626;">❌ Ошибка сети</span>'; })
					.finally(function(){ btn.disabled = false; btn.textContent = '🔄 Обновить список'; });
			});

			// Yandex OAuth exchange & reset
			document.getElementById('seo-btn-confirm-yandex')?.addEventListener('click', function(){
				var code = document.getElementById('seo-ya-auth-code').value.trim();
				if (!code) { alert('Введите код подтверждения!'); return; }
				var resEl = document.getElementById('seo-result-ya-auth');
				resEl.innerHTML = '⏳ Обмен кода на токен...';
				var fd = new FormData();
				fd.append('action', 'seo_core_ya_exchange_code');
				fd.append('nonce', nonce);
				fd.append('code', code);
				fetch(ajaxUrl, { method: 'POST', body: fd })
					.then(function(r){ return r.json(); })
					.then(function(res){
						if (res.success) {
							resEl.innerHTML = '<span style="color:#16a34a;font-weight:600;">✅ ' + res.data + '</span>';
							setTimeout(function(){ location.reload(); }, 1200);
						} else {
							resEl.innerHTML = '<span style="color:#dc2626;">❌ ' + res.data + '</span>';
						}
					});
			});

			document.getElementById('seo-btn-reset-yandex')?.addEventListener('click', function(){
				if (!confirm('Сбросить сохранённый OAuth-токен Яндекса?')) return;
				var fd = new FormData();
				fd.append('action', 'seo_core_ya_reset_token');
				fd.append('nonce', nonce);
				fetch(ajaxUrl, { method: 'POST', body: fd })
					.then(function(r){ return r.json(); })
					.then(function(res){
						if (res.success) location.reload();
						else alert('Ошибка: ' + res.data);
					});
			});

			// Test buttons
			document.getElementById('seo-btn-test-yandex')?.addEventListener('click', function(){ runTest('seo_core_test_yandex', 'seo-result-yandex'); });
			document.getElementById('seo-btn-test-metrika')?.addEventListener('click', function(){ runTest('seo_core_test_metrika', 'seo-result-yandex'); });
			document.getElementById('seo-btn-test-gsc')?.addEventListener('click', function(){ runTest('seo_core_test_gsc', 'seo-result-google'); });
			document.getElementById('seo-btn-test-ga4')?.addEventListener('click', function(){
				runTest('seo_core_test_ga4', 'seo-result-google', { property_id: document.getElementById('ga4_property_id').value });
			});
			document.getElementById('seo-btn-test-bukvarix')?.addEventListener('click', function(){
				runTest('seo_core_test_bukvarix', 'seo-result-bukvarix', { key: document.getElementById('bukvarix_api_key').value });
			});

			// Generate random REST API key
			document.getElementById('seo-btn-gen-api-key')?.addEventListener('click', function(){
				var chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
				var key = '';
				for (var i = 0; i < 32; i++) key += chars.charAt(Math.floor(Math.random() * chars.length));
				document.getElementById('analytics_api_key').value = key;
			});
		})();
		</script>
		<?php
	}

	/**
	 * Tab: Universal E-E-A-T Badge Settings
	 */
	protected function render_tab_eeat( $options ) {
		$public_types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $public_types['attachment'] );
		$selected_types = is_array( $options['eeat_post_types'] ) ? $options['eeat_post_types'] : array( 'post', 'page' );
		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'seo_core_admin_action', 'seo_core_admin_nonce' ); ?>
			<input type="hidden" name="seo_core_action" value="save_settings" />
			<input type="hidden" name="seo_core_tab" value="eeat" />

			<div class="seo-card">
				<h2>🛡️ Универсальная E-E-A-T Плашка проверки качества</h2>
				<p class="description">Выводите компактный интерактивный спойлер проверки с микроразметкой <code>Schema.org/Review</code> в конце статей через шорткод <code>[seo_verified type="guide" rating="Высокое качество" score="4.9"]</code> (также поддерживаются <code>[ali_verified]</code> и <code>[mb_verified]</code>).</p>

				<table class="form-table">
					<tr>
						<th scope="row">Включить E-E-A-T модуль</th>
						<td>
							<label><input type="checkbox" name="enable_eeat_badge" value="1" <?php checked( $options['enable_eeat_badge'], 1 ); ?> /> Активировать шорткоды верификации и колонку статуса в списке записей</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="eeat_reviewer_name">Название редакции (Проверяющий)</label></th>
						<td>
							<input type="text" id="eeat_reviewer_name" name="eeat_reviewer_name" value="<?php echo esc_attr( $options['eeat_reviewer_name'] ); ?>" class="regular-text" placeholder="Редакция <?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" />
							<p class="description">Оставьте пустым для автоматической подстановки: <strong>Редакция <?php echo esc_html( get_bloginfo( 'name' ) ); ?></strong>.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="eeat_accent_color">Акцентный цвет плашки</label></th>
						<td>
							<input type="color" id="eeat_accent_color" name="eeat_accent_color" value="<?php echo esc_attr( $options['eeat_accent_color'] ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row">Типы записей для колонки E-E-A-T</th>
						<td>
							<?php foreach ( $public_types as $slug => $pt_obj ) : ?>
								<label style="display:inline-block;margin-right:15px;">
									<input type="checkbox" name="eeat_post_types[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $selected_types, true ) ); ?> />
									<?php echo esc_html( $pt_obj->labels->name ); ?> (<code><?php echo esc_html( $slug ); ?></code>)
								</label>
							<?php endforeach; ?>
						</td>
					</tr>
				</table>

				<?php submit_button( 'Сохранить настройки E-E-A-T' ); ?>
			</div>
		</form>
		<?php
	}
}
