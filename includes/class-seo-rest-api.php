<?php
/**
 * REST API Endpoints for SEO Core Best (MCP & External Integrations)
 *
 * Supports both 'seo-core/v1' and legacy 'ali-seo/v1' namespaces.
 *
 * @package SeoCoreBest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seo_Core_REST_API {

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		$namespaces = array( 'seo-core/v1', 'ali-seo/v1' );

		foreach ( $namespaces as $ns ) {
			register_rest_route( $ns, '/stats', array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_seo_stats' ),
				'permission_callback' => array( $this, 'check_auth' ),
			) );

			register_rest_route( $ns, '/keywords', array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_bukvarix_keywords' ),
				'permission_callback' => array( $this, 'check_auth' ),
			) );
		}
	}

	public function check_auth( WP_REST_Request $request ) {
		if ( current_user_can( 'edit_posts' ) ) {
			return true;
		}
		$provided = $request->get_header( 'x-api-key' );
		$stored   = Seo_Core_Options::get( 'analytics_api_key', '' ) ?: get_option( 'ali_seo_secret_key', '' );
		return ( ! empty( $provided ) && ! empty( $stored ) && hash_equals( $stored, $provided ) );
	}

	public function get_bukvarix_keywords( WP_REST_Request $request ) {
		$q = sanitize_text_field( $request->get_param( 'q' ) );
		if ( empty( $q ) ) {
			return new WP_Error( 'no_query', 'Параметр q обязателен', array( 'status' => 400 ) );
		}
		if ( ! class_exists( 'Seo_Core_Bukvarix' ) ) {
			return new WP_Error( 'no_module', 'Модуль Букварикс не загружен', array( 'status' => 500 ) );
		}
		$bux = new Seo_Core_Bukvarix();
		$res = $bux->get_keywords( $q, intval( $request->get_param( 'limit' ) ?: 30 ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return rest_ensure_response( array( 'query' => $q, 'keywords' => $res ) );
	}

	public function get_seo_stats( WP_REST_Request $request ) {
		$post_id   = (int) $request->get_param( 'post_id' );
		$url_param = $request->get_param( 'url' ) ?: '';
		$limit     = max( 1, min( 500, intval( $request->get_param( 'limit' ) ?: 50 ) ) );

		if ( empty( $post_id ) && ! empty( $url_param ) ) {
			$post_id = url_to_postid( $url_param );
		}

		$page_url = $post_id ? get_permalink( $post_id ) : $url_param;

		$gsc_queries = array();
		$gsc_totals  = array( 'clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0 );

		if ( class_exists( 'Seo_Core_GSC' ) ) {
			$gsc   = new Seo_Core_GSC();
			$token = $gsc->get_access_token();
			if ( ! is_wp_error( $token ) ) {
				$site_url = $gsc->resolve_site_url( $token );
				$gsc_resp = $gsc->get_search_analytics( $token, $site_url, $post_id, $page_url );
				if ( ! is_wp_error( $gsc_resp ) && ! empty( $gsc_resp['rows'] ) ) {
					$rows = $gsc_resp['rows'];
					$tctr = 0;
					$tpos = 0;
					foreach ( $rows as $row ) {
						$gsc_totals['clicks']      += $row['clicks'] ?? 0;
						$gsc_totals['impressions'] += $row['impressions'] ?? 0;
						$tctr                      += $row['ctr'] ?? 0;
						$tpos                      += $row['position'] ?? 0;
						if ( count( $gsc_queries ) < $limit && isset( $row['keys'][0] ) ) {
							$gsc_queries[] = array(
								'query'       => $row['keys'][0],
								'clicks'      => $row['clicks'] ?? 0,
								'impressions' => $row['impressions'] ?? 0,
								'ctr'         => round( ( $row['ctr'] ?? 0 ) * 100, 2 ),
								'position'    => round( $row['position'] ?? 0, 1 ),
							);
						}
					}
					$cnt = count( $rows );
					if ( $cnt > 0 ) {
						$gsc_totals['ctr']      = round( ( $tctr / $cnt ) * 100, 2 );
						$gsc_totals['position'] = round( $tpos / $cnt, 1 );
					}
				}
			}
		}

		return rest_ensure_response( array(
			'url'         => $page_url,
			'post_id'     => $post_id,
			'google'      => $gsc_totals,
			'top_queries' => array( 'google' => $gsc_queries ),
			'period'      => 'last_30_days',
		) );
	}
}
