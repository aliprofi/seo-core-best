<?php
/**
 * XML Sitemap Generator
 *
 * @package SeoCoreBest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seo_Core_Sitemap {

	public function __construct() {
		if ( ! Seo_Core_Options::get( 'enable_sitemap', 1 ) ) {
			return;
		}

		add_action( 'init', array( $this, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'register_query_vars' ) );
		add_filter( 'redirect_canonical', array( $this, 'disable_canonical_redirect' ) );
		add_action( 'template_redirect', array( $this, 'render_sitemap' ), 1 );

		// Clear transient on post/term update
		add_action( 'save_post', array( $this, 'clear_cache' ) );
		add_action( 'edited_term', array( $this, 'clear_cache' ) );
	}

	/**
	 * Add rewrite rules for XML sitemaps
	 */
	public function add_rewrite_rules() {
		add_rewrite_rule( '^sitemap_index\.xml$', 'index.php?seo_sitemap=index', 'top' );
		add_rewrite_rule( '^([a-zA-Z0-9_-]+)-sitemap([0-9]*)\.xml$', 'index.php?seo_sitemap=$matches[1]&seo_sitemap_page=$matches[2]', 'top' );
	}

	/**
	 * Register query variables
	 *
	 * @param array $vars
	 * @return array
	 */
	public function register_query_vars( $vars ) {
		$vars[] = 'seo_sitemap';
		$vars[] = 'seo_sitemap_page';
		return $vars;
	}

	/**
	 * Disable WordPress canonical trailing-slash redirect for XML sitemaps
	 *
	 * @param string|false $redirect_url
	 * @return string|false
	 */
	public function disable_canonical_redirect( $redirect_url ) {
		if ( get_query_var( 'seo_sitemap' ) ) {
			return false;
		}
		return $redirect_url;
	}

	/**
	 * Render sitemap XML if requested
	 */
	public function render_sitemap() {
		$sitemap = get_query_var( 'seo_sitemap' );
		if ( empty( $sitemap ) ) {
			return;
		}

		$page = get_query_var( 'seo_sitemap_page' );
		$page = ! empty( $page ) ? max( 1, intval( $page ) ) : 1;

		if ( 'index' === $sitemap ) {
			$this->render_index();
			exit;
		}

		if ( 'news' === $sitemap && Seo_Core_Options::get( 'enable_news_sitemap', 1 ) ) {
			$this->render_news_sitemap();
			exit;
		}

		if ( 'video' === $sitemap && Seo_Core_Options::get( 'enable_video_sitemap', 1 ) ) {
			$this->render_video_sitemap( $page );
			exit;
		}

		if ( 'catalog' === $sitemap && Seo_Core_Options::get( 'enable_catalog_sitemap', 1 ) ) {
			$this->render_catalog_sitemap();
			exit;
		}

		$this->render_type_sitemap( $sitemap, $page );
		exit;
	}

	/**
	 * Render Sitemap Index (/sitemap_index.xml)
	 */
	protected function render_index() {
		$this->send_headers();

		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

		// Post Types
		$pts      = Seo_Core_Options::get( 'sitemap_post_types', array( 'post', 'page' ) );
		$cpt_tpls = Seo_Core_Options::get( 'cpt_templates', array() );
		foreach ( $pts as $pt ) {
			if ( ! post_type_exists( $pt ) ) {
				continue;
			}
			$pt_robots = ( 'post' === $pt ) ? Seo_Core_Options::get( 'post_robots', '' ) : ( ( 'page' === $pt ) ? Seo_Core_Options::get( 'page_robots', '' ) : ( $cpt_tpls[ $pt ]['robots'] ?? '' ) );
			if ( false !== stripos( $pt_robots, 'noindex' ) ) {
				continue;
			}
			$count = $this->count_indexable_posts( $pt );
			if ( $count <= 0 ) {
				continue;
			}

			$limit = Seo_Core_Options::get( 'sitemap_items_per_page', 1000 );
			$total_pages = ceil( $count / $limit );

			for ( $i = 1; $i <= $total_pages; $i++ ) {
				$page_suffix = $i > 1 ? $i : '';
				$loc = home_url( "/{$pt}-sitemap{$page_suffix}.xml" );
				$lastmod = $this->get_last_modified_date( $pt );

				echo "  <sitemap>\n";
				echo "    <loc>" . esc_url( $loc ) . "</loc>\n";
				if ( ! empty( $lastmod ) ) {
					echo "    <lastmod>" . esc_html( $lastmod ) . "</lastmod>\n";
				}
				echo "  </sitemap>\n";
			}
		}

		// Taxonomies
		$taxes    = Seo_Core_Options::get( 'sitemap_taxonomies', array( 'category' ) );
		$tax_tpls = Seo_Core_Options::get( 'tax_templates', array() );
		foreach ( $taxes as $tax ) {
			if ( ! taxonomy_exists( $tax ) ) {
				continue;
			}
			$tax_robots = ( 'category' === $tax ) ? Seo_Core_Options::get( 'category_robots', '' ) : ( ( 'post_tag' === $tax ) ? Seo_Core_Options::get( 'tag_robots', '' ) : ( $tax_tpls[ $tax ]['robots'] ?? '' ) );
			if ( false !== stripos( $tax_robots, 'noindex' ) ) {
				continue;
			}
			$loc = home_url( "/{$tax}-sitemap.xml" );
			echo "  <sitemap>\n";
			echo "    <loc>" . esc_url( $loc ) . "</loc>\n";
			echo "    <lastmod>" . date( 'c' ) . "</lastmod>\n";
			echo "  </sitemap>\n";
		}

		// Google News Sitemap
		if ( Seo_Core_Options::get( 'enable_news_sitemap', 1 ) ) {
			$news_posts = $this->get_news_sitemap_posts( 1 );
			if ( ! empty( $news_posts ) ) {
				$first_id = reset( $news_posts );
				echo "  <sitemap>\n";
				echo "    <loc>" . esc_url( home_url( '/news-sitemap.xml' ) ) . "</loc>\n";
				echo "    <lastmod>" . esc_html( get_the_date( 'c', $first_id ) ) . "</lastmod>\n";
				echo "  </sitemap>\n";
			}
		}

		// Video Sitemap
		if ( Seo_Core_Options::get( 'enable_video_sitemap', 1 ) ) {
			$video_items = $this->get_video_sitemap_items();
			$video_count = count( $video_items );
			if ( $video_count > 0 ) {
				$limit       = max( 50, intval( Seo_Core_Options::get( 'sitemap_items_per_page', 1000 ) ) );
				$total_pages = ceil( $video_count / $limit );
				$lastmod     = ! empty( $video_items[0]['lastmod'] ) ? $video_items[0]['lastmod'] : date( 'c' );
				for ( $i = 1; $i <= $total_pages; $i++ ) {
					$page_suffix = $i > 1 ? $i : '';
					echo "  <sitemap>\n";
					echo "    <loc>" . esc_url( home_url( "/video-sitemap{$page_suffix}.xml" ) ) . "</loc>\n";
					echo "    <lastmod>" . esc_html( $lastmod ) . "</lastmod>\n";
					echo "  </sitemap>\n";
				}
			}
		}

		// Catalog Sitemap (Ali-Sale categories)
		if ( Seo_Core_Options::get( 'enable_catalog_sitemap', 1 ) ) {
			$catalog_urls = $this->get_catalog_sitemap_urls();
			if ( ! empty( $catalog_urls ) ) {
				$lastmod = post_type_exists( 'ali_sale' ) ? $this->get_last_modified_date( 'ali_sale' ) : date( 'c' );
				echo "  <sitemap>\n";
				echo "    <loc>" . esc_url( home_url( '/catalog-sitemap.xml' ) ) . "</loc>\n";
				echo "    <lastmod>" . esc_html( $lastmod ) . "</lastmod>\n";
				echo "  </sitemap>\n";
			}
		}

		echo '</sitemapindex>';
	}

	/**
	 * Render individual type sitemap
	 *
	 * @param string $type
	 * @param int    $page
	 */
	protected function render_type_sitemap( $type, $page = 1 ) {
		$this->send_headers();

		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
		echo '        xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

		$limit = Seo_Core_Options::get( 'sitemap_items_per_page', 1000 );
		$offset = ( $page - 1 ) * $limit;

		if ( post_type_exists( $type ) ) {
			$posts = get_posts( array(
				'post_type'      => $type,
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'offset'         => $offset,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'fields'         => 'ids',
			) );

			foreach ( $posts as $post_id ) {
				// Check noindex
				if ( $this->is_post_noindexed( $post_id ) ) {
					continue;
				}

				$loc     = get_permalink( $post_id );
				$lastmod = get_the_modified_date( 'c', $post_id );

				echo "  <url>\n";
				echo "    <loc>" . esc_url( $loc ) . "</loc>\n";
				echo "    <lastmod>" . esc_html( $lastmod ) . "</lastmod>\n";

				// Images
				if ( Seo_Core_Options::get( 'sitemap_include_images', 1 ) && has_post_thumbnail( $post_id ) ) {
					$img_url = get_the_post_thumbnail_url( $post_id, 'full' );
					if ( ! empty( $img_url ) ) {
						echo "    <image:image>\n";
						echo "      <image:loc>" . esc_url( $img_url ) . "</image:loc>\n";
						echo "    </image:image>\n";
					}
				}

				echo "  </url>\n";
			}
		} elseif ( taxonomy_exists( $type ) ) {
			$terms = get_terms( array(
				'taxonomy'   => $type,
				'hide_empty' => true,
				'number'     => $limit,
				'offset'     => $offset,
			) );

			if ( ! empty( $terms ) && ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$loc = get_term_link( $term );
					echo "  <url>\n";
					echo "    <loc>" . esc_url( $loc ) . "</loc>\n";
					echo "    <lastmod>" . date( 'c' ) . "</lastmod>\n";
					echo "  </url>\n";
				}
			}
		}

		echo '</urlset>';
	}

	/**
	 * Render Google News Sitemap (/news-sitemap.xml)
	 */
	protected function render_news_sitemap() {
		$this->send_headers();

		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
		echo '        xmlns:news="http://www.google.com/schemas/sitemap-news/0.9"' . "\n";
		echo '        xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

		$pub_name = trim( (string) Seo_Core_Options::get( 'news_sitemap_name', '' ) );
		if ( '' === $pub_name ) {
			$pub_name = trim( (string) Seo_Core_Options::get( 'org_name', '' ) );
		}
		if ( '' === $pub_name ) {
			$pub_name = get_bloginfo( 'name' );
		}
		$pub_name = wp_strip_all_tags( html_entity_decode( $pub_name, ENT_QUOTES, 'UTF-8' ) );
		$pub_lang = $this->get_news_language();

		$posts = $this->get_news_sitemap_posts( 1000 );
		foreach ( $posts as $post_id ) {
			if ( $this->is_post_noindexed( $post_id ) ) {
				continue;
			}

			$loc      = get_permalink( $post_id );
			$pub_date = get_the_date( 'c', $post_id );
			$title    = wp_strip_all_tags( html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' ) );

			echo "  <url>\n";
			echo "    <loc>" . esc_url( $loc ) . "</loc>\n";
			echo "    <news:news>\n";
			echo "      <news:publication>\n";
			echo "        <news:name>" . esc_html( $pub_name ) . "</news:name>\n";
			echo "        <news:language>" . esc_html( $pub_lang ) . "</news:language>\n";
			echo "      </news:publication>\n";
			echo "      <news:publication_date>" . esc_html( $pub_date ) . "</news:publication_date>\n";
			echo "      <news:title>" . esc_html( $title ) . "</news:title>\n";
			echo "    </news:news>\n";

			if ( Seo_Core_Options::get( 'sitemap_include_images', 1 ) && has_post_thumbnail( $post_id ) ) {
				$img_url = get_the_post_thumbnail_url( $post_id, 'full' );
				if ( ! empty( $img_url ) ) {
					echo "    <image:image>\n";
					echo "      <image:loc>" . esc_url( $img_url ) . "</image:loc>\n";
					echo "    </image:image>\n";
				}
			}

			echo "  </url>\n";
		}

		echo '</urlset>';
	}

	/**
	 * Query recent posts for Google News Sitemap
	 *
	 * @param int $limit
	 * @return array
	 */
	protected function get_news_sitemap_posts( $limit = 1000 ) {
		$raw_types  = (array) Seo_Core_Options::get( 'news_sitemap_post_types', array( 'ali_news', 'post' ) );
		$post_types = array_values( array_filter( $raw_types, 'post_type_exists' ) );

		if ( empty( $post_types ) ) {
			return array();
		}

		$args = array(
			'post_type'              => $post_types,
			'post_status'            => 'publish',
			'posts_per_page'         => max( 1, min( 1000, intval( $limit ) ) ),
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		);

		$hours = intval( Seo_Core_Options::get( 'news_sitemap_hours', 48 ) );
		if ( $hours > 0 ) {
			$args['date_query'] = array(
				array(
					'column'    => 'post_date_gmt',
					'after'     => gmdate( 'Y-m-d H:i:s', time() - ( $hours * HOUR_IN_SECONDS ) ),
					'inclusive' => true,
				),
			);
		}

		return get_posts( $args );
	}

	/**
	 * Resolve ISO 639-1 language code for Google News Sitemap
	 *
	 * @return string
	 */
	protected function get_news_language() {
		$locale = strtolower( str_replace( '_', '-', (string) get_bloginfo( 'language' ) ) );
		if ( 0 === strpos( $locale, 'zh-cn' ) || 0 === strpos( $locale, 'zh-tw' ) ) {
			return $locale;
		}
		$parts = explode( '-', $locale );
		return ! empty( $parts[0] ) ? substr( $parts[0], 0, 2 ) : 'ru';
	}

	/**
	 * Render Video Sitemap (/video-sitemap.xml)
	 *
	 * @param int $page
	 */
	protected function render_video_sitemap( $page = 1 ) {
		$this->send_headers();

		$items  = $this->get_video_sitemap_items();
		$limit  = max( 50, intval( Seo_Core_Options::get( 'sitemap_items_per_page', 1000 ) ) );
		$offset = ( max( 1, intval( $page ) ) - 1 ) * $limit;
		$slice  = array_slice( $items, $offset, $limit );

		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
		echo '        xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">' . "\n";

		foreach ( $slice as $item ) {
			if ( empty( $item['loc'] ) || empty( $item['videos'] ) ) {
				continue;
			}
			echo "  <url>\n";
			echo "    <loc>" . esc_url( $item['loc'] ) . "</loc>\n";

			foreach ( $item['videos'] as $video ) {
				if ( empty( $video['thumbnail_loc'] ) || ( empty( $video['player_loc'] ) && empty( $video['content_loc'] ) ) ) {
					continue;
				}
				echo "    <video:video>\n";
				echo "      <video:thumbnail_loc>" . esc_url( $video['thumbnail_loc'] ) . "</video:thumbnail_loc>\n";
				echo "      <video:title>" . esc_html( $video['title'] ) . "</video:title>\n";
				echo "      <video:description>" . esc_html( $video['description'] ) . "</video:description>\n";
				if ( ! empty( $video['content_loc'] ) ) {
					echo "      <video:content_loc>" . esc_url( $video['content_loc'] ) . "</video:content_loc>\n";
				} elseif ( ! empty( $video['player_loc'] ) ) {
					echo "      <video:player_loc>" . esc_url( $video['player_loc'] ) . "</video:player_loc>\n";
				}
				if ( ! empty( $video['publication_date'] ) ) {
					echo "      <video:publication_date>" . esc_html( $video['publication_date'] ) . "</video:publication_date>\n";
				}
				echo "      <video:family_friendly>yes</video:family_friendly>\n";
				echo "    </video:video>\n";
			}

			echo "  </url>\n";
		}

		echo '</urlset>';
	}

	/**
	 * Collect Video Sitemap entries (cached in transient)
	 *
	 * @return array
	 */
	protected function get_video_sitemap_items() {
		$cached = get_transient( 'seo_core_video_sitemap_items' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$items            = array();
		$covered_post_ids = array();

		// 1. Отдельные видео-страницы ali-sale (/ali-sale/{slug}/video/)
		if ( Seo_Core_Options::get( 'video_sitemap_ali_sale', 1 ) && post_type_exists( 'ali_sale' ) ) {
			$ali_ids = $wpdb->get_col(
				"SELECT DISTINCT p.ID
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
				 WHERE p.post_type = 'ali_sale'
				   AND p.post_status = 'publish'
				   AND pm.meta_key IN ('_ali_video_url', '_ru_video_data')
				   AND pm.meta_value <> ''
				 ORDER BY p.post_modified DESC"
			);

			foreach ( $ali_ids as $post_id ) {
				$post_id = intval( $post_id );
				if ( $this->is_post_noindexed( $post_id ) ) {
					continue;
				}

				$video_url = get_post_meta( $post_id, '_ali_video_url', true );
				if ( empty( $video_url ) ) {
					$ru_data = get_post_meta( $post_id, '_ru_video_data', true );
					if ( is_array( $ru_data ) && ! empty( $ru_data['iframe'] ) ) {
						$video_url = $ru_data['iframe'];
					}
				}
				if ( empty( $video_url ) ) {
					continue;
				}

				$permalink = get_permalink( $post_id );
				if ( empty( $permalink ) ) {
					continue;
				}

				$prod_name = get_post_meta( $post_id, '_ali_short_title', true );
				if ( empty( $prod_name ) ) {
					$prod_name = get_post_meta( $post_id, '_ali_product_name', true );
				}
				if ( empty( $prod_name ) ) {
					$prod_name = get_the_title( $post_id );
				}
				$clean_name = $this->clean_video_text( $prod_name, 90 );

				$thumb = get_post_meta( $post_id, '_ali_video_poster', true );
				if ( empty( $thumb ) ) {
					$thumb = get_post_meta( $post_id, '_ali_external_image', true );
				}
				if ( empty( $thumb ) && has_post_thumbnail( $post_id ) ) {
					$thumb = get_the_post_thumbnail_url( $post_id, 'large' );
				}
				if ( empty( $thumb ) ) {
					$thumb = home_url( '/wp-content/aliprofi-poster.jpg' );
				}

				$video_entry = $this->build_video_source_fields( $video_url, $thumb );
				if ( empty( $video_entry['player_loc'] ) && empty( $video_entry['content_loc'] ) ) {
					continue;
				}

				$video_entry['title']            = $this->clean_video_text( 'Видеообзор: ' . $clean_name, 100 );
				$video_entry['description']      = $this->clean_video_text( "Видеообзор товара «{$clean_name}» с AliExpress: реальная распаковка, тесты и отзывы.", 300 );
				$video_entry['publication_date'] = get_the_date( 'c', $post_id );

				$items[] = array(
					'loc'     => trailingslashit( $permalink ) . 'video/',
					'lastmod' => get_the_modified_date( 'c', $post_id ),
					'videos'  => array( $video_entry ),
				);
				$covered_post_ids[ $post_id ] = true;
			}
		}

		// 2. Встроенные видео в контенте обычных записей
		if ( Seo_Core_Options::get( 'video_sitemap_content', 1 ) ) {
			$raw_types  = (array) Seo_Core_Options::get( 'video_sitemap_post_types', array( 'post', 'ali_sale' ) );
			$post_types = array_values( array_filter( $raw_types, 'post_type_exists' ) );

			if ( ! empty( $post_types ) ) {
				$placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
				$sql          = $wpdb->prepare(
					"SELECT ID, post_title, post_excerpt, post_content, post_date, post_modified
					 FROM {$wpdb->posts}
					 WHERE post_type IN ({$placeholders})
					   AND post_status = 'publish'
					   AND (
					     post_content LIKE %s OR
					     post_content LIKE %s OR
					     post_content LIKE %s OR
					     post_content LIKE %s OR
					     post_content LIKE %s OR
					     post_content LIKE %s
					   )
					 ORDER BY post_modified DESC
					 LIMIT 1000",
					array_merge(
						$post_types,
						array( '%youtube.com%', '%youtu.be%', '%rutube.ru%', '%vk.com/video%', '%vkvideo.ru%', '%<video%' )
					)
				);

				$rows = $wpdb->get_results( $sql );
				foreach ( $rows as $row ) {
					$post_id = intval( $row->ID );
					if ( isset( $covered_post_ids[ $post_id ] ) || $this->is_post_noindexed( $post_id ) ) {
						continue;
					}

					$videos = $this->extract_videos_from_content( $row );
					if ( empty( $videos ) ) {
						continue;
					}

					$permalink = get_permalink( $post_id );
					if ( empty( $permalink ) ) {
						continue;
					}

					$items[] = array(
						'loc'     => $permalink,
						'lastmod' => date( 'c', strtotime( $row->post_modified ) ),
						'videos'  => $videos,
					);
				}
			}
		}

		set_transient( 'seo_core_video_sitemap_items', $items, 6 * HOUR_IN_SECONDS );
		return $items;
	}

	/**
	 * Extract embedded video entries from post content
	 *
	 * @param object $post_row
	 * @return array
	 */
	protected function extract_videos_from_content( $post_row ) {
		$post_id = intval( $post_row->ID );
		$content = (string) $post_row->post_content;
		$found   = array();
		$seen    = array();

		$title = $this->clean_video_text( $post_row->post_title, 100 );
		$desc  = ! empty( $post_row->post_excerpt ) ? $post_row->post_excerpt : wp_trim_words( wp_strip_all_tags( strip_shortcodes( $content ) ), 30, '...' );
		$desc  = $this->clean_video_text( $desc, 300 );
		if ( empty( $desc ) ) {
			$desc = $title;
		}
		$pub_date      = date( 'c', strtotime( $post_row->post_date ) );
		$default_thumb = has_post_thumbnail( $post_id ) ? get_the_post_thumbnail_url( $post_id, 'large' ) : '';

		// Ищем URL видеохостингов и прямые mp4/webm/mov ссылки
		$patterns = array(
			'#https?://(?:www\.)?(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([a-zA-Z0-9_-]{6,15})[^\s"\'<>]*#i',
			'#https?://(?:www\.)?rutube\.ru/(?:video|play/embed)/([a-zA-Z0-9_-]+)/?[^\s"\'<>]*#i',
			'#https?://(?:www\.)?(?:vk\.com|vkvideo\.ru)/video(?:_ext\.php\?[^\s"\'<>]+|-?\d+_\d+)[^\s"\'<>]*#i',
			'#<video[^>]+src=["\']([^"\']+)["\']#i',
			'#<source[^>]+src=["\']([^"\']+\.(?:mp4|webm|mov|m4v)(?:\?[^"\']*)?)["\']#i',
		);

		foreach ( $patterns as $idx => $pattern ) {
			if ( ! preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $matches as $match ) {
				$raw_url = ( $idx >= 3 && ! empty( $match[1] ) ) ? $match[1] : $match[0];
				$raw_url = html_entity_decode( trim( $raw_url ), ENT_QUOTES, 'UTF-8' );
				$entry   = $this->build_video_source_fields( $raw_url, $default_thumb );

				$key = ! empty( $entry['content_loc'] ) ? $entry['content_loc'] : $entry['player_loc'];
				if ( empty( $key ) || isset( $seen[ $key ] ) || empty( $entry['thumbnail_loc'] ) ) {
					continue;
				}
				$seen[ $key ] = true;

				$entry['title']            = $title;
				$entry['description']      = $desc;
				$entry['publication_date'] = $pub_date;
				$found[]                   = $entry;

				if ( count( $found ) >= 3 ) {
					return $found;
				}
			}
		}

		return $found;
	}

	/**
	 * Normalize video URL into player_loc or content_loc and resolve thumbnail
	 *
	 * @param string $url
	 * @param string $fallback_thumb
	 * @return array
	 */
	protected function build_video_source_fields( $url, $fallback_thumb = '' ) {
		$url   = trim( (string) $url );
		$thumb = trim( (string) $fallback_thumb );
		$res   = array(
			'player_loc'    => '',
			'content_loc'   => '',
			'thumbnail_loc' => $thumb,
		);

		if ( empty( $url ) ) {
			return $res;
		}

		// Прямой видеофайл
		if ( preg_match( '#\.(mp4|webm|mov|m4v)(\?.*)?$#i', $url ) ) {
			$res['content_loc'] = $url;
			if ( empty( $res['thumbnail_loc'] ) ) {
				$res['thumbnail_loc'] = home_url( '/wp-content/aliprofi-poster.jpg' );
			}
			return $res;
		}

		// YouTube
		if ( preg_match( '#(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([a-zA-Z0-9_-]{6,15})#i', $url, $m ) ) {
			$yt_id             = $m[1];
			$res['player_loc'] = 'https://www.youtube.com/embed/' . $yt_id;
			if ( empty( $res['thumbnail_loc'] ) ) {
				$res['thumbnail_loc'] = 'https://i.ytimg.com/vi/' . $yt_id . '/hqdefault.jpg';
			}
			return $res;
		}

		// Rutube
		if ( preg_match( '#rutube\.ru/(?:video|play/embed)/([a-zA-Z0-9_-]+)#i', $url, $m ) ) {
			$res['player_loc'] = 'https://rutube.ru/play/embed/' . $m[1] . '/';
			if ( empty( $res['thumbnail_loc'] ) ) {
				$res['thumbnail_loc'] = home_url( '/wp-content/aliprofi-poster.jpg' );
			}
			return $res;
		}

		// Остальные плееры (VK / iframe)
		if ( 0 === strpos( $url, 'http' ) ) {
			$res['player_loc'] = $url;
			if ( empty( $res['thumbnail_loc'] ) ) {
				$res['thumbnail_loc'] = home_url( '/wp-content/aliprofi-poster.jpg' );
			}
		}

		return $res;
	}

	/**
	 * Clean and truncate text for XML Video Sitemap tags
	 *
	 * @param string $text
	 * @param int    $max_len
	 * @return string
	 */
	protected function clean_video_text( $text, $max_len = 200 ) {
		$text = wp_strip_all_tags( strip_shortcodes( html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ) ) );
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		if ( '' === $text ) {
			return '';
		}
		return function_exists( 'mb_strimwidth' ) ? mb_strimwidth( $text, 0, $max_len, '...', 'UTF-8' ) : substr( $text, 0, $max_len );
	}

	/**
	 * Render Catalog Sitemap (/catalog-sitemap.xml) for Ali-Sale category landing pages
	 */
	protected function render_catalog_sitemap() {
		$this->send_headers();

		$urls    = $this->get_catalog_sitemap_urls();
		$lastmod = post_type_exists( 'ali_sale' ) ? $this->get_last_modified_date( 'ali_sale' ) : date( 'c' );

		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

		foreach ( $urls as $loc ) {
			echo "  <url>\n";
			echo "    <loc>" . esc_url( $loc ) . "</loc>\n";
			echo "    <lastmod>" . esc_html( $lastmod ) . "</lastmod>\n";
			echo "    <changefreq>daily</changefreq>\n";
			echo "    <priority>0.8</priority>\n";
			echo "  </url>\n";
		}

		echo '</urlset>';
	}

	/**
	 * Get non-empty Ali-Sale catalog category landing URLs (/catalog-aliexpress/{slug}/)
	 *
	 * @return array
	 */
	protected function get_catalog_sitemap_urls() {
		if ( ! class_exists( 'Ali_Sale_Catalog' ) || ! method_exists( 'Ali_Sale_Catalog', 'get_instance' ) ) {
			return array();
		}

		$catalog = Ali_Sale_Catalog::get_instance();
		if ( ! method_exists( $catalog, 'get_categories_with_counts' ) ) {
			return array();
		}

		$cats = $catalog->get_categories_with_counts();
		if ( empty( $cats ) || ! is_array( $cats ) ) {
			return array();
		}

		$urls = array();
		foreach ( $cats as $key => $cat ) {
			$slug  = isset( $cat['slug'] ) ? (string) $cat['slug'] : '';
			$count = isset( $cat['count'] ) ? intval( $cat['count'] ) : 0;

			// Главная /catalog-aliexpress/ уже есть в page-sitemap.xml, пустые рубрики не добавляем
			if ( empty( $slug ) || 'all' === $slug || 'all' === $key || $count <= 0 ) {
				continue;
			}

			$url = method_exists( $catalog, 'get_category_page_url' )
				? $catalog->get_category_page_url( $slug, 1 )
				: home_url( '/catalog-aliexpress/' . sanitize_title( $slug ) . '/' );

			if ( ! empty( $url ) ) {
				$urls[] = $url;
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Send XML Headers
	 */
	protected function send_headers() {
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, follow' );
	}

	/**
	 * Check if post is marked noindex
	 *
	 * @param int $post_id
	 * @return bool
	 */
	protected function is_post_noindexed( $post_id ) {
		$robots = get_post_meta( $post_id, '_seo_robots', true );
		if ( empty( $robots ) ) {
			$robots = get_post_meta( $post_id, 'rank_math_robots', true );
		}

		if ( is_array( $robots ) ) {
			return in_array( 'noindex', $robots, true );
		}

		if ( is_string( $robots ) ) {
			return false !== stripos( $robots, 'noindex' );
		}

		return false;
	}

	/**
	 * Count indexable posts for post type
	 *
	 * @param string $post_type
	 * @return int
	 */
	protected function count_indexable_posts( $post_type ) {
		$counts = wp_count_posts( $post_type );
		return isset( $counts->publish ) ? intval( $counts->publish ) : 0;
	}

	/**
	 * Get last modified date for post type
	 *
	 * @param string $post_type
	 * @return string
	 */
	protected function get_last_modified_date( $post_type ) {
		global $wpdb;
		$date = $wpdb->get_var( $wpdb->prepare(
			"SELECT post_modified FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' ORDER BY post_modified DESC LIMIT 1",
			$post_type
		) );

		return ! empty( $date ) ? date( 'c', strtotime( $date ) ) : date( 'c' );
	}

	/**
	 * Clear sitemap cache
	 */
	public function clear_cache() {
		delete_transient( 'seo_core_sitemap_index' );
		delete_transient( 'seo_core_video_sitemap_items' );
	}
}
