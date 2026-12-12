<?php
/**
 * HTML Sitemap Shortcode Generator ([rank_math_html_sitemap] & [seo_html_sitemap])
 *
 * @package SeoCoreBest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seo_Core_HTML_Sitemap {

	/**
	 * Track whether inline CSS/JS assets were already printed on the current page
	 *
	 * @var bool
	 */
	private static $assets_printed = false;

	public function __construct() {
		add_shortcode( 'rank_math_html_sitemap', array( $this, 'render_shortcode' ) );
		add_shortcode( 'seo_html_sitemap', array( $this, 'render_shortcode' ) );

		// Invalidate HTML sitemap cache on content/settings changes
		add_action( 'save_post', array( $this, 'clear_cache' ) );
		add_action( 'deleted_post', array( $this, 'clear_cache' ) );
		add_action( 'edited_term', array( $this, 'clear_cache' ) );
		add_action( 'created_term', array( $this, 'clear_cache' ) );
		add_action( 'delete_term', array( $this, 'clear_cache' ) );
		add_action( 'update_option_' . Seo_Core_Options::OPTION_NAME, array( $this, 'clear_cache' ) );
	}

	/**
	 * Bump cache version to invalidate all cached HTML sitemap variants
	 */
	public function clear_cache() {
		update_option( 'seo_core_html_sitemap_ver', time(), false );
	}

	/**
	 * Render HTML sitemap shortcode
	 *
	 * @param array $atts Shortcode attributes
	 * @return string
	 */
	public function render_shortcode( $atts = array() ) {
		if ( ! Seo_Core_Options::get( 'enable_html_sitemap', 1 ) ) {
			return '';
		}

		$atts = shortcode_atts(
			array(
				'post_types' => '',
				'taxonomies' => '',
				'show_dates' => '',
				'sort'       => '',
				'limit'      => '',
			),
			$atts,
			'rank_math_html_sitemap'
		);

		$post_types = ! empty( $atts['post_types'] )
			? array_filter( array_map( 'trim', explode( ',', $atts['post_types'] ) ) )
			: (array) Seo_Core_Options::get( 'html_sitemap_post_types', array( 'post', 'page' ) );

		$taxonomies = ! empty( $atts['taxonomies'] )
			? array_filter( array_map( 'trim', explode( ',', $atts['taxonomies'] ) ) )
			: (array) Seo_Core_Options::get( 'html_sitemap_taxonomies', array( 'category' ) );

		if ( '' !== $atts['show_dates'] ) {
			$show_dates = in_array( strtolower( (string) $atts['show_dates'] ), array( '1', 'true', 'yes' ), true );
		} else {
			$show_dates = (bool) Seo_Core_Options::get( 'html_sitemap_show_dates', 1 );
		}

		$sort = ! empty( $atts['sort'] )
			? sanitize_key( $atts['sort'] )
			: (string) Seo_Core_Options::get( 'html_sitemap_sort', 'published' );

		$limit = '' !== $atts['limit']
			? max( 0, intval( $atts['limit'] ) )
			: max( 0, intval( Seo_Core_Options::get( 'html_sitemap_limit', 500 ) ) );

		$exclude_posts = $this->parse_id_list( Seo_Core_Options::get( 'html_sitemap_exclude_posts', '' ) );
		$exclude_terms = $this->parse_id_list( Seo_Core_Options::get( 'html_sitemap_exclude_terms', '' ) );

		$cache_ver = get_option( 'seo_core_html_sitemap_ver', '1' );
		$cache_key = 'seo_html_sm_' . md5(
			wp_json_encode(
				array(
					$cache_ver,
					$post_types,
					$taxonomies,
					$show_dates,
					$sort,
					$limit,
					$exclude_posts,
					$exclude_terms,
				)
			)
		);

		$cached_html = get_transient( $cache_key );
		if ( false !== $cached_html ) {
			return $this->get_assets_once() . $cached_html;
		}

		$sections = array();

		// 1. Taxonomies sections
		foreach ( $taxonomies as $tax_name ) {
			$tax_obj = get_taxonomy( $tax_name );
			if ( ! $tax_obj || ! $tax_obj->public ) {
				continue;
			}

			$terms = get_terms(
				array(
					'taxonomy'   => $tax_name,
					'hide_empty' => true,
					'exclude'    => $exclude_terms,
					'orderby'    => 'name',
					'order'      => 'ASC',
				)
			);

			if ( empty( $terms ) || is_wp_error( $terms ) ) {
				continue;
			}

			// Filter out noindex terms
			$terms = array_values(
				array_filter(
					$terms,
					function( $term ) {
						return ! $this->is_term_noindex( $term->term_id );
					}
				)
			);

			if ( empty( $terms ) ) {
				continue;
			}

			$sections[] = array(
				'id'           => 'tax-' . sanitize_html_class( $tax_name ),
				'title'        => $tax_obj->labels->name,
				'count'        => count( $terms ),
				'type'         => 'taxonomy',
				'hierarchical' => (bool) $tax_obj->hierarchical,
				'items'        => $terms,
			);
		}

		// 2. Post types sections
		$order_args = $this->get_sort_args( $sort );
		foreach ( $post_types as $pt_name ) {
			$pt_obj = get_post_type_object( $pt_name );
			if ( ! $pt_obj || ! $pt_obj->public || 'attachment' === $pt_name ) {
				continue;
			}

			$query_args = array(
				'post_type'              => $pt_name,
				'post_status'            => 'publish',
				'posts_per_page'         => $limit > 0 ? $limit : -1,
				'post__not_in'           => $exclude_posts,
				'orderby'                => $order_args['orderby'],
				'order'                  => $order_args['order'],
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			);

			$posts = get_posts( $query_args );
			if ( empty( $posts ) ) {
				continue;
			}

			// Filter out noindex posts
			$posts = array_values(
				array_filter(
					$posts,
					function( $post_item ) {
						return ! $this->is_post_noindex( $post_item->ID );
					}
				)
			);

			if ( empty( $posts ) ) {
				continue;
			}

			$sections[] = array(
				'id'           => 'pt-' . sanitize_html_class( $pt_name ),
				'title'        => $pt_obj->labels->name,
				'count'        => count( $posts ),
				'type'         => 'post_type',
				'hierarchical' => (bool) $pt_obj->hierarchical,
				'items'        => $posts,
			);
		}

		if ( empty( $sections ) ) {
			return '';
		}

		$html = $this->build_html( $sections, $show_dates );
		set_transient( $cache_key, $html, 6 * HOUR_IN_SECONDS );

		return $this->get_assets_once() . $html;
	}

	/**
	 * Build complete HTML markup for all sitemap sections
	 *
	 * @param array $sections
	 * @param bool  $show_dates
	 * @return string
	 */
	private function build_html( $sections, $show_dates ) {
		ob_start();
		?>
		<div class="seo-html-sitemap" data-seo-sitemap="1">
			<div class="seo-html-sitemap-toolbar">
				<div class="seo-html-sitemap-search-wrap">
					<span class="seo-html-sitemap-search-icon" aria-hidden="true">🔍</span>
					<input type="search" class="seo-html-sitemap-search" placeholder="<?php esc_attr_e( 'Быстрый поиск по карте сайта…', 'seo-core-best' ); ?>" aria-label="<?php esc_attr_e( 'Поиск по карте сайта', 'seo-core-best' ); ?>" />
					<span class="seo-html-sitemap-search-count"></span>
				</div>
				<?php if ( count( $sections ) > 1 ) : ?>
					<nav class="seo-html-sitemap-nav" aria-label="<?php esc_attr_e( 'Разделы карты сайта', 'seo-core-best' ); ?>">
						<?php foreach ( $sections as $section ) : ?>
							<a class="seo-html-sitemap-pill" href="#seo-sm-<?php echo esc_attr( $section['id'] ); ?>">
								<span><?php echo esc_html( $section['title'] ); ?></span>
								<span class="seo-html-sitemap-badge"><?php echo intval( $section['count'] ); ?></span>
							</a>
						<?php endforeach; ?>
					</nav>
				<?php endif; ?>
			</div>

			<div class="seo-html-sitemap-sections">
				<?php foreach ( $sections as $section ) : ?>
					<section class="seo-html-sitemap-card" id="seo-sm-<?php echo esc_attr( $section['id'] ); ?>">
						<header class="seo-html-sitemap-card-header">
							<h2 class="seo-html-sitemap-heading"><?php echo esc_html( $section['title'] ); ?></h2>
							<span class="seo-html-sitemap-count"><?php echo intval( $section['count'] ); ?></span>
						</header>

						<div class="seo-html-sitemap-card-body">
							<?php
							if ( 'taxonomy' === $section['type'] ) {
								if ( $section['hierarchical'] ) {
									echo $this->render_term_tree( $section['items'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								} else {
									echo $this->render_term_cloud( $section['items'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								}
							} else {
								if ( $section['hierarchical'] ) {
									echo $this->render_post_tree( $section['items'], $show_dates ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								} else {
									echo $this->render_post_list( $section['items'], $show_dates ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								}
							}
							?>
						</div>
					</section>
				<?php endforeach; ?>
			</div>

			<p class="seo-html-sitemap-empty" style="display:none;"><?php esc_html_e( 'По вашему запросу ничего не найдено.', 'seo-core-best' ); ?></p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render hierarchical taxonomy tree (e.g. categories)
	 *
	 * @param array $terms
	 * @param int   $parent_id
	 * @return string
	 */
	private function render_term_tree( $terms, $parent_id = 0 ) {
		$children = array();
		$all_ids  = wp_list_pluck( $terms, 'term_id' );

		foreach ( $terms as $term ) {
			$effective_parent = ( $term->parent > 0 && in_array( $term->parent, $all_ids, true ) ) ? (int) $term->parent : 0;
			if ( $effective_parent === (int) $parent_id ) {
				$children[] = $term;
			}
		}

		if ( empty( $children ) ) {
			return '';
		}

		$class = 0 === $parent_id ? 'seo-html-sitemap-tree' : 'seo-html-sitemap-subtree';
		$html  = '<ul class="' . esc_attr( $class ) . '">';

		foreach ( $children as $term ) {
			$link = get_term_link( $term );
			if ( is_wp_error( $link ) ) {
				continue;
			}

			$html .= '<li class="seo-html-sitemap-item">';
			$html .= '<div class="seo-html-sitemap-row">';
			$html .= '<a class="seo-html-sitemap-link" href="' . esc_url( $link ) . '">' . esc_html( $term->name ) . '</a>';
			$html .= '<span class="seo-html-sitemap-meta">(' . intval( $term->count ) . ')</span>';
			$html .= '</div>';
			$html .= $this->render_term_tree( $terms, (int) $term->term_id );
			$html .= '</li>';
		}

		$html .= '</ul>';
		return $html;
	}

	/**
	 * Render flat taxonomy items as compact tag pills
	 *
	 * @param array $terms
	 * @return string
	 */
	private function render_term_cloud( $terms ) {
		$html = '<ul class="seo-html-sitemap-tags">';
		foreach ( $terms as $term ) {
			$link = get_term_link( $term );
			if ( is_wp_error( $link ) ) {
				continue;
			}
			$html .= '<li class="seo-html-sitemap-item">';
			$html .= '<a class="seo-html-sitemap-tag-pill seo-html-sitemap-link" href="' . esc_url( $link ) . '">';
			$html .= esc_html( $term->name );
			$html .= ' <span class="seo-html-sitemap-tag-num">' . intval( $term->count ) . '</span>';
			$html .= '</a>';
			$html .= '</li>';
		}
		$html .= '</ul>';
		return $html;
	}

	/**
	 * Render hierarchical post tree (e.g. pages)
	 *
	 * @param array $posts
	 * @param bool  $show_dates
	 * @param int   $parent_id
	 * @return string
	 */
	private function render_post_tree( $posts, $show_dates, $parent_id = 0 ) {
		$children = array();
		$all_ids  = wp_list_pluck( $posts, 'ID' );

		foreach ( $posts as $post_item ) {
			$effective_parent = ( $post_item->post_parent > 0 && in_array( $post_item->post_parent, $all_ids, true ) ) ? (int) $post_item->post_parent : 0;
			if ( $effective_parent === (int) $parent_id ) {
				$children[] = $post_item;
			}
		}

		if ( empty( $children ) ) {
			return '';
		}

		$class = 0 === $parent_id ? 'seo-html-sitemap-tree' : 'seo-html-sitemap-subtree';
		$html  = '<ul class="' . esc_attr( $class ) . '">';

		foreach ( $children as $post_item ) {
			$html .= '<li class="seo-html-sitemap-item">';
			$html .= $this->render_post_row( $post_item, $show_dates );
			$html .= $this->render_post_tree( $posts, $show_dates, (int) $post_item->ID );
			$html .= '</li>';
		}

		$html .= '</ul>';
		return $html;
	}

	/**
	 * Render flat post list
	 *
	 * @param array $posts
	 * @param bool  $show_dates
	 * @return string
	 */
	private function render_post_list( $posts, $show_dates ) {
		$html = '<ul class="seo-html-sitemap-list">';
		foreach ( $posts as $post_item ) {
			$html .= '<li class="seo-html-sitemap-item">';
			$html .= $this->render_post_row( $post_item, $show_dates );
			$html .= '</li>';
		}
		$html .= '</ul>';
		return $html;
	}

	/**
	 * Render a single post link row
	 *
	 * @param WP_Post $post_item
	 * @param bool    $show_dates
	 * @return string
	 */
	private function render_post_row( $post_item, $show_dates ) {
		$title = get_the_title( $post_item );
		if ( '' === trim( $title ) ) {
			$title = sprintf( __( 'Запись #%d', 'seo-core-best' ), $post_item->ID );
		}

		$html  = '<div class="seo-html-sitemap-row">';
		$html .= '<a class="seo-html-sitemap-link" href="' . esc_url( get_permalink( $post_item ) ) . '">' . esc_html( $title ) . '</a>';
		if ( $show_dates ) {
			$html .= '<time class="seo-html-sitemap-date" datetime="' . esc_attr( get_the_date( 'c', $post_item ) ) . '">' . esc_html( get_the_date( '', $post_item ) ) . '</time>';
		}
		$html .= '</div>';

		return $html;
	}

	/**
	 * Parse comma-separated IDs into integer array
	 *
	 * @param string $raw
	 * @return array
	 */
	private function parse_id_list( $raw ) {
		if ( empty( $raw ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'absint', explode( ',', (string) $raw ) ) ) );
	}

	/**
	 * Map sort option to WP_Query orderby/order
	 *
	 * @param string $sort
	 * @return array
	 */
	private function get_sort_args( $sort ) {
		$map = array(
			'modified'     => array( 'orderby' => 'modified', 'order' => 'DESC' ),
			'alphabetical' => array( 'orderby' => 'title', 'order' => 'ASC' ),
			'post_id'      => array( 'orderby' => 'ID', 'order' => 'DESC' ),
			'published'    => array( 'orderby' => 'date', 'order' => 'DESC' ),
		);
		return isset( $map[ $sort ] ) ? $map[ $sort ] : $map['published'];
	}

	/**
	 * Check if a post is marked noindex
	 *
	 * @param int $post_id
	 * @return bool
	 */
	private function is_post_noindex( $post_id ) {
		$robots = get_post_meta( $post_id, '_seo_robots', true );
		if ( empty( $robots ) && Seo_Core_Options::get( 'rank_math_compat_read', 1 ) ) {
			$robots = get_post_meta( $post_id, 'rank_math_robots', true );
		}
		return $this->robots_contains_noindex( $robots );
	}

	/**
	 * Check if a term is marked noindex
	 *
	 * @param int $term_id
	 * @return bool
	 */
	private function is_term_noindex( $term_id ) {
		$robots = get_term_meta( $term_id, '_seo_robots', true );
		if ( empty( $robots ) && Seo_Core_Options::get( 'rank_math_compat_read', 1 ) ) {
			$robots = get_term_meta( $term_id, 'rank_math_robots', true );
		}
		return $this->robots_contains_noindex( $robots );
	}

	/**
	 * Check whether robots meta value contains 'noindex'
	 *
	 * @param mixed $robots
	 * @return bool
	 */
	private function robots_contains_noindex( $robots ) {
		if ( empty( $robots ) ) {
			return false;
		}
		if ( is_array( $robots ) ) {
			return in_array( 'noindex', $robots, true );
		}
		return false !== strpos( (string) $robots, 'noindex' );
	}

	/**
	 * Return inline CSS and lightweight JS once per page
	 *
	 * @return string
	 */
	private function get_assets_once() {
		if ( self::$assets_printed ) {
			return '';
		}
		self::$assets_printed = true;

		ob_start();
		?>
		<style>
			.seo-html-sitemap {
				--sm-bg: #ffffff;
				--sm-surface: #f8fafc;
				--sm-border: #e2e8f0;
				--sm-text: #1e293b;
				--sm-muted: #64748b;
				--sm-accent: #2563eb;
				--sm-accent-soft: #eff6ff;
				margin: 1.5rem 0;
				font-family: inherit;
				color: var(--sm-text);
			}
			.seo-html-sitemap-toolbar {
				display: flex;
				flex-direction: column;
				gap: 12px;
				margin-bottom: 20px;
			}
			.seo-html-sitemap-search-wrap {
				position: relative;
				display: flex;
				align-items: center;
			}
			.seo-html-sitemap-search-icon {
				position: absolute;
				left: 14px;
				font-size: 14px;
				pointer-events: none;
				opacity: 0.7;
			}
			.seo-html-sitemap-search {
				width: 100%;
				padding: 11px 90px 11px 40px;
				border: 1px solid var(--sm-border);
				border-radius: 10px;
				background: var(--sm-bg);
				color: var(--sm-text);
				font-size: 15px;
				line-height: 1.4;
				transition: border-color 0.2s, box-shadow 0.2s;
				box-sizing: border-box;
			}
			.seo-html-sitemap-search:focus {
				outline: none;
				border-color: var(--sm-accent);
				box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
			}
			.seo-html-sitemap-search-count {
				position: absolute;
				right: 14px;
				font-size: 12px;
				color: var(--sm-muted);
				pointer-events: none;
			}
			.seo-html-sitemap-nav {
				display: flex;
				flex-wrap: wrap;
				gap: 8px;
			}
			.seo-html-sitemap-pill {
				display: inline-flex;
				align-items: center;
				gap: 6px;
				padding: 6px 12px;
				background: var(--sm-surface);
				border: 1px solid var(--sm-border);
				border-radius: 999px;
				color: var(--sm-text);
				text-decoration: none;
				font-size: 13px;
				font-weight: 500;
				transition: background-color 0.15s, border-color 0.15s, color 0.15s;
			}
			.seo-html-sitemap-pill:hover {
				background: var(--sm-accent-soft);
				border-color: var(--sm-accent);
				color: var(--sm-accent);
			}
			.seo-html-sitemap-badge {
				display: inline-block;
				padding: 1px 7px;
				border-radius: 999px;
				background: var(--sm-border);
				font-size: 11px;
				font-weight: 600;
			}
			.seo-html-sitemap-sections {
				display: grid;
				grid-template-columns: 1fr;
				gap: 20px;
			}
			.seo-html-sitemap-card {
				background: var(--sm-bg);
				border: 1px solid var(--sm-border);
				border-radius: 12px;
				overflow: hidden;
				box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
			}
			.seo-html-sitemap-card-header {
				display: flex;
				align-items: center;
				justify-content: space-between;
				padding: 14px 20px;
				background: var(--sm-surface);
				border-bottom: 1px solid var(--sm-border);
			}
			.seo-html-sitemap-heading {
				margin: 0 !important;
				font-size: 18px;
				font-weight: 600;
				line-height: 1.3;
				color: var(--sm-text);
			}
			.seo-html-sitemap-count {
				font-size: 12px;
				font-weight: 600;
				color: var(--sm-muted);
				background: var(--sm-bg);
				border: 1px solid var(--sm-border);
				border-radius: 999px;
				padding: 2px 10px;
			}
			.seo-html-sitemap-card-body {
				padding: 16px 20px;
			}
			.seo-html-sitemap-list,
			.seo-html-sitemap-tree,
			.seo-html-sitemap-subtree {
				list-style: none;
				margin: 0;
				padding: 0;
			}
			.seo-html-sitemap-subtree {
				margin-left: 20px;
				padding-left: 14px;
				border-left: 2px solid var(--sm-border);
				margin-top: 4px;
			}
			.seo-html-sitemap-item {
				margin: 0;
			}
			.seo-html-sitemap-row {
				display: flex;
				align-items: baseline;
				justify-content: space-between;
				gap: 12px;
				padding: 7px 10px;
				border-radius: 8px;
				transition: background-color 0.15s;
			}
			.seo-html-sitemap-row:hover {
				background: var(--sm-surface);
			}
			.seo-html-sitemap-link {
				color: var(--sm-text);
				text-decoration: none;
				font-weight: 500;
				line-height: 1.45;
				word-break: break-word;
			}
			.seo-html-sitemap-link:hover {
				color: var(--sm-accent);
				text-decoration: underline;
			}
			.seo-html-sitemap-date,
			.seo-html-sitemap-meta {
				flex-shrink: 0;
				font-size: 12px;
				color: var(--sm-muted);
				white-space: nowrap;
			}
			.seo-html-sitemap-tags {
				list-style: none;
				margin: 0;
				padding: 0;
				display: flex;
				flex-wrap: wrap;
				gap: 8px;
			}
			.seo-html-sitemap-tag-pill {
				display: inline-flex;
				align-items: center;
				gap: 6px;
				padding: 5px 12px;
				background: var(--sm-surface);
				border: 1px solid var(--sm-border);
				border-radius: 8px;
				font-size: 13px;
				text-decoration: none;
			}
			.seo-html-sitemap-tag-pill:hover {
				background: var(--sm-accent-soft);
				border-color: var(--sm-accent);
				text-decoration: none;
			}
			.seo-html-sitemap-tag-num {
				font-size: 11px;
				color: var(--sm-muted);
			}
			.seo-html-sitemap-empty {
				text-align: center;
				padding: 24px;
				color: var(--sm-muted);
				background: var(--sm-surface);
				border-radius: 10px;
				border: 1px dashed var(--sm-border);
			}
			@media (max-width: 640px) {
				.seo-html-sitemap-row {
					flex-direction: column;
					gap: 2px;
				}
				.seo-html-sitemap-card-header,
				.seo-html-sitemap-card-body {
					padding: 12px 14px;
				}
			}
		</style>
		<script>
			document.addEventListener('DOMContentLoaded', function () {
				var containers = document.querySelectorAll('.seo-html-sitemap[data-seo-sitemap="1"]');
				containers.forEach(function (root) {
					var input = root.querySelector('.seo-html-sitemap-search');
					var counter = root.querySelector('.seo-html-sitemap-search-count');
					var emptyMsg = root.querySelector('.seo-html-sitemap-empty');
					var cards = root.querySelectorAll('.seo-html-sitemap-card');
					if (!input) return;

					input.addEventListener('input', function () {
						var q = input.value.trim().toLowerCase();
						var totalVisible = 0;

						cards.forEach(function (card) {
							var items = card.querySelectorAll('.seo-html-sitemap-item');
							var cardVisible = 0;

							items.forEach(function (item) {
								var text = item.textContent.toLowerCase();
								var match = !q || text.indexOf(q) !== -1;
								item.style.display = match ? '' : 'none';
								if (match) {
									cardVisible++;
									totalVisible++;
								}
							});

							card.style.display = cardVisible > 0 ? '' : 'none';
						});

						if (counter) {
							counter.textContent = q ? ('Найдено: ' + totalVisible) : '';
						}
						if (emptyMsg) {
							emptyMsg.style.display = (q && totalVisible === 0) ? '' : 'none';
						}
					});
				});
			});
		</script>
		<?php
		return (string) ob_get_clean();
	}
}
