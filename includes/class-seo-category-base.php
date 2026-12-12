<?php
/**
 * Strip or customize /category/ and /tag/ bases in URLs & 301 Redirect old URLs
 *
 * @package SeoCoreBest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seo_Core_Category_Base {

	/**
	 * @var bool
	 */
	private $strip_category_base = false;

	/**
	 * @var string
	 */
	private $custom_category_base = '';

	/**
	 * @var bool
	 */
	private $strip_tag_base = false;

	/**
	 * @var string
	 */
	private $custom_tag_base = '';

	public function __construct() {
		$this->strip_category_base  = (bool) Seo_Core_Options::get( 'strip_category_base', 0 );
		$this->custom_category_base = trim( (string) Seo_Core_Options::get( 'custom_category_base', '' ), '/' );
		$this->strip_tag_base       = (bool) Seo_Core_Options::get( 'strip_tag_base', 0 );
		$this->custom_tag_base      = trim( (string) Seo_Core_Options::get( 'custom_tag_base', '' ), '/' );

		add_action( 'init', array( $this, 'maybe_flush_rewrites' ), 99 );

		$has_category_custom = ! $this->strip_category_base && '' !== $this->custom_category_base;
		$has_tag_custom      = ! $this->strip_tag_base && '' !== $this->custom_tag_base;

		if ( ! $this->strip_category_base && ! $this->strip_tag_base && ! $has_category_custom && ! $has_tag_custom ) {
			return;
		}

		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_filter( 'request', array( $this, 'handle_request' ), 1 );

		if ( $has_category_custom ) {
			add_filter( 'pre_option_category_base', array( $this, 'filter_custom_category_base' ) );
		}

		if ( $this->strip_category_base ) {
			add_filter( 'category_rewrite_rules', array( $this, 'category_rewrite_rules' ) );
			add_filter( 'category_link', array( $this, 'strip_category_base' ), 999 );
			add_filter( 'term_link', array( $this, 'no_category_base' ), 999, 3 );

			add_action( 'created_category', array( $this, 'schedule_flush_rewrites' ) );
			add_action( 'delete_category', array( $this, 'schedule_flush_rewrites' ) );
			add_action( 'edited_category', array( $this, 'schedule_flush_rewrites' ) );
		}

		if ( $has_tag_custom ) {
			add_filter( 'pre_option_tag_base', array( $this, 'filter_custom_tag_base' ) );
		}

		if ( $this->strip_tag_base ) {
			add_filter( 'tag_rewrite_rules', array( $this, 'tag_rewrite_rules' ) );
			add_filter( 'tag_link', array( $this, 'strip_tag_base' ), 999 );
			add_filter( 'term_link', array( $this, 'no_tag_base' ), 999, 3 );

			add_action( 'created_post_tag', array( $this, 'schedule_flush_rewrites' ) );
			add_action( 'delete_post_tag', array( $this, 'schedule_flush_rewrites' ) );
			add_action( 'edited_post_tag', array( $this, 'schedule_flush_rewrites' ) );
		}
	}

	/**
	 * Flush rewrite rules when flagged after settings save
	 */
	public function maybe_flush_rewrites() {
		if ( get_option( 'seo_core_flush_rewrite_rules' ) ) {
			delete_option( 'seo_core_flush_rewrite_rules' );
			flush_rewrite_rules();
		}
	}

	/**
	 * Schedule flush of rewrite rules
	 */
	public function schedule_flush_rewrites() {
		flush_rewrite_rules();
	}

	/**
	 * Return custom category base option
	 *
	 * @return string
	 */
	public function filter_custom_category_base() {
		return $this->custom_category_base;
	}

	/**
	 * Return custom tag base option
	 *
	 * @return string
	 */
	public function filter_custom_tag_base() {
		return $this->custom_tag_base;
	}

	/**
	 * Add custom redirect query vars
	 *
	 * @param array $query_vars
	 * @return array
	 */
	public function query_vars( $query_vars ) {
		if ( $this->strip_category_base ) {
			$query_vars[] = 'seo_core_category_redirect';
		}
		if ( $this->strip_tag_base ) {
			$query_vars[] = 'seo_core_tag_redirect';
		}
		return $query_vars;
	}

	/**
	 * Handle request:
	 * 1. 301 Redirect old /category/ or /tag/ URLs to new URLs
	 * 2. Fallback category/tag matching if rewrite rules haven't flushed yet
	 *
	 * @param array $query_vars
	 * @return array
	 */
	public function handle_request( $query_vars ) {
		// 1. 301 Redirect old /category/ URL to new clean URL
		if ( $this->strip_category_base && isset( $query_vars['seo_core_category_redirect'] ) ) {
			$cat_slug = sanitize_text_field( $query_vars['seo_core_category_redirect'] );
			$cat_link = trailingslashit( home_url() ) . user_trailingslashit( $cat_slug, 'category' );
			wp_safe_redirect( $cat_link, 301 );
			exit;
		}

		// 2. 301 Redirect old /tag/ URL to new clean URL
		if ( $this->strip_tag_base && isset( $query_vars['seo_core_tag_redirect'] ) ) {
			$tag_slug = sanitize_text_field( $query_vars['seo_core_tag_redirect'] );
			$tag_link = trailingslashit( home_url() ) . user_trailingslashit( $tag_slug, 'post_tag' );
			wp_safe_redirect( $tag_link, 301 );
			exit;
		}

		// 3. Catch direct /category/ and /tag/ URLs before WP processes them
		if ( ! is_admin() && ! empty( $_SERVER['REQUEST_URI'] ) ) {
			$site_path = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
			$req_path  = (string) wp_parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );

			if ( $this->strip_category_base ) {
				$wp_cat_base = trim( (string) get_option( 'category_base' ), '/' );
				$prefixes    = array_unique( array_filter( array( $wp_cat_base, $this->custom_category_base, 'category' ) ) );
				$this->maybe_redirect_prefix( $req_path, $site_path, $prefixes, '' );
			} elseif ( '' !== $this->custom_category_base && 'category' !== $this->custom_category_base ) {
				$this->maybe_redirect_prefix( $req_path, $site_path, array( 'category' ), $this->custom_category_base );
			}

			if ( $this->strip_tag_base ) {
				$wp_tag_base = trim( (string) get_option( 'tag_base' ), '/' );
				$prefixes    = array_unique( array_filter( array( $wp_tag_base, $this->custom_tag_base, 'tag' ) ) );
				$this->maybe_redirect_prefix( $req_path, $site_path, $prefixes, '' );
			} elseif ( '' !== $this->custom_tag_base && 'tag' !== $this->custom_tag_base ) {
				$this->maybe_redirect_prefix( $req_path, $site_path, array( 'tag' ), $this->custom_tag_base );
			}
		}

		// 4. Fallback category/tag match if rewrite rules haven't been flushed yet
		if ( empty( $query_vars['category_name'] ) && empty( $query_vars['tag'] ) && ! empty( $query_vars['name'] ) ) {
			$slug = $query_vars['name'];

			if ( ! $this->post_or_page_exists( $slug ) ) {
				if ( $this->strip_category_base ) {
					$cat = get_category_by_slug( $slug );
					if ( $cat && ! is_wp_error( $cat ) ) {
						unset( $query_vars['name'] );
						$query_vars['category_name'] = $slug;
						return $query_vars;
					}
				}

				if ( $this->strip_tag_base ) {
					$tag = get_term_by( 'slug', $slug, 'post_tag' );
					if ( $tag && ! is_wp_error( $tag ) ) {
						unset( $query_vars['name'] );
						$query_vars['tag'] = $slug;
					}
				}
			}
		}

		return $query_vars;
	}

	/**
	 * Build clean category rewrite rules without category base
	 *
	 * @return array
	 */
	public function category_rewrite_rules() {
		global $wp_rewrite;

		$category_rewrite = $this->get_category_rules();

		// Add 301 redirect rule for old category URLs
		$old_base = str_replace( '%category%', '(.+)', $wp_rewrite->get_category_permastruct() );
		$old_base = trim( $old_base, '/' );
		if ( ! empty( $old_base ) ) {
			$category_rewrite[ $old_base . '$' ] = 'index.php?seo_core_category_redirect=$matches[1]';
		}

		return $category_rewrite;
	}

	/**
	 * Build clean tag rewrite rules without tag base
	 *
	 * @return array
	 */
	public function tag_rewrite_rules() {
		global $wp_rewrite;

		$tag_rewrite     = array();
		$tags            = get_tags( array( 'hide_empty' => false ) );
		$blog_prefix     = $this->get_blog_prefix();
		$pagination_base = isset( $wp_rewrite->pagination_base ) ? $wp_rewrite->pagination_base : 'page';

		if ( ! empty( $tags ) ) {
			foreach ( $tags as $tag ) {
				$tag_rewrite = $this->add_term_rewrites( $tag_rewrite, $tag->slug, 'tag', $blog_prefix, $pagination_base );
			}
		}

		// Add 301 redirect rule for old tag URLs
		$old_base = str_replace( '%post_tag%', '(.+)', $wp_rewrite->get_tag_permastruct() );
		$old_base = trim( $old_base, '/' );
		if ( ! empty( $old_base ) ) {
			$tag_rewrite[ $old_base . '$' ] = 'index.php?seo_core_tag_redirect=$matches[1]';
		}

		return $tag_rewrite;
	}

	/**
	 * Remove category base from category links
	 *
	 * @param string $link
	 * @param object $term
	 * @param string $taxonomy
	 * @return string
	 */
	public function no_category_base( $link, $term = null, $taxonomy = '' ) {
		if ( ! empty( $taxonomy ) && 'category' !== $taxonomy ) {
			return $link;
		}

		return $this->strip_category_base( $link );
	}

	/**
	 * Remove tag base from tag links
	 *
	 * @param string $link
	 * @param object $term
	 * @param string $taxonomy
	 * @return string
	 */
	public function no_tag_base( $link, $term = null, $taxonomy = '' ) {
		if ( ! empty( $taxonomy ) && 'post_tag' !== $taxonomy ) {
			return $link;
		}

		return $this->strip_tag_base( $link );
	}

	/**
	 * Strip category base string from URL
	 *
	 * @param string $link
	 * @return string
	 */
	public function strip_category_base( $link ) {
		global $wp_rewrite;
		$permastruct = isset( $wp_rewrite ) ? $wp_rewrite->get_category_permastruct() : '';
		return $this->strip_taxonomy_base( $link, 'category_base', $permastruct, '%category%', 'category' );
	}

	/**
	 * Strip tag base string from URL
	 *
	 * @param string $link
	 * @return string
	 */
	public function strip_tag_base( $link ) {
		global $wp_rewrite;
		$permastruct = isset( $wp_rewrite ) ? $wp_rewrite->get_tag_permastruct() : '';
		return $this->strip_taxonomy_base( $link, 'tag_base', $permastruct, '%post_tag%', 'tag' );
	}

	/**
	 * Strip taxonomy base string from URL
	 *
	 * @param string $link
	 * @param string $option_name
	 * @param string $permastruct
	 * @param string $tag_placeholder
	 * @param string $default_base
	 * @return string
	 */
	private function strip_taxonomy_base( $link, $option_name, $permastruct, $tag_placeholder, $default_base ) {
		$base = get_option( $option_name );
		if ( empty( $base ) && ! empty( $permastruct ) ) {
			$base = trim( str_replace( $tag_placeholder, '', $permastruct ), '/' );
		}

		if ( empty( $base ) ) {
			$base = $default_base;
		}

		$base    = trim( $base, '/' );
		$pattern = '#/' . preg_quote( $base, '#' ) . '/#';
		return preg_replace( $pattern, '/', $link, 1 );
	}

	/**
	 * Redirect requests matching old taxonomy base prefixes
	 *
	 * @param string $req_path
	 * @param string $site_path
	 * @param array  $prefixes
	 * @param string $target_prefix
	 */
	private function maybe_redirect_prefix( $req_path, $site_path, $prefixes, $target_prefix ) {
		foreach ( $prefixes as $prefix ) {
			$base_prefix = $site_path . '/' . $prefix . '/';
			if ( 0 === strpos( $req_path, $base_prefix ) ) {
				$clean_subpath = ltrim( substr( $req_path, strlen( $base_prefix ) ), '/' );
				if ( '' === $clean_subpath ) {
					return;
				}
				$target_path = '' !== $target_prefix ? '/' . trim( $target_prefix, '/' ) . '/' . $clean_subpath : '/' . $clean_subpath;
				$new_url     = home_url( $target_path );
				if ( ! empty( $_SERVER['QUERY_STRING'] ) ) {
					$new_url .= '?' . $_SERVER['QUERY_STRING'];
				}
				wp_safe_redirect( $new_url, 301 );
				exit;
			}
		}
	}

	/**
	 * Check whether a published post or page exists with the given slug
	 *
	 * @param string $slug
	 * @return bool
	 */
	private function post_or_page_exists( $slug ) {
		global $wpdb;
		$post_exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type IN ('post', 'page') AND post_status = 'publish' LIMIT 1",
				$slug
			)
		);
		return ! empty( $post_exists );
	}

	/**
	 * Get category rewrite rules for all categories including children
	 *
	 * @return array
	 */
	private function get_category_rules() {
		global $wp_rewrite;

		$category_rewrite = array();
		$categories       = get_categories( array( 'hide_empty' => false ) );
		$blog_prefix      = $this->get_blog_prefix();
		$pagination_base  = isset( $wp_rewrite->pagination_base ) ? $wp_rewrite->pagination_base : 'page';

		if ( empty( $categories ) ) {
			return $category_rewrite;
		}

		foreach ( $categories as $category ) {
			$category_nicename = $this->get_category_parents( $category ) . $category->slug;
			$category_rewrite  = $this->add_term_rewrites( $category_rewrite, $category_nicename, 'category_name', $blog_prefix, $pagination_base );
		}

		return $category_rewrite;
	}

	/**
	 * Add rewrite rules for a single term (category or tag)
	 *
	 * @param array  $rules
	 * @param string $term_nicename
	 * @param string $query_var
	 * @param string $blog_prefix
	 * @param string $pagination_base
	 * @return array
	 */
	private function add_term_rewrites( $rules, $term_nicename, $query_var, $blog_prefix, $pagination_base ) {
		$rules[ $blog_prefix . '(' . $term_nicename . ')/(?:feed/)?(feed|rdf|rss|rss2|atom)/?$' ]    = 'index.php?' . $query_var . '=$matches[1]&feed=$matches[2]';
		$rules[ $blog_prefix . '(' . $term_nicename . ')/' . $pagination_base . '/?([0-9]{1,})/?$' ] = 'index.php?' . $query_var . '=$matches[1]&paged=$matches[2]';
		$rules[ $blog_prefix . '(' . $term_nicename . ')/?$' ]                                       = 'index.php?' . $query_var . '=$matches[1]';

		return $rules;
	}

	/**
	 * Retrieve category parents path
	 *
	 * @param WP_Term $category
	 * @return string
	 */
	private function get_category_parents( $category ) {
		if ( $category->parent === $category->cat_ID || absint( $category->parent ) < 1 ) {
			return '';
		}

		$parents = get_category_parents( $category->parent, false, '/', true );
		return is_wp_error( $parents ) ? '' : $parents;
	}

	/**
	 * Multisite blog prefix support
	 *
	 * @return string
	 */
	private function get_blog_prefix() {
		$permalink_structure = get_option( 'permalink_structure' );
		if ( is_multisite() && ! is_subdomain_install() && is_main_site() && 0 === strpos( $permalink_structure, '/blog/' ) ) {
			return 'blog/';
		}

		return '';
	}
}
