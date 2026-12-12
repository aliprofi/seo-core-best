<?php
/**
 * Options Manager for SEO Core Best
 *
 * @package SeoCoreBest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seo_Core_Options {

	const OPTION_NAME = 'seo_core_best_settings';

	/**
	 * Get all plugin options merged with defaults
	 *
	 * @return array
	 */
	public static function get_all() {
		$defaults = self::get_defaults();
		$saved    = get_option( self::OPTION_NAME, array() );

		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return wp_parse_args( $saved, $defaults );
	}

	/**
	 * Get a specific option value
	 *
	 * @param string $key
	 * @param mixed  $default
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$options = self::get_all();
		if ( isset( $options[ $key ] ) && '' !== $options[ $key ] && array() !== $options[ $key ] ) {
			return $options[ $key ];
		}

		// Legacy fallback from ali-seo plugin options when current option is empty
		static $legacy_map = array(
			'ya_token'            => 'ali_seo_yandex_token',
			'ya_refresh_token'    => 'ali_seo_ya_refresh_token',
			'ya_client_id'        => 'ali_seo_ya_client_id',
			'ya_client_secret'    => 'ali_seo_ya_client_secret',
			'ya_host'             => 'ali_seo_yandex_host',
			'metrika_api_token'   => 'ali_seo_metrika_token',
			'tracking_metrika_id' => 'ali_seo_metrika_counter_id',
			'gsc_json_path'       => 'ali_seo_gsc_json_path',
			'gsc_site_url'        => 'ali_seo_gsc_site_url',
			'ga4_json_path'       => 'ali_seo_ga4_json_path',
			'ga4_property_id'     => 'ali_seo_ga4_property_id',
			'bukvarix_api_key'    => 'ali_seo_bukvarix_key',
			'analytics_api_key'   => 'ali_seo_secret_key',
		);

		if ( isset( $legacy_map[ $key ] ) ) {
			$legacy_val = get_option( $legacy_map[ $key ], '' );
			if ( '' !== $legacy_val && false !== $legacy_val ) {
				return $legacy_val;
			}
		}

		if ( isset( $options[ $key ] ) ) {
			return $options[ $key ];
		}

		$defaults = self::get_defaults();
		if ( isset( $defaults[ $key ] ) ) {
			return $defaults[ $key ];
		}

		return $default;
	}

	/**
	 * Update an option or multiple options
	 *
	 * @param array $new_options
	 * @return bool
	 */
	public static function update_all( array $new_options ) {
		$current = self::get_all();
		$merged  = array_merge( $current, $new_options );
		return update_option( self::OPTION_NAME, $merged );
	}

	/**
	 * Default settings
	 *
	 * @return array
	 */
	public static function get_defaults() {
		return array(
			// General
			'title_separator'            => '—',
			'org_name'                   => get_bloginfo( 'name' ),
			'org_logo'                   => '',
			'org_url'                    => home_url(),
			'strip_category_base'        => 0,
			'custom_category_base'       => '',
			'strip_tag_base'             => 0,
			'custom_tag_base'            => '',
			'nofollow_external_links'    => 0,
			'open_external_blank'        => 0,
			'enable_breadcrumbs'         => 1,
			'breadcrumbs_separator'      => '—',

			// Titles & Meta Templates
			'homepage_title'             => '%sitename% %sep% %sitedesc%',
			'homepage_description'       => '',
			'post_title_template'        => '%title% %sep% %sitename%',
			'post_desc_template'         => '%excerpt%',
			'post_robots'                => '',
			'page_title_template'        => '%title% %sep% %sitename%',
			'page_desc_template'         => '%excerpt%',
			'page_robots'                => '',
			'category_title_template'    => '%term% %sep% %sitename%',
			'category_desc_template'     => '%term_description%',
			'category_robots'            => '',
			'tag_title_template'         => '%term% %sep% %sitename%',
			'tag_desc_template'          => '%term_description%',
			'tag_robots'                 => '',
			'author_title_template'      => '%name% %sep% %sitename%',
			'search_title_template'      => 'Результаты поиска по запросу «%searchquery%» %sep% %sitename%',
			'404_title_template'         => 'Страница не найдена %sep% %sitename%',

			// Custom Post Types & Taxonomies templates (auto-extended)
			'cpt_templates'              => array(
				'ali_sale'      => array(
					'title' => '%title% %sep% %sitename%',
					'desc'  => '%excerpt%',
				),
				'dwqa-question' => array(
					'title' => '%title% %sep% %sitename%',
					'desc'  => '%excerpt%',
				),
			),
			'tax_templates'              => array(),

			// Social / OpenGraph
			'enable_opengraph'           => 1,
			'enable_twitter_cards'       => 1,
			'default_og_image'           => '',
			'twitter_card_type'          => 'summary_large_image',
			'social_telegram'            => '',
			'social_vk'                  => '',
			'social_youtube'             => '',
			'social_twitter'             => '',
			'social_facebook'            => '',

			// Robots / Indexing
			'noindex_empty_taxonomies'   => 1,
			'noindex_search'             => 1,
			'noindex_archives_date'      => 1,
			'noindex_archives_author'    => 0,
			'noindex_paginated_pages'    => 0,

			// XML Sitemap
			'enable_sitemap'             => 1,
			'sitemap_items_per_page'     => 1000,
			'sitemap_post_types'         => array( 'post', 'page', 'ali_sale', 'dwqa-question' ),
			'sitemap_taxonomies'         => array( 'category' ),
			'sitemap_include_images'     => 1,

			// HTML Sitemap
			'enable_html_sitemap'        => 1,
			'html_sitemap_sort'          => 'published',
			'html_sitemap_show_dates'    => 1,
			'html_sitemap_post_types'    => array( 'post', 'page' ),
			'html_sitemap_taxonomies'    => array( 'category' ),
			'html_sitemap_exclude_posts' => '',
			'html_sitemap_exclude_terms' => '',
			'html_sitemap_limit'         => 500,

			// Google News Sitemap
			'enable_news_sitemap'        => 1,
			'news_sitemap_name'          => '',
			'news_sitemap_post_types'    => array( 'ali_news', 'post' ),
			'news_sitemap_hours'         => 48,

			// Video Sitemap
			'enable_video_sitemap'       => 1,
			'video_sitemap_ali_sale'     => 1,
			'video_sitemap_content'      => 1,
			'video_sitemap_post_types'   => array( 'post', 'ali_sale' ),

			// Catalog Sitemap (Ali-Sale categories)
			'enable_catalog_sitemap'     => 1,

			// Redirections & 404 Monitor
			'enable_redirects'           => 1,
			'redirect_fallback_404'      => 0,
			'redirect_fallback_url'      => '',
			'keep_redirect_stats'        => 1,
			'redirect_ignore_query_params' => "srsltid\nutm_source\nutm_medium\nutm_campaign\nutm_term\nutm_content\nfbclid\ngclid",
			'enable_404_monitor'         => 1,
			'log_404_images'             => 1,
			'hide_bots_from_404'         => 1,
			'autoban_scanners_instant'   => 1,
			'ignore_404_patterns'        => '',

			// Auto-Ban & Bot Protection
			'autoban_enabled'            => 0,
			'autoban_404_threshold'      => 15,
			'autoban_scanner_paths'      => 1,
			'autoban_duration'           => '24h', // '24h', '7d', 'forever'
			'autoban_whitelist_ips'      => '',
			'autoban_trusted_proxies'    => '',
			'autoban_feed_url'           => '',
			'autoban_check_endpoint'     => '',

			// Instant Indexing (Google & IndexNow API)
			'enable_instant_indexing'    => 1,
			'google_json_key'            => '',
			'google_index_post_types'    => array( 'post', 'page', 'ali_sale', 'dwqa-question' ),
			'indexnow_api_key'           => '',
			'indexnow_post_types'        => array( 'post', 'page', 'ali_sale', 'dwqa-question' ),

			// Image SEO (Auto Alt & Title)
			'enable_auto_image_alt'      => 1,
			'auto_image_alt_template'    => '%title%',
			'enable_auto_image_title'    => 0,
			'auto_image_title_template'  => '%title%',

			// AI Assistant (DeepSeek & Mistral)
			'ai_provider'                => 'deepseek', // 'deepseek' or 'mistral'
			'deepseek_api_key'           => '',
			'deepseek_model'             => 'deepseek-chat',
			'mistral_api_key'            => '',
			'mistral_model'              => 'mistral-small-latest',

			// Rank Math Compatibility Mode
			'rank_math_compat_read'      => 1, // Fallback to rank_math_* meta if _seo_* is empty
			'rank_math_compat_write'     => 1, // Also update rank_math_* meta when saving _seo_*

			// Frontend Tracking Counters (GA4 & Yandex Metrika with Lazy Load)
			'tracking_ga4_id'            => '',
			'tracking_metrika_id'        => '',
			'tracking_lazy_load'         => 1, // 1 = load on scroll/interaction, 0 = instant
			'tracking_lazy_delay'        => 3500, // fallback delay in ms (0 = interaction only)
			'tracking_exclude_admins'    => 1,
			'metrika_webvisor'           => 1,
			'metrika_clickmap'           => 1,
			'metrika_track_links'        => 1,

			// E-E-A-T Verification Badge
			'enable_eeat_badge'          => 1,
			'eeat_reviewer_name'         => '', // Empty = auto "Редакция {site_name}"
			'eeat_accent_color'          => '#ff6a00',
			'eeat_post_types'            => array( 'post', 'page' ),

			// External Analytics API & Bar (GSC, GA4, Yandex Webmaster, Metrika, Bukvarix)
			'enable_analytics_bar'       => 1,
			'analytics_api_key'          => '',
			'gsc_site_url'               => '',
			'gsc_json_path'              => '',
			'ga4_property_id'            => '',
			'ga4_json_path'              => '',
			'ya_client_id'               => '',
			'ya_client_secret'           => '',
			'ya_host'                    => '',
			'metrika_api_token'          => '',
			'bukvarix_api_key'           => '',
		);
	}
}
