<?php
/**
 * Universal E-E-A-T Verification Badge & Admin Column
 *
 * Shortcodes: [seo_verified], [ali_verified], [mb_verified], [ali_eeat_badge]
 *
 * @package SeoCoreBest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seo_Core_EEAT {

	public function __construct() {
		if ( ! Seo_Core_Options::get( 'enable_eeat_badge', 1 ) ) {
			return;
		}

		// Register universal & legacy shortcodes
		add_shortcode( 'seo_verified', array( $this, 'render_shortcode' ) );
		add_shortcode( 'ali_verified', array( $this, 'render_shortcode' ) );
		add_shortcode( 'mb_verified', array( $this, 'render_shortcode' ) );
		add_shortcode( 'ali_eeat_badge', array( $this, 'render_shortcode' ) );

		// Frontend styles
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );

		// Admin list columns
		$included_types = Seo_Core_Options::get( 'eeat_post_types', array( 'post', 'page' ) );
		if ( ! is_array( $included_types ) ) {
			$included_types = array( 'post', 'page' );
		}

		foreach ( $included_types as $pt ) {
			add_filter( "manage_{$pt}_posts_columns", array( $this, 'add_admin_column' ), 20 );
			add_action( "manage_{$pt}_posts_custom_column", array( $this, 'render_admin_column' ), 10, 2 );
		}
	}

	/**
	 * Inline CSS for compact E-E-A-T badge
	 */
	public function enqueue_styles() {
		$accent = sanitize_hex_color( Seo_Core_Options::get( 'eeat_accent_color', '#ff6a00' ) );
		if ( empty( $accent ) ) {
			$accent = '#ff6a00';
		}

		$css = "
		.ap-eeat-badge {
			margin: 30px 0 20px 0;
			background: #ffffff;
			border: 1px solid #e2e8f0;
			border-left: 5px solid {$accent};
			border-radius: 12px;
			box-shadow: 0 4px 15px rgba(0, 0, 0, 0.04);
			font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
			color: #2d3748;
			font-size: 14px;
			overflow: hidden;
		}
		.ap-eeat-badge__summary {
			list-style: none;
			display: flex;
			align-items: center;
			justify-content: space-between;
			flex-wrap: wrap;
			gap: 10px;
			padding: 12px 18px;
			cursor: pointer;
			user-select: none;
			background: #fffdfb;
			transition: background 0.2s ease;
		}
		.ap-eeat-badge__summary:hover { background: #fff8f3; }
		.ap-eeat-badge__summary::-webkit-details-marker { display: none; }
		.ap-eeat-badge__left {
			display: flex;
			align-items: center;
			gap: 10px;
			font-weight: 600;
			color: #1a202c;
		}
		.ap-eeat-badge__right {
			display: flex;
			align-items: center;
			gap: 12px;
		}
		.ap-eeat-badge__status {
			display: inline-flex;
			align-items: center;
			gap: 5px;
			padding: 4px 10px;
			border-radius: 20px;
			font-size: 12px;
			font-weight: 700;
			background: #fff7ed;
			color: #c2410c;
			border: 1px solid #fed7aa;
		}
		.ap-eeat-badge__status.status-veryhigh {
			background: linear-gradient(135deg, #FDA102 0%, {$accent} 60%, #D9231E 100%);
			color: #ffffff;
			border: none;
		}
		.ap-eeat-badge__arrow {
			font-size: 12px;
			color: #718096;
			transition: transform 0.2s ease;
		}
		details[open] .ap-eeat-badge__arrow { transform: rotate(180deg); }
		.ap-eeat-badge__spoiler {
			padding: 0 18px 16px 18px;
			border-top: 1px solid #edf2f7;
			background: #ffffff;
		}
		.ap-eeat-badge__checklist {
			list-style: none;
			margin: 12px 0 14px 0;
			padding: 0;
			display: grid;
			grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
			gap: 8px 16px;
		}
		.ap-eeat-badge__checklist li {
			display: flex;
			align-items: flex-start;
			gap: 6px;
			font-size: 13px;
			line-height: 1.4;
			color: #4a5568;
		}
		.ap-eeat-badge__check {
			color: {$accent};
			font-weight: bold;
			flex-shrink: 0;
		}
		.ap-eeat-badge__footer {
			display: flex;
			align-items: center;
			justify-content: space-between;
			flex-wrap: wrap;
			gap: 8px;
			font-size: 12px;
			color: #718096;
			background: #f8fafc;
			padding: 8px 12px;
			border-radius: 6px;
		}
		.ap-eeat-badge__reviewer b { color: #2d3748; }
		@media (max-width: 600px) {
			.ap-eeat-badge__summary { padding: 10px 14px; }
			.ap-eeat-badge__right { width: 100%; justify-content: space-between; }
		}
		";

		wp_register_style( 'seo-core-eeat-badge', false );
		wp_enqueue_style( 'seo-core-eeat-badge' );
		wp_add_inline_style( 'seo-core-eeat-badge', $css );
	}

	/**
	 * Render E-E-A-T shortcode
	 */
	public function render_shortcode( $atts ) {
		$post_id = get_the_ID();

		$default_reviewer = trim( (string) Seo_Core_Options::get( 'eeat_reviewer_name', '' ) );
		if ( empty( $default_reviewer ) ) {
			$default_reviewer = 'Редакция ' . get_bloginfo( 'name' );
		}

		$saved_status = $post_id ? ( get_post_meta( $post_id, '_ali_eeat_status', true ) ?: get_post_meta( $post_id, '_seo_eeat_status', true ) ) : '';
		$saved_score  = $post_id ? ( get_post_meta( $post_id, '_ali_eeat_score', true ) ?: get_post_meta( $post_id, '_seo_eeat_score', true ) ) : '';
		$saved_date   = $post_id ? ( get_post_meta( $post_id, '_ali_eeat_date', true ) ?: get_post_meta( $post_id, '_seo_eeat_date', true ) ) : '';

		$a = shortcode_atts( array(
			'type'     => '',
			'rating'   => $saved_status ?: 'Высокое качество',
			'score'    => $saved_score ?: '4.9',
			'date'     => $saved_date ?: ( $post_id ? get_the_modified_date( 'Y-m-d', $post_id ) : current_time( 'Y-m-d' ) ),
			'reviewer' => $default_reviewer,
			'expert'   => '',
		), $atts );

		// Auto-detect type
		$type = strtolower( trim( $a['type'] ) );
		if ( empty( $type ) && $post_id ) {
			$pt = get_post_type( $post_id );
			if ( in_array( $pt, array( 'ali_sale', 'product' ), true ) ) {
				$type = 'product';
			} elseif ( in_array( $pt, array( 'brands', 'store' ), true ) ) {
				$type = 'store';
			} elseif ( 'dwqa-question' === $pt ) {
				$type = 'qa';
			} else {
				$type = 'guide';
			}
		}

		$checklist = $this->get_checklist_by_type( $type );

		$rating_clean = trim( $a['rating'] );
		$is_veryhigh  = ( mb_stripos( $rating_clean, 'Высш' ) !== false || floatval( $a['score'] ) >= 4.95 );
		$status_class = $is_veryhigh ? 'status-veryhigh' : '';
		$status_icon  = $is_veryhigh ? '🌟' : '⭐';

		$formatted_date = $a['date'];
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $formatted_date ) ) {
			$formatted_date = date_i18n( 'd.m.Y', strtotime( $formatted_date ) );
		}

		// Отключаем Schema.org/Review с вложенным itemReviewed->Product для страниц товаров/ali_sale,
		// так как полноценный JSON-LD Product уже выводится плагином ali-sale, а пустой Product без offers/review даёт ошибку в Google.
		$use_review_schema = false;

		if ( $use_review_schema ) {
			$html = '<details class="ap-eeat-badge" itemscope itemtype="https://schema.org/Review">';
		} else {
			$html = '<details class="ap-eeat-badge">';
		}
		$html .= '  <summary class="ap-eeat-badge__summary">';
		$html .= '    <div class="ap-eeat-badge__left">';
		$html .= '      <span class="ap-eeat-badge__shield">🛡️</span>';
		$html .= '      <span>Материал проверен редакцией и асессорами</span>';
		$html .= '    </div>';
		$html .= '    <div class="ap-eeat-badge__right">';
		$html .= '      <span class="ap-eeat-badge__status ' . esc_attr( $status_class ) . '">' . $status_icon . ' ' . esc_html( $rating_clean ) . '</span>';
		$html .= '      <span class="ap-eeat-badge__arrow">Детали проверки ▼</span>';
		$html .= '    </div>';
		$html .= '  </summary>';
		$html .= '  <div class="ap-eeat-badge__spoiler">';
		$html .= '    <ul class="ap-eeat-badge__checklist">';
		foreach ( $checklist as $item ) {
			$html .= '      <li><span class="ap-eeat-badge__check">✓</span><span>' . esc_html( $item ) . '</span></li>';
		}
		$html .= '    </ul>';
		$html .= '    <div class="ap-eeat-badge__footer">';
		if ( $use_review_schema ) {
			$html .= '      <div class="ap-eeat-badge__reviewer" itemprop="author" itemscope itemtype="https://schema.org/Organization">';
			$html .= '        <span>Проверил:</span> <b itemprop="name">' . esc_html( $a['reviewer'] ) . '</b>';
		} else {
			$html .= '      <div class="ap-eeat-badge__reviewer">';
			$html .= '        <span>Проверил:</span> <b>' . esc_html( $a['reviewer'] ) . '</b>';
		}
		if ( ! empty( $a['expert'] ) ) {
			$html .= '        <span style="margin-left: 8px; color: #ff5500; font-weight: 600;">(Эксперт: ' . esc_html( $a['expert'] ) . ')</span>';
		}
		$html .= '      </div>';
		$html .= '      <div class="ap-eeat-badge__date">';
		$html .= '        <span>Актуализировано:</span> <b>' . esc_html( $formatted_date ) . '</b>';
		$html .= '      </div>';
		$html .= '    </div>';

		if ( $use_review_schema ) {
			$item_title = $post_id ? wp_strip_all_tags( do_shortcode( get_the_title( $post_id ) ) ) : get_bloginfo( 'name' );
			$item_url   = $post_id ? get_permalink( $post_id ) : home_url( '/' );

			$html .= '    <div itemprop="itemReviewed" itemscope itemtype="https://schema.org/Product" style="display:none;">';
			$html .= '      <meta itemprop="name" content="' . esc_attr( $item_title ) . '">';
			$html .= '      <link itemprop="url" href="' . esc_url( $item_url ) . '">';
			$html .= '    </div>';
			$html .= '    <meta itemprop="dateModified" content="' . esc_attr( $a['date'] ) . '">';
			$html .= '    <div itemprop="reviewRating" itemscope itemtype="https://schema.org/Rating" style="display:none;">';
			$html .= '      <meta itemprop="ratingValue" content="' . esc_attr( $a['score'] ) . '">';
			$html .= '      <meta itemprop="bestRating" content="5">';
			$html .= '    </div>';
		}
		$html .= '  </div>';
		$html .= '</details>';

		return $html;
	}

	/**
	 * Adaptive checklist per content type
	 */
	protected function get_checklist_by_type( $type ) {
		switch ( $type ) {
			case 'product':
				return array(
					'Актуальность цен, скидок и условий предложения на момент проверки',
					'Проверена репутация продавца, отзывы и рейтинг площадки',
					'Сверены характеристики, комплектация и условия доставки',
					'Отсутствие скрытых наценок и вводящих в заблуждение формулировок',
				);
			case 'store':
				return array(
					'Проверен реальный рейтинг магазина, возраст и история работы',
					'Подтверждена подлинность бренда и официального статуса (при наличии)',
					'Оценены условия гарантии, возврата и разрешения споров',
					'Независимая экспертная оценка надёжности сервиса',
				);
			case 'qa':
				return array(
					'Ответ проверен по актуальной базе знаний и регламентам',
					'Отсечены устаревшие правила и неработающие инструкции',
					'Чёткий пошаговый алгоритм решения проблемы пользователя',
					'Проверено на отсутствие технических и фактических ошибок',
				);
			case 'guide':
			default:
				return array(
					'Актуальность интерфейса, инструкций и правил на текущий момент',
					'Фактчекинг всех цифр, сроков, лимитов и условий',
					'Практическая польза и чёткая структура пошагового руководства',
					'Проверка редакцией на полноту раскрытия темы (E-E-A-T)',
				);
		}
	}

	/**
	 * Add EEAT column to post list
	 */
	public function add_admin_column( $columns ) {
		$columns['seo_core_eeat'] = '🛡️ E-E-A-T';
		return $columns;
	}

	/**
	 * Render EEAT status in admin column
	 */
	public function render_admin_column( $column, $post_id ) {
		if ( 'seo_core_eeat' !== $column ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			echo '—';
			return;
		}

		$status = get_post_meta( $post_id, '_seo_eeat_status', true ) ?: get_post_meta( $post_id, '_ali_eeat_status', true );
		$date   = get_post_meta( $post_id, '_seo_eeat_date', true ) ?: get_post_meta( $post_id, '_ali_eeat_date', true );

		if ( ! $status && preg_match( '/\[(seo_verified|ali_verified|mb_verified|ali_eeat_badge)([^\]]*)\]/i', $post->post_content, $m ) ) {
			$attrs  = $m[2];
			$status = 'Высокое качество';
			if ( preg_match( '/rating=["\']([^"\']+)["\']/i', $attrs, $mr ) ) {
				$status = $mr[1];
			}
			if ( preg_match( '/date=["\']([^"\']+)["\']/i', $attrs, $md ) ) {
				$date = $md[1];
			}
		}

		if ( $status ) {
			echo '<span style="display:inline-block;padding:2px 8px;border-radius:12px;background:#fff7ed;color:#c2410c;border:1px solid #fed7aa;font-size:11px;font-weight:600;">⭐ ' . esc_html( $status ) . '</span>';
			if ( $date ) {
				echo '<br><small style="color:#64748b;">' . esc_html( $date ) . '</small>';
			}
		} else {
			echo '<span style="color:#94a3b8;font-size:11px;">Не проверено</span>';
		}
	}
}
