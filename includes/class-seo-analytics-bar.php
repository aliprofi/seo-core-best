<?php
/**
 * Analytics Bar — SEO Diagnostic Tool (Google focus)
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Seo_Core_Analytics_Bar {

    public function __construct() {
        if ( ! Seo_Core_Options::get( 'enable_analytics_bar', 1 ) ) {
            return;
        }
        add_action( 'admin_bar_menu', array( $this, 'render' ), 100 );
        add_action( 'wp_footer', array( $this, 'render_floating_panel' ) );
        add_action( 'admin_footer', array( $this, 'render_floating_panel' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

        add_action( 'wp_ajax_ali_seo_bar_data', array( $this, 'ajax_data' ) );
        add_action( 'wp_ajax_ali_seo_bar_title', array( $this, 'ajax_admin_bar_title' ) );
        add_action( 'wp_ajax_ali_seo_page_keywords', array( $this, 'ajax_page_keywords' ) );
        add_action( 'wp_ajax_ali_seo_yandex_page_data', array( $this, 'ajax_yandex_page_data' ) );
    }

    public function enqueue_assets() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        wp_enqueue_style( 'seo-core-analytics-bar', SEO_CORE_BEST_URL . 'assets/css/analytics-bar.css', array(), SEO_CORE_BEST_VERSION );
        wp_enqueue_script( 'seo-core-analytics-bar', SEO_CORE_BEST_URL . 'assets/js/analytics-bar.js', array( 'jquery', 'jquery-ui-draggable' ), SEO_CORE_BEST_VERSION, true );
        wp_localize_script( 'seo-core-analytics-bar', 'aliSeoBar', array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'ali_seo_bar' ),
        ) );
    }

    private function get_current_page_url() {
        $url = '';
        if ( is_admin() ) {
            if ( isset( $_GET['post'] ) ) $url = get_permalink( (int) $_GET['post'] );
            if ( empty( $url ) ) $url = home_url( '/' );
        } elseif ( is_front_page() ) {
            $url = home_url( '/' );
        } elseif ( is_singular() ) {
            $url = get_permalink();
        } elseif ( is_category() || is_tag() || is_tax() ) {
            $url = get_term_link( get_queried_object() );
        } else {
            global $wp;
            $url = home_url( $wp->request );
        }
        
        if (empty($url)) return '';

        // Очистка от параметров и якорей для точного совпадения в GSC/Яндексе
        return strtok($url, '?#');
    }

    public function render_floating_panel() {
        if ( is_admin() || ! current_user_can( 'manage_options' ) ) return;
        $url = $this->get_current_page_url();
        $title = is_singular() ? 'Эта страница' : 'Архив/Рубрика';
        if ( is_front_page() ) $title = 'Главная';
        ?>

        <div id="ali-seo-floating-panel" class="ali-seo-panel-closed" data-page-url="<?php echo esc_url( $url ); ?>">
            <div id="ali-seo-panel-trigger" title="Google SEO Diagnostic">
                <span class="dashicons dashicons-chart-line"></span>
                <span class="ali-trigger-label">SEO</span>
            </div>
            <div id="ali-seo-panel-content">
                <div class="ali-panel-header">
                    <span class="ali-panel-title">🔍 SEO Диагност</span>
                    <button type="button" id="ali-seo-panel-close">&times;</button>
                </div>
                <div class="ali-panel-body">
                    <div class="ali-bar-periods" style="margin-bottom:15px; display:flex; gap:5px; justify-content:center;">
                        <button class="ali-bar-period-btn" data-days="7">7д</button>
                        <button class="ali-bar-period-btn active" data-days="30">30д</button>
                        <button class="ali-bar-period-btn" data-days="180">180д</button>
                    </div>
                    <div class="ali-panel-loader">⏳ Анализирую...</div>
                    <div id="ali-panel-data-container"></div>
                </div>
                <div class="ali-panel-footer">
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=seo-core-best-analytics' ) ); ?>" target="_blank">Настройки</a>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=seo-core-best-ai&tab=chat' ) ); ?>" target="_blank">SEO Чат</a>
                </div>
            </div>
            <div id="ali-seo-keywords-popup">
                <div class="ali-popup-header"></div>
                <div class="ali-popup-content"><div class="ali-popup-loader">Загрузка...</div><div id="ali-keywords-list"></div></div>
            </div>
        </div>
        <?php
    }

    public function render( $wp_admin_bar ) {
        if ( ! current_user_can( 'manage_options' ) ) return;
        $wp_admin_bar->add_node( array(
            'id'    => 'ali-seo-analytics',
            'title' => $this->get_bar_title(),
            'href'  => admin_url( 'admin.php?page=seo-core-best-analytics' ),
            'meta'  => array(
                'class'              => 'ali-seo-bar-node',
                'data-ali-seo-url'   => $this->get_current_page_url(),
                'data-ali-seo-loaded' => '0',
            ),
        ) );
    }

    private function get_bar_title() {
        return '<span class="ali-seo-bar-title">SEO Core <span class="ali-seo-bar-hint">(загрузить данные)</span></span>';
    }

    private function get_bar_title_with_data( $data ) {
        $parts = array();

        // Google Index status
        $gsc_indexed = false;
        $gsc_dot_color = '#777';
        $gsc_dot_title = 'Google: нет данных';
        if ( ! empty( $data['gsc'] ) && ! empty( $data['gsc']['inspect'] ) ) {
            $gsc_indexed = ! empty( $data['gsc']['inspect']['is_indexed'] );
            $gsc_dot_color = $gsc_indexed ? '#27ae60' : '#d63638'; // Green if indexed, Red if not
            $gsc_dot_title = $gsc_indexed ? 'Страница в индексе Google' : 'Страница НЕ в индексе Google (' . esc_attr( $data['gsc']['inspect']['coverage_state'] ?? '—' ) . ')';
        }
        $parts[] = '<span style="color:#aaa; font-size:11px; font-weight:900; margin-left:2px; vertical-align:middle;">G</span><span class="ali-gsc-index-dot" style="display:inline-block; width:8px; height:8px; border-radius:50%; background:' . $gsc_dot_color . '; margin-left:3px; vertical-align:middle; cursor:help;" title="' . esc_attr($gsc_dot_title) . '"></span>';

        $parts[] = '<span style="color:#666; margin-left:4px; margin-right:4px; vertical-align:middle;">|</span>';

        // Yandex Index status
        $ya_indexed = false;
        $ya_dot_color = '#777';
        $ya_dot_title = 'Яндекс: нет данных';
        if ( ! empty( $data['yandex'] ) && isset( $data['yandex']['is_indexed'] ) ) {
            $ya_indexed = ! empty( $data['yandex']['is_indexed'] );
            $ya_dot_color = $ya_indexed ? '#27ae60' : '#f39c12'; // Green if indexed, Yellow (#f39c12) if not
            $ya_dot_title = $ya_indexed ? 'Страница в индексе Яндекса' : 'Страница НЕ в индексе Яндекса';
        }
        $parts[] = '<span style="color:#ffae00; font-size:11px; font-weight:900; vertical-align:middle;">Y</span><span class="ali-yandex-index-dot" style="display:inline-block; width:8px; height:8px; border-radius:50%; background:' . $ya_dot_color . '; margin-left:3px; vertical-align:middle; cursor:help;" title="' . esc_attr($ya_dot_title) . '"></span>';

        if ( ! empty( $data['gsc'] ) ) {
            $g = $data['gsc'];
            $val_s = 'style="color:#fff; font-weight:bold; font-size:13px; margin-left:4px;"';
            $lab_s = 'style="color:#aaa; font-size:10px; text-transform:uppercase; margin-left:10px;"';
            
            $parts[] = '<span '.$lab_s.'>Клики:</span><span '.$val_s.'>' . number_format($g['clicks']) . '</span>';
            $parts[] = '<span '.$lab_s.'>Показы:</span><span '.$val_s.'>' . number_format($g['impressions']) . '</span>';
            $parts[] = '<span '.$lab_s.'>CTR:</span><span '.$val_s.'>' . $g['ctr'] . '%</span>';
            $parts[] = '<span '.$lab_s.'>Поз:</span><span '.$val_s.'>' . $g['position'] . '</span>';
        }

        if ( ! empty( $data['metrika'] ) ) {
            $m = $data['metrika'];
            $val_m = 'style="color:#fff; font-weight:bold; font-size:13px; margin-left:4px;"';
            $lab_m = 'style="color:#ffae00; font-size:10px; text-transform:uppercase; margin-left:15px;"';
            
            $parts[] = '<span '.$lab_m.'>Ya:</span><span '.$val_m.'>' . $m['yandex_search_visits'] . '</span>';
            $parts[] = '<span style="color:#666; margin-left:5px;">/</span>';
            $parts[] = '<span '.$lab_m.' style="margin-left:5px;">Go:</span><span '.$val_m.'>' . $m['google_search_visits'] . '</span>';
            $parts[] = '<span '.$lab_m.'>Отказы:</span><span '.$val_m.'>' . $m['bounce_rate'] . '%</span>';

            if ( ! empty( $data['yandex'] ) && isset( $data['yandex']['pos'] ) ) {
                $parts[] = '<span '.$lab_m.'>Поз (Ya):</span><span '.$val_m.'>' . $data['yandex']['pos'] . '</span>';
            }
        }
        
        return '<span class="ali-seo-bar-title">' . ( !empty($parts) ? implode('', $parts) : 'SEO Core' ) . '</span>';
    }

    public function render_metrics( $data ) {
        ob_start();
        $gsc = $data['gsc'] ?? null; $ga4 = $data['ga4_page'] ?? null; $yandex = $data['yandex'] ?? null;
        $avg_time = '—';
        if (isset($ga4['avg_time']) && $ga4['avg_time'] > 0) {
            $m = floor($ga4['avg_time'] / 60); $s = $ga4['avg_time'] % 60;
            $avg_time = ($m > 0 ? $m . 'м ' : '') . $s . 'с';
        }
        ?>
        <div class="ali-diag-section">
            <div class="ali-diag-label">📡 Видимость (GSC)</div>
            <div class="ali-diag-grid">
                <div class="ali-diag-item">
                    <div class="ali-diag-val"><?php echo number_format($gsc['clicks'] ?? 0); ?></div>
                    <div class="ali-diag-desc">Клики</div>
                </div>
                <div class="ali-diag-item">
                    <div class="ali-diag-val"><?php echo number_format($gsc['impressions'] ?? 0); ?></div>
                    <div class="ali-diag-desc">Показы</div>
                </div>
                <div class="ali-diag-item">
                    <div class="ali-diag-val"><?php echo ($gsc['ctr'] ?? 0); ?>%</div><div class="ali-diag-desc">CTR</div>
                    <div class="ali-diag-status <?php echo ($gsc['ctr'] > 3) ? 'ali-status-ok' : (($gsc['ctr'] > 1) ? 'ali-status-warn' : 'ali-status-bad'); ?>"><?php echo ($gsc['ctr'] > 3) ? 'Отлично' : (($gsc['ctr'] > 1) ? 'Средне' : 'Низкий'); ?></div>
                </div>
                <div class="ali-diag-item"><div class="ali-diag-val"><?php echo ($gsc['position'] ?? '—'); ?></div><div class="ali-diag-desc">Позиция</div></div>
                <div class="ali-diag-item">
                    <div class="ali-diag-val" style="font-size:14px; font-weight:bold;"><?php 
                        if ( isset( $gsc['inspect'] ) ) {
                            echo $gsc['inspect']['is_indexed'] ? '🟢 Да' : '🔴 Нет';
                        } else {
                            echo '—';
                        }
                    ?></div>
                    <div class="ali-diag-desc">В индексе (Google)</div>
                </div>
                <div class="ali-diag-item">
                    <div class="ali-diag-val" style="font-size:14px; font-weight:bold;"><?php 
                        if ( isset( $yandex['is_indexed'] ) ) {
                            echo $yandex['is_indexed'] ? '🟢 Да' : '🟡 Нет';
                        } else {
                            echo '—';
                        }
                    ?></div>
                    <div class="ali-diag-desc">В индексе (Яндекс)</div>
                </div>
            </div>
        </div>
        <div class="ali-diag-section">
            <div class="ali-diag-label">💎 Качество (GA4)</div>
            <div class="ali-diag-grid">
                <div class="ali-diag-item"><div class="ali-diag-val"><?php echo $avg_time; ?></div><div class="ali-diag-desc">Время</div></div>
                <div class="ali-diag-item"><div class="ali-diag-val"><?php echo ($ga4['eng_rate'] ?? 0); ?>%</div><div class="ali-diag-desc">Вовлеч.</div></div>
                <div class="ali-diag-item"><div class="ali-diag-val"><?php echo ($ga4['bounce_rate'] ?? 0); ?>%</div><div class="ali-diag-desc">Отказы</div></div>
                <div class="ali-diag-item"><div class="ali-diag-val"><?php echo number_format($ga4['views'] ?? 0); ?></div><div class="ali-diag-desc">Просмотры</div></div>
            </div>
        </div>
        <div class="ali-btn-actions">
            <button class="ali-action-btn" id="ali-btn-keywords">🔑 Ключи</button>
            <button class="ali-action-btn btn-yandex" id="ali-btn-yandex">🔴 Яндекс</button>
        </div>
        <?php
        return ob_get_clean();
    }

    public function render_sparkline( $chart_data ) {
        $vals = array_column( $chart_data['google'] ?? array(), 'clicks' );
        if ( empty( $vals ) ) return '';
        $width = 310; $height = 60; $max = max($vals) ?: 1; $count = count($vals);
        $points = array(); $count_m1 = max($count - 1, 1);
        for ($i = 0; $i < $count; $i++) {
            $x = 5 + ($i / $count_m1) * 300; $y = 55 - (($vals[$i]) / $max) * 50;
            $points[] = round($x, 1) . ',' . round($y, 1);
        }
        $area = implode(' ', $points) . ' ' . round($x,1) . ',60 5,60';
        return '<div style="background:#f9f9f9; padding:8px; border-radius:8px; border:1px solid #eee; margin-top:10px;">'
            . '<svg width="100%" height="60" viewBox="0 0 310 60" preserveAspectRatio="none">'
            . '<polygon points="'.esc_attr($area).'" fill="#4285f4" fill-opacity="0.1"/><polyline points="'.implode(' ', $points).'" fill="none" stroke="#4285f4" stroke-width="2"/></svg></div>';
    }

    public function get_cached_data( $days = 30, $page_url = '' ) {
        $cache_key = 'ali_seo_diag_v17_' . $days . '_' . md5( $page_url );
        $cached = get_transient( $cache_key );
        if ( $cached !== false ) return $cached;
        $data = $this->fetch_data( $days, $page_url );
        set_transient( $cache_key, $data, 15 * MINUTE_IN_SECONDS );
        return $data;
    }

    public function fetch_data( $days = 30, $page_url = '' ) {
        $gsc = new Seo_Core_GSC(); $ga4 = new Seo_Core_GA4(); 
        $yandex = new Seo_Core_Yandex(); $metrika = new Seo_Core_Metrika();
        
        $gsc_res = $gsc->get_site_summary( min( $days, 30 ), $page_url );
        $ya_res  = $yandex->get_page_summary( $days, $page_url );
        $met_res = $metrika->get_summary( $days, $page_url );
        
        // Подменяем клики в Яндексе данными из Метрики для точности на странице
        if ($met_res && isset($met_res['yandex_search_visits'])) {
            if (!$ya_res) $ya_res = ['clicks' => 0];
            $ya_res['clicks'] = $met_res['yandex_search_visits'];
        }

        // Если Метрика видит визиты — страница 100% в индексе Яндекса
        if ( $met_res && ( $met_res['visits'] ?? 0 ) > 0 ) {
            if ( ! is_array( $ya_res ) ) {
                $ya_res = array();
            }
            $ya_res['is_indexed'] = true;
        }

        // Проверяем индексацию страницы в Google через URL Inspection API
        $inspect_url = ($gsc_res && ! empty( $gsc_res['resolved_url'] )) ? $gsc_res['resolved_url'] : $page_url;
        $gsc_inspect = $gsc->inspect_url( $inspect_url );
        if ( $gsc_inspect ) {
            if ( ! is_array( $gsc_res ) ) {
                $gsc_res = array(
                    'clicks'      => 0,
                    'impressions' => 0,
                    'ctr'         => 0,
                    'position'    => '—',
                );
            }
            $gsc_res['inspect'] = $gsc_inspect;
        }

        error_log("Analytics Bar: Fetching for URL: $page_url");
        if ($gsc_res && isset($gsc_res['resolved_url'])) {
            error_log("GSC: Data found for variant: " . $gsc_res['resolved_url']);
        }
        error_log("GSC Result: " . ($gsc_res ? json_encode($gsc_res) : 'NULL'));
        error_log("Yandex (via Metrika) Result: " . ($ya_res ? json_encode($ya_res) : 'NULL'));

        return array( 
            'gsc'      => $gsc_res, 
            'ga4_page' => $ga4->get_page_summary( $days, $page_url ), 
            'yandex'   => $ya_res,
            'metrika'  => $met_res,
            'chart'    => array( 'google' => $gsc->get_chart_data( $days, $page_url ) ) 
        );
    }

    public function ajax_admin_bar_title() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'ali_seo_bar', 'nonce', false ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }

        $days = isset( $_POST['days'] ) ? absint( wp_unslash( $_POST['days'] ) ) : 30;
        $days = in_array( $days, array( 7, 30, 180 ), true ) ? $days : 30;
        $page_url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : home_url( '/' );
        $data = $this->get_cached_data( $days, $page_url );

        wp_send_json_success( array( 'title' => $this->get_bar_title_with_data( $data ) ) );
    }

    public function ajax_data() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'ali_seo_bar', 'nonce', false ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }

        $days = isset( $_POST['days'] ) ? absint( wp_unslash( $_POST['days'] ) ) : 30;
        $days = in_array( $days, array( 7, 30, 180 ), true ) ? $days : 30;
        $page_url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : home_url( '/' );
        $data = $this->get_cached_data( $days, $page_url );
        wp_send_json_success( array( 'metrics' => $this->render_metrics( $data ), 'chart' => $this->render_sparkline( $data['chart'] ) ) );
    }

    public function ajax_page_keywords() {
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Нет доступа' );
        $page_url = esc_url_raw( $_POST['url'] ); $gsc = new Seo_Core_GSC(); $json = Seo_Core_Options::get( 'gsc_json_path', '' ); 
        $kw = array(); if ($json) { $token = $gsc->get_access_token($json); if (!is_wp_error($token)) { $site = $gsc->resolve_site_url($token); $resp = $gsc->get_search_analytics($token, $site, 0, $page_url, 30); if (isset($resp['rows'])) { foreach ($resp['rows'] as $r) { $kw[] = array('query' => $r['keys'][0], 'clicks' => $r['clicks'], 'impressions' => $r['impressions'], 'ctr' => round($r['ctr']*100,1), 'pos' => round($r['position'],1)); } } } }
        wp_send_json_success(array('google' => array_slice($kw, 0, 20)));
    }

    public function ajax_yandex_page_data() {
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Нет доступа' );
        $page_url    = esc_url_raw( $_POST['url'] );
        $yandex      = new Seo_Core_Yandex();
        $metrika     = new Seo_Core_Metrika();
        $ya_summary  = $yandex->get_page_summary( 30, $page_url );
        $met_summary = $metrika->get_summary( 30, $page_url );

        // Дефолтная структура если Вебмастер недоступен
        if ( ! $ya_summary ) {
            $ya_summary = [
                'clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'pos' => 0,
                'links' => 0, 'links_label' => 'Ссылки', 'is_indexed' => false, 'queries_list' => []
            ];
        }

        // Обогащение данными Метрики — она фильтрует по конкретной странице и не врёт
        if ( $met_summary ) {
            // Яндекс-визиты из Метрики точнее, чем slug-фильтрация Вебмастера (slug в латинице, запросы в кириллице)
            $ya_summary['clicks'] = (int) ( $met_summary['yandex_search_visits'] ?? 0 );
            // Если Метрика видит визиты — страница 100% в индексе Яндекса
            if ( ( $met_summary['visits'] ?? 0 ) > 0 ) {
                $ya_summary['is_indexed'] = true;
            }
        }

        // Флаг: есть Яндекс-трафик но позиция не определена (API не фильтрует по странице)
        $pos_val      = $ya_summary['pos'] ?? 0;
        $ya_has_traffic = $ya_summary['clicks'] > 0;

        ob_start();
        ?>
        <div class="ali-diag-section">
            <div class="ali-diag-label">🔴 Яндекс.Метрика</div>
            <div class="ali-diag-grid">
                <div class="ali-diag-item"><div class="ali-diag-val"><?php echo number_format($met_summary['visits'] ?? 0); ?></div><div class="ali-diag-desc">Визиты</div></div>
                <div class="ali-diag-item"><div class="ali-diag-val"><?php echo ($met_summary['bounce_rate'] ?? 0); ?>%</div><div class="ali-diag-desc">Отказы</div></div>
                <div class="ali-diag-item"><?php $t = $met_summary['avg_time'] ?? 0; $time_str = ($t > 0) ? floor($t/60)."м ".($t%60)."с" : "—"; ?><div class="ali-diag-val"><?php echo $time_str; ?></div><div class="ali-diag-desc">Время</div></div>
                <div class="ali-diag-item"><div class="ali-diag-val"><?php echo number_format($met_summary['users'] ?? 0); ?></div><div class="ali-diag-desc">Люди</div></div>
            </div>
        </div>
        <div class="ali-diag-section">
            <div class="ali-diag-label">🕸 Яндекс.Вебмастер</div>
            <div class="ali-diag-grid">
                <div class="ali-diag-item"><div class="ali-diag-val" style="font-size:12px;"><?php echo ($ya_summary['is_indexed'] ? '✅ Да' : '❌ Нет'); ?></div><div class="ali-diag-desc">В индексе</div></div>
                <div class="ali-diag-item"><div class="ali-diag-val"><?php echo number_format($ya_summary['links'] ?? 0); ?></div><div class="ali-diag-desc"><?php echo esc_html( $ya_summary['links_label'] ?? 'Ссылки' ); ?></div></div>
                <div class="ali-diag-item"><div class="ali-diag-val"><?php echo number_format($ya_summary['clicks']); ?></div><div class="ali-diag-desc">Поиск (Яндекс)</div></div>
                <div class="ali-diag-item"><div class="ali-diag-val"><?php
                    if ( $pos_val > 0 ) {
                        echo number_format( $pos_val, 1 );
                    } elseif ( $ya_has_traffic ) {
                        echo '▲ есть';
                    } else {
                        echo '—';
                    }
                ?></div><div class="ali-diag-desc">Позиция (Ya)</div></div>
            </div>
        </div>
        <?php
        wp_send_json_success(array('html' => ob_get_clean()));
    }
}
