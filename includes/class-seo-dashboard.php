<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class Seo_Core_Dashboard {

    public function __construct() {
        add_action( 'wp_ajax_ali_seo_bulk_check_google',  array( $this, 'ajax_bulk_check_google' ) );
        add_action( 'wp_ajax_ali_seo_bulk_check_yandex',  array( $this, 'ajax_bulk_check_yandex' ) );
        add_action( 'wp_ajax_ali_seo_toggle_ignore',      array( $this, 'ajax_toggle_ignore' ) );
        add_action( 'wp_ajax_ali_seo_get_indexing_data',  array( $this, 'ajax_get_indexing_data' ) );
    }

    public function ajax_bulk_check_google() {
        ( new Seo_Core_GSC() )->ajax_bulk_check();
    }

    public function ajax_bulk_check_yandex() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'ali_seo_bar', 'nonce', false ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }
        $yandex = new Seo_Core_Yandex();
        $urls   = isset( $_POST['urls'] ) ? (array) $_POST['urls'] : array();
        if ( empty( $urls ) ) {
            $all_urls = ( new Seo_Core_GSC() )->get_site_urls();
            wp_send_json_success( array( 'total' => count( $all_urls ), 'urls' => $all_urls ) );
        }
        $results = array();
        foreach ( $urls as $url ) {
            $url     = esc_url_raw( $url );
            $summary = $yandex->get_page_summary( 30, $url );
            $yandex->add_important_url( $url );
            $is_indexed  = $summary['is_indexed'] ?? false;
            $status_code = $summary['important']['excluded_url_status'] ?? ( $is_indexed ? 'SEARCHABLE' : 'NOTHING_FOUND' );
            $results[ $url ] = array(
                'is_indexed'  => $is_indexed,
                'status_text' => $is_indexed ? 'В индексе' : $yandex->map_exclusion_status( $status_code ),
                'status_code' => $status_code,
                'last_access' => $summary['important']['indexing_status']['access_date'] ?? '—',
                'http_code'   => $summary['important']['indexing_status']['http_code'] ?? ( $is_indexed ? '200' : '—' ),
            );
            $post_id = url_to_postid( $url );
            if ( $post_id ) {
                update_post_meta( $post_id, '_ali_seo_ya_indexed', $is_indexed ? 'yes' : 'no' );
                update_post_meta( $post_id, '_ali_seo_ya_status', $status_code );
                update_post_meta( $post_id, '_ali_seo_ya_check_date', current_time( 'mysql' ) );
            }
        }
        wp_send_json_success( $results );
    }

    public function ajax_toggle_ignore() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'ali_seo_bar', 'nonce', false ) ) {
            wp_send_json_error( 'Нет доступа' );
        }
        $url     = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
        $post_id = url_to_postid( $url );
        if ( $post_id ) {
            $current = get_post_meta( $post_id, '_ali_seo_ignored', true );
            $new     = ( 'yes' === $current ) ? 'no' : 'yes';
            update_post_meta( $post_id, '_ali_seo_ignored', $new );
            wp_send_json_success( array( 'ignored' => $new ) );
        }
        wp_send_json_error( 'Страница не найдена' );
    }

    public function ajax_get_indexing_data() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'ali_seo_bar', 'nonce', false ) ) {
            wp_send_json_error( 'Нет доступа' );
        }
        $yandex = new Seo_Core_Yandex();
        $data   = array( 'google' => array(), 'yandex' => array() );
        $types  = Seo_Core_Options::get( 'sitemap_post_types', array( 'post', 'page' ) );
        $query  = new WP_Query( array(
            'post_type'      => $types,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'meta_query'     => array(
                'relation' => 'OR',
                array( 'key' => '_ali_seo_gsc_status', 'compare' => 'EXISTS' ),
                array( 'key' => '_ali_seo_ya_status', 'compare' => 'EXISTS' ),
                array( 'key' => '_ali_seo_ignored', 'value' => 'yes' ),
            ),
        ) );
        foreach ( $query->posts as $post ) {
            $url      = get_permalink( $post->ID );
            $ignored  = get_post_meta( $post->ID, '_ali_seo_ignored', true ) === 'yes';
            $g_status = get_post_meta( $post->ID, '_ali_seo_gsc_status', true );
            if ( $g_status || $ignored ) {
                $data['google'][ $url ] = array(
                    'verdict'        => $g_status ?: '—',
                    'coverage_state' => get_post_meta( $post->ID, '_ali_seo_gsc_state', true ) ?: '—',
                    'is_indexed'     => ( 'PASS' === $g_status ),
                    'ignored'        => $ignored,
                );
            }
            $y_status = get_post_meta( $post->ID, '_ali_seo_ya_status', true );
            if ( $y_status || $ignored ) {
                $data['yandex'][ $url ] = array(
                    'is_indexed'  => ( get_post_meta( $post->ID, '_ali_seo_ya_indexed', true ) === 'yes' ),
                    'status_text' => $yandex->map_exclusion_status( $y_status ),
                    'status_code' => $y_status ?: '—',
                    'last_access' => '—',
                    'http_code'   => '—',
                    'ignored'     => $ignored,
                );
            }
        }
        wp_send_json_success( $data );
    }

    private function translate_ya_problem($code) {
        $map = [
            'URL_ALERT_4XX' => 'Страницы с ошибками 4xx',
            'URL_ALERT_5XX' => 'Сервер выдает ошибки 5xx',
            'NOT_IN_SPRAV'  => 'Сайт не добавлен в Яндекс.Справочник',
            'TOO_MANY_DOMAINS_ON_SEARCH' => 'Много зеркал сайта в поиске',
            'SITEMAP_ERRORS' => 'Ошибки в Sitemap.xml',
            'ROBOTS_ERRORS'  => 'Ошибки в robots.txt',
            'MOBILE_FRIENDLY' => 'Проблемы с мобильной версией',
            'HTTPS_ERRORS'   => 'Проблемы с HTTPS/SSL',
            'DUPLICATE_CONTENT_ATTRS' => 'Дублирование контента (атрибуты)',
            'NO_ADVERTISING' => 'Отсутствует рекламная разметка',
            'BAD_TITLE' => 'Проблемы с тегами Title',
            'BAD_DESCRIPTION' => 'Проблемы с Description',
            'REDIRECTION_LOOP' => 'Циклическая переадресация',
            'HTTP_404' => 'Ошибка 404 (Не найдено)',
            'SOFT_404' => 'Софт-404 (Пустая страница)',
            'DUPLICATE' => 'Дубликат основной страницы',
            'REDIRECT' => 'Страница с редиректом',
            'DISALLOWED_BY_USER' => 'Запрещено в robots.txt или noindex',
            'BAD_QUALITY' => 'Недостаточно качественная страница',
            'CANONICAL' => 'Неканоническая страница',
            'FATAL' => '🚨 ФАТАЛЬНО', 'CRITICAL' => '⚠️ КРИТИЧНО', 'POSSIBLE_PROBLEM' => '🔔 ПРОБЛЕМА', 'RECOMMENDATION' => '💡 СОВЕТ'
        ];
        return $map[$code] ?? $code;
    }

    private function render_mini_chart($history, $is_position = false) {
        if (empty($history)) return '—';
        $vals = is_array($history) ? array_values($history) : [];
        // Если это массив объектов из API истории индексации
        if (isset($vals[0]['value'])) {
            $vals = array_column($vals, 'value');
        }
        
        $count = count($vals);
        if ($count < 2) return end($vals);
        
        $width = 80; $height = 20;
        $min = min($vals); $max = max($vals);
        $range = ($max - $min) ?: 1;

        $points = [];
        for ($i = 0; $i < $count; $i++) {
            $x = ($i / ($count - 1)) * $width;
            if ($is_position) {
                $y = (($vals[$i] - $min) / $range) * $height;
            } else {
                $y = $height - (($vals[$i] - $min) / $range) * $height;
            }
            $points[] = round($x, 1) . ',' . round($y, 1);
        }
        $color = $is_position ? ($vals[0] > end($vals) ? '#27ae60' : '#d63638') : '#4285f4';
        return '<svg width="'.$width.'" height="'.$height.'" style="overflow:visible; vertical-align:middle;">'
             . '<polyline points="'.implode(' ', $points).'" fill="none" stroke="'.$color.'" stroke-width="1.5"/></svg>';
    }

    public function render() {
        $current_tab = $_GET['tab'] ?? 'main';
        $yandex = new Seo_Core_Yandex();
        $gsc = new Seo_Core_GSC();
        $metrika = new Seo_Core_Metrika();

        ?>
        <div class="wrap ali-seo-dashboard">
            <h1 class="ali-dash-title">🐘 SEO Core Control Center</h1>

            <h2 class="nav-tab-wrapper" style="margin-bottom: 20px;">
                <a href="?page=seo-core-best-dashboard&tab=main" class="nav-tab <?php echo $current_tab == 'main' ? 'nav-tab-active' : ''; ?>">📊 Сводка</a>
                <a href="?page=seo-core-best-hub" class="nav-tab">📑 Все страницы & E-E-A-T</a>
                <a href="?page=seo-core-best-dashboard&tab=dynamics_query" class="nav-tab <?php echo $current_tab == 'dynamics_query' ? 'nav-tab-active' : ''; ?>">🔑 Динамика запросов</a>
                <a href="?page=seo-core-best-dashboard&tab=dynamics_url" class="nav-tab <?php echo $current_tab == 'dynamics_url' ? 'nav-tab-active' : ''; ?>">📄 Динамика страниц</a>
                <a href="?page=seo-core-best-dashboard&tab=indexing" class="nav-tab <?php echo $current_tab == 'indexing' ? 'nav-tab-active' : ''; ?>">📂 Индексирование</a>
            </h2>

            <?php if ($current_tab === 'indexing') : 
                $idx_summary = $yandex->get_indexing_summary();
                $causes = $yandex->get_exclusion_causes();
                $excluded = $yandex->get_excluded_samples(50);
                $idx_history = $yandex->get_indexing_history();
                ?>
                <div class="ali-dash-grid-stats">
                    <div class="ali-stat-card">
                        <div class="ali-stat-label">ИКС (Яндекс)</div>
                        <div class="ali-stat-val"><?php echo $idx_summary['sqi'] ?? '—'; ?></div>
                    </div>
                    <div class="ali-stat-card ya">
                        <div class="ali-stat-label">В поиске</div>
                        <div class="ali-stat-val"><?php echo number_format($idx_summary['searchable_pages_count'] ?? 0); ?></div>
                    </div>
                    <div class="ali-stat-card <?php echo ($idx_summary['excluded_pages_count'] ?? 0) > 0 ? 'goog' : ''; ?>" style="<?php echo ($idx_summary['excluded_pages_count'] ?? 0) > 0 ? 'border-top-color:#d63638;' : ''; ?>">
                        <div class="ali-stat-label">Исключено</div>
                        <div class="ali-stat-val"><?php echo number_format($idx_summary['excluded_pages_count'] ?? 0); ?></div>
                    </div>
                </div>

                <!-- Google Indexing Section -->
                <div class="ali-card" style="padding:20px; margin-bottom: 20px; border-top: 4px solid #4285f4;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px;">
                        <h2 style="margin:0;">🕵️ Массовая проверка индексации в Google</h2>
                        <button id="ali-seo-start-google-check" class="button button-primary" style="background:#4285f4; border-color:#4285f4;">Начать проверку сайта</button>
                    </div>
                    
                    <div id="ali-seo-google-progress-container" style="display:none; margin-bottom:20px; background:#f0f0f1; border-radius:4px; height:20px; overflow:hidden; position:relative;">
                        <div id="ali-seo-google-progress-bar" style="width:0%; height:100%; background:#4285f4; transition:width 0.3s;"></div>
                        <div id="ali-seo-google-progress-text" style="position:absolute; width:100%; text-align:center; top:0; font-size:11px; line-height:20px; color:#000; font-weight:700;">0%</div>
                    </div>

                    <div id="ali-seo-google-stats" style="display:none; grid-template-columns:repeat(4, 1fr); gap:10px; margin-bottom:20px;">
                        <div style="background:#f9f9f9; padding:10px; border-radius:8px; text-align:center;">
                            <div style="font-size:10px; color:#888;">ВСЕГО</div>
                            <div id="google-stat-total" style="font-size:18px; font-weight:700;">0</div>
                        </div>
                        <div style="background:#f9f9f9; padding:10px; border-radius:8px; text-align:center;">
                            <div style="font-size:10px; color:#888;">В ИНДЕКСЕ</div>
                            <div id="google-stat-indexed" style="font-size:18px; font-weight:700; color:#27ae60;">0</div>
                        </div>
                        <div style="background:#f9f9f9; padding:10px; border-radius:8px; text-align:center;">
                            <div style="font-size:10px; color:#888;">НЕ В ИНДЕКСЕ</div>
                            <div id="google-stat-not-indexed" style="font-size:18px; font-weight:700; color:#d63638;">0</div>
                        </div>
                        <div style="background:#f9f9f9; padding:10px; border-radius:8px; text-align:center;">
                            <div style="font-size:10px; color:#888;">ОШИБКИ</div>
                            <div id="google-stat-errors" style="font-size:18px; font-weight:700; color:#666;">0</div>
                        </div>
                    </div>

                    <div id="ali-seo-google-results-container" style="display:none;">
                        <h3 style="font-size:13px;">⚠️ Страницы вне индекса Google</h3>
                        <table class="ali-dash-table" id="ali-seo-google-results-table">
                            <thead>
                                <tr>
                                    <th>URL Страницы</th>
                                    <th>Статус Google</th>
                                    <th>Причина</th>
                                    <th style="text-align:right;">Действия</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>

                <!-- Yandex Indexing Section -->
                <div class="ali-card" style="padding:20px; margin-bottom: 20px; border-top: 4px solid #ff0000;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px;">
                        <h2 style="margin:0;">🕵️ Мониторинг важных страниц в Яндексе</h2>
                        <button id="ali-seo-start-yandex-check" class="button button-primary" style="background:#ff0000; border-color:#ff0000;">Начать проверку сайта</button>
                    </div>
                    
                    <div id="ali-seo-yandex-progress-container" style="display:none; margin-bottom:20px; background:#f0f0f1; border-radius:4px; height:20px; overflow:hidden; position:relative;">
                        <div id="ali-seo-yandex-progress-bar" style="width:0%; height:100%; background:#ff0000; transition:width 0.3s;"></div>
                        <div id="ali-seo-yandex-progress-text" style="position:absolute; width:100%; text-align:center; top:0; font-size:11px; line-height:20px; color:#000; font-weight:700;">0%</div>
                    </div>

                    <div id="ali-seo-yandex-stats" style="display:none; grid-template-columns:repeat(4, 1fr); gap:10px; margin-bottom:20px;">
                        <div style="background:#f9f9f9; padding:10px; border-radius:8px; text-align:center;">
                            <div style="font-size:10px; color:#888;">ВСЕГО</div>
                            <div id="yandex-stat-total" style="font-size:18px; font-weight:700;">0</div>
                        </div>
                        <div style="background:#f9f9f9; padding:10px; border-radius:8px; text-align:center;">
                            <div style="font-size:10px; color:#888;">В ИНДЕКСЕ</div>
                            <div id="yandex-stat-indexed" style="font-size:18px; font-weight:700; color:#27ae60;">0</div>
                        </div>
                        <div style="background:#f9f9f9; padding:10px; border-radius:8px; text-align:center;">
                            <div style="font-size:10px; color:#888;">НЕ В ИНДЕКСЕ</div>
                            <div id="yandex-stat-not-indexed" style="font-size:18px; font-weight:700; color:#d63638;">0</div>
                        </div>
                        <div style="background:#f9f9f9; padding:10px; border-radius:8px; text-align:center;">
                            <div style="font-size:10px; color:#888;">ОШИБКИ</div>
                            <div id="yandex-stat-errors" style="font-size:18px; font-weight:700; color:#666;">0</div>
                        </div>
                    </div>

                    <div id="ali-seo-yandex-results-container" style="display:none;">
                        <h3 style="font-size:13px;">⚠️ Проблемные страницы в Яндексе</h3>
                        <table class="ali-dash-table" id="ali-seo-yandex-results-table">
                            <thead>
                                <tr>
                                    <th>URL Страницы</th>
                                    <th>Статус Яндекса</th>
                                    <th>Код</th>
                                    <th>Обход</th>
                                    <th style="text-align:right;">Действия</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>

                <div class="ali-card" style="padding:20px; margin-bottom: 20px;">
                    <h2>История индексирования (Тренды)</h2>
                    <table class="ali-dash-table">
                        <thead><tr><th>Статус</th><th>Динамика (30д)</th><th style="text-align:right;">Текущее кол-во</th></tr></thead>
                        <tbody>
                            <?php 
                            $status_map = [
                                'HTTP_2XX' => '✅ Доступны (200 OK)',
                                'HTTP_3XX' => '↪️ Редиректы (3xx)',
                                'HTTP_4XX' => '🚫 Ошибки 4xx (Не найдено)',
                                'HTTP_5XX' => '🔥 Ошибки 5xx (Сервер)',
                            ];
                            foreach ($status_map as $key => $label) : 
                                $history = $idx_history[$key] ?? [];
                                $current = !empty($history) ? end($history)['value'] : 0;
                                ?>
                                <tr>
                                    <td><?php echo $label; ?></td>
                                    <td><?php echo $this->render_mini_chart($history); ?></td>
                                    <td style="text-align:right; font-weight:700;"><?php echo number_format($current); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="ali-dash-main-grid">
                    <div class="ali-card" style="padding:20px;">
                        <h2>Причины исключения из поиска</h2>
                        <table class="ali-dash-table">
                            <thead><tr><th>Причина</th><th style="text-align:right;">Страниц</th></tr></thead>
                            <tbody>
                                <?php foreach ($causes as $c) : ?>
                                    <tr>
                                        <td><?php echo $this->translate_ya_problem($c['cause']); ?></td>
                                        <td style="text-align:right; font-weight:700;"><?php echo number_format($c['count']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="ali-card" style="padding:20px;">
                        <h2>Примеры ошибок индексации (4xx/5xx)</h2>
                        <?php 
                        $real_errors = array_filter($excluded, fn($p) => (int)$p['code'] >= 400);
                        if (!empty($real_errors)) : ?>
                            <table class="ali-dash-table">
                                <thead><tr><th>URL Страницы</th><th style="text-align:center;">Код</th></tr></thead>
                                <tbody>
                                    <?php foreach ($real_errors as $p) : 
                                        $is_404 = ($p['code'] == 404);
                                        ?>
                                        <tr>
                                            <td style="max-width:300px; overflow:hidden; text-overflow:ellipsis;"><a href="<?php echo esc_url($p['url']); ?>" target="_blank" style="font-family:monospace; font-size:11px; <?php echo $is_404 ? 'color:#d63638;' : ''; ?>"><?php echo esc_html($p['url']); ?></a></td>
                                            <td style="text-align:center;"><span class="ali-prob-badge" style="<?php echo $is_404 ? 'background:#d63638; color:#fff;' : 'background:#eee; color:#666;'; ?>"><?php echo $p['code']; ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php else : ?><div class="ali-status-ok-box">✅ Критичных ошибок не найдено.</div><?php endif; ?>
                    </div>
                </div>
            <?php elseif ($current_tab === 'dynamics_query' || $current_tab === 'dynamics_url') : 
                $type = ($current_tab === 'dynamics_url') ? 'URL' : 'QUERY';
                $title = ($type === 'URL') ? 'Тренд страниц (Яндекс)' : 'Тренд запросов (Яндекс)';
                $history_data = $yandex->get_analytics_history(50, $type);
                ?>
                <div class="ali-card" style="padding:20px;">
                    <h2><?php echo $title; ?> (ТОП-50 за 14 дней)</h2>
                    <table class="ali-dash-table">
                        <thead>
                            <tr>
                                <th><?php echo ($type === 'URL') ? 'Страница' : 'Поисковый запрос'; ?></th>
                                <th>Динамика</th>
                                <th style="text-align:center;">Было</th>
                                <th style="text-align:center;">Стало</th>
                                <th style="text-align:center;">Изм.</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($history_data as $item) : 
                                $diff = $item['prev_pos'] - $item['current_pos'];
                                $diff_html = '';
                                if ($diff > 0) $diff_html = '<span style="color:#27ae60;">+'.round($diff,1).' ↑</span>';
                                elseif ($diff < 0) $diff_html = '<span style="color:#d63638;">'.round($diff,1).' ↓</span>';
                                else $diff_html = '<span style="color:#999;">—</span>';
                                ?>
                                <tr>
                                    <td style="font-weight:700; max-width: 400px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                        <?php if ($type === 'URL') : ?>
                                            <a href="<?php echo esc_url($item['target']); ?>" target="_blank" title="<?php echo esc_attr($item['target']); ?>"><?php echo esc_html(parse_url($item['target'], PHP_URL_PATH)); ?></a>
                                            <div style="font-size:9px; color:#aaa; font-weight:normal;">🔑 <?php echo esc_html($item['complementary']); ?></div>
                                        <?php else : ?>
                                            <?php echo esc_html($item['target']); ?>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo $this->render_mini_chart($item['history'], true); ?></td>
                                    <td style="text-align:center; color:#888;"><?php echo $item['prev_pos']; ?></td>
                                    <td style="text-align:center; font-weight:700; font-size:14px;"><?php echo $item['current_pos']; ?></td>
                                    <td style="text-align:center; font-weight:700;"><?php echo $diff_html; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else : 
                // ГЛАВНАЯ ВКЛАДКА
                $low_ctr_google = []; $top_queries_google = [];
                $genai_summary = ['clicks' => 0, 'impressions' => 0, 'ctr' => 0];
                $genai_pages = [];
                try { $low_ctr_google = $gsc->get_low_ctr_pages(6); } catch (Exception $e) {}
                try { $top_queries_google = $gsc->get_top_queries(8); } catch (Exception $e) {}
                try { $genai_summary = $gsc->get_generative_ai_summary(30); } catch (Exception $e) {}
                try { $genai_pages = $gsc->get_generative_ai_pages(15, 30); } catch (Exception $e) {}

                $ya_problems = null; $low_ctr_yandex = []; $top_queries_yandex = []; $recent_links = []; $broken_pages = [];
                $detailed_analytics = [];
                try { $ya_problems = $yandex->get_site_diagnostics(); } catch (Exception $e) {}
                try { $low_ctr_yandex = $yandex->get_site_low_ctr_pages(6); } catch (Exception $e) {}
                try { $top_queries_yandex = $yandex->get_top_queries(8); } catch (Exception $e) {}
                try { $recent_links = $yandex->get_recent_links(8); } catch (Exception $e) {}
                try { $broken_pages = $yandex->get_broken_pages_samples(); } catch (Exception $e) {}
                try { $detailed_analytics = $yandex->get_detailed_query_analytics(10); } catch (Exception $e) {}

                $search_data = null;
                try { $search_data = $metrika->get_search_engines_data(30); } catch (Exception $e) {}
                ?>
                <!-- СТАТИСТИКА -->
                <div class="ali-dash-grid-stats">
                    <div class="ali-stat-card ya">
                        <div class="ali-stat-label">Яндекс Поиск (30д)</div>
                        <div class="ali-stat-val"><?php echo number_format($search_data['yandex'] ?? 0); ?></div>
                        <div class="ali-stat-footer">визитов из поиска</div>
                    </div>
                    <div class="ali-stat-card goog">
                        <div class="ali-stat-label">Google Поиск (30д)</div>
                        <div class="ali-stat-val"><?php echo number_format($search_data['google'] ?? 0); ?></div>
                        <div class="ali-stat-footer">визитов из поиска</div>
                    </div>
                    <div class="ali-stat-card ratio">
                        <div class="ali-stat-label">Доля рынка</div>
                        <?php 
                        $total = ($search_data['yandex'] ?? 0) + ($search_data['google'] ?? 0);
                        $ya_p = $total > 0 ? round(($search_data['yandex'] / $total) * 100) : 0;
                        $go_p = 100 - $ya_p;
                        ?>
                        <div class="ali-stat-val"><?php echo $ya_p; ?>% / <?php echo $go_p; ?>%</div>
                    </div>
                    <div class="ali-stat-card goog" style="border-top-color:#FF6B00;">
                        <div class="ali-stat-label">🤖 Google AI Overviews (30д)</div>
                        <div class="ali-stat-val"><?php echo number_format($genai_summary['clicks'] ?? 0); ?></div>
                        <div class="ali-stat-footer"><?php echo number_format($genai_summary['impressions'] ?? 0); ?> показов · CTR <?php echo esc_html($genai_summary['ctr'] ?? 0); ?>%</div>
                    </div>
                </div>

                <div class="ali-dash-main-grid">
                    <!-- ТОП ЗАПРОСОВ GOOGLE -->
                    <div class="ali-card ali-collapsible ali-card-closed">
                        <div class="ali-card-header"><span class="ali-toggle-icon">▶</span>🔑 <h2>ТОП запросов (Google) <small>(<?php echo count($top_queries_google); ?>)</small></h2></div>
                        <div class="ali-card-body">
                            <table class="ali-dash-table">
                                <thead><tr><th>Запрос</th><th>Клики</th><th>CTR</th><th>Поз.</th></tr></thead>
                                <tbody>
                                    <?php foreach ($top_queries_google as $q) : ?>
                                        <tr><td><?php echo esc_html($q['query']); ?></td><td><?php echo $q['clicks']; ?></td><td><?php echo $q['ctr']; ?>%</td><td><?php echo $q['pos']; ?></td></tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- ТОП ЗАПРОСОВ ЯНДЕКС -->
                    <div class="ali-card ali-collapsible ali-card-closed">
                        <div class="ali-card-header"><span class="ali-toggle-icon">▶</span>🔑 <h2>ТОП запросов (Яндекс) <small>(<?php echo count($top_queries_yandex); ?>)</small></h2></div>
                        <div class="ali-card-body">
                            <table class="ali-dash-table">
                                <thead><tr><th>Запрос</th><th>Клики</th><th>Пок.</th><th>Поз.</th></tr></thead>
                                <tbody>
                                    <?php foreach ($top_queries_yandex as $q) : ?>
                                        <tr><td><?php echo esc_html($q['query']); ?></td><td><?php echo $q['clicks']; ?></td><td><?php echo number_format($q['impr']); ?></td><td><?php echo $q['pos']; ?></td></tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- МОНИТОРИНГ СТРАНИЦ ЯНДЕКС -->
                    <div class="ali-card ali-collapsible ali-card-closed">
                        <div class="ali-card-header"><span class="ali-toggle-icon">▶</span>📄 <h2>Мониторинг страниц (Яндекс) <small>(<?php echo count($detailed_analytics); ?>)</small></h2></div>
                        <div class="ali-card-body">
                            <?php if (!empty($detailed_analytics)) : ?>
                                <table class="ali-dash-table">
                                    <thead><tr><th>Страница и ТОП запрос</th><th style="text-align:right;">Кл.</th><th style="text-align:right;">Пок.</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($detailed_analytics as $item) : ?>
                                            <tr>
                                                <td>
                                                    <a href="<?php echo esc_url($item['url']); ?>" target="_blank" style="font-weight:700; font-size:11px;"><?php echo esc_html(parse_url($item['url'], PHP_URL_PATH)); ?></a>
                                                    <div style="font-size:10px; color:#999; margin-top:2px;">🔑 <?php echo esc_html($item['query']); ?></div>
                                                </td>
                                                <td style="text-align:right; font-weight:700;"><?php echo $item['clicks']; ?></td>
                                                <td style="text-align:right; color:#888;"><?php echo number_format($item['impr']); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php else : ?><div class="ali-no-data">Данные мониторинга пока недоступны.</div><?php endif; ?>
                        </div>
                    </div>

                    <!-- ТОЧКИ РОСТА ЯНДЕКС -->
                    <div class="ali-card ali-collapsible ali-card-closed">
                        <div class="ali-card-header"><span class="ali-toggle-icon">▶</span>🚀 <h2>Точки роста (Яндекс: Запросы) <small>(<?php echo count($low_ctr_yandex); ?>)</small></h2></div>
                        <div class="ali-card-body">
                            <table class="ali-dash-table">
                                <thead><tr><th>Запрос</th><th>Показы</th><th>CTR</th></tr></thead>
                                <tbody>
                                    <?php foreach ($low_ctr_yandex as $q) : ?>
                                        <tr><td><?php echo esc_html($q['query']); ?></td><td><?php echo number_format($q['impr']); ?></td><td class="ali-status-bad"><?php echo $q['ctr']; ?>%</td></tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- ВНЕШНИЕ ССЫЛКИ -->
                    <div class="ali-card ali-collapsible ali-card-closed">
                        <div class="ali-card-header"><span class="ali-toggle-icon">▶</span>🔗 <h2>Новые ссылки (Яндекс) <small>(<?php echo count($recent_links); ?>)</small></h2></div>
                        <div class="ali-card-body">
                            <?php if (!empty($recent_links)) : ?>
                                <ul class="ali-links-list">
                                    <?php foreach ($recent_links as $link) : ?>
                                        <li>
                                            <div class="ali-link-source">от: <a href="<?php echo esc_url($link['source_url']); ?>" target="_blank" title="<?php echo esc_attr($link['source_url']); ?>"><?php echo esc_html(parse_url($link['source_url'], PHP_URL_HOST)); ?></a></div>
                                            <div class="ali-link-dest">на: <span><?php echo esc_html(parse_url($link['destination_url'], PHP_URL_PATH)); ?></span></div>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else : ?><div class="ali-no-data">Новых внешних ссылок пока не обнаружено.</div><?php endif; ?>
                        </div>
                    </div>

                    <!-- БИТЫЕ ВНЕШНИЕ ССЫЛКИ (404) -->
                    <div class="ali-card ali-collapsible ali-card-closed">
                        <?php $only_404 = array_filter($broken_pages, fn($p) => $p['code'] == 404); ?>
                        <div class="ali-card-header"><span class="ali-toggle-icon">▶</span>🚫 <h2>Битые внешние ссылки (404) <small>(<?php echo count($only_404); ?>)</small></h2></div>
                        <div class="ali-card-body">
                            <?php if (!empty($only_404)) : ?>
                                <table class="ali-dash-table">
                                    <thead><tr><th>Страница (404)</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($only_404 as $p) : ?>
                                            <tr><td><a href="<?php echo esc_url($p['url']); ?>" target="_blank" style="font-family:monospace; font-size:11px;"><?php echo esc_html($p['url']); ?></a></td></tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php else : ?><div class="ali-status-ok-box">✅ Битых ссылок не обнаружено.</div><?php endif; ?>
                        </div>
                    </div>

                    <!-- СТРАНИЦЫ В GOOGLE AI OVERVIEWS / AI MODE -->
                    <div class="ali-card ali-collapsible ali-card-closed">
                        <div class="ali-card-header"><span class="ali-toggle-icon">▶</span>🤖 <h2>Google AI Overviews / AI Mode <small>(<?php echo count($genai_pages); ?>)</small></h2></div>
                        <div class="ali-card-body">
                            <?php if (!empty($genai_pages)) : ?>
                                <table class="ali-dash-table">
                                    <thead><tr><th>Страница</th><th>Клики</th><th>Показы</th><th>CTR</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($genai_pages as $gp) :
                                            $gp_path = wp_parse_url($gp['url'], PHP_URL_PATH) ?: $gp['url'];
                                        ?>
                                            <tr>
                                                <td><a href="<?php echo esc_url($gp['url']); ?>" target="_blank" title="<?php echo esc_attr($gp['url']); ?>"><?php echo esc_html(mb_strimwidth($gp_path, 0, 55, '...')); ?></a></td>
                                                <td><strong><?php echo number_format($gp['clicks']); ?></strong></td>
                                                <td><?php echo number_format($gp['impressions']); ?></td>
                                                <td><?php echo esc_html($gp['ctr']); ?>%</td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php else : ?>
                                <div class="ali-status-ok-box">Пока нет данных по показам в AI Overviews / AI Mode за последние 30 дней (данные обновляются из GSC API с <code>scope: generativeAi</code>).</div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- ДИАГНОСТИКА ЯНДЕКСА -->
                    <div class="ali-card ali-collapsible ali-card-closed">
                        <div class="ali-card-header"><span class="ali-toggle-icon">▶</span>🛠 <h2>Диагностика Яндекса</h2></div>
                        <div class="ali-card-body">
                            <?php 
                            $has_real_problems = false;
                            if (!empty($ya_problems)) {
                                foreach ($ya_problems as $level => $codes) {
                                    if (empty($codes) || $codes === 'ABSENT') continue;
                                    foreach ((array)$codes as $code) { if ($code !== 'ABSENT') { $has_real_problems = true; break 2; } }
                                }
                            }
                            if ($has_real_problems) : ?>
                                <div class="ali-status-error-box"><span style="font-size: 20px;">⚠️</span> Есть проблемы. <a href="https://webmaster.yandex.ru/" target="_blank">Открыть Вебмастер</a></div>
                            <?php else : ?><div class="ali-status-ok-box">✅ Ошибок не обнаружено.</div><?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <script>
            jQuery(document).ready(function($) {
                $('.ali-card.ali-collapsible .ali-card-header').css('cursor', 'pointer').on('click', function() {
                    var $card = $(this).closest('.ali-card');
                    $card.toggleClass('ali-card-closed');
                    var $icon = $(this).find('.ali-toggle-icon');
                    $icon.text($card.hasClass('ali-card-closed') ? '▶' : '▼');
                });

                // Global Nonce
                var aliSeoNonce = '<?php echo wp_create_nonce("ali_seo_bar"); ?>';

                // Initial Load
                function loadSavedData() {
                    $.post(ajaxurl, {
                        action: 'ali_seo_get_indexing_data',
                        nonce: aliSeoNonce
                    }, function(response) {
                        if (response.success) {
                            // Google
                            Object.keys(response.data.google).forEach(function(url) {
                                var res = response.data.google[url];
                                if (!res.is_indexed || res.ignored) {
                                    addGoogleResultRow(url, res);
                                }
                            });
                            // Yandex
                            Object.keys(response.data.yandex).forEach(function(url) {
                                var res = response.data.yandex[url];
                                if (!res.is_indexed || res.ignored) {
                                    addYandexResultRow(url, res);
                                }
                            });
                        }
                    });
                }
                loadSavedData();

                // Google Bulk Check Logic
                var googleCheckRunning = false;
                var googleUrlsQueue = [];
                var googleStats = { total: 0, checked: 0, indexed: 0, notIndexed: 0, errors: 0 };

                $('#ali-seo-start-google-check').on('click', function() {
                    if (googleCheckRunning) return;
                    
                    var $btn = $(this);
                    $btn.prop('disabled', true).text('⏳ Получение списка URL...');
                    
                    $('#ali-seo-google-progress-container').show();
                    $('#ali-seo-google-stats').css('display', 'grid');
                    $('#ali-seo-google-results-table tbody').empty();

                    // Reset stats
                    googleStats = { total: 0, checked: 0, indexed: 0, notIndexed: 0, errors: 0 };
                    updateGoogleUI();

                    // Step 1: Get all URLs
                    $.post(ajaxurl, {
                        action: 'ali_seo_bulk_check_google',
                        nonce: aliSeoNonce
                    }, function(response) {
                        if (response.success) {
                            googleUrlsQueue = response.data.urls;
                            googleStats.total = response.data.total;
                            updateGoogleUI();
                            
                            $btn.text('🚀 Проверка...');
                            googleCheckRunning = true;
                            processGoogleQueue();
                        } else {
                            alert('Ошибка: ' + response.data);
                            $btn.prop('disabled', false).text('Начать проверку сайта');
                        }
                    });
                });

                function processGoogleQueue() {
                    if (googleUrlsQueue.length === 0) {
                        googleCheckRunning = false;
                        $('#ali-seo-start-google-check').prop('disabled', false).text('Проверка завершена ✅');
                        return;
                    }

                    var batch = googleUrlsQueue.splice(0, 2);
                    
                    $.post(ajaxurl, {
                        action: 'ali_seo_bulk_check_google',
                        nonce: aliSeoNonce,
                        urls: batch
                    }, function(response) {
                        if (response.success) {
                            Object.keys(response.data).forEach(function(url) {
                                var res = response.data[url];
                                googleStats.checked++;
                                
                                if (res.verdict === 'ERROR') {
                                    googleStats.errors++;
                                } else if (res.is_indexed) {
                                    googleStats.indexed++;
                                } else {
                                    googleStats.notIndexed++;
                                    addGoogleResultRow(url, res);
                                }
                            });
                        } else {
                            googleStats.checked += batch.length;
                            googleStats.errors += batch.length;
                        }

                        updateGoogleUI();
                        setTimeout(processGoogleQueue, 500);
                    });
                }

                function updateGoogleUI() {
                    var progress = googleStats.total > 0 ? Math.round((googleStats.checked / googleStats.total) * 100) : 0;
                    $('#ali-seo-google-progress-bar').css('width', progress + '%');
                    $('#ali-seo-google-progress-text').text(progress + '% (' + googleStats.checked + ' / ' + googleStats.total + ')');
                    
                    $('#google-stat-total').text(googleStats.total);
                    $('#google-stat-indexed').text(googleStats.indexed);
                    $('#google-stat-not-indexed').text(googleStats.notIndexed);
                    $('#google-stat-errors').text(googleStats.errors);

                    if (googleStats.notIndexed > 0 || $('#ali-seo-google-results-table tbody tr').length > 0) {
                        $('#ali-seo-google-results-container').show();
                    }
                }

                function addGoogleResultRow(url, res) {
                    var $oldRow = $('#ali-seo-google-results-table tr[data-url="' + url + '"]');
                    if ($oldRow.length) $oldRow.remove();

                    var path = url.replace(/^(?:\/\/|[^\/]+)*\//, '/');
                    var ignoredClass = res.ignored ? 'ali-row-ignored' : '';
                    var ignoreText = res.ignored ? '🔄 Восстановить' : '🚫 Исключить';
                    
                    var html = '<tr data-url="' + url + '" class="' + ignoredClass + '">' +
                        '<td><a href="' + url + '" target="_blank" style="font-family:monospace; font-size:11px;">' + path + '</a></td>' +
                        '<td><span class="ali-prob-badge" style="background:#fff5f5; color:#d63638; border:1px solid #f8d7da;">' + res.verdict + '</span></td>' +
                        '<td style="font-size:10px; color:#666;">' + res.coverage_state + '</td>' +
                        '<td style="text-align:right;">' +
                            '<button class="ali-recheck-btn" data-url="' + url + '" data-type="google" title="Перепроверить">🔄</button>' +
                            '<button class="ali-ignore-btn" data-url="' + url + '" title="В черный список">' + ignoreText + '</button>' +
                        '</td>' +
                        '</tr>';
                    $('#ali-seo-google-results-table tbody').append(html);
                    $('#ali-seo-google-results-container').show();
                }

                // Yandex Bulk Check Logic
                var yandexCheckRunning = false;
                var yandexUrlsQueue = [];
                var yandexStats = { total: 0, checked: 0, indexed: 0, notIndexed: 0, errors: 0 };

                $('#ali-seo-start-yandex-check').on('click', function() {
                    if (yandexCheckRunning) return;
                    
                    var $btn = $(this);
                    $btn.prop('disabled', true).text('⏳ Получение списка URL...');
                    
                    $('#ali-seo-yandex-progress-container').show();
                    $('#ali-seo-yandex-stats').css('display', 'grid');
                    $('#ali-seo-yandex-results-table tbody').empty();

                    // Reset stats
                    yandexStats = { total: 0, checked: 0, indexed: 0, notIndexed: 0, errors: 0 };
                    updateYandexUI();

                    // Step 1: Get all URLs
                    $.post(ajaxurl, {
                        action: 'ali_seo_bulk_check_yandex',
                        nonce: aliSeoNonce
                    }, function(response) {
                        if (response.success) {
                            yandexUrlsQueue = response.data.urls;
                            yandexStats.total = response.data.total;
                            updateYandexUI();
                            
                            $btn.text('🚀 Проверка...');
                            yandexCheckRunning = true;
                            processYandexQueue();
                        } else {
                            alert('Ошибка: ' + response.data);
                            $btn.prop('disabled', false).text('Начать проверку сайта');
                        }
                    });
                });

                function processYandexQueue() {
                    if (yandexUrlsQueue.length === 0) {
                        yandexCheckRunning = false;
                        $('#ali-seo-start-yandex-check').prop('disabled', false).text('Проверка завершена ✅');
                        return;
                    }

                    var batch = yandexUrlsQueue.splice(0, 1);
                    
                    $.post(ajaxurl, {
                        action: 'ali_seo_bulk_check_yandex',
                        nonce: aliSeoNonce,
                        urls: batch
                    }, function(response) {
                        if (response.success) {
                            Object.keys(response.data).forEach(function(url) {
                                var res = response.data[url];
                                yandexStats.checked++;
                                
                                if (res.is_indexed) {
                                    yandexStats.indexed++;
                                } else {
                                    yandexStats.notIndexed++;
                                    addYandexResultRow(url, res);
                                }
                            });
                        } else {
                            yandexStats.checked += batch.length;
                            yandexStats.errors += batch.length;
                        }

                        updateYandexUI();
                        setTimeout(processYandexQueue, 1000);
                    });
                }

                function updateYandexUI() {
                    var progress = yandexStats.total > 0 ? Math.round((yandexStats.checked / yandexStats.total) * 100) : 0;
                    $('#ali-seo-yandex-progress-bar').css('width', progress + '%');
                    $('#ali-seo-yandex-progress-text').text(progress + '% (' + yandexStats.checked + ' / ' + yandexStats.total + ')');
                    
                    $('#yandex-stat-total').text(yandexStats.total);
                    $('#yandex-stat-indexed').text(yandexStats.indexed);
                    $('#yandex-stat-not-indexed').text(yandexStats.notIndexed);
                    $('#yandex-stat-errors').text(yandexStats.errors);

                    if (yandexStats.notIndexed > 0 || $('#ali-seo-yandex-results-table tbody tr').length > 0) {
                        $('#ali-seo-yandex-results-container').show();
                    }
                }

                function addYandexResultRow(url, res) {
                    var $oldRow = $('#ali-seo-yandex-results-table tr[data-url="' + url + '"]');
                    if ($oldRow.length) $oldRow.remove();

                    var path = url.replace(/^(?:\/\/|[^\/]+)*\//, '/');
                    var ignoredClass = res.ignored ? 'ali-row-ignored' : '';
                    var ignoreText = res.ignored ? '🔄 Восстановить' : '🚫 Исключить';

                    var html = '<tr data-url="' + url + '" class="' + ignoredClass + '">' +
                        '<td><a href="' + url + '" target="_blank" style="font-family:monospace; font-size:11px;">' + path + '</a></td>' +
                        '<td><span class="ali-prob-badge" style="background:#fff5f5; color:#d63638; border:1px solid #f8d7da;">' + res.status_text + '</span></td>' +
                        '<td>' + res.http_code + '</td>' +
                        '<td style="font-size:10px; color:#666;">' + res.last_access + '</td>' +
                        '<td style="text-align:right;">' +
                            '<button class="ali-recheck-btn" data-url="' + url + '" data-type="yandex" title="Перепроверить">🔄</button>' +
                            '<button class="ali-ignore-btn" data-url="' + url + '" title="В черный список">' + ignoreText + '</button>' +
                        '</td>' +
                        '</tr>';
                    $('#ali-seo-yandex-results-table tbody').append(html);
                    $('#ali-seo-yandex-results-container').show();
                }

                // Actions handlers
                $(document).on('click', '.ali-ignore-btn', function() {
                    var $btn = $(this);
                    var url = $btn.data('url');
                    var $row = $btn.closest('tr');
                    
                    $btn.prop('disabled', true).text('⏳');
                    
                    $.post(ajaxurl, {
                        action: 'ali_seo_toggle_ignore',
                        url: url,
                        nonce: aliSeoNonce
                    }, function(response) {
                        if (response.success) {
                            if (response.data.ignored === 'yes') {
                                $row.addClass('ali-row-ignored');
                                $btn.text('🔄 Восстановить');
                            } else {
                                $row.removeClass('ali-row-ignored');
                                $btn.text('🚫 Исключить');
                            }
                        }
                        $btn.prop('disabled', false);
                    });
                });

                $(document).on('click', '.ali-recheck-btn', function() {
                    var $btn = $(this);
                    var url = $btn.data('url');
                    var type = $btn.data('type');
                    var action = (type === 'google') ? 'ali_seo_bulk_check_google' : 'ali_seo_bulk_check_yandex';
                    
                    $btn.addClass('ali-spinning');
                    
                    $.post(ajaxurl, {
                        action: action,
                        nonce: aliSeoNonce,
                        urls: [url]
                    }, function(response) {
                        $btn.removeClass('ali-spinning');
                        if (response.success) {
                            var res = response.data[url];
                            if (res.is_indexed) {
                                $btn.closest('tr').fadeOut(function() { $(this).remove(); });
                            } else {
                                if (type === 'google') addGoogleResultRow(url, res);
                                else addYandexResultRow(url, res);
                            }
                        }
                    });
                });
            });
            </script>

            <style>
                .ali-seo-dashboard { margin-top: 20px; font-family: -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; }
                .ali-dash-title { font-size: 22px; font-weight: 800; color: #1d2327; margin-bottom: 25px; }
                .ali-dash-grid-stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px; margin-bottom: 30px; }
                .ali-stat-card { background: #fff; border-radius: 12px; padding: 20px; border: 1px solid #e1e1e1; box-shadow: 0 2px 10px rgba(0,0,0,0.03); }
                .ali-stat-card.ya { border-top: 4px solid #ff0000; }
                .ali-stat-card.goog { border-top: 4px solid #4285f4; }
                .ali-stat-card.ratio { border-top: 4px solid #27ae60; }
                .ali-stat-label { font-size: 10px; color: #888; text-transform: uppercase; font-weight: 700; letter-spacing: 0.5px; }
                .ali-stat-val { font-size: 26px; font-weight: 800; color: #1d2327; margin: 8px 0; }
                .ali-stat-footer { font-size: 11px; color: #999; }
                .ali-dash-main-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
                .ali-card { background: #fff; border-radius: 12px; border: 1px solid #e1e1e1; overflow: hidden; display: flex; flex-direction: column; transition: all 0.3s ease; margin-bottom: 20px;}
                .ali-card.ali-card-closed { height: fit-content; }
                .ali-card.ali-card-closed .ali-card-body { display: none; }
                .ali-card-header { padding: 12px 15px; background: #fcfcfc; border-bottom: 1px solid #eee; display: flex; align-items: center; gap: 10px; user-select: none; }
                .ali-card-header h2 { margin: 0; font-size: 14px; font-weight: 700; }
                .ali-card-header h2 small { font-size: 11px; color: #aaa; font-weight: normal; margin-left: 5px; }
                .ali-toggle-icon { font-size: 10px; color: #ccc; width: 15px; }
                .ali-card-header:hover .ali-toggle-icon { color: #2271b1; }
                .ali-card-body { padding: 15px; flex: 1; }
                .ali-dash-table { width: 100%; border-collapse: collapse; font-size: 12px; }
                .ali-dash-table th { text-align: left; color: #aaa; padding-bottom: 10px; font-weight: 600; text-transform: uppercase; font-size: 10px; }
                .ali-dash-table td { padding: 10px 0; border-bottom: 1px solid #f9f9f9; }
                .ali-dash-table a { color: #2271b1; text-decoration: none; font-weight: 500; }
                .ali-status-bad { color: #d63638; font-weight: 800; }
                .ali-status-ok-box { padding: 15px; text-align: center; background: #edfaef; color: #00a32a; border-radius: 8px; font-weight: 700; font-size: 13px; }
                .ali-status-error-box { padding: 15px; text-align: center; background: #fff5f5; color: #d63638; border-radius: 8px; border: 1px solid #f8d7da; font-weight: 700; font-size: 13px; }
                .ali-no-data { text-align: center; padding: 20px; color: #999; font-style: italic; font-size: 12px; }
                .ali-links-list { list-style: none; margin: 0; padding: 0; }
                .ali-links-list li { padding: 10px; border-bottom: 1px solid #eee; font-size: 11px; }
                .ali-link-source a { font-weight: 700; color: #2271b1; }
                .ali-link-dest { color: #999; margin-top: 3px; }
                .ali-link-dest span { color: #666; font-family: monospace; }
                .ali-txt-bold { font-weight: 700; color: #333; }
                
                /* Action buttons */
                .ali-recheck-btn, .ali-ignore-btn { 
                    border: 1px solid #ddd; background: #fff; border-radius: 4px; padding: 2px 8px; font-size: 11px; cursor: pointer; transition: all 0.2s;
                    margin-left: 5px;
                }
                .ali-recheck-btn:hover { background: #f0f0f1; border-color: #999; }
                .ali-ignore-btn:hover { background: #fff5f5; border-color: #d63638; color: #d63638; }
                .ali-row-ignored { opacity: 0.5; background: #f9f9f9 !important; }
                .ali-row-ignored .ali-prob-badge { filter: grayscale(1); opacity: 0.5; }
                
                @keyframes ali-spin { 100% { transform: rotate(360deg); } }
                .ali-spinning { animation: ali-spin 1s linear infinite; display: inline-block; }
            </style>
        </div>
        <?php
    }
}
