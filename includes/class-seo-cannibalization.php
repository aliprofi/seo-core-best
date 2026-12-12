<?php
/**
 * Keyword Cannibalization Detector & AI Resolver (GSC + DeepSeek)
 *
 * @package SeoCoreBest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seo_Core_Cannibalization {

	/**
	 * Register AJAX handlers.
	 */
	public function __construct() {
		if ( is_admin() ) {
			add_action( 'wp_ajax_seo_core_cannibal_ai_analyze', array( $this, 'ajax_ai_analyze' ) );
			add_action( 'wp_ajax_seo_core_cannibal_apply_meta', array( $this, 'ajax_apply_meta' ) );
			add_action( 'wp_ajax_seo_core_cannibal_quick_fix', array( $this, 'ajax_quick_fix' ) );
		}
	}

	/**
	 * Normalize URL to avoid false cannibalization from query params, anchors, or trailing slashes.
	 *
	 * @param string $url
	 * @return string
	 */
	public static function normalize_url( $url ) {
		$parsed = wp_parse_url( trim( (string) $url ) );
		if ( empty( $parsed['path'] ) ) {
			$path = '/';
		} else {
			$path = '/' . ltrim( $parsed['path'], '/' );
			$path = preg_replace( '#/amp/?$#i', '/', $path );
		}
		if ( '/' !== $path ) {
			$path = trailingslashit( $path );
		}
		$host = isset( $parsed['host'] ) ? strtolower( $parsed['host'] ) : '';
		$scheme = isset( $parsed['scheme'] ) ? strtolower( $parsed['scheme'] ) : 'https';

		return $host ? ( $scheme . '://' . $host . $path ) : home_url( $path );
	}

	/**
	 * Check if URL is a pagination or feed URL that shouldn't be treated as content cannibal.
	 *
	 * @param string $url
	 * @return bool
	 */
	protected static function is_pagination_url( $url ) {
		return (bool) preg_match( '#/page/\d+/?$|/comment-page-\d+/?$|/feed/?$#i', (string) wp_parse_url( $url, PHP_URL_PATH ) );
	}

	/**
	 * Build cannibalization pairs from GSC (query, page) rows.
	 *
	 * @param array $rows
	 * @param int   $min_impr
	 * @param bool  $exclude_pagination
	 * @return array
	 */
	public static function analyze_rows( array $rows, $min_impr = 10, $exclude_pagination = true ) {
		$by_query = array();

		foreach ( $rows as $row ) {
			$query = isset( $row['keys'][0] ) ? trim( (string) $row['keys'][0] ) : '';
			$raw_url = isset( $row['keys'][1] ) ? trim( (string) $row['keys'][1] ) : '';
			if ( '' === $query || '' === $raw_url ) {
				continue;
			}
			if ( $exclude_pagination && self::is_pagination_url( $raw_url ) ) {
				continue;
			}

			$norm_url = self::normalize_url( $raw_url );
			$clicks   = intval( $row['clicks'] ?? 0 );
			$impr     = intval( $row['impressions'] ?? 0 );
			$pos      = floatval( $row['position'] ?? 0 );

			if ( ! isset( $by_query[ $query ][ $norm_url ] ) ) {
				$by_query[ $query ][ $norm_url ] = array(
					'url'      => $norm_url,
					'clicks'   => 0,
					'impr'     => 0,
					'pos_sum'  => 0.0,
				);
			}
			$by_query[ $query ][ $norm_url ]['clicks']  += $clicks;
			$by_query[ $query ][ $norm_url ]['impr']    += $impr;
			$by_query[ $query ][ $norm_url ]['pos_sum'] += ( $pos * max( 1, $impr ) );
		}

		$pairs = array();

		foreach ( $by_query as $query => $urls_map ) {
			// Filter out URLs below minimum impressions threshold for this query.
			$active = array();
			foreach ( $urls_map as $u => $stat ) {
				if ( $stat['impr'] >= $min_impr ) {
					$stat['pos'] = round( $stat['pos_sum'] / max( 1, $stat['impr'] ), 1 );
					$active[]    = $stat;
				}
			}

			if ( count( $active ) < 2 ) {
				continue;
			}

			// Sort competitors by clicks DESC, then impressions DESC.
			usort( $active, function( $a, $b ) {
				if ( $a['clicks'] !== $b['clicks'] ) {
					return $b['clicks'] <=> $a['clicks'];
				}
				return $b['impr'] <=> $a['impr'];
			} );

			$leader = $active[0];
			$total_comp = count( $active );
			for ( $i = 1; $i < $total_comp; $i++ ) {
				$cannibal = $active[ $i ];
				$pair_key = $leader['url'] . '|' . $cannibal['url'];

				if ( ! isset( $pairs[ $pair_key ] ) ) {
					$pairs[ $pair_key ] = array(
						'leader_url'      => $leader['url'],
						'cannibal_url'    => $cannibal['url'],
						'leader_clicks'   => 0,
						'leader_impr'     => 0,
						'cannibal_clicks' => 0,
						'cannibal_impr'   => 0,
						'queries'         => array(),
					);
				}

				$pairs[ $pair_key ]['leader_clicks']   += $leader['clicks'];
				$pairs[ $pair_key ]['leader_impr']     += $leader['impr'];
				$pairs[ $pair_key ]['cannibal_clicks'] += $cannibal['clicks'];
				$pairs[ $pair_key ]['cannibal_impr']   += $cannibal['impr'];
				$pairs[ $pair_key ]['queries'][] = array(
					'query'        => $query,
					'leader_clicks'=> $leader['clicks'],
					'leader_impr'  => $leader['impr'],
					'leader_pos'   => $leader['pos'],
					'can_clicks'   => $cannibal['clicks'],
					'can_impr'     => $cannibal['impr'],
					'can_pos'      => $cannibal['pos'],
				);
			}
		}

		// Compute severity and enrich with WP post info.
		$result = array();
		foreach ( $pairs as $pair ) {
			$total_impr = max( 1, $pair['leader_impr'] + $pair['cannibal_impr'] );
			$share_pct  = round( ( $pair['cannibal_impr'] / $total_impr ) * 100, 1 );
			$q_count    = count( $pair['queries'] );

			usort( $pair['queries'], function( $a, $b ) {
				return ( $b['leader_impr'] + $b['can_impr'] ) <=> ( $a['leader_impr'] + $a['can_impr'] );
			} );

			$top_q = $pair['queries'][0];
			$both_mid_serp = ( $top_q['leader_pos'] >= 4 && $top_q['leader_pos'] <= 25 && $top_q['can_pos'] >= 4 && $top_q['can_pos'] <= 25 );

			if ( $share_pct >= 20 || ( $both_mid_serp && $share_pct >= 12 ) || $q_count >= 10 ) {
				$severity = 'high';
			} elseif ( $share_pct >= 7 || $q_count >= 4 ) {
				$severity = 'medium';
			} else {
				$severity = 'low';
			}

			$pair['share_pct']    = $share_pct;
			$pair['query_count']  = $q_count;
			$pair['severity']     = $severity;
			$pair['leader_id']    = url_to_postid( $pair['leader_url'] );
			$pair['cannibal_id']  = url_to_postid( $pair['cannibal_url'] );
			$pair['impact_score'] = $pair['cannibal_impr'] + ( $pair['cannibal_clicks'] * 20 ) + ( $q_count * 50 );

			$result[] = $pair;
		}

		usort( $result, function( $a, $b ) {
			return $b['impact_score'] <=> $a['impact_score'];
		} );

		return $result;
	}

	/**
	 * Render admin tab for Keyword Cannibalization.
	 */
	public static function render() {
		$days               = isset( $_GET['days'] ) ? intval( $_GET['days'] ) : 30;
		$min_impr           = isset( $_GET['min_impr'] ) ? intval( $_GET['min_impr'] ) : 10;
		$severity_filter    = isset( $_GET['severity'] ) ? sanitize_key( $_GET['severity'] ) : 'all';
		$exclude_pagination = isset( $_GET['excl_pag'] ) ? ( '1' === $_GET['excl_pag'] ) : true;
		$search             = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$force_refresh      = isset( $_GET['refresh_gsc'] ) && '1' === $_GET['refresh_gsc'];

		$gsc   = new Seo_Core_GSC();
		$rows  = $gsc->get_query_page_pairs( $days, 10000, $force_refresh );
		$nonce = wp_create_nonce( 'seo_core_cannibal_nonce' );
		?>
		<div class="seo-card" style="background:#FFF4E8; border:1px solid #f0d8be; padding:18px 20px; border-radius:8px; margin-bottom:18px;">
			<div style="display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap;">
				<div>
					<h2 style="margin:0 0 6px 0; color:#1e293b;">⚔️ Поиск каннибализации ключевых слов (GSC + DeepSeek)</h2>
					<p style="margin:0; color:#475569; max-width:820px;">
						Модуль находит страницы вашего сайта, которые конкурируют друг с другом в Google по одним и тем же поисковым запросам, забирая друг у друга позиции и CTR.
					</p>
				</div>
				<a href="<?php echo esc_url( add_query_arg( array( 'refresh_gsc' => '1', 'days' => $days, 'min_impr' => $min_impr ) ) ); ?>" class="button button-primary" style="background:#D9231E; border-color:#b81b16;">
					🔄 Обновить данные из GSC
				</a>
			</div>

			<details style="margin-top:14px; background:#fff; border:1px solid #f0d8be; border-radius:6px; padding:10px 14px;">
				<summary style="cursor:pointer; font-weight:600; color:#0f172a;">📘 Правильные SEO-практики: как устранять каннибализацию (шпаргалка)</summary>
				<div style="margin-top:10px; display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:12px; font-size:13px; color:#334155;">
					<div style="padding:10px; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:6px;">
						<strong style="color:#166534;">🟢 Слабая (доля &lt; 7%)</strong>
						<p style="margin:6px 0 0;">Удалять страницу <strong>не нужно</strong>. Разведите мета-теги (уберите пересекающийся ключ из <code>Title</code>/<code>H1</code> слабой страницы через DeepSeek) и поставьте внутреннюю ссылку со слабой страницы на лидера с этим ключом в анкоре.</p>
					</div>
					<div style="padding:10px; background:#fffbeb; border:1px solid #fde68a; border-radius:6px;">
						<strong style="color:#92400e;">🟡 Умеренная (7–20%)</strong>
						<p style="margin:6px 0 0;">Разведите <strong>интент</strong>: пусть одна статья отвечает на «как сделать / инструкция», а вторая — на «обзор / выбор». Перепишите подзаголовки H2 и залинкуйте слабую статью на лидера.</p>
					</div>
					<div style="padding:10px; background:#fef2f2; border:1px solid #fecaca; border-radius:6px;">
						<strong style="color:#991b1b;">🔴 Сильная (&gt; 20% или много общих ключей)</strong>
						<p style="margin:6px 0 0;">Если статьи об одном и том же: перенесите полезные абзацы в лидера и поставьте <strong>301-редирект</strong> со слабой страницы. Если слабая страница нужна людям (тег/подборка) — поставьте ей <strong>Canonical</strong> на лидера.</p>
					</div>
				</div>
			</details>
		</div>

		<?php
		if ( is_wp_error( $rows ) ) {
			echo '<div class="notice notice-error" style="padding:14px;"><p><strong>Ошибка GSC:</strong> ' . esc_html( $rows->get_error_message() ) . '</p></div>';
			return;
		}

		$all_pairs = self::analyze_rows( $rows, $min_impr, $exclude_pagination );

		$counts = array( 'all' => count( $all_pairs ), 'high' => 0, 'medium' => 0, 'low' => 0 );
		$filtered = array();
		foreach ( $all_pairs as $p ) {
			$counts[ $p['severity'] ]++;
			if ( 'all' !== $severity_filter && $p['severity'] !== $severity_filter ) {
				continue;
			}
			if ( '' !== $search ) {
				$haystack = strtolower( $p['leader_url'] . ' ' . $p['cannibal_url'] );
				$found_q  = false;
				foreach ( $p['queries'] as $q_item ) {
					if ( false !== mb_stripos( $q_item['query'], $search ) ) {
						$found_q = true;
						break;
					}
				}
				if ( false === stripos( $haystack, $search ) && ! $found_q ) {
					continue;
				}
			}
			$filtered[] = $p;
		}
		?>

		<form method="get" style="display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-bottom:16px; background:#fff; padding:12px 16px; border:1px solid #e2e8f0; border-radius:8px;">
			<input type="hidden" name="page" value="seo-core-best-hub" />
			<input type="hidden" name="tab" value="cannibalization" />

			<label>Период:
				<select name="days">
					<option value="30" <?php selected( $days, 30 ); ?>>30 дней</option>
					<option value="60" <?php selected( $days, 60 ); ?>>60 дней</option>
					<option value="90" <?php selected( $days, 90 ); ?>>90 дней</option>
				</select>
			</label>

			<label>Мин. показов на ключ:
				<select name="min_impr">
					<option value="5" <?php selected( $min_impr, 5 ); ?>>5+</option>
					<option value="10" <?php selected( $min_impr, 10 ); ?>>10+</option>
					<option value="20" <?php selected( $min_impr, 20 ); ?>>20+</option>
					<option value="50" <?php selected( $min_impr, 50 ); ?>>50+</option>
					<option value="100" <?php selected( $min_impr, 100 ); ?>>100+</option>
				</select>
			</label>

			<label>Серьёзность:
				<select name="severity">
					<option value="all" <?php selected( $severity_filter, 'all' ); ?>>Все (<?php echo intval( $counts['all'] ); ?>)</option>
					<option value="high" <?php selected( $severity_filter, 'high' ); ?>>🔴 Сильная (<?php echo intval( $counts['high'] ); ?>)</option>
					<option value="medium" <?php selected( $severity_filter, 'medium' ); ?>>🟡 Умеренная (<?php echo intval( $counts['medium'] ); ?>)</option>
					<option value="low" <?php selected( $severity_filter, 'low' ); ?>>🟢 Слабая (<?php echo intval( $counts['low'] ); ?>)</option>
				</select>
			</label>

			<label style="display:flex; align-items:center; gap:4px;">
				<input type="hidden" name="excl_pag" value="0" />
				<input type="checkbox" name="excl_pag" value="1" <?php checked( $exclude_pagination ); ?> />
				Скрыть пагинацию (/page/N/)
			</label>

			<input type="text" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="Поиск по URL или ключу..." class="regular-text" style="width:210px;" />

			<button type="submit" class="button button-secondary">Применить</button>
		</form>

		<?php if ( empty( $filtered ) ) : ?>
			<div class="notice notice-success" style="padding:14px;">
				<p>✅ По заданным фильтрам пересечений-каннибалов не найдено (проанализировано строк из GSC: <?php echo intval( count( $rows ) ); ?>).</p>
			</div>
		<?php else : ?>
			<p style="color:#64748b; margin-bottom:10px;">
				Найдено пар-каннибалов: <strong><?php echo intval( count( $filtered ) ); ?></strong> (показываются первые 100 наиболее значимых по охвату; проанализировано строк GSC: <?php echo intval( count( $rows ) ); ?>).
			</p>
			<table class="wp-list-table widefat fixed striped" id="seo-cannibal-table" style="border-radius:8px; overflow:hidden;">
				<thead>
					<tr>
						<th style="width:110px;">Риск / Доля</th>
						<th>🏆 Страница-лидер</th>
						<th>⚔️ Конкурент (каннибал)</th>
						<th style="width:260px;">🔑 Общие запросы</th>
						<th style="width:220px;">⚡ Действия</th>
					</tr>
				</thead>
				<tbody>
					<?php
					$shown = 0;
					foreach ( $filtered as $idx => $pair ) :
						if ( ++$shown > 100 ) {
							break;
						}
						$sev_badge = array(
							'high'   => '<span style="display:inline-block;padding:3px 8px;border-radius:12px;background:#fee2e2;color:#991b1b;font-weight:600;font-size:12px;">🔴 Сильная</span>',
							'medium' => '<span style="display:inline-block;padding:3px 8px;border-radius:12px;background:#fef3c7;color:#92400e;font-weight:600;font-size:12px;">🟡 Умеренная</span>',
							'low'    => '<span style="display:inline-block;padding:3px 8px;border-radius:12px;background:#dcfce7;color:#166534;font-weight:600;font-size:12px;">🟢 Слабая</span>',
						)[ $pair['severity'] ];

						$leader_title   = $pair['leader_id'] ? get_the_title( $pair['leader_id'] ) : wp_parse_url( $pair['leader_url'], PHP_URL_PATH );
						$cannibal_title = $pair['cannibal_id'] ? get_the_title( $pair['cannibal_id'] ) : wp_parse_url( $pair['cannibal_url'], PHP_URL_PATH );
						$top_queries    = array_slice( $pair['queries'], 0, 8 );
						$payload_json   = wp_json_encode( array(
							'leader_id'    => $pair['leader_id'],
							'cannibal_id'  => $pair['cannibal_id'],
							'leader_url'   => $pair['leader_url'],
							'cannibal_url' => $pair['cannibal_url'],
							'severity'     => $pair['severity'],
							'share_pct'    => $pair['share_pct'],
							'queries'      => array_slice( $pair['queries'], 0, 12 ),
						) );
					?>
						<tr class="seo-cannibal-row" data-row-idx="<?php echo intval( $idx ); ?>">
							<td>
								<?php echo $sev_badge; ?>
								<div style="margin-top:6px; font-size:12px; color:#475569;">
									Доля: <strong><?php echo esc_html( $pair['share_pct'] ); ?>%</strong><br>
									Ключей: <strong><?php echo intval( $pair['query_count'] ); ?></strong>
								</div>
							</td>
							<td>
								<strong><?php echo esc_html( $leader_title ?: $pair['leader_url'] ); ?></strong>
								<div style="font-size:11px; color:#64748b; word-break:break-all; margin:2px 0;">
									<a href="<?php echo esc_url( $pair['leader_url'] ); ?>" target="_blank"><?php echo esc_html( wp_parse_url( $pair['leader_url'], PHP_URL_PATH ) ); ?> ↗</a>
									<?php if ( $pair['leader_id'] ) : ?>
										| <a href="<?php echo esc_url( get_edit_post_link( $pair['leader_id'] ) ); ?>" target="_blank">Ред.</a>
									<?php endif; ?>
								</div>
								<div style="font-size:12px; color:#0f172a;">
									Клики: <strong><?php echo intval( $pair['leader_clicks'] ); ?></strong> · Показы: <strong><?php echo intval( $pair['leader_impr'] ); ?></strong>
								</div>
							</td>
							<td>
								<strong><?php echo esc_html( $cannibal_title ?: $pair['cannibal_url'] ); ?></strong>
								<div style="font-size:11px; color:#64748b; word-break:break-all; margin:2px 0;">
									<a href="<?php echo esc_url( $pair['cannibal_url'] ); ?>" target="_blank"><?php echo esc_html( wp_parse_url( $pair['cannibal_url'], PHP_URL_PATH ) ); ?> ↗</a>
									<?php if ( $pair['cannibal_id'] ) : ?>
										| <a href="<?php echo esc_url( get_edit_post_link( $pair['cannibal_id'] ) ); ?>" target="_blank">Ред.</a>
									<?php endif; ?>
								</div>
								<div style="font-size:12px; color:#0f172a;">
									Клики: <strong><?php echo intval( $pair['cannibal_clicks'] ); ?></strong> · Показы: <strong><?php echo intval( $pair['cannibal_impr'] ); ?></strong>
								</div>
							</td>
							<td>
								<details>
									<summary style="cursor:pointer; font-size:12px; font-weight:600; color:#1d4ed8;">
										Топ-<?php echo count( $top_queries ); ?> из <?php echo intval( $pair['query_count'] ); ?> ключей
									</summary>
									<ul style="margin:6px 0 0; padding-left:14px; font-size:11px; line-height:1.5;">
										<?php foreach ( $top_queries as $q ) : ?>
											<li>
												<strong><?php echo esc_html( $q['query'] ); ?></strong>
												<span style="color:#64748b;">
													(Л: <?php echo intval( $q['leader_impr'] ); ?> пок / #<?php echo esc_html( $q['leader_pos'] ); ?> |
													К: <?php echo intval( $q['can_impr'] ); ?> пок / #<?php echo esc_html( $q['can_pos'] ); ?>)
												</span>
											</li>
										<?php endforeach; ?>
									</ul>
								</details>
							</td>
							<td>
								<div style="display:flex; flex-direction:column; gap:5px;">
									<button type="button" class="button button-primary button-small seo-can-ai-btn" style="background:#FF6B00; border-color:#e05e00;" data-payload="<?php echo esc_attr( $payload_json ); ?>">
										🤖 DeepSeek: разбор и фикс
									</button>
									<div style="display:flex; gap:4px; flex-wrap:wrap;">
										<button type="button" class="button button-small seo-can-quick-btn" data-mode="redirect" data-from="<?php echo esc_attr( $pair['cannibal_url'] ); ?>" data-to="<?php echo esc_attr( $pair['leader_url'] ); ?>" data-post-id="<?php echo intval( $pair['cannibal_id'] ); ?>" title="Создать 301-редирект со слабой страницы на лидера">
											🔀 301 на лидера
										</button>
										<?php if ( $pair['cannibal_id'] ) : ?>
											<button type="button" class="button button-small seo-can-quick-btn" data-mode="canonical" data-from="<?php echo esc_attr( $pair['cannibal_url'] ); ?>" data-to="<?php echo esc_attr( $pair['leader_url'] ); ?>" data-post-id="<?php echo intval( $pair['cannibal_id'] ); ?>" title="Указать rel=canonical слабой страницы на лидера">
												🔗 Canonical
											</button>
										<?php endif; ?>
									</div>
									<span class="seo-can-row-status" style="font-size:11px;"></span>
								</div>
							</td>
						</tr>
						<tr class="seo-cannibal-ai-drawer" id="seo-can-drawer-<?php echo intval( $idx ); ?>" style="display:none; background:#FFF4E8;">
							<td colspan="5" style="padding:14px 18px; border-top:1px solid #f0d8be;"></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<script>
		jQuery(function($){
			var cNonce = '<?php echo esc_js( $nonce ); ?>';

			$(document).on('click', '.seo-can-quick-btn', function(){
				var btn = $(this);
				var mode = btn.data('mode');
				var msg = mode === 'redirect'
					? 'Создать 301-редирект со страницы-каннибала на страницу-лидера?'
					: 'Прописать rel="canonical" на страницу-лидера для слабой страницы?';
				if (!confirm(msg)) return;

				var row = btn.closest('.seo-cannibal-row');
				btn.prop('disabled', true);
				$.post(ajaxurl, {
					action: 'seo_core_cannibal_quick_fix',
					nonce: cNonce,
					mode: mode,
					from: btn.data('from'),
					to: btn.data('to'),
					post_id: btn.data('post-id')
				}, function(res){
					btn.prop('disabled', false);
					if (res.success) {
						row.find('.seo-can-row-status').html('<span style="color:#16a34a;font-weight:600;">✅ ' + res.data + '</span>');
					} else {
						row.find('.seo-can-row-status').html('<span style="color:#dc2626;">❌ ' + (res.data || 'Ошибка') + '</span>');
					}
				});
			});

			$(document).on('click', '.seo-can-ai-btn', function(){
				var btn = $(this);
				var row = btn.closest('.seo-cannibal-row');
				var idx = row.data('row-idx');
				var drawer = $('#seo-can-drawer-' + idx);
				var cell = drawer.find('td');

				if (drawer.is(':visible') && cell.data('loaded')) {
					drawer.hide();
					return;
				}

				drawer.show();
				cell.html('<span class="spinner is-active" style="float:none;margin:0 8px 0 0;"></span> <strong>DeepSeek анализирует обе статьи и пересекающиеся ключи...</strong>');

				$.post(ajaxurl, {
					action: 'seo_core_cannibal_ai_analyze',
					nonce: cNonce,
					payload: btn.attr('data-payload')
				}, function(res){
					if (!res.success) {
						cell.html('<div style="color:#dc2626;">❌ ' + (res.data || 'Ошибка DeepSeek API') + '</div>');
						return;
					}
					var d = res.data;
					cell.data('loaded', true);

					var verdictMap = {
						'split': '🟢 Развести мета-теги и интент (удалить дублирующие ключи со слабой)',
						'merge_301': '🔴 Объединить контент в лидера + 301-редирект',
						'canonical': '🟡 Оставить для людей, поставить Canonical на лидера',
						'keep': '⚪ Ложная тревога — можно оставить как есть'
					};
					var verdictLabel = verdictMap[d.verdict] || d.verdict;

					var html = '<div style="display:grid; grid-template-columns:1fr 1fr; gap:16px;">';
					html += '<div style="background:#fff; padding:12px; border:1px solid #f0d8be; border-radius:6px;">';
					html += '<div style="font-weight:700; margin-bottom:6px; color:#0f172a;">' + $('<div>').text(verdictLabel).html() + '</div>';
					html += '<p style="margin:0 0 8px; color:#334155;">' + $('<div>').text(d.reason || '').html() + '</p>';
					if (Array.isArray(d.actions) && d.actions.length) {
						html += '<strong>Пошаговые действия:</strong><ul style="margin:4px 0 8px; padding-left:18px;">';
						d.actions.forEach(function(act){
							html += '<li>' + $('<div>').text(act).html() + '</li>';
						});
						html += '</ul>';
					}
					if (d.leader_tip) {
						html += '<div style="font-size:12px; color:#475569; background:#f8fafc; padding:6px 8px; border-radius:4px;"><strong>Совет для лидера:</strong> ' + $('<div>').text(d.leader_tip).html() + '</div>';
					}
					html += '</div>';

					html += '<div style="background:#fff; padding:12px; border:1px solid #f0d8be; border-radius:6px;">';
					html += '<strong style="display:block; margin-bottom:8px; color:#0f172a;">✏️ Новые мета-теги для слабой страницы (без пересекающихся ключей):</strong>';
					if (d.cannibal_id > 0) {
						html += '<label style="display:block; margin-bottom:6px; font-size:12px;">SEO Title:<br><input type="text" class="widefat seo-ai-new-title" value="' + $('<div>').text(d.weak_new_title || '').html() + '" /></label>';
						html += '<label style="display:block; margin-bottom:6px; font-size:12px;">Meta Description:<br><textarea class="widefat seo-ai-new-desc" rows="2">' + $('<div>').text(d.weak_new_description || '').html() + '</textarea></label>';
						html += '<label style="display:block; margin-bottom:8px; font-size:12px;">Focus Keyword:<br><input type="text" class="widefat seo-ai-new-kw" value="' + $('<div>').text(d.weak_new_focus_keyword || '').html() + '" /></label>';
						html += '<button type="button" class="button button-primary seo-can-apply-meta-btn" data-post-id="' + d.cannibal_id + '" style="background:#D9231E; border-color:#b81b16;">✅ Применить к слабой странице</button>';
						html += '<span class="seo-can-apply-status" style="margin-left:8px; font-size:12px;"></span>';
					} else {
						html += '<p style="color:#64748b;">URL слабой страницы не привязан к записи WordPress (возможно, архив или категория), мета-теги можно скопировать вручную.</p>';
					}
					html += '</div></div>';

					cell.html(html);
				});
			});

			$(document).on('click', '.seo-can-apply-meta-btn', function(){
				var btn = $(this);
				var box = btn.closest('div');
				btn.prop('disabled', true);
				$.post(ajaxurl, {
					action: 'seo_core_cannibal_apply_meta',
					nonce: cNonce,
					post_id: btn.data('post-id'),
					title: box.find('.seo-ai-new-title').val(),
					description: box.find('.seo-ai-new-desc').val(),
					focus_keyword: box.find('.seo-ai-new-kw').val()
				}, function(res){
					btn.prop('disabled', false);
					if (res.success) {
						box.find('.seo-can-apply-status').html('<span style="color:#16a34a;font-weight:600;">✅ Сохранено!</span>');
					} else {
						box.find('.seo-can-apply-status').html('<span style="color:#dc2626;">❌ ' + (res.data || 'Ошибка') + '</span>');
					}
				});
			});
		});
		</script>
		<?php
	}

	/**
	 * Build post snapshot for AI analysis.
	 *
	 * @param int    $post_id
	 * @param string $url
	 * @return array
	 */
	protected static function get_post_snapshot( $post_id, $url ) {
		if ( $post_id <= 0 ) {
			return array(
				'id'          => 0,
				'url'         => $url,
				'title'       => $url,
				'seo_title'   => '',
				'seo_desc'    => '',
				'focus_kw'    => '',
				'excerpt'     => '(не является отдельной записью WordPress)',
			);
		}
		$post    = get_post( $post_id );
		$content = $post ? wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) : '';
		$content = preg_replace( '/\s+/u', ' ', trim( $content ) );

		return array(
			'id'        => $post_id,
			'url'       => $url,
			'title'     => get_the_title( $post_id ),
			'seo_title' => (string) get_post_meta( $post_id, 'rank_math_title', true ),
			'seo_desc'  => (string) get_post_meta( $post_id, 'rank_math_description', true ),
			'focus_kw'  => (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ),
			'excerpt'   => mb_substr( $content, 0, 1000 ),
		);
	}

	/**
	 * AJAX: Analyze cannibalization pair using DeepSeek (Seo_Core_AI).
	 */
	public function ajax_ai_analyze() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_cannibal_nonce', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}

		$raw_payload = wp_unslash( $_POST['payload'] ?? '' );
		$payload     = json_decode( $raw_payload, true );
		if ( ! is_array( $payload ) || empty( $payload['leader_url'] ) || empty( $payload['cannibal_url'] ) ) {
			wp_send_json_error( 'Некорректные данные пары.' );
		}

		$leader   = self::get_post_snapshot( intval( $payload['leader_id'] ?? 0 ), esc_url_raw( $payload['leader_url'] ) );
		$cannibal = self::get_post_snapshot( intval( $payload['cannibal_id'] ?? 0 ), esc_url_raw( $payload['cannibal_url'] ) );
		$queries  = isset( $payload['queries'] ) && is_array( $payload['queries'] ) ? $payload['queries'] : array();

		$q_lines = array();
		foreach ( array_slice( $queries, 0, 12 ) as $q ) {
			$q_lines[] = sprintf(
				'- "%s" (Лидер: %d пок / %d кл / поз %.1f | Слабая: %d пок / %d кл / поз %.1f)',
				$q['query'] ?? '',
				intval( $q['leader_impr'] ?? 0 ),
				intval( $q['leader_clicks'] ?? 0 ),
				floatval( $q['leader_pos'] ?? 0 ),
				intval( $q['can_impr'] ?? 0 ),
				intval( $q['can_clicks'] ?? 0 ),
				floatval( $q['can_pos'] ?? 0 )
			);
		}

		$prompt = "Проанализируй каннибализацию ключевых слов между двумя страницами сайта (данные из Google Search Console).\n"
			. "Степень по метрикам: {$payload['severity']} (доля слабой страницы: {$payload['share_pct']}%).\n\n"
			. "=== СТРАНИЦА-ЛИДЕР ===\n"
			. "URL: {$leader['url']}\nH1/Title: {$leader['title']}\nSEO Title: {$leader['seo_title']}\nSEO Description: {$leader['seo_desc']}\nFocus Keyword: {$leader['focus_kw']}\nФрагмент текста: {$leader['excerpt']}\n\n"
			. "=== СЛАБАЯ СТРАНИЦА (КАННИБАЛ) ===\n"
			. "URL: {$cannibal['url']}\nH1/Title: {$cannibal['title']}\nSEO Title: {$cannibal['seo_title']}\nSEO Description: {$cannibal['seo_desc']}\nFocus Keyword: {$cannibal['focus_kw']}\nФрагмент текста: {$cannibal['excerpt']}\n\n"
			. "=== ПЕРЕСЕКАЮЩИЕСЯ ЗАПРОСЫ ===\n" . implode( "\n", $q_lines ) . "\n\n"
			. "Верни СТРОГО валидный JSON со следующими полями:\n"
			. "{\n"
			. "  \"verdict\": \"split\" | \"merge_301\" | \"canonical\" | \"keep\",\n"
			. "  \"reason\": \"Краткое объяснение на русском (2-3 предложения), почему выбран этот вариант\",\n"
			. "  \"actions\": [\"конкретный шаг 1\", \"конкретный шаг 2\", \"конкретный шаг 3\"],\n"
			. "  \"leader_tip\": \"Короткий совет для усиления страницы-лидера\",\n"
			. "  \"weak_new_title\": \"Новый SEO Title для слабой страницы БЕЗ пересекающихся ключей (до 60-65 симв., если нужен год — пиши [currentyear])\",\n"
			. "  \"weak_new_description\": \"Новый Meta Description для слабой страницы (до 155 симв., акцент на её уникальном интенте)\",\n"
			. "  \"weak_new_focus_keyword\": \"Новый уникальный focus keyword для слабой страницы\"\n"
			. "}";

		$res = Seo_Core_AI::chat_completion(
			array(
				array(
					'role'    => 'system',
					'content' => 'Ты опытный SEO-архитектор. Отвечай строго в формате JSON без markdown-обёрток.',
				),
				array(
					'role'    => 'user',
					'content' => $prompt,
				),
			),
			array(
				'json_mode'   => true,
				'temperature' => 0.35,
				'max_tokens'  => 1600,
			)
		);

		if ( is_wp_error( $res ) ) {
			wp_send_json_error( $res->get_error_message() );
		}

		$json = json_decode( $res['content'], true );
		if ( ! is_array( $json ) ) {
			wp_send_json_error( 'AI вернул некорректный JSON.' );
		}

		$json['cannibal_id'] = $cannibal['id'];
		wp_send_json_success( $json );
	}

	/**
	 * AJAX: Apply new meta tags to weak page.
	 */
	public function ajax_apply_meta() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_cannibal_nonce', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}

		$post_id = intval( $_POST['post_id'] ?? 0 );
		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			wp_send_json_error( 'Запись не найдена.' );
		}

		$title = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$desc  = sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) );
		$kw    = sanitize_text_field( wp_unslash( $_POST['focus_keyword'] ?? '' ) );

		if ( '' !== $title ) {
			update_post_meta( $post_id, 'rank_math_title', $title );
		}
		if ( '' !== $desc ) {
			update_post_meta( $post_id, 'rank_math_description', $desc );
		}
		if ( '' !== $kw ) {
			update_post_meta( $post_id, 'rank_math_focus_keyword', $kw );
		}

		wp_send_json_success( 'Мета-теги обновлены' );
	}

	/**
	 * AJAX: Quick fix (301 redirect or Canonical).
	 */
	public function ajax_quick_fix() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_cannibal_nonce', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}

		$mode    = sanitize_key( $_POST['mode'] ?? '' );
		$from    = esc_url_raw( wp_unslash( $_POST['from'] ?? '' ) );
		$to      = esc_url_raw( wp_unslash( $_POST['to'] ?? '' ) );
		$post_id = intval( $_POST['post_id'] ?? 0 );

		if ( 'redirect' === $mode ) {
			if ( empty( $from ) || empty( $to ) ) {
				wp_send_json_error( 'Не указаны URL.' );
			}
			$from_path = '/' . ltrim( (string) wp_parse_url( $from, PHP_URL_PATH ), '/' );
			$id        = Seo_Core_Redirects::add( $from_path, $to, 301, 'exact' );
			if ( ! $id ) {
				wp_send_json_error( 'Не удалось создать 301-редирект.' );
			}
			wp_send_json_success( '301-редирект создан!' );
		}

		if ( 'canonical' === $mode ) {
			if ( $post_id <= 0 || empty( $to ) ) {
				wp_send_json_error( 'Не удалось определить запись или URL лидера.' );
			}
			update_post_meta( $post_id, 'rank_math_canonical_url', $to );
			wp_send_json_success( 'Canonical установлен!' );
		}

		wp_send_json_error( 'Неизвестное действие.' );
	}
}
