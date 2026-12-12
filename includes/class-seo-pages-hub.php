<?php
/**
 * Класс Seo_Core_Pages_Hub
 * Каталог всех страниц сайта с фильтрацией по типам, проверкой E-E-A-T,
 * интеграцией посещаемости из Top-Page и подгрузкой данных GSC / Яндекс Вебмастера.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Seo_Core_Pages_Hub {

    protected static $genai_map = array();

    private static function get_genai_for_url( $url ) {
        $path = '/' . ltrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
        $key  = trailingslashit( strtolower( $path ) );
        return self::$genai_map[ $key ] ?? null;
    }

    public function __construct() {
        add_action( 'wp_ajax_ali_seo_fetch_page_seo_data', array( __CLASS__, 'ajax_fetch_page_seo_data' ) );
        add_action( 'wp_ajax_ali_seo_sync_ga4_views', array( __CLASS__, 'ajax_sync_ga4_views' ) );
        add_action( 'wp_ajax_ali_seo_check_page_index', array( __CLASS__, 'ajax_check_page_index' ) );
        add_action( 'wp_ajax_ali_seo_get_page_history', array( __CLASS__, 'ajax_get_page_history' ) );
    }

    /**
     * AJAX: история позиций, кликов и показов страницы (снимки + GSC по дням)
     */
    public static function ajax_get_page_history() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }
        check_ajax_referer( 'ali_seo_pages_hub_nonce', 'nonce' );

        $post_id = isset( $_POST['post_id'] ) ? intval( $_POST['post_id'] ) : 0;
        $url     = isset( $_POST['url'] ) ? esc_url_raw( $_POST['url'] ) : '';
        if ( ! $url && $post_id ) {
            $url = get_permalink( $post_id );
        }

        $history_raw = $post_id ? get_post_meta( $post_id, '_ali_seo_history', true ) : array();
        $history     = array();
        if ( is_array( $history_raw ) ) {
            ksort( $history_raw );
            foreach ( $history_raw as $date_key => $row ) {
                if ( is_array( $row ) ) {
                    $row['date'] = $date_key;
                    $history[]   = $row;
                }
            }
        }

        $gsc_daily = array();
        if ( ! empty( $url ) && class_exists( 'Seo_Core_GSC' ) ) {
            try {
                $gsc       = new Seo_Core_GSC();
                $gsc_daily = $gsc->get_chart_data( 30, $url );
                if ( ! is_array( $gsc_daily ) ) {
                    $gsc_daily = array();
                }
            } catch ( Exception $e ) {
                $gsc_daily = array();
            }
        }

        wp_send_json_success( array(
            'title'     => $post_id ? get_the_title( $post_id ) : $url,
            'url'       => $url,
            'history'   => $history,
            'gsc_daily' => $gsc_daily,
        ) );
    }

    /**
     * AJAX: массовая синхронизация посещаемости из Google Analytics 4 за 30 дней
     */
    public static function ajax_sync_ga4_views() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }
        check_ajax_referer( 'ali_seo_pages_hub_nonce', 'nonce' );

        if ( ! class_exists( 'Seo_Core_GA4' ) ) {
            wp_send_json_error( 'Модуль GA4 не подключён.' );
        }

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 120 );
        }
        @ignore_user_abort( true );

        $ga4    = new Seo_Core_GA4();
        $report = $ga4->get_all_pages_views( 30, 10000 );
        if ( is_wp_error( $report ) ) {
            wp_send_json_error( $report->get_error_message() );
        }

        global $wpdb;
        $public_types = self::get_indexable_post_types();
        $types_in     = ! empty( $public_types ) ? "'" . implode( "','", array_map( 'esc_sql', array_keys( $public_types ) ) ) . "'" : "'post'";
        $posts_rows   = $wpdb->get_results( "SELECT * FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$types_in})" );

        $updated      = 0;
        $with_traffic = 0;

        if ( is_array( $posts_rows ) && ! empty( $posts_rows ) ) {
            update_post_caches( $posts_rows, 'any', false, false );

            $insert_rows = array();
            $target_ids  = array();

            foreach ( $posts_rows as $p_obj ) {
                $pid  = intval( $p_obj->ID );
                $link = get_permalink( $p_obj );
                if ( empty( $link ) ) {
                    continue;
                }
                $path = parse_url( $link, PHP_URL_PATH );
                $norm = '/' . ltrim( trim( (string) $path ), '/' );
                if ( '/' !== $norm ) {
                    $norm = trailingslashit( $norm );
                }

                $views = isset( $report[ $norm ] ) ? intval( $report[ $norm ]['views'] ) : 0;
                $users = isset( $report[ $norm ] ) ? intval( $report[ $norm ]['users'] ) : 0;

                $target_ids[]  = $pid;
                $insert_rows[] = $wpdb->prepare( '(%d, %s, %s)', $pid, '_ali_seo_ga4_views_30', (string) $views );
                if ( $users > 0 ) {
                    $insert_rows[] = $wpdb->prepare( '(%d, %s, %s)', $pid, '_ali_seo_ga4_users_30', (string) $users );
                }

                $updated++;
                if ( $views > 0 ) {
                    $with_traffic++;
                }
            }

            if ( ! empty( $target_ids ) ) {
                // Очищаем старые значения и вставляем пачками за несколько быстрых SQL-запросов
                foreach ( array_chunk( $target_ids, 500 ) as $id_chunk ) {
                    $ids_sql = implode( ',', $id_chunk );
                    $wpdb->query(
                        "DELETE FROM {$wpdb->postmeta}
                         WHERE post_id IN ({$ids_sql})
                           AND meta_key IN ('_ali_seo_ga4_views_30', '_ali_seo_ga4_users_30')"
                    );
                }

                foreach ( array_chunk( $insert_rows, 500 ) as $val_chunk ) {
                    $wpdb->query(
                        "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ', ', $val_chunk )
                    );
                }

                if ( function_exists( 'wp_cache_flush_group' ) ) {
                    @wp_cache_flush_group( 'post_meta' );
                }
            }
        }

        $sync_time = current_time( 'mysql' );
        update_option( 'ali_seo_ga4_last_sync', $sync_time, false );

        wp_send_json_success( array(
            'updated'      => $updated,
            'with_traffic' => $with_traffic,
            'ga4_rows'     => count( $report ),
            'last_sync'    => date_i18n( 'd.m.Y H:i', strtotime( $sync_time ) ),
        ) );
    }

    /**
     * AJAX: проверка индексации одной страницы в Google и Яндексе
     */
    public static function ajax_check_page_index() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }
        check_ajax_referer( 'ali_seo_pages_hub_nonce', 'nonce' );

        $post_id = isset( $_POST['post_id'] ) ? intval( $_POST['post_id'] ) : 0;
        $url     = isset( $_POST['url'] ) ? esc_url_raw( $_POST['url'] ) : '';
        if ( ! $url && $post_id ) {
            $url = get_permalink( $post_id );
        }
        if ( empty( $url ) ) {
            wp_send_json_error( 'Не указан URL страницы.' );
        }

        $google_res = array( 'checked' => false, 'indexed' => false, 'status' => 'Не проверено', 'detail' => '' );
        if ( class_exists( 'Seo_Core_GSC' ) ) {
            try {
                $gsc     = new Seo_Core_GSC();
                $inspect = $gsc->inspect_url( $url );
                if ( is_array( $inspect ) && ! empty( $inspect ) ) {
                    $verdict = $inspect['verdict'] ?? '';
                    $state   = $inspect['coverageState'] ?? '';
                    $google_res = array(
                        'checked' => true,
                        'indexed' => ( 'PASS' === $verdict ),
                        'status'  => ( 'PASS' === $verdict ) ? 'В индексе' : 'Не в индексе',
                        'detail'  => $state ?: ( $inspect['indexingState'] ?? '' ),
                        'crawl'   => ! empty( $inspect['lastCrawlTime'] ) ? date_i18n( 'd.m.Y', strtotime( $inspect['lastCrawlTime'] ) ) : '',
                    );
                } else {
                    $google_res['detail'] = 'Нет ответа от URL Inspection API';
                }
            } catch ( Exception $e ) {
                $google_res['detail'] = $e->getMessage();
            }
        }

        $yandex_res = array( 'checked' => false, 'indexed' => false, 'status' => 'Не проверено', 'detail' => '' );
        if ( class_exists( 'Seo_Core_Yandex' ) ) {
            try {
                $ya         = new Seo_Core_Yandex();
                $ya_summary = $ya->get_page_summary( 30, $url );
                $is_ya_idx  = is_array( $ya_summary ) && ! empty( $ya_summary['is_indexed'] );

                if ( ! $is_ya_idx && class_exists( 'Seo_Core_Metrika' ) ) {
                    $met = new Seo_Core_Metrika();
                    $ms  = $met->get_summary( 30, $url );
                    if ( is_array( $ms ) && ( ( $ms['visits'] ?? 0 ) > 0 || ( $ms['yandex_search_visits'] ?? 0 ) > 0 ) ) {
                        $is_ya_idx = true;
                    }
                }

                $yandex_res = array(
                    'checked' => true,
                    'indexed' => $is_ya_idx,
                    'status'  => $is_ya_idx ? 'В индексе' : 'Не найден',
                    'detail'  => ( is_array( $ya_summary ) && ! empty( $ya_summary['clicks'] ) ) ? ( 'Кликов: ' . intval( $ya_summary['clicks'] ) ) : '',
                );
            } catch ( Exception $e ) {
                $yandex_res['detail'] = $e->getMessage();
            }
        }

        $payload = array(
            'google'     => $google_res,
            'yandex'     => $yandex_res,
            'checked_at' => current_time( 'mysql' ),
        );

        if ( $post_id ) {
            update_post_meta( $post_id, '_ali_seo_index_check', $payload );
        }

        wp_send_json_success( $payload );
    }

    /**
     * AJAX-обработчик подгрузки данных из GSC и Яндекс Вебмастера
     */
    public static function ajax_fetch_page_seo_data() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }

        check_ajax_referer( 'ali_seo_pages_hub_nonce', 'nonce' );

        $post_id = isset( $_POST['post_id'] ) ? intval( $_POST['post_id'] ) : 0;
        $url     = isset( $_POST['url'] ) ? esc_url_raw( $_POST['url'] ) : '';

        if ( ! $post_id && empty( $url ) ) {
            wp_send_json_error( 'Не указан ID или URL страницы.' );
        }

        if ( ! $url && $post_id ) {
            $url = get_permalink( $post_id );
        }

        if ( empty( $url ) ) {
            wp_send_json_error( 'Не удалось определить URL страницы.' );
        }

        $yandex_data = null;
        $gsc_data    = null;

        // 1. Получаем данные Яндекс Вебмастера
        if ( class_exists( 'Seo_Core_Yandex' ) ) {
            try {
                $ya = new Seo_Core_Yandex();
                $yandex_data = $ya->get_page_summary( 30, $url );
            } catch ( Exception $e ) {
                $yandex_data = array( 'error' => $e->getMessage() );
            }
        }

        // 2. Получаем данные Google Search Console (без старого кэша при ручном/пакетном обновлении)
        if ( class_exists( 'Seo_Core_GSC' ) ) {
            try {
                $gsc = new Seo_Core_GSC();
                $gsc_data = $gsc->get_site_summary( 30, $url, true );
            } catch ( Exception $e ) {
                $gsc_data = array( 'error' => $e->getMessage() );
            }
        }

        $now = current_time( 'mysql' );

        $ya_prev = null;
        $gsc_prev = null;

        // Сохраняем в кэш / мету поста с отслеживанием предыдущих значений для динамики
        if ( $post_id ) {
            $existing_ya  = get_post_meta( $post_id, '_ali_seo_ya_stats_30', true );
            $existing_gsc = get_post_meta( $post_id, '_ali_seo_gsc_stats_30', true );

            // Игнорируем старые ошибочные данные хоста (114 кликов и 1730 показов), чтобы не формировать ложную дельту падения
            if ( $existing_ya && isset( $existing_ya['clicks'], $existing_ya['impressions'] ) && (int)$existing_ya['clicks'] === 114 && (int)$existing_ya['impressions'] === 1730 ) {
                $existing_ya = null;
            }

            // Если старые данные уже были, запоминаем их как предыдущий снимок (prev)
            if ( $existing_ya && ! isset( $existing_ya['error'] ) && $yandex_data && ! isset( $yandex_data['error'] ) ) {
                update_post_meta( $post_id, '_ali_seo_ya_prev_30', $existing_ya );
                $ya_prev = $existing_ya;
            } else {
                $ya_prev = get_post_meta( $post_id, '_ali_seo_ya_prev_30', true );
            }

            if ( $existing_gsc && ! isset( $existing_gsc['error'] ) && $gsc_data && ! isset( $gsc_data['error'] ) ) {
                update_post_meta( $post_id, '_ali_seo_gsc_prev_30', $existing_gsc );
                $gsc_prev = $existing_gsc;
            } else {
                $gsc_prev = get_post_meta( $post_id, '_ali_seo_gsc_prev_30', true );
            }

            if ( $yandex_data && ! isset( $yandex_data['error'] ) ) {
                update_post_meta( $post_id, '_ali_seo_ya_stats_30', $yandex_data );
            }
            if ( $gsc_data && ! isset( $gsc_data['error'] ) ) {
                update_post_meta( $post_id, '_ali_seo_gsc_stats_30', $gsc_data );
            }
            update_post_meta( $post_id, '_ali_seo_stats_updated', $now );

            // Сохраняем компактный дневной снимок в историю (макс. 1 точка в день, до 90 точек)
            $has_ya_ok  = ( $yandex_data && ! isset( $yandex_data['error'] ) );
            $has_gsc_ok = ( $gsc_data && ! isset( $gsc_data['error'] ) );
            if ( $has_ya_ok || $has_gsc_ok ) {
                $today_key = current_time( 'Y-m-d' );
                $hist      = get_post_meta( $post_id, '_ali_seo_history', true );
                if ( ! is_array( $hist ) ) {
                    $hist = array();
                }
                $prev_snap = isset( $hist[ $today_key ] ) && is_array( $hist[ $today_key ] ) ? $hist[ $today_key ] : array();
                $hist[ $today_key ] = array(
                    'ya_clk'  => $has_ya_ok ? intval( $yandex_data['clicks'] ?? 0 ) : ( $prev_snap['ya_clk'] ?? null ),
                    'ya_imp'  => $has_ya_ok ? intval( $yandex_data['impressions'] ?? 0 ) : ( $prev_snap['ya_imp'] ?? null ),
                    'ya_pos'  => $has_ya_ok ? round( floatval( $yandex_data['pos'] ?? 0 ), 1 ) : ( $prev_snap['ya_pos'] ?? null ),
                    'gsc_clk' => $has_gsc_ok ? intval( $gsc_data['clicks'] ?? 0 ) : ( $prev_snap['gsc_clk'] ?? null ),
                    'gsc_imp' => $has_gsc_ok ? intval( $gsc_data['impressions'] ?? 0 ) : ( $prev_snap['gsc_imp'] ?? null ),
                    'gsc_pos' => $has_gsc_ok ? round( floatval( $gsc_data['position'] ?? 0 ), 1 ) : ( $prev_snap['gsc_pos'] ?? null ),
                );
                ksort( $hist );
                if ( count( $hist ) > 90 ) {
                    $hist = array_slice( $hist, -90, 90, true );
                }
                update_post_meta( $post_id, '_ali_seo_history', $hist );
            }
        }

        wp_send_json_success( array(
            'post_id'     => $post_id,
            'url'         => $url,
            'yandex'      => $yandex_data,
            'yandex_prev' => $ya_prev,
            'gsc'         => $gsc_data,
            'gsc_prev'    => $gsc_prev,
            'updated_at'  => $now,
            'updated_txt' => 'Сегодня в ' . current_time( 'H:i' )
        ) );
    }

    /**
     * Определение типа публикации и рубрики
     */
    public static function get_item_section( $post ) {
        $pt = $post->post_type;

        if ( $pt === 'ali_sale' ) {
            return array( 'slug' => 'ali_sale', 'label' => '🏷️ Скидка', 'color' => '#ff5722' );
        }
        if ( $pt === 'page' ) {
            return array( 'slug' => 'page', 'label' => '📄 Страница', 'color' => '#607d8b' );
        }
        if ( $pt === 'dwqa-question' ) {
            return array( 'slug' => 'qa', 'label' => '❓ Вопрос Q&A', 'color' => '#9c27b0' );
        }
        if ( $pt === 'ali-news' || $pt === 'ali_news' ) {
            return array( 'slug' => 'news', 'label' => '📰 Новость', 'color' => '#00bcd4' );
        }
        if ( $pt === 'brands' || $pt === 'store' ) {
            return array( 'slug' => 'store', 'label' => '🏪 Магазин', 'color' => '#e91e63' );
        }

        // Для стандартных постов post анализируем метаполе ali-store и категории
        if ( $pt === 'post' ) {
            if ( ! empty( get_post_meta( $post->ID, '_ali_store_db_id', true ) ) ) {
                return array( 'slug' => 'store', 'label' => '🏪 Магазин', 'color' => '#e91e63' );
            }
            $brands_cat_ids = self::get_store_category_ids();
            if ( ! empty( $brands_cat_ids ) && has_category( $brands_cat_ids, $post->ID ) ) {
                return array( 'slug' => 'store', 'label' => '🏪 Магазин', 'color' => '#e91e63' );
            }
            $categories = wp_get_post_categories( $post->ID, array( 'fields' => 'names' ) );
            $cat_str = is_array( $categories ) ? mb_strtolower( implode( ' ', $categories ) ) : '';
            if ( strpos( $cat_str, 'магазин' ) !== false || strpos( $cat_str, 'бренд' ) !== false ) {
                return array( 'slug' => 'store', 'label' => '🏪 Магазин', 'color' => '#e91e63' );
            }
            if ( strpos( $cat_str, 'новост' ) !== false || strpos( $cat_str, 'акци' ) !== false ) {
                return array( 'slug' => 'news', 'label' => '📰 Новость', 'color' => '#00bcd4' );
            }
            if ( strpos( $cat_str, 'инструкци' ) !== false || strpos( $cat_str, 'помощ' ) !== false || strpos( $cat_str, 'справк' ) !== false ) {
                return array( 'slug' => 'guide', 'label' => '📘 Инструкция', 'color' => '#2196f3' );
            }
            return array( 'slug' => 'post', 'label' => '📝 Статья', 'color' => '#3f51b5' );
        }

        return array( 'slug' => $pt, 'label' => '📦 ' . esc_html( $pt ), 'color' => '#757575' );
    }

    /**
     * Возвращает ID рубрик магазинов/брендов (рубрика 4687, её дочерние и по названию)
     */
    public static function get_store_category_ids() {
        static $cached_ids = null;
        if ( null !== $cached_ids ) {
            return $cached_ids;
        }

        $cat_ids = array();
        $brands_term = get_term( 4687, 'category' );
        if ( $brands_term && ! is_wp_error( $brands_term ) ) {
            $cat_ids[] = 4687;
            $children  = get_term_children( 4687, 'category' );
            if ( is_array( $children ) && ! empty( $children ) ) {
                $cat_ids = array_merge( $cat_ids, $children );
            }
        }

        global $wpdb;
        $by_name = $wpdb->get_col(
            "SELECT tt.term_id
             FROM {$wpdb->term_taxonomy} tt
             INNER JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
             WHERE tt.taxonomy = 'category'
               AND (t.name LIKE '%магазин%' OR t.name LIKE '%бренд%')"
        );
        if ( is_array( $by_name ) && ! empty( $by_name ) ) {
            $cat_ids = array_merge( $cat_ids, $by_name );
        }

        $cached_ids = array_values( array_unique( array_filter( array_map( 'intval', $cat_ids ) ) ) );
        return $cached_ids;
    }

    /**
     * Возвращает ID всех опубликованных статей магазинов (из ali-store и CPT store/brands)
     */
    public static function get_store_post_ids() {
        static $cached_post_ids = null;
        if ( null !== $cached_post_ids ) {
            return $cached_post_ids;
        }

        global $wpdb;
        $ids = array();

        // 1. CPT store / brands (если зарегистрированы)
        $cpt_ids = $wpdb->get_col(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_status = 'publish' AND post_type IN ('store', 'brands')"
        );
        if ( is_array( $cpt_ids ) ) {
            $ids = array_merge( $ids, $cpt_ids );
        }

        // 2. Посты с метаполем _ali_store_db_id (основной маркер плагина ali-store)
        $meta_ids = $wpdb->get_col(
            "SELECT DISTINCT p.ID
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             WHERE p.post_status = 'publish'
               AND p.post_type = 'post'
               AND pm.meta_key = '_ali_store_db_id'
               AND pm.meta_value <> ''
               AND pm.meta_value <> '0'"
        );
        if ( is_array( $meta_ids ) ) {
            $ids = array_merge( $ids, $meta_ids );
        }

        // 3. Посты из рубрик магазинов/брендов
        $cat_ids = self::get_store_category_ids();
        if ( ! empty( $cat_ids ) ) {
            $cat_in  = implode( ',', $cat_ids );
            $cat_pid = $wpdb->get_col(
                "SELECT DISTINCT p.ID
                 FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                 WHERE p.post_status = 'publish'
                   AND p.post_type = 'post'
                   AND tt.taxonomy = 'category'
                   AND tt.term_id IN ({$cat_in})"
            );
            if ( is_array( $cat_pid ) ) {
                $ids = array_merge( $ids, $cat_pid );
            }
        }

        $cached_post_ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
        return $cached_post_ids;
    }

    /**
     * Проверяет, закрыт ли весь тип записи в noindex в настройках плагина
     */
    public static function is_post_type_noindexed( $post_type ) {
        if ( ! class_exists( 'Seo_Core_Options' ) ) {
            return false;
        }
        if ( 'post' === $post_type ) {
            return ( false !== stripos( (string) Seo_Core_Options::get( 'post_robots', '' ), 'noindex' ) );
        }
        if ( 'page' === $post_type ) {
            return ( false !== stripos( (string) Seo_Core_Options::get( 'page_robots', '' ), 'noindex' ) );
        }
        $cpt_tpls = Seo_Core_Options::get( 'cpt_templates', array() );
        $robots   = $cpt_tpls[ $post_type ]['robots'] ?? '';
        return ( false !== stripos( (string) $robots, 'noindex' ) );
    }

    /**
     * Возвращает ID записей, закрытых в noindex через метаполя (_seo_robots / rank_math_robots)
     */
    public static function get_noindexed_post_ids() {
        static $cached_noindex = null;
        if ( null !== $cached_noindex ) {
            return $cached_noindex;
        }

        global $wpdb;
        $ids = $wpdb->get_col(
            "SELECT DISTINCT post_id
             FROM {$wpdb->postmeta}
             WHERE meta_key IN ('_seo_robots', 'rank_math_robots')
               AND meta_value LIKE '%noindex%'"
        );

        $cached_noindex = is_array( $ids ) ? array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ) : array();
        return $cached_noindex;
    }

    /**
     * Оценка ROI-потенциала и SEO-сегмента страницы по данным GSC и Яндекс Вебмастера
     *
     * @param array|null $ya
     * @param array|null $gsc
     * @param array|null $ya_prev
     * @param array|null $gsc_prev
     * @param string     $se 'both'|'google'|'yandex'
     */
    public static function evaluate_roi_opportunity( $ya, $gsc, $ya_prev = null, $gsc_prev = null, $se = 'both' ) {
        if ( 'google' === $se ) {
            $ya      = null;
            $ya_prev = null;
        } elseif ( 'yandex' === $se ) {
            $gsc      = null;
            $gsc_prev = null;
        }

        $has_ya  = is_array( $ya ) && ! isset( $ya['error'] );
        $has_gsc = is_array( $gsc ) && ! isset( $gsc['error'] );

        $ya_pos  = $has_ya ? floatval( $ya['pos'] ?? 0 ) : 0;
        $ya_imp  = $has_ya ? intval( $ya['impressions'] ?? 0 ) : 0;
        $ya_clk  = $has_ya ? intval( $ya['clicks'] ?? 0 ) : 0;
        $ya_ctr  = $has_ya ? floatval( $ya['ctr'] ?? ( $ya_imp > 0 ? ( $ya_clk / $ya_imp ) * 100 : 0 ) ) : 0;

        $gsc_pos = $has_gsc ? floatval( $gsc['position'] ?? 0 ) : 0;
        $gsc_imp = $has_gsc ? intval( $gsc['impressions'] ?? 0 ) : 0;
        $gsc_clk = $has_gsc ? intval( $gsc['clicks'] ?? 0 ) : 0;
        $gsc_ctr = $has_gsc ? floatval( $gsc['ctr'] ?? ( $gsc_imp > 0 ? ( $gsc_clk / $gsc_imp ) * 100 : 0 ) ) : 0;

        $is_pos_4_15 = ( ( $gsc_pos >= 4.0 && $gsc_pos <= 15.0 && $gsc_imp >= 20 ) || ( $ya_pos >= 4.0 && $ya_pos <= 15.0 && $ya_imp >= 20 ) );
        $is_pos_11_20 = ( ( $gsc_pos > 10.0 && $gsc_pos <= 20.0 && $gsc_imp >= 10 ) || ( $ya_pos > 10.0 && $ya_pos <= 20.0 && $ya_imp >= 10 ) );
        $is_low_ctr  = ( ( $gsc_imp >= 100 && $gsc_ctr < 3.0 ) || ( $ya_imp >= 100 && $ya_ctr < 3.0 ) );

        $gsc_top = ( $gsc_pos > 0 && $gsc_pos <= 3.5 && $gsc_clk >= 10 && $gsc_ctr >= 3.0 );
        $ya_top  = ( $ya_pos > 0 && $ya_pos <= 3.5 && $ya_clk >= 10 && $ya_ctr >= 3.0 );
        $is_top_1_3 = ( $gsc_top || $ya_top );

        $is_almost_winner = ( $is_pos_4_15 || $is_low_ctr ) && ! ( $is_top_1_3 && ! $is_pos_4_15 && ! $is_low_ctr );

        // Вне Топ-30 (ни в Google, ни в Яндексе нет позиций <= 30, кликов <= 2)
        $has_any_data = ( $has_ya || $has_gsc );
        $gsc_in_top30 = ( $gsc_pos > 0 && $gsc_pos <= 30.0 );
        $ya_in_top30  = ( $ya_pos > 0 && $ya_pos <= 30.0 );
        $is_beyond_top30 = ( $has_any_data && ! $gsc_in_top30 && ! $ya_in_top30 && ( $gsc_clk + $ya_clk ) <= 2 );

        // Просевшие страницы (клики упали >= 20% или позиция просела >= 2 п.)
        $is_declining   = false;
        $decline_score  = 0;
        if ( $has_gsc && is_array( $gsc_prev ) ) {
            $p_clk = intval( $gsc_prev['clicks'] ?? 0 );
            $p_pos = floatval( $gsc_prev['position'] ?? 0 );
            if ( $p_clk >= 5 && $gsc_clk <= $p_clk * 0.8 ) {
                $is_declining   = true;
                $decline_score += ( $p_clk - $gsc_clk );
            }
            if ( $p_pos > 0 && $gsc_pos > 0 && ( $gsc_pos - $p_pos ) >= 2.0 ) {
                $is_declining   = true;
                $decline_score += intval( ( $gsc_pos - $p_pos ) * 5 );
            }
        }
        if ( $has_ya && is_array( $ya_prev ) ) {
            $p_clk = intval( $ya_prev['clicks'] ?? 0 );
            $p_pos = floatval( $ya_prev['pos'] ?? 0 );
            if ( $p_clk >= 5 && $ya_clk <= $p_clk * 0.8 ) {
                $is_declining   = true;
                $decline_score += ( $p_clk - $ya_clk );
            }
            if ( $p_pos > 0 && $ya_pos > 0 && ( $ya_pos - $p_pos ) >= 2.0 ) {
                $is_declining   = true;
                $decline_score += intval( ( $ya_pos - $p_pos ) * 5 );
            }
        }

        $score   = 0;
        $reasons = array();
        if ( $gsc_pos >= 4.0 && $gsc_pos <= 15.0 && $gsc_imp >= 20 ) {
            $score += $gsc_imp * ( 16 - $gsc_pos );
            $reasons[] = 'G поз. ' . round( $gsc_pos, 1 );
        }
        if ( $ya_pos >= 4.0 && $ya_pos <= 15.0 && $ya_imp >= 20 ) {
            $score += $ya_imp * ( 16 - $ya_pos );
            $reasons[] = 'Я поз. ' . round( $ya_pos, 1 );
        }
        if ( $gsc_imp >= 100 && $gsc_ctr < 3.0 ) {
            $score += $gsc_imp * ( 3.5 - $gsc_ctr );
            $reasons[] = 'G CTR ' . round( $gsc_ctr, 1 ) . '%';
        }
        if ( $ya_imp >= 100 && $ya_ctr < 3.0 ) {
            $score += $ya_imp * ( 3.5 - $ya_ctr );
            $reasons[] = 'Я CTR ' . round( $ya_ctr, 1 ) . '%';
        }

        $page2_score = 0;
        if ( $gsc_pos > 10.0 && $gsc_pos <= 20.0 && $gsc_imp >= 10 ) {
            $page2_score += $gsc_imp;
        }
        if ( $ya_pos > 10.0 && $ya_pos <= 20.0 && $ya_imp >= 10 ) {
            $page2_score += $ya_imp;
        }

        return array(
            'is_pos_4_15'      => $is_pos_4_15,
            'is_pos_11_20'     => $is_pos_11_20,
            'is_low_ctr'       => $is_low_ctr,
            'is_top_1_3'       => $is_top_1_3,
            'is_almost_winner' => $is_almost_winner,
            'is_beyond_top30'  => $is_beyond_top30,
            'is_declining'     => $is_declining,
            'score'            => $score,
            'page2_score'      => $page2_score,
            'decline_score'    => $decline_score,
            'badge'            => ! empty( $reasons ) ? implode( ' • ', array_slice( $reasons, 0, 2 ) ) : '',
        );
    }

    /**
     * Возвращает отсортированный по приоритету список ID записей для выбранного SEO-фильтра
     */
    public static function get_roi_post_ids( $mode = 'almost_winners', $se = 'both' ) {
        global $wpdb;

        if ( 'zombie' === $mode ) {
            // Зомби-страницы (Content Pruning): опубликованы > 90 дней назад, 0 в GA4 и <= 5 в Top-Page за 30 дн.
            $date_90_ago = date( 'Y-m-d H:i:s', strtotime( '-90 days' ) );
            $date_30     = date( 'Y-m-d', strtotime( '-30 days' ) );
            $table_tpd   = $wpdb->base_prefix . 'top_page_daily';
            $has_daily   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_tpd ) );

            $tpd_join  = $has_daily ? "LEFT JOIN (SELECT postnumber, SUM(cntaccess) as views_month FROM {$table_tpd} WHERE dp_date >= '{$date_30}' GROUP BY postnumber) tpd ON p.ID = tpd.postnumber" : '';
            $tpd_where = $has_daily ? 'AND COALESCE(tpd.views_month, 0) <= 5' : '';

            $sql = $wpdb->prepare(
                "SELECT p.ID
                 FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pm_ga4 ON (p.ID = pm_ga4.post_id AND pm_ga4.meta_key = '_ali_seo_ga4_views_30')
                 {$tpd_join}
                 WHERE p.post_status = 'publish'
                   AND p.post_date <= %s
                   AND CAST(COALESCE(pm_ga4.meta_value, 0) AS UNSIGNED) = 0
                   {$tpd_where}
                 ORDER BY p.post_date ASC",
                $date_90_ago
            );
            $ids = $wpdb->get_col( $sql );
            return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
        }

        $rows = $wpdb->get_results(
            "SELECT pm.post_id, pm.meta_key, pm.meta_value, p.post_date
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key IN ('_ali_seo_ya_stats_30', '_ali_seo_gsc_stats_30', '_ali_seo_ya_prev_30', '_ali_seo_gsc_prev_30')
               AND p.post_status = 'publish'",
            ARRAY_A
        );

        if ( empty( $rows ) || ! is_array( $rows ) ) {
            return array();
        }

        $by_post = array();
        foreach ( $rows as $r ) {
            $pid = intval( $r['post_id'] );
            if ( ! isset( $by_post[ $pid ] ) ) {
                $by_post[ $pid ] = array(
                    'ya'        => null,
                    'gsc'       => null,
                    'ya_prev'   => null,
                    'gsc_prev'  => null,
                    'post_date' => $r['post_date'],
                );
            }
            $val = maybe_unserialize( $r['meta_value'] );
            if ( '_ali_seo_ya_stats_30' === $r['meta_key'] ) {
                $by_post[ $pid ]['ya'] = $val;
            } elseif ( '_ali_seo_gsc_stats_30' === $r['meta_key'] ) {
                $by_post[ $pid ]['gsc'] = $val;
            } elseif ( '_ali_seo_ya_prev_30' === $r['meta_key'] ) {
                $by_post[ $pid ]['ya_prev'] = $val;
            } elseif ( '_ali_seo_gsc_prev_30' === $r['meta_key'] ) {
                $by_post[ $pid ]['gsc_prev'] = $val;
            }
        }

        $cutoff_60 = strtotime( '-60 days' );
        $matched   = array();

        foreach ( $by_post as $pid => $stats ) {
            $eval = self::evaluate_roi_opportunity( $stats['ya'], $stats['gsc'], $stats['ya_prev'], $stats['gsc_prev'], $se );
            if ( 'almost_winners' === $mode && $eval['is_almost_winner'] ) {
                $matched[ $pid ] = $eval['score'];
            } elseif ( 'pos_4_15' === $mode && $eval['is_pos_4_15'] ) {
                $matched[ $pid ] = $eval['score'];
            } elseif ( 'pos_11_20' === $mode && $eval['is_pos_11_20'] ) {
                $matched[ $pid ] = $eval['page2_score'];
            } elseif ( 'low_ctr' === $mode && $eval['is_low_ctr'] ) {
                $matched[ $pid ] = $eval['score'];
            } elseif ( 'declining' === $mode && $eval['is_declining'] ) {
                $matched[ $pid ] = $eval['decline_score'];
            } elseif ( 'beyond_top30' === $mode && $eval['is_beyond_top30'] ) {
                // Исключаем свежие статьи моложе 60 дней
                if ( strtotime( $stats['post_date'] ) <= $cutoff_60 ) {
                    $ya_imp  = ( 'google' !== $se && is_array( $stats['ya'] ) ) ? intval( $stats['ya']['impressions'] ?? 0 ) : 0;
                    $gsc_imp = ( 'yandex' !== $se && is_array( $stats['gsc'] ) ) ? intval( $stats['gsc']['impressions'] ?? 0 ) : 0;
                    $matched[ $pid ] = $ya_imp + $gsc_imp;
                }
            } elseif ( 'top_1_3' === $mode && $eval['is_top_1_3'] ) {
                $ya_c  = ( 'google' !== $se && is_array( $stats['ya'] ) ) ? intval( $stats['ya']['clicks'] ?? 0 ) : 0;
                $gsc_c = ( 'yandex' !== $se && is_array( $stats['gsc'] ) ) ? intval( $stats['gsc']['clicks'] ?? 0 ) : 0;
                $matched[ $pid ] = $ya_c + $gsc_c;
            }
        }

        arsort( $matched, SORT_NUMERIC );
        return array_keys( $matched );
    }

    /**
     * Проверяет попадание числового значения метрики в выбранный диапазон
     */
    private static function match_metric_range( $val, $range ) {
        $val = intval( $val );
        if ( '0' === $range ) {
            return ( 0 === $val );
        }
        if ( '1_10' === $range ) {
            return ( $val >= 1 && $val <= 10 );
        }
        if ( '11_50' === $range ) {
            return ( $val >= 11 && $val <= 50 );
        }
        if ( '51_plus' === $range ) {
            return ( $val >= 51 );
        }
        return true;
    }

    /**
     * Возвращает ID записей, подходящих под фильтры диапазонов показов и кликов (учитывает Я+G / Яндекс / Google)
     */
    public static function get_metrics_range_post_ids( $imp_range = 'all', $clk_range = 'all', $se = 'both' ) {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT pm.post_id, pm.meta_key, pm.meta_value
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key IN ('_ali_seo_ya_stats_30', '_ali_seo_gsc_stats_30')
               AND p.post_status = 'publish'",
            ARRAY_A
        );

        if ( empty( $rows ) || ! is_array( $rows ) ) {
            return array();
        }

        $by_post = array();
        foreach ( $rows as $r ) {
            $pid = intval( $r['post_id'] );
            if ( ! isset( $by_post[ $pid ] ) ) {
                $by_post[ $pid ] = array( 'ya' => null, 'gsc' => null );
            }
            $val = maybe_unserialize( $r['meta_value'] );
            if ( '_ali_seo_ya_stats_30' === $r['meta_key'] ) {
                $by_post[ $pid ]['ya'] = $val;
            } else {
                $by_post[ $pid ]['gsc'] = $val;
            }
        }

        $matched = array();
        foreach ( $by_post as $pid => $stats ) {
            $has_ya  = is_array( $stats['ya'] ) && ! isset( $stats['ya']['error'] );
            $has_gsc = is_array( $stats['gsc'] ) && ! isset( $stats['gsc']['error'] );

            if ( 'yandex' === $se && ! $has_ya ) {
                continue;
            }
            if ( 'google' === $se && ! $has_gsc ) {
                continue;
            }
            if ( 'both' === $se && ! $has_ya && ! $has_gsc ) {
                continue;
            }

            $ya_imp  = ( 'google' !== $se && $has_ya ) ? intval( $stats['ya']['impressions'] ?? 0 ) : 0;
            $gsc_imp = ( 'yandex' !== $se && $has_gsc ) ? intval( $stats['gsc']['impressions'] ?? 0 ) : 0;
            $ya_clk  = ( 'google' !== $se && $has_ya ) ? intval( $stats['ya']['clicks'] ?? 0 ) : 0;
            $gsc_clk = ( 'yandex' !== $se && $has_gsc ) ? intval( $stats['gsc']['clicks'] ?? 0 ) : 0;

            $total_imp = $ya_imp + $gsc_imp;
            $total_clk = $ya_clk + $gsc_clk;

            if ( 'all' !== $imp_range && ! self::match_metric_range( $total_imp, $imp_range ) ) {
                continue;
            }
            if ( 'all' !== $clk_range && ! self::match_metric_range( $total_clk, $clk_range ) ) {
                continue;
            }

            $matched[ $pid ] = ( $total_imp * 1000 ) + $total_clk;
        }

        asort( $matched, SORT_NUMERIC );
        return array_keys( $matched );
    }

    /**
     * Возвращает список реальных просматриваемых и индексируемых типов записей
     * (исключает служебные CPT вроде promo_product, promo_single_code, dwqa-answer, ali_widget и noindex-типы)
     */
    public static function get_indexable_post_types() {
        $all_public = get_post_types( array( 'public' => true ), 'names' );
        $excluded   = array( 'attachment', 'dwqa-answer', 'ali_widget', 'promo_product', 'promo_single_code' );

        foreach ( array_keys( $all_public ) as $pt_key ) {
            if ( in_array( $pt_key, $excluded, true ) || ! is_post_type_viewable( $pt_key ) || self::is_post_type_noindexed( $pt_key ) ) {
                unset( $all_public[ $pt_key ] );
            }
        }

        return $all_public;
    }

    /**
     * Генерирует кликабельный заголовок столбца с переключением сортировки ASC/DESC
     */
    private static function render_sortable_th( $label, $desc_key, $asc_key, $current_orderby, $width = '' ) {
        $is_desc  = ( $current_orderby === $desc_key );
        $is_asc   = ( $current_orderby === $asc_key );
        $next_key = $is_desc ? $asc_key : $desc_key;
        $arrow    = $is_desc ? ' ↓' : ( $is_asc ? ' ↑' : ' ↕' );
        $url      = add_query_arg( array( 'orderby' => $next_key, 'paged' => 1 ) );
        $style    = $width ? ' style="width: ' . esc_attr( $width ) . ';"' : '';
        $cls      = ( $is_desc || $is_asc ) ? 'ali-sort-link is-sorted' : 'ali-sort-link';

        return '<th' . $style . '><a href="' . esc_url( $url ) . '" class="' . esc_attr( $cls ) . '">' . esc_html( $label ) . '<span class="ali-sort-arrow">' . esc_html( $arrow ) . '</span></a></th>';
    }

    /**
     * Рендеринг ячейки статуса индексации в Google и Яндексе
     */
    private static function render_index_cell( $post_id, $permalink, $index_data ) {
        if ( is_array( $index_data ) && ( isset( $index_data['google'] ) || isset( $index_data['yandex'] ) ) ) {
            $g = $index_data['google'] ?? array();
            $y = $index_data['yandex'] ?? array();
            $g_ok = ! empty( $g['indexed'] );
            $y_ok = ! empty( $y['indexed'] );
            $checked_txt = ! empty( $index_data['checked_at'] ) ? date_i18n( 'd.m H:i', strtotime( $index_data['checked_at'] ) ) : '';
            ?>
            <div class="ali-idx-wrap">
                <div class="ali-idx-badge <?php echo ! empty( $y['checked'] ) ? ( $y_ok ? 'is-ok' : 'is-bad' ) : 'is-unk'; ?>" title="<?php echo esc_attr( $y['detail'] ?? '' ); ?>">
                    <b>Я:</b> <?php echo ! empty( $y['checked'] ) ? ( $y_ok ? '✅ В индексе' : '⚠️ Нет' ) : '—'; ?>
                </div>
                <div class="ali-idx-badge <?php echo ! empty( $g['checked'] ) ? ( $g_ok ? 'is-ok' : 'is-bad' ) : 'is-unk'; ?>" title="<?php echo esc_attr( $g['detail'] ?? '' ); ?>">
                    <b>G:</b> <?php echo ! empty( $g['checked'] ) ? ( $g_ok ? '✅ В индексе' : '❌ Нет' ) : '—'; ?>
                </div>
                <div class="ali-idx-footer">
                    <?php if ( $checked_txt ) : ?>
                        <span class="ali-seo-date"><?php echo esc_html( $checked_txt ); ?></span>
                    <?php endif; ?>
                    <button type="button" class="ali-check-index-btn ali-re-fetch-btn" data-id="<?php echo esc_attr( $post_id ); ?>" data-url="<?php echo esc_url( $permalink ); ?>" title="Перепроверить индексацию в Google и Яндексе">🔄</button>
                </div>
            </div>
            <?php
        } else {
            ?>
            <button type="button" class="button ali-check-index-btn" data-id="<?php echo esc_attr( $post_id ); ?>" data-url="<?php echo esc_url( $permalink ); ?>">
                🔍 Индекс G+Я
            </button>
            <?php
        }
    }

    /**
     * Определение E-E-A-T статуса материала
     */
    public static function get_eeat_info( $post ) {
        $status = get_post_meta( $post->ID, '_ali_eeat_status', true ) ?: get_post_meta( $post->ID, '_mb_eeat_status', true );
        $score  = get_post_meta( $post->ID, '_ali_eeat_score', true ) ?: get_post_meta( $post->ID, '_mb_eeat_score', true );
        $date   = get_post_meta( $post->ID, '_ali_eeat_date', true ) ?: get_post_meta( $post->ID, '_mb_eeat_date', true );
        $type   = '';

        $has_shortcode = ( 
            strpos( $post->post_content, '[mb_verified' ) !== false || 
            strpos( $post->post_content, '[ali_verified' ) !== false || 
            strpos( $post->post_content, '[ali_eeat_badge' ) !== false ||
            strpos( $post->post_content, 'ap-eeat-badge' ) !== false ||
            strpos( $post->post_content, 'ali-verified-badge' ) !== false ||
            strpos( $post->post_content, 'mb-verified-badge' ) !== false
        );

        if ( $has_shortcode ) {
            if ( ! $status ) $status = 'Высокое качество';
            if ( ! $score )  $score  = '4.9';

            if ( preg_match( '/rating=["\']([^"\']+)["\']/i', $post->post_content, $m ) ) {
                $status = $m[1];
            }
            if ( preg_match( '/score=["\']([^"\']+)["\']/i', $post->post_content, $m ) ) {
                $score = $m[1];
            }
            if ( preg_match( '/date=["\']([^"\']+)["\']/i', $post->post_content, $m ) ) {
                $date = $m[1];
            }
            if ( preg_match( '/type=["\']([^"\']+)["\']/i', $post->post_content, $m ) ) {
                $type = $m[1];
            }
        } elseif ( $post->post_type === 'dwqa-question' ) {
            // Для вопросов Q&A проверяем наличие утвержденного лучшего ответа
            $best_ans_id = get_post_meta( $post->ID, '_dwqa_best_answer', true );
            if ( $best_ans_id ) {
                $status = '⭐ Решение подтверждено';
                $score  = '4.9';
                $date   = get_the_modified_date( 'Y-m-d', $best_ans_id );
                $type   = 'qa';
            }
        }

        if ( ! empty( $status ) ) {
            return array(
                'verified' => true,
                'status'   => $status,
                'score'    => $score ?: '4.9',
                'date'     => $date ?: get_the_modified_date( 'Y-m-d', $post->ID ),
                'type'     => $type
            );
        }

        return array(
            'verified' => false,
            'status'   => 'Не проверено',
            'score'    => null,
            'date'     => null,
            'type'     => null
        );
    }

    /**
     * Пакетное получение данных просмотров из плагина Top-Page
     */
    public static function get_top_page_stats( $post_ids ) {
        global $wpdb;

        $results = array();
        if ( empty( $post_ids ) ) return $results;

        foreach ( $post_ids as $id ) {
            $results[$id] = array( 'all' => 0, 'month' => 0 );
        }

        $table_main  = $wpdb->base_prefix . 'top_page';
        $table_daily = $wpdb->base_prefix . 'top_page_daily';

        $has_main  = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_main ) );
        $has_daily = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_daily ) );

        $ids_str = implode( ',', array_map( 'intval', $post_ids ) );

        // 1. За всё время
        if ( $has_main ) {
            $rows_all = $wpdb->get_results( "SELECT postnumber, cntaccess FROM {$table_main} WHERE postnumber IN ({$ids_str})" );
            if ( ! empty( $rows_all ) ) {
                foreach ( $rows_all as $r ) {
                    $pid = (int) $r->postnumber;
                    if ( isset( $results[$pid] ) ) {
                        $results[$pid]['all'] = (int) $r->cntaccess;
                    }
                }
            }
        }

        // 2. За последние 30 дней
        if ( $has_daily ) {
            $date_30 = date( 'Y-m-d', strtotime( '-30 days' ) );
            $rows_daily = $wpdb->get_results( $wpdb->prepare(
                "SELECT postnumber, SUM(cntaccess) as views_30 FROM {$table_daily} WHERE postnumber IN ({$ids_str}) AND dp_date >= %s GROUP BY postnumber",
                $date_30
            ) );
            if ( ! empty( $rows_daily ) ) {
                foreach ( $rows_daily as $r ) {
                    $pid = (int) $r->postnumber;
                    if ( isset( $results[$pid] ) ) {
                        $results[$pid]['month'] = (int) $r->views_30;
                    }
                }
            }
        }

        return $results;
    }

    /**
     * Основной рендер страницы каталога
     */
    public static function render() {
        global $wpdb;

        $current_section = isset( $_GET['section'] ) ? sanitize_text_field( $_GET['section'] ) : 'all';
        $eeat_filter     = isset( $_GET['eeat'] ) ? sanitize_text_field( $_GET['eeat'] ) : 'all';
        $traffic_filter  = isset( $_GET['traffic'] ) ? sanitize_text_field( $_GET['traffic'] ) : 'all';
        $roi_filter      = isset( $_GET['roi'] ) ? sanitize_key( $_GET['roi'] ) : 'all';
        $roi_se          = isset( $_GET['roi_se'] ) ? sanitize_key( $_GET['roi_se'] ) : 'both';
        if ( ! in_array( $roi_se, array( 'both', 'google', 'yandex' ), true ) ) {
            $roi_se = 'both';
        }
        $imp_range       = isset( $_GET['imp_range'] ) ? sanitize_key( $_GET['imp_range'] ) : 'all';
        $clk_range       = isset( $_GET['clk_range'] ) ? sanitize_key( $_GET['clk_range'] ) : 'all';
        $orderby         = isset( $_GET['orderby'] ) ? sanitize_text_field( $_GET['orderby'] ) : ( 'all' !== $roi_filter ? 'roi_desc' : 'views_month' );
        $search_query    = isset( $_GET['s'] ) ? trim( sanitize_text_field( $_GET['s'] ) ) : '';
        $paged           = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
        $per_page        = isset( $_GET['per_page'] ) ? max( 10, min( 200, intval( $_GET['per_page'] ) ) ) : 50;

        // Базовые индексируемые типы записей (только просматриваемые на фронтенде, без служебных CPT и noindex)
        $all_public_types = self::get_indexable_post_types();

        $noindexed_ids = self::get_noindexed_post_ids();
        $noindexed_map = ! empty( $noindexed_ids ) ? array_flip( $noindexed_ids ) : array();

        // Сбор статистики по разделам (с исключением noindex)
        $store_ids = array_values( array_filter( self::get_store_post_ids(), function( $id ) use ( $noindexed_map ) {
            return ! isset( $noindexed_map[ $id ] );
        } ) );
        $store_count = count( $store_ids );

        $type_counts = array();
        if ( ! empty( $all_public_types ) ) {
            $pt_in         = "'" . implode( "','", array_map( 'esc_sql', array_keys( $all_public_types ) ) ) . "'";
            $noindex_where = ! empty( $noindexed_ids ) ? " AND ID NOT IN (" . implode( ',', $noindexed_ids ) . ")" : '';
            $cnt_rows      = $wpdb->get_results(
                "SELECT post_type, COUNT(*) as cnt
                 FROM {$wpdb->posts}
                 WHERE post_status = 'publish' AND post_type IN ({$pt_in}){$noindex_where}
                 GROUP BY post_type"
            );
            if ( is_array( $cnt_rows ) ) {
                foreach ( $cnt_rows as $cr ) {
                    $type_counts[ $cr->post_type ] = (int) $cr->cnt;
                }
            }
        }

        $store_cpt_count      = ( $type_counts['store'] ?? 0 ) + ( $type_counts['brands'] ?? 0 );
        $store_in_posts_count = max( 0, $store_count - $store_cpt_count );
        $all_posts_raw        = $type_counts['post'] ?? 0;

        $counts = array(
            'all'      => 0,
            'post'     => max( 0, $all_posts_raw - $store_in_posts_count ),
            'page'     => $type_counts['page'] ?? 0,
            'ali_sale' => $type_counts['ali_sale'] ?? 0,
            'qa'       => $type_counts['dwqa-question'] ?? 0,
            'news'     => ( $type_counts['ali-news'] ?? 0 ) + ( $type_counts['ali_news'] ?? 0 ),
            'store'    => $store_count,
        );
        // Суммируем только уникальные типы записей
        $counts['all'] = $all_posts_raw + $counts['page'] + $counts['ali_sale'] + $counts['qa'] + $counts['news'] + $store_cpt_count;

        // Формирование SQL-запроса
        $table_posts = $wpdb->posts;
        $table_tp    = $wpdb->base_prefix . 'top_page';
        $table_tpd   = $wpdb->base_prefix . 'top_page_daily';
        $date_30     = date( 'Y-m-d', strtotime( '-30 days' ) );

        $where_clauses = array();
        $where_clauses[] = "{$table_posts}.post_status = 'publish'";
        if ( ! empty( $noindexed_ids ) ) {
            $where_clauses[] = "{$table_posts}.ID NOT IN (" . implode( ',', $noindexed_ids ) . ")";
        }

        // Фильтр по типам / разделам
        if ( $current_section === 'post' ) {
            if ( isset( $all_public_types['post'] ) ) {
                $post_cond = "{$table_posts}.post_type = 'post'";
                if ( ! empty( $store_ids ) ) {
                    $post_cond .= " AND {$table_posts}.ID NOT IN (" . implode( ',', $store_ids ) . ")";
                }
                $where_clauses[] = $post_cond;
            } else {
                $where_clauses[] = '1 = 0';
            }
        } elseif ( $current_section === 'page' ) {
            $where_clauses[] = isset( $all_public_types['page'] ) ? "{$table_posts}.post_type = 'page'" : '1 = 0';
        } elseif ( $current_section === 'ali_sale' ) {
            $where_clauses[] = isset( $all_public_types['ali_sale'] ) ? "{$table_posts}.post_type = 'ali_sale'" : '1 = 0';
        } elseif ( $current_section === 'qa' ) {
            $where_clauses[] = isset( $all_public_types['dwqa-question'] ) ? "{$table_posts}.post_type = 'dwqa-question'" : '1 = 0';
        } elseif ( $current_section === 'news' ) {
            $news_types = array_intersect( array( 'ali-news', 'ali_news' ), array_keys( $all_public_types ) );
            $where_clauses[] = ! empty( $news_types ) ? "{$table_posts}.post_type IN ('" . implode( "','", array_map( 'esc_sql', $news_types ) ) . "')" : '1 = 0';
        } elseif ( $current_section === 'store' ) {
            if ( ! empty( $store_ids ) ) {
                $where_clauses[] = "{$table_posts}.ID IN (" . implode( ',', $store_ids ) . ")";
            } else {
                $where_clauses[] = '1 = 0';
            }
        } else {
            // all
            if ( ! empty( $all_public_types ) ) {
                $types_in = "'" . implode( "','", array_map( 'esc_sql', array_keys( $all_public_types ) ) ) . "'";
                $where_clauses[] = "{$table_posts}.post_type IN ({$types_in})";
            } else {
                $where_clauses[] = '1 = 0';
            }
        }

        // Поиск (поддерживает обычный текст, полный URL, относительный путь, слаг или ID)
        if ( ! empty( $search_query ) ) {
            $raw_search  = $search_query;
            $slug_search = '';

            // 1. Извлекаем слаг, если передан полный или относительный URL
            if ( preg_match( '#^https?://#i', $raw_search ) ) {
                $parsed_path = parse_url( $raw_search, PHP_URL_PATH );
                if ( $parsed_path ) {
                    $path_parts = array_values( array_filter( explode( '/', trim( (string) $parsed_path, '/' ) ) ) );
                    $slug_search = ! empty( $path_parts ) ? end( $path_parts ) : '';
                }
            } elseif ( strpos( $raw_search, '/' ) !== false ) {
                $clean = preg_replace( '#^https?://#i', '', $raw_search );
                $parts = array_values( array_filter( explode( '/', trim( $clean, '/' ) ) ) );
                // Если первая часть - домен (содержит точку, например aliprofi.ru)
                if ( count( $parts ) > 1 && strpos( $parts[0], '.' ) !== false ) {
                    array_shift( $parts );
                }
                $slug_search = ! empty( $parts ) ? end( $parts ) : '';
            }

            $like_raw = '%' . $wpdb->esc_like( $raw_search ) . '%';

            // Если введено точное число (ID статьи)
            if ( is_numeric( $raw_search ) ) {
                $post_id_search = intval( $raw_search );
                $where_clauses[] = $wpdb->prepare(
                    "({$table_posts}.ID = %d OR {$table_posts}.post_title LIKE %s OR {$table_posts}.post_name LIKE %s)",
                    $post_id_search,
                    $like_raw,
                    $like_raw
                );
            } elseif ( ! empty( $slug_search ) ) {
                // Если был передан URL — ищем по извлеченному слагу (точное совпадение и LIKE)
                $like_slug = '%' . $wpdb->esc_like( $slug_search ) . '%';
                $where_clauses[] = $wpdb->prepare(
                    "({$table_posts}.post_name = %s OR {$table_posts}.post_name LIKE %s OR {$table_posts}.post_title LIKE %s)",
                    $slug_search,
                    $like_slug,
                    $like_slug
                );
            } else {
                // Обычный текстовый поиск
                $where_clauses[] = $wpdb->prepare(
                    "({$table_posts}.post_title LIKE %s OR {$table_posts}.post_name LIKE %s)",
                    $like_raw,
                    $like_raw
                );
            }
        }

        // Фильтр по E-E-A-T
        if ( $eeat_filter === 'verified' ) {
            $where_clauses[] = "({$table_posts}.post_content LIKE '%[mb_verified%' OR {$table_posts}.post_content LIKE '%[ali_verified%' OR {$table_posts}.post_content LIKE '%[ali_eeat_badge%' OR {$table_posts}.post_content LIKE '%ap-eeat-badge%' OR ({$table_posts}.post_type = 'dwqa-question' AND {$table_posts}.ID IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_dwqa_best_answer' AND meta_value != '')))";
        } elseif ( $eeat_filter === 'unverified' ) {
            $where_clauses[] = "({$table_posts}.post_content NOT LIKE '%[mb_verified%' AND {$table_posts}.post_content NOT LIKE '%[ali_verified%' AND {$table_posts}.post_content NOT LIKE '%[ali_eeat_badge%' AND {$table_posts}.post_content NOT LIKE '%ap-eeat-badge%' AND NOT ({$table_posts}.post_type = 'dwqa-question' AND {$table_posts}.ID IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_dwqa_best_answer' AND meta_value != '')))";
        }

        // Сортировка и JOIN с Top-Page
        $join_clause = "";
        $order_by_sql = "{$table_posts}.post_modified DESC";

        $has_daily = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_tpd ) );
        $has_main  = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_tp ) );

        if ( $has_daily ) {
            $join_clause .= " LEFT JOIN (
                SELECT postnumber, SUM(cntaccess) as views_month 
                FROM {$table_tpd} 
                WHERE dp_date >= '{$date_30}' 
                GROUP BY postnumber
            ) tpd ON {$table_posts}.ID = tpd.postnumber ";
        }

        if ( $has_main ) {
            $join_clause .= " LEFT JOIN {$table_tp} tp ON {$table_posts}.ID = tp.postnumber ";
        }

        // JOIN с кэшем просмотров GA4 за 30 дней
        $join_clause .= " LEFT JOIN {$wpdb->postmeta} pm_ga4 ON ({$table_posts}.ID = pm_ga4.post_id AND pm_ga4.meta_key = '_ali_seo_ga4_views_30') ";

        // Фильтр по посещаемости
        if ( $traffic_filter === 'active' && $has_daily ) {
            $where_clauses[] = "COALESCE(tpd.views_month, 0) > 0";
        } elseif ( $traffic_filter === 'zero' && $has_daily ) {
            $where_clauses[] = "COALESCE(tpd.views_month, 0) = 0";
        } elseif ( $traffic_filter === 'ga4_active' ) {
            $where_clauses[] = "CAST(COALESCE(pm_ga4.meta_value, 0) AS UNSIGNED) > 0";
        } elseif ( $traffic_filter === 'ga4_zero' ) {
            $where_clauses[] = "CAST(COALESCE(pm_ga4.meta_value, 0) AS UNSIGNED) = 0";
        }

        // Фильтр по ROI-потенциалу (Google/Яндекс: позиции 4-15, низкий CTR, Топ-1-3)
        $roi_ordered_ids = array();
        if ( 'all' !== $roi_filter ) {
            $roi_ordered_ids = self::get_roi_post_ids( $roi_filter, $roi_se );
            if ( ! empty( $roi_ordered_ids ) ) {
                $where_clauses[] = "{$table_posts}.ID IN (" . implode( ',', $roi_ordered_ids ) . ")";
            } else {
                $where_clauses[] = '1 = 0';
            }
        }

        // Фильтр по диапазонам показов и кликов (0, 1-10, 11-50, >50)
        if ( 'all' !== $imp_range || 'all' !== $clk_range ) {
            $metrics_ids = self::get_metrics_range_post_ids( $imp_range, $clk_range, $roi_se );
            if ( ! empty( $metrics_ids ) ) {
                $where_clauses[] = "{$table_posts}.ID IN (" . implode( ',', $metrics_ids ) . ")";
            } else {
                $where_clauses[] = '1 = 0';
            }
        }

        // Определение сортировки (поддержка ASC и DESC)
        if ( 'roi_desc' === $orderby && ! empty( $roi_ordered_ids ) ) {
            $order_by_sql = "FIELD({$table_posts}.ID, " . implode( ',', $roi_ordered_ids ) . ")";
        } elseif ( $orderby === 'views_month' && $has_daily ) {
            $order_by_sql = "COALESCE(tpd.views_month, 0) DESC, {$table_posts}.post_modified DESC";
        } elseif ( $orderby === 'views_month_asc' && $has_daily ) {
            $order_by_sql = "COALESCE(tpd.views_month, 0) ASC, {$table_posts}.post_modified ASC";
        } elseif ( $orderby === 'views_all' && $has_main ) {
            $order_by_sql = "COALESCE(tp.cntaccess, 0) DESC, {$table_posts}.post_modified DESC";
        } elseif ( $orderby === 'views_all_asc' && $has_main ) {
            $order_by_sql = "COALESCE(tp.cntaccess, 0) ASC, {$table_posts}.post_modified ASC";
        } elseif ( $orderby === 'ga4_views' ) {
            $order_by_sql = "CAST(COALESCE(pm_ga4.meta_value, 0) AS UNSIGNED) DESC, {$table_posts}.post_modified DESC";
        } elseif ( $orderby === 'ga4_views_asc' ) {
            $order_by_sql = "CAST(COALESCE(pm_ga4.meta_value, 0) AS UNSIGNED) ASC, {$table_posts}.post_modified ASC";
        } elseif ( $orderby === 'date_desc' ) {
            $order_by_sql = "{$table_posts}.post_date DESC";
        } elseif ( $orderby === 'date_asc' ) {
            $order_by_sql = "{$table_posts}.post_date ASC";
        } elseif ( $orderby === 'modified_desc' ) {
            $order_by_sql = "{$table_posts}.post_modified DESC";
        } elseif ( $orderby === 'modified_asc' ) {
            $order_by_sql = "{$table_posts}.post_modified ASC";
        } elseif ( $orderby === 'title_asc' ) {
            $order_by_sql = "{$table_posts}.post_title ASC";
        } elseif ( $orderby === 'title_desc' ) {
            $order_by_sql = "{$table_posts}.post_title DESC";
        } elseif ( $orderby === 'id_desc' ) {
            $order_by_sql = "{$table_posts}.ID DESC";
        } elseif ( $orderby === 'id_asc' ) {
            $order_by_sql = "{$table_posts}.ID ASC";
        }

        $where_sql = implode( ' AND ', $where_clauses );

        // Считаем общее количество найденных постов
        $total_items = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT {$table_posts}.ID) FROM {$table_posts} {$join_clause} WHERE {$where_sql}" );
        $total_pages = ceil( $total_items / $per_page );
        $offset      = ( $paged - 1 ) * $per_page;

        // Выбираем посты
        $posts_sql = "SELECT {$table_posts}.* FROM {$table_posts} {$join_clause} WHERE {$where_sql} ORDER BY {$order_by_sql} LIMIT {$per_page} OFFSET {$offset}";
        $posts = $wpdb->get_results( $posts_sql );
        if ( ! is_array( $posts ) ) {
            $posts = array();
        }

        // Вытягиваем ID постов для пакетного получения статистики Top-Page
        $post_ids = wp_list_pluck( $posts, 'ID' );
        $tp_stats = self::get_top_page_stats( $post_ids );

        $nonce = wp_create_nonce( 'ali_seo_pages_hub_nonce' );

        $genai_summary = array( 'clicks' => 0, 'impressions' => 0, 'ctr' => 0 );
        $genai_pages   = array();
        if ( class_exists( 'Seo_Core_GSC' ) ) {
            $refresh_genai = isset( $_GET['refresh_genai'] ) && '1' === $_GET['refresh_genai'];
            $gsc_hub       = new Seo_Core_GSC();
            $genai_summary = $gsc_hub->get_generative_ai_summary( 30, $refresh_genai );
            $genai_pages   = $gsc_hub->get_generative_ai_pages( 500, 30, $refresh_genai );
            if ( is_array( $genai_pages ) ) {
                foreach ( $genai_pages as $gp ) {
                    $gp_path = '/' . ltrim( (string) wp_parse_url( $gp['url'] ?? '', PHP_URL_PATH ), '/' );
                    self::$genai_map[ trailingslashit( strtolower( $gp_path ) ) ] = $gp;
                }
            }
        }
        ?>

        <div class="wrap ali-pages-hub">
            <div class="ali-hub-header">
                <div class="ali-hub-header__left">
                    <h1 class="ali-hub-title">📑 Каталог всех страниц, E-E-A-T & Трафик</h1>
                    <p class="ali-hub-subtitle">Полная карта страниц сайта с мониторингом посещаемости, Google Search Console, Яндекс Вебмастера и статуса верификации асессорами.</p>
                </div>
                <div class="ali-hub-header__right" style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                    <?php
                    $ga4_last_sync = get_option( 'ali_seo_ga4_last_sync', '' );
                    $ga4_sync_hint = $ga4_last_sync ? 'Последняя синхронизация: ' . date_i18n( 'd.m.Y H:i', strtotime( $ga4_last_sync ) ) : 'Загрузить просмотры за 30 дней из Google Analytics 4';
                    ?>
                    <button type="button" id="ali-sync-ga4-btn" class="button ali-ga4-btn" title="<?php echo esc_attr( $ga4_sync_hint ); ?>">
                        📊 Загрузить GA4 (30 дн.)<?php echo $ga4_last_sync ? ' • ' . esc_html( date_i18n( 'd.m H:i', strtotime( $ga4_last_sync ) ) ) : ''; ?>
                    </button>
                    <button type="button" id="ali-batch-fetch-btn" class="button button-primary ali-batch-btn">
                        ⚡ Проверить SEO (Яндекс + GSC) для всех на странице
                    </button>
                </div>
            </div>

            <!-- Сводка Google AI Overviews / AI Mode -->
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; background:#FFF4E8; border:1px solid #f0d8be; border-radius:8px; padding:10px 14px; margin-bottom:14px; font-size:13px; color:#1e293b;">
                <div>
                    <strong>🤖 Google AI Overviews / AI Mode (30 дн.):</strong>
                    <span style="margin-left:8px;">Клики: <strong><?php echo number_format( intval( $genai_summary['clicks'] ?? 0 ), 0, '', ' ' ); ?></strong></span>
                    <span style="margin:0 6px; color:#cbd5e1;">|</span>
                    <span>Показы: <strong><?php echo number_format( intval( $genai_summary['impressions'] ?? 0 ), 0, '', ' ' ); ?></strong></span>
                    <span style="margin:0 6px; color:#cbd5e1;">|</span>
                    <span>CTR: <strong><?php echo esc_html( $genai_summary['ctr'] ?? 0 ); ?>%</strong></span>
                    <span style="margin:0 6px; color:#cbd5e1;">|</span>
                    <span>Страниц в ответах ИИ: <strong><?php echo intval( count( self::$genai_map ) ); ?></strong></span>
                </div>
                <a href="<?php echo esc_url( add_query_arg( 'refresh_genai', '1' ) ); ?>" class="button button-small" title="Обновить данные Google AI Overviews из GSC">🔄 Обновить AI-данные</a>
            </div>

            <!-- Индикатор пакетной загрузки -->
            <div id="ali-batch-progress" class="ali-batch-progress" style="display:none;">
                <div class="ali-batch-progress__bar">
                    <div id="ali-batch-progress-fill" class="ali-batch-progress__fill" style="width: 0%;"></div>
                </div>
                <div class="ali-batch-progress__text">
                    <span id="ali-batch-progress-status">Загрузка данных поисковиков...</span>
                    <span id="ali-batch-progress-count">0 / 0</span>
                </div>
            </div>

            <!-- Быстрые фильтры-кнопки по разделам -->
            <div class="ali-hub-tabs">
                <?php
                $tab_items = array(
                    'all'      => array( 'label' => '🌐 Все страницы', 'count' => $counts['all'] ),
                    'post'     => array( 'label' => '📝 Статьи',      'count' => $counts['post'] ),
                    'page'     => array( 'label' => '📄 Страницы',    'count' => $counts['page'] ),
                    'ali_sale' => array( 'label' => '🏷️ Скидки',      'count' => $counts['ali_sale'] ),
                    'store'    => array( 'label' => '🏪 Магазины',    'count' => $counts['store'] ),
                    'qa'       => array( 'label' => '❓ Вопросы',     'count' => $counts['qa'] ),
                    'news'     => array( 'label' => '📰 Новости',     'count' => $counts['news'] ),
                );

                foreach ( $tab_items as $tab_key => $tab_val ) :
                    $is_active = ( $current_section === $tab_key );
                    $url = add_query_arg( array(
                        'page'    => 'seo-core-best-hub',
                        'section' => $tab_key,
                        'paged'   => 1
                    ), admin_url( 'admin.php' ) );
                ?>
                    <a href="<?php echo esc_url( $url ); ?>" class="ali-hub-tab <?php echo $is_active ? 'is-active' : ''; ?>">
                        <span class="ali-hub-tab__label"><?php echo esc_html( $tab_val['label'] ); ?></span>
                        <span class="ali-hub-tab__badge"><?php echo esc_html( $tab_val['count'] ); ?></span>
                    </a>
                <?php endforeach; ?>
            </div>

            <!-- Панель фильтров и поиска -->
            <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="ali-hub-toolbar">
                <input type="hidden" name="page" value="seo-core-best-hub">
                <input type="hidden" name="section" value="<?php echo esc_attr( $current_section ); ?>">

                <div class="ali-hub-toolbar__filters">
                    <!-- Фильтр E-E-A-T -->
                    <div class="ali-hub-filter-group">
                        <label>🛡️ E-E-A-T:</label>
                        <select name="eeat" onchange="this.form.submit()">
                            <option value="all" <?php selected( $eeat_filter, 'all' ); ?>>Все статусы</option>
                            <option value="verified" <?php selected( $eeat_filter, 'verified' ); ?>>⭐ Только проверенные</option>
                            <option value="unverified" <?php selected( $eeat_filter, 'unverified' ); ?>>⏳ Не проверенные</option>
                        </select>
                    </div>

                    <!-- Фильтр трафика Top-Page / GA4 -->
                    <div class="ali-hub-filter-group">
                        <label>🔥 Трафик:</label>
                        <select name="traffic" onchange="this.form.submit()">
                            <option value="all" <?php selected( $traffic_filter, 'all' ); ?>>Любой</option>
                            <option value="active" <?php selected( $traffic_filter, 'active' ); ?>>🔥 Top-Page &gt; 0 (30 дн.)</option>
                            <option value="zero" <?php selected( $traffic_filter, 'zero' ); ?>>💀 Top-Page = 0 (30 дн.)</option>
                            <option value="ga4_active" <?php selected( $traffic_filter, 'ga4_active' ); ?>>📊 GA4 &gt; 0 (30 дн.)</option>
                            <option value="ga4_zero" <?php selected( $traffic_filter, 'ga4_zero' ); ?>>🪦 GA4 = 0 (30 дн.)</option>
                        </select>
                    </div>

                    <!-- Фильтр ROI (Google/Яндекс точки роста и Content Pruning) -->
                    <div class="ali-hub-filter-group">
                        <label>🎯 SEO-анализ:</label>
                        <select name="roi" onchange="this.form.submit()">
                            <option value="all" <?php selected( $roi_filter, 'all' ); ?>>Все страницы</option>
                            <option value="almost_winners" <?php selected( $roi_filter, 'almost_winners' ); ?>>🎯 Почти успешные (поз. 4–15 / низкий CTR)</option>
                            <option value="pos_4_15" <?php selected( $roi_filter, 'pos_4_15' ); ?>>📈 Позиции 4–15 (шаг до Топ-3)</option>
                            <option value="pos_11_20" <?php selected( $roi_filter, 'pos_11_20' ); ?>>🥈 2-я страница (поз. 11–20 → в Топ-10)</option>
                            <option value="low_ctr" <?php selected( $roi_filter, 'low_ctr' ); ?>>✍️ Высокие показы, CTR &lt; 3%</option>
                            <option value="declining" <?php selected( $roi_filter, 'declining' ); ?>>📉 Просевшие (упали клики / позиции)</option>
                            <option value="beyond_top30" <?php selected( $roi_filter, 'beyond_top30' ); ?>>🥉 Вне Топ-30 (&gt;60 дн. — слияние / удаление)</option>
                            <option value="zombie" <?php selected( $roi_filter, 'zombie' ); ?>>💀 Зомби-страницы (&gt;90 дн., 0 трафика)</option>
                            <option value="top_1_3" <?php selected( $roi_filter, 'top_1_3' ); ?>>🏆 Лидеры Топ-1–3 (не трогать)</option>
                        </select>
                        <select name="roi_se" onchange="this.form.submit()" title="По какому поисковику фильтровать">
                            <option value="both" <?php selected( $roi_se, 'both' ); ?>>🌐 Я + G</option>
                            <option value="yandex" <?php selected( $roi_se, 'yandex' ); ?>>Яндекс</option>
                            <option value="google" <?php selected( $roi_se, 'google' ); ?>>Google</option>
                        </select>
                    </div>

                    <!-- Фильтры по показам и кликам (поиск мёртвых страниц) -->
                    <div class="ali-hub-filter-group">
                        <label>👁️ Показы:</label>
                        <select name="imp_range" onchange="this.form.submit()">
                            <option value="all" <?php selected( $imp_range, 'all' ); ?>>Любые</option>
                            <option value="0" <?php selected( $imp_range, '0' ); ?>>0 показов</option>
                            <option value="1_10" <?php selected( $imp_range, '1_10' ); ?>>1–10 показов</option>
                            <option value="11_50" <?php selected( $imp_range, '11_50' ); ?>>11–50 показов</option>
                            <option value="51_plus" <?php selected( $imp_range, '51_plus' ); ?>>&gt; 50 показов</option>
                        </select>
                    </div>

                    <div class="ali-hub-filter-group">
                        <label>🖱️ Клики:</label>
                        <select name="clk_range" onchange="this.form.submit()">
                            <option value="all" <?php selected( $clk_range, 'all' ); ?>>Любые</option>
                            <option value="0" <?php selected( $clk_range, '0' ); ?>>0 кликов</option>
                            <option value="1_10" <?php selected( $clk_range, '1_10' ); ?>>1–10 кликов</option>
                            <option value="11_50" <?php selected( $clk_range, '11_50' ); ?>>11–50 кликов</option>
                            <option value="51_plus" <?php selected( $clk_range, '51_plus' ); ?>>&gt; 50 кликов</option>
                        </select>
                    </div>

                    <!-- Сортировка -->
                    <div class="ali-hub-filter-group">
                        <label>Сортировка:</label>
                        <select name="orderby" onchange="this.form.submit()">
                            <option value="views_month" <?php selected( $orderby, 'views_month' ); ?>>Top-Page 30 дн. ↓</option>
                            <option value="views_month_asc" <?php selected( $orderby, 'views_month_asc' ); ?>>Top-Page 30 дн. ↑ (с 0)</option>
                            <option value="ga4_views" <?php selected( $orderby, 'ga4_views' ); ?>>GA4 за 30 дн. ↓</option>
                            <option value="ga4_views_asc" <?php selected( $orderby, 'ga4_views_asc' ); ?>>GA4 за 30 дн. ↑ (с 0)</option>
                            <option value="views_all" <?php selected( $orderby, 'views_all' ); ?>>Top-Page всё время ↓</option>
                            <option value="views_all_asc" <?php selected( $orderby, 'views_all_asc' ); ?>>Top-Page всё время ↑ (с 0)</option>
                            <option value="modified_desc" <?php selected( $orderby, 'modified_desc' ); ?>>Недавно обновлённые ↓</option>
                            <option value="modified_asc" <?php selected( $orderby, 'modified_asc' ); ?>>Давно не обновлялись ↑</option>
                            <option value="date_desc" <?php selected( $orderby, 'date_desc' ); ?>>Дата публикации ↓</option>
                            <option value="title_asc" <?php selected( $orderby, 'title_asc' ); ?>>По названию (А-Я)</option>
                        </select>
                    </div>

                    <!-- Количество на страницу -->
                    <div class="ali-hub-filter-group">
                        <label>На стр.:</label>
                        <select name="per_page" onchange="this.form.submit()">
                            <option value="25" <?php selected( $per_page, 25 ); ?>>25</option>
                            <option value="50" <?php selected( $per_page, 50 ); ?>>50</option>
                            <option value="100" <?php selected( $per_page, 100 ); ?>>100</option>
                        </select>
                    </div>
                </div>

                <div class="ali-hub-toolbar__search">
                    <input type="search" name="s" value="<?php echo esc_attr( $search_query ); ?>" placeholder="Поиск по названию или URL..." class="regular-text">
                    <button type="submit" class="button">Найти</button>
                    <?php if ( ! empty( $search_query ) || $eeat_filter !== 'all' || $traffic_filter !== 'all' || $roi_filter !== 'all' || $roi_se !== 'both' || $imp_range !== 'all' || $clk_range !== 'all' || ! in_array( $orderby, array( 'views_month', 'roi_desc' ), true ) ) : ?>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=seo-core-best-hub&section=' . $current_section ) ); ?>" class="button button-link-delete">Сбросить</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php
            $roi_hints = array(
                'almost_winners' => '🎯 <b>Максимальный ROI (2–4 нед.):</b> страницы на позициях 4–15 или с высокими показами и низким CTR (&lt;3%). Доработайте Title/Description, добавьте ответы на частые вопросы и перелинковку.',
                'pos_4_15'       => '📈 <b>Шаг до Топ-3:</b> страницы уже в зоне видимости (поз. 4–15). Усильте коммерческие блоки, таблицы сравнения, E-E-A-T и внутренние анкоры.',
                'pos_11_20'      => '🥈 <b>2-я страница выдачи (поз. 11–20):</b> Google уже доверяет странице, но не хватает релевантности. Расширьте контент недостающими подтемами, обновите дату/факты и поставьте 3–5 внутренних ссылок с сильных статей.',
                'low_ctr'        => '✍️ <b>Низкий CTR при высоких показах:</b> вас видят, но не кликают. Перепишите SEO Title и Description (добавьте выгоду, цифры, <code>[currentyear]</code> / <code>[upcomingmonth]</code>) и проверьте микроразметку.',
                'declining'      => '📉 <b>Просевшие страницы:</b> клики упали минимум на 20% или позиции снизились на 2+ пункта. Проверьте конкурентов в выдаче и обновите устаревшую информацию.',
                'beyond_top30'   => '🥉 <b>Вне Топ-30 (старше 60 дн.):</b> статья не пробилась в Топ-30 ни в Google, ни в Яндексе. Проверьте каннибализацию: объедините с более сильной статьёй (слияние + 301-редирект) или удалите.',
                'zombie'         => '💀 <b>Зомби-страницы (Content Pruning):</b> опубликованы более 90 дней назад, 0 просмотров в GA4 и ≤5 в Top-Page. Кандидаты на удаление с 301-редиректом или полное переписывание под новый запрос.',
                'top_1_3'        => '🏆 <b>Лидеры Топ-1–3:</b> стабильный трафик и высокий CTR — не меняйте структуру без острой необходимости.',
            );
            if ( 'all' !== $roi_filter && isset( $roi_hints[ $roi_filter ] ) ) :
            ?>
                <div style="background:#eff6ff;border:1px solid #bfdbfe;border-left:4px solid #2563eb;border-radius:6px;padding:10px 14px;margin-bottom:14px;font-size:12.5px;color:#1e3a8a;">
                    <?php echo wp_kses_post( $roi_hints[ $roi_filter ] ); ?>
                </div>
            <?php endif; ?>

            <!-- Основная таблица страниц -->
            <div class="ali-hub-table-wrapper">
                <table class="wp-list-table widefat striped ali-hub-table">
                    <thead>
                        <tr>
                            <?php echo self::render_sortable_th( 'ID', 'id_desc', 'id_asc', $orderby, '56px' ); ?>
                            <?php echo self::render_sortable_th( 'Страница и URL', 'title_asc', 'title_desc', $orderby, '23%' ); ?>
                            <th style="width: 96px;">Раздел</th>
                            <th style="width: 86px;" title="Статус проверки E-E-A-T">🛡️ E-E-A-T</th>
                            <th style="width: 190px;">
                                <div class="ali-th-sort-group">
                                    <span>🔥 Трафик:</span>
                                    <?php
                                    $tp_next  = ( 'views_month' === $orderby ) ? 'views_month_asc' : 'views_month';
                                    $tp_arrow = ( 'views_month' === $orderby ) ? '↓' : ( ( 'views_month_asc' === $orderby ) ? '↑' : '↕' );
                                    $ga_next  = ( 'ga4_views' === $orderby ) ? 'ga4_views_asc' : 'ga4_views';
                                    $ga_arrow = ( 'ga4_views' === $orderby ) ? '↓' : ( ( 'ga4_views_asc' === $orderby ) ? '↑' : '↕' );
                                    ?>
                                    <a href="<?php echo esc_url( add_query_arg( array( 'orderby' => $tp_next, 'paged' => 1 ) ) ); ?>" class="ali-sort-pill <?php echo in_array( $orderby, array( 'views_month', 'views_month_asc' ), true ) ? 'is-sorted' : ''; ?>">TP <?php echo esc_html( $tp_arrow ); ?></a>
                                    <a href="<?php echo esc_url( add_query_arg( array( 'orderby' => $ga_next, 'paged' => 1 ) ) ); ?>" class="ali-sort-pill <?php echo in_array( $orderby, array( 'ga4_views', 'ga4_views_asc' ), true ) ? 'is-sorted' : ''; ?>">GA4 <?php echo esc_html( $ga_arrow ); ?></a>
                                </div>
                            </th>
                            <th style="width: 112px;">🔍 Индекс</th>
                            <th style="min-width: 400px;">🌐 Поисковики (GSC &amp; Яндекс)</th>
                        </tr>
                    </thead>
                    <tbody id="ali-hub-table-body">
                        <?php if ( empty( $posts ) ) : ?>
                            <tr>
                                <td colspan="7" style="text-align: center; padding: 40px; color: #888;">
                                    Страницы не найдены. Попробуйте изменить параметры фильтрации или поисковый запрос.
                                </td>
                            </tr>
                        <?php else : ?>
                            <?php foreach ( $posts as $p ) :
                                $permalink = get_permalink( $p->ID );
                                $edit_url  = get_edit_post_link( $p->ID );
                                $section   = self::get_item_section( $p );
                                $eeat      = self::get_eeat_info( $p );
                                $stats     = $tp_stats[$p->ID] ?? array( 'all' => 0, 'month' => 0 );

                                // Кэшированные данные поисковиков
                                $ya_cached  = get_post_meta( $p->ID, '_ali_seo_ya_stats_30', true );
                                $ya_prev    = get_post_meta( $p->ID, '_ali_seo_ya_prev_30', true );
                                if ( $ya_prev && isset( $ya_prev['clicks'], $ya_prev['impressions'] ) && (int)$ya_prev['clicks'] === 114 && (int)$ya_prev['impressions'] === 1730 ) {
                                    $ya_prev = null;
                                }
                                $gsc_cached  = get_post_meta( $p->ID, '_ali_seo_gsc_stats_30', true );
                                $gsc_prev    = get_post_meta( $p->ID, '_ali_seo_gsc_prev_30', true );
                                $stats_time  = get_post_meta( $p->ID, '_ali_seo_stats_updated', true );
                                $ga4_views   = get_post_meta( $p->ID, '_ali_seo_ga4_views_30', true );
                                $ga4_users   = get_post_meta( $p->ID, '_ali_seo_ga4_users_30', true );
                                $index_check = get_post_meta( $p->ID, '_ali_seo_index_check', true );
                            ?>
                                <tr id="ali-row-<?php echo esc_attr( $p->ID ); ?>" class="ali-hub-row" data-id="<?php echo esc_attr( $p->ID ); ?>" data-url="<?php echo esc_url( $permalink ); ?>">
                                    <td class="ali-col-id">
                                        <span class="ali-id-tag">#<?php echo esc_html( $p->ID ); ?></span>
                                    </td>
                                    <td class="ali-col-title">
                                        <div class="ali-title-wrap">
                                            <a href="<?php echo esc_url( $edit_url ); ?>" class="ali-post-title" target="_blank" title="Редактировать в админке">
                                                <b><?php echo esc_html( $p->post_title ?: '(Без заголовка)' ); ?></b>
                                            </a>
                                            <div class="ali-post-url">
                                                <a href="<?php echo esc_url( $permalink ); ?>" target="_blank" class="ali-permalink" title="Открыть страницу на сайте">
                                                    <?php echo esc_html( wp_make_link_relative( $permalink ) ); ?> ↗
                                                </a>
                                            </div>
                                            <div class="ali-post-meta-sub">
                                                <span>Обновлено: <?php echo esc_html( get_the_modified_date( 'd.m.Y H:i', $p->ID ) ); ?></span>
                                                <span class="ali-sep">•</span>
                                                <a href="<?php echo esc_url( $edit_url ); ?>" class="ali-quick-edit">✏️ Редактировать</a>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="ali-col-section">
                                        <span class="ali-section-pill" style="border-left-color: <?php echo esc_attr( $section['color'] ); ?>;">
                                            <?php echo esc_html( $section['label'] ); ?>
                                        </span>
                                    </td>
                                    <td class="ali-col-eeat">
                                        <?php if ( $eeat['verified'] ) :
                                            $eeat_tip = trim( $eeat['status'] . ( $eeat['type'] ? ' • ' . $eeat['type'] : '' ) . ( $eeat['date'] ? ' • ' . $eeat['date'] : '' ) );
                                        ?>
                                            <span class="ali-eeat-pill is-verified" title="<?php echo esc_attr( $eeat_tip ); ?>">
                                                ⭐ <?php echo esc_html( $eeat['score'] ?: '4.9' ); ?>
                                            </span>
                                            <?php if ( ! empty( $eeat['type'] ) ) : ?>
                                                <div class="ali-eeat-sub"><?php echo esc_html( $eeat['type'] ); ?></div>
                                            <?php endif; ?>
                                        <?php else : ?>
                                            <span class="ali-eeat-pill is-unverified" title="Шорткод [mb_verified] или [ali_verified] не найден">
                                                ⏳ Нет
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="ali-col-traffic">
                                        <div class="ali-traffic-metrics">
                                            <div class="ali-metric-box <?php echo $stats['month'] > 0 ? 'is-active' : 'is-zero'; ?>" title="Просмотры по плагину Top-Page за 30 дней">
                                                <div class="ali-metric-label">TP 30Д</div>
                                                <div class="ali-metric-val"><?php echo number_format( $stats['month'] ); ?></div>
                                            </div>
                                            <div class="ali-metric-box is-alltime" title="Просмотры по плагину Top-Page за всё время">
                                                <div class="ali-metric-label">TP ВСЕГО</div>
                                                <div class="ali-metric-val"><?php echo number_format( $stats['all'] ); ?></div>
                                            </div>
                                            <?php $ga4_v = ( '' !== $ga4_views ) ? intval( $ga4_views ) : null; ?>
                                            <div class="ali-metric-box <?php echo ( null !== $ga4_v && $ga4_v > 0 ) ? 'is-ga4' : 'is-zero'; ?>" title="<?php echo ( null !== $ga4_v ) ? esc_attr( 'Google Analytics 4 за 30 дн. (пользователей: ' . intval( $ga4_users ) . ')' ) : 'Нажмите «Загрузить GA4 (30 дн.)» вверху страницы'; ?>">
                                                <div class="ali-metric-label">GA4 30Д</div>
                                                <div class="ali-metric-val"><?php echo ( null !== $ga4_v ) ? number_format( $ga4_v ) : '—'; ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="ali-col-index">
                                        <div class="ali-index-cell-content" id="ali-index-data-<?php echo esc_attr( $p->ID ); ?>">
                                            <?php self::render_index_cell( $p->ID, $permalink, $index_check ); ?>
                                        </div>
                                    </td>
                                    <td class="ali-col-seo">
                                        <div class="ali-seo-cell-content" id="ali-seo-data-<?php echo esc_attr( $p->ID ); ?>">
                                            <?php if ( $ya_cached || $gsc_cached ) : ?>
                                                <?php self::render_seo_cell_data( $ya_cached, $gsc_cached, $stats_time, $p->ID, $permalink, $ya_prev, $gsc_prev ); ?>
                                            <?php else : ?>
                                                <button type="button" class="button ali-fetch-single-btn" data-id="<?php echo esc_attr( $p->ID ); ?>" data-url="<?php echo esc_url( $permalink ); ?>">
                                                    🔄 Получить данные
                                                </button>
                                                <?php $genai_row = self::get_genai_for_url( $permalink ); ?>
                                                <?php if ( $genai_row ) : ?>
                                                    <div style="margin-top:5px; font-size:11px; color:#9a3412; background:#FFF4E8; border:1px solid #f0d8be; border-radius:4px; padding:2px 6px; display:inline-block;">
                                                        🤖 AI: <b><?php echo intval( $genai_row['clicks'] ); ?></b> кл. • <b><?php echo number_format( intval( $genai_row['impressions'] ), 0, '', ' ' ); ?></b> пок. • CTR <?php echo esc_html( $genai_row['ctr'] ); ?>%
                                                    </div>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Пагинация -->
            <?php if ( $total_pages > 1 ) : ?>
                <div class="ali-hub-pagination">
                    <span class="ali-pagination-total">
                        Страница <b><?php echo intval( $paged ); ?></b> из <b><?php echo intval( $total_pages ); ?></b> • Всего найдено: <b><?php echo number_format( $total_items ); ?></b> записей
                    </span>
                    <div class="ali-pagination-links">
                        <?php
                        echo paginate_links( array(
                            'base'      => add_query_arg( 'paged', '%#%' ),
                            'format'    => '',
                            'prev_text' => '« Назад',
                            'next_text' => 'Вперёд »',
                            'total'     => $total_pages,
                            'current'   => $paged,
                            'mid_size'  => 2,
                            'end_size'  => 1,
                        ) );
                        ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- JS скрипт страницы -->
        <script>
        jQuery(document).ready(function($) {
            var nonce = '<?php echo esc_js( $nonce ); ?>';

            // Одиночный запрос на получение данных
            $(document).on('click', '.ali-fetch-single-btn', function(e) {
                e.preventDefault();
                var $btn = $(this);
                var postId = $btn.data('id');
                var postUrl = $btn.data('url');
                var $cell = $('#ali-seo-data-' + postId);

                $btn.prop('disabled', true).text('⏳ Загрузка...');

                fetchSeoData(postId, postUrl, function(success, data) {
                    if (success) {
                        $cell.html(renderSeoHtml(data, postId, postUrl));
                    } else {
                        $cell.html('<span class="ali-err-text">Ошибка API</span> <button type="button" class="button ali-fetch-single-btn" data-id="' + postId + '" data-url="' + postUrl + '">Повторить</button>');
                    }
                });
            });

            // Функция AJAX запроса к бэкенду
            function fetchSeoData(postId, url, callback) {
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    dataType: 'json',
                    data: {
                        action: 'ali_seo_fetch_page_seo_data',
                        nonce: nonce,
                        post_id: postId,
                        url: url
                    },
                    success: function(resp) {
                        if (resp && resp.success) {
                            callback(true, resp.data);
                        } else {
                            callback(false, resp ? resp.data : 'Error');
                        }
                    },
                    error: function() {
                        callback(false, 'Network error');
                    }
                });
            }

            function formatNum(num) {
                return Number(num || 0).toLocaleString('ru-RU');
            }

            function formatDelta(curr, prev, isPos, unit) {
                if (prev === null || prev === undefined || prev === '' || isNaN(prev) || isNaN(curr)) {
                    return '';
                }
                var c = parseFloat(curr);
                var p = parseFloat(prev);

                if (c === p) {
                    return '';
                }

                if (isPos) {
                    var diffPoints = parseFloat((p - c).toFixed(1));
                    var pct = p > 0 ? ((p - c) / p) * 100 : 0;
                    var pctFmt = (Math.abs(pct) >= 10 || Math.round(pct) === pct) ? Math.round(pct) : parseFloat(pct.toFixed(1));

                    if (diffPoints > 0) {
                        var txt = '+' + Math.abs(pctFmt) + '%';
                        var tip = 'Позиция улучшилась с ' + p + ' до ' + c + ' (на +' + diffPoints + ' п.)';
                        return '<span class="ali-delta is-up" title="' + tip + '">▲ ' + txt + '</span>';
                    } else if (diffPoints < 0) {
                        var txt = '-' + Math.abs(pctFmt) + '%';
                        var tip = 'Позиция снизилась с ' + p + ' до ' + c + ' (на ' + diffPoints + ' п.)';
                        return '<span class="ali-delta is-down" title="' + tip + '">▼ ' + txt + '</span>';
                    }
                    return '';
                }

                var diffVal = Math.round(c - p);
                var pctVal = p > 0 ? ((c - p) / p) * 100 : 100;
                var pctDisplay = (Math.abs(pctVal) >= 10 || Math.round(pctVal) === pctVal) ? Math.round(pctVal) : parseFloat(pctVal.toFixed(1));

                var unitStr = unit ? ' ' + unit : '';
                var diffStr = (diffVal > 0 ? '+' : '') + formatNum(diffVal) + unitStr;

                if (diffVal > 0) {
                    var txt = '+' + Math.abs(pctDisplay) + '%';
                    var tip = 'Было: ' + formatNum(p) + ' (' + diffStr + ')';
                    return '<span class="ali-delta is-up" title="' + tip + '">' + txt + ' ↗</span>';
                } else if (diffVal < 0) {
                    var txt = '-' + Math.abs(pctDisplay) + '%';
                    var tip = 'Было: ' + formatNum(p) + ' (' + diffStr + ')';
                    return '<span class="ali-delta is-down" title="' + tip + '">' + txt + ' ↘</span>';
                }
                return '';
            }

            // Рендер HTML содержимого ячейки SEO (горизонтальный компактный вид с дельтами)
            function renderSeoHtml(data, postId, postUrl) {
                var ya = (data.yandex && !data.yandex.error) ? data.yandex : null;
                var yaPrev = data.yandex_prev || null;
                var gsc = (data.gsc && !data.gsc.error) ? data.gsc : null;
                var gscPrev = data.gsc_prev || null;

                var html = '<div class="ali-seo-horiz-wrap">';
                
                // Яндекс
                html += '<div class="ali-seo-line ya">';
                html += '  <span class="ali-se-tag ya">Яндекс</span>';
                if (ya) {
                    var yaClDelta = yaPrev ? formatDelta(ya.clicks, yaPrev.clicks, false, 'кл.') : '';
                    var yaImpDelta = yaPrev ? formatDelta(ya.impressions, yaPrev.impressions, false, 'пок.') : '';
                    var yaPosDelta = (yaPrev && ya.pos) ? formatDelta(ya.pos, yaPrev.pos, true) : '';
                    var yaCtr = (ya.ctr !== undefined && ya.ctr !== null) ? parseFloat(ya.ctr) : (ya.impressions > 0 ? (ya.clicks / ya.impressions) * 100 : 0);
                    var yaCtrColor = (ya.impressions >= 100 && yaCtr < 3) ? '#c2410c' : (yaCtr >= 5 ? '#15803d' : '#374151');

                    html += '  <span class="ali-se-val"><b>' + formatNum(ya.clicks) + '</b>' + yaClDelta + ' кл.</span>';
                    html += '  <span class="ali-se-sep">•</span>';
                    html += '  <span class="ali-se-val"><b>' + formatNum(ya.impressions) + '</b>' + yaImpDelta + ' пок.</span>';
                    if (ya.impressions > 0) {
                        html += '  <span class="ali-se-sep">•</span>';
                        html += '  <span class="ali-se-val" style="color:' + yaCtrColor + '">CTR <b>' + yaCtr.toFixed(1) + '%</b></span>';
                    }
                    if (ya.pos) {
                        html += '  <span class="ali-se-sep">•</span>';
                        html += '  <span class="ali-se-val">поз. <b>' + parseFloat(ya.pos).toFixed(1) + '</b>' + yaPosDelta + '</span>';
                    }
                } else if (data.yandex && data.yandex.error) {
                    html += '  <span class="ali-se-empty" style="color:#dc2626;" title="' + data.yandex.error + '">⚠️ ' + data.yandex.error.substring(0, 45) + '</span>';
                } else {
                    html += '  <span class="ali-se-empty">0 кликов • 0 показов</span>';
                }
                html += '</div>';

                // Google
                html += '<div class="ali-seo-line gsc">';
                html += '  <span class="ali-se-tag gsc">Google</span>';
                if (gsc) {
                    var gscClDelta = gscPrev ? formatDelta(gsc.clicks, gscPrev.clicks, false, 'кл.') : '';
                    var gscImpDelta = gscPrev ? formatDelta(gsc.impressions, gscPrev.impressions, false, 'пок.') : '';
                    var gscPosDelta = (gscPrev && gsc.position) ? formatDelta(gsc.position, gscPrev.position, true) : '';
                    var gscCtr = (gsc.ctr !== undefined && gsc.ctr !== null) ? parseFloat(gsc.ctr) : (gsc.impressions > 0 ? (gsc.clicks / gsc.impressions) * 100 : 0);
                    var gscCtrColor = (gsc.impressions >= 100 && gscCtr < 3) ? '#c2410c' : (gscCtr >= 5 ? '#15803d' : '#374151');

                    html += '  <span class="ali-se-val"><b>' + formatNum(gsc.clicks) + '</b>' + gscClDelta + ' кл.</span>';
                    html += '  <span class="ali-se-sep">•</span>';
                    html += '  <span class="ali-se-val"><b>' + formatNum(gsc.impressions) + '</b>' + gscImpDelta + ' пок.</span>';
                    if (gsc.impressions > 0) {
                        html += '  <span class="ali-se-sep">•</span>';
                        html += '  <span class="ali-se-val" style="color:' + gscCtrColor + '">CTR <b>' + gscCtr.toFixed(1) + '%</b></span>';
                    }
                    if (gsc.position) {
                        html += '  <span class="ali-se-sep">•</span>';
                        html += '  <span class="ali-se-val">поз. <b>' + parseFloat(gsc.position).toFixed(1) + '</b>' + gscPosDelta + '</span>';
                    }
                } else if (data.gsc && data.gsc.error) {
                    html += '  <span class="ali-se-empty" style="color:#dc2626;white-space:normal;" title="' + data.gsc.error + '">⚠️ ' + data.gsc.error + '</span>';
                } else {
                    html += '  <span class="ali-se-empty">0 кликов • 0 показов</span>';
                }
                html += '</div>';

                // Подвал с датой и кнопками график/обновить
                html += '<div class="ali-seo-horiz-footer">';
                html += '  <span class="ali-seo-date">' + (data.updated_txt || 'Только что') + '</span>';
                html += '  <span class="ali-seo-actions">';
                html += '    <button type="button" class="ali-history-btn" data-id="' + postId + '" data-url="' + postUrl + '" title="График позиций, показов и кликов">📈</button>';
                html += '    <button type="button" class="ali-re-fetch-btn" data-id="' + postId + '" data-url="' + postUrl + '" title="Обновить данные">🔄</button>';
                html += '  </span>';
                html += '</div>';

                html += '</div>';
                return html;
            }

            // Кнопка повторного обновления
            $(document).on('click', '.ali-re-fetch-btn', function(e) {
                e.preventDefault();
                var $btn = $(this);
                var postId = $btn.data('id');
                var postUrl = $btn.data('url');
                var $cell = $('#ali-seo-data-' + postId);

                $btn.addClass('ali-spin');
                fetchSeoData(postId, postUrl, function(success, data) {
                    if (success) {
                        $cell.html(renderSeoHtml(data, postId, postUrl));
                    } else {
                        $btn.removeClass('ali-spin');
                        alert('Ошибка обновления данных');
                    }
                });
            });

            // Пакетная проверка всех на странице
            $('#ali-batch-fetch-btn').on('click', function() {
                var rows = $('.ali-hub-row');
                if (!rows.length) return;

                var total = rows.length;
                var current = 0;
                var $batchBtn = $(this);
                var $progress = $('#ali-batch-progress');
                var $fill = $('#ali-batch-progress-fill');
                var $status = $('#ali-batch-progress-status');
                var $count = $('#ali-batch-progress-count');

                $batchBtn.prop('disabled', true);
                $progress.slideDown();

                function processNext() {
                    if (current >= total) {
                        $status.text('✅ Все данные на странице успешно загружены!');
                        $batchBtn.prop('disabled', false).text('⚡ Готово');
                        setTimeout(function() { $progress.slideUp(); }, 4000);
                        return;
                    }

                    var $row = $(rows[current]);
                    var postId = $row.data('id');
                    var postUrl = $row.data('url');
                    var $cell = $('#ali-seo-data-' + postId);

                    current++;
                    var pct = Math.round((current / total) * 100);
                    $fill.css('width', pct + '%');
                    $count.text(current + ' / ' + total);
                    $status.text('Проверяем: #' + postId + '...');

                    fetchSeoData(postId, postUrl, function(success, data) {
                        if (success) {
                            $cell.html(renderSeoHtml(data, postId, postUrl));
                        }
                        // Задержка 250мс между запросами для сохранения квот
                        setTimeout(processNext, 250);
                    });
                }

                processNext();
            });

            // Массовая синхронизация GA4 за 30 дней для всего сайта
            $('#ali-sync-ga4-btn').on('click', function() {
                var $btn = $(this);
                var origText = $btn.text();
                $btn.prop('disabled', true).text('⏳ Загружаем GA4 API...');

                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    dataType: 'json',
                    timeout: 120000,
                    data: {
                        action: 'ali_seo_sync_ga4_views',
                        nonce: nonce
                    },
                    success: function(resp) {
                        if (resp && resp.success) {
                            $btn.text('✅ GA4: ' + resp.data.with_traffic + ' стр. с трафиком (' + resp.data.updated + ' обновл.)');
                            setTimeout(function() { location.reload(); }, 900);
                        } else {
                            $btn.prop('disabled', false).text(origText);
                            alert('Ошибка GA4: ' + (resp && resp.data ? resp.data : 'Неизвестная ошибка'));
                        }
                    },
                    error: function(xhr, status) {
                        $btn.prop('disabled', false).text(origText);
                        var details = (xhr && xhr.status) ? ('HTTP ' + xhr.status + ' / ' + status) : status;
                        alert('Ошибка соединения при запросе к GA4 API (' + details + '). Проверьте, обновились ли данные после перезагрузки страницы.');
                    }
                });
            });

            // Проверка индексации одной страницы в Google + Яндекс
            $(document).on('click', '.ali-check-index-btn', function(e) {
                e.preventDefault();
                var $btn = $(this);
                var postId = $btn.data('id');
                var postUrl = $btn.data('url');
                var $cell = $('#ali-index-data-' + postId);

                $btn.prop('disabled', true);
                if ($btn.hasClass('ali-re-fetch-btn')) {
                    $btn.addClass('ali-spin');
                } else {
                    $btn.text('⏳ Проверка...');
                }

                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    dataType: 'json',
                    data: {
                        action: 'ali_seo_check_page_index',
                        nonce: nonce,
                        post_id: postId,
                        url: postUrl
                    },
                    success: function(resp) {
                        if (resp && resp.success && resp.data) {
                            var g = resp.data.google || {};
                            var y = resp.data.yandex || {};
                            var gCls = g.checked ? (g.indexed ? 'is-ok' : 'is-bad') : 'is-unk';
                            var yCls = y.checked ? (y.indexed ? 'is-ok' : 'is-bad') : 'is-unk';
                            var gTxt = g.checked ? (g.indexed ? '✅ В индексе' : '❌ Нет') : '—';
                            var yTxt = y.checked ? (y.indexed ? '✅ В индексе' : '⚠️ Нет') : '—';

                            var html = '<div class="ali-idx-wrap">';
                            html += '<div class="ali-idx-badge ' + yCls + '" title="' + (y.detail || '').replace(/"/g, '&quot;') + '"><b>Я:</b> ' + yTxt + '</div>';
                            html += '<div class="ali-idx-badge ' + gCls + '" title="' + (g.detail || '').replace(/"/g, '&quot;') + '"><b>G:</b> ' + gTxt + '</div>';
                            html += '<div class="ali-idx-footer"><span class="ali-seo-date">Только что</span>';
                            html += '<button type="button" class="ali-check-index-btn ali-re-fetch-btn" data-id="' + postId + '" data-url="' + postUrl + '" title="Перепроверить индексацию">🔄</button></div>';
                            html += '</div>';
                            $cell.html(html);
                        } else {
                            $btn.prop('disabled', false).removeClass('ali-spin').text('🔍 Индекс G+Я');
                            alert('Ошибка проверки индексации: ' + (resp && resp.data ? resp.data : 'Error'));
                        }
                    },
                    error: function() {
                        $btn.prop('disabled', false).removeClass('ali-spin').text('🔍 Индекс G+Я');
                        alert('Сетевая ошибка при проверке индексации.');
                    }
                });
            });

            // Модальное окно графика истории позиций, показов и кликов (в стиле GSC)
            var histState = { data: null, mode: 'gsc_daily', showClk: true, showImp: true, showPos: true };

            if (!$('#ali-seo-history-modal').length) {
                $('body').append(
                    '<div id="ali-seo-history-modal" style="display:none;">' +
                    '  <div class="ali-hist-backdrop"></div>' +
                    '  <div class="ali-hist-dialog">' +
                    '    <div class="ali-hist-header">' +
                    '      <div><h3 id="ali-hist-title">📈 Динамика страницы</h3><div id="ali-hist-url"></div></div>' +
                    '      <button type="button" class="ali-hist-close" title="Закрыть">&times;</button>' +
                    '    </div>' +
                    '    <div class="ali-hist-controls">' +
                    '      <div class="ali-hist-tabs">' +
                    '        <button type="button" class="button ali-hist-tab is-active" data-mode="gsc_daily">📈 GSC по дням (30 дн.)</button>' +
                    '        <button type="button" class="button ali-hist-tab" data-mode="snapshots_gsc">🗂️ Снимки Google</button>' +
                    '        <button type="button" class="button ali-hist-tab" data-mode="snapshots_ya">🗂️ Снимки Яндекс</button>' +
                    '      </div>' +
                    '      <div class="ali-hist-toggles">' +
                    '        <label class="ali-hist-chk is-clk"><input type="checkbox" id="ali-chk-clk" checked> Клики</label>' +
                    '        <label class="ali-hist-chk is-imp"><input type="checkbox" id="ali-chk-imp" checked> Показы</label>' +
                    '        <label class="ali-hist-chk is-pos"><input type="checkbox" id="ali-chk-pos" checked> Позиция</label>' +
                    '      </div>' +
                    '    </div>' +
                    '    <div id="ali-hist-body">' +
                    '      <div id="ali-hist-chart"></div>' +
                    '      <div id="ali-hist-tooltip" style="display:none;"></div>' +
                    '      <div id="ali-hist-table-wrap"></div>' +
                    '    </div>' +
                    '  </div>' +
                    '</div>'
                );
            }

            function renderHistoryChart() {
                var d = histState.data;
                if (!d) return;

                var points = [];
                if (histState.mode === 'gsc_daily') {
                    points = (d.gsc_daily || []).map(function(r) {
                        return { date: r.date, clk: Number(r.clicks || 0), imp: Number(r.impressions || 0), pos: Number(r.position || 0) };
                    });
                } else if (histState.mode === 'snapshots_gsc') {
                    points = (d.history || []).filter(function(r) { return r.gsc_clk !== null && r.gsc_clk !== undefined; }).map(function(r) {
                        return { date: r.date, clk: Number(r.gsc_clk || 0), imp: Number(r.gsc_imp || 0), pos: Number(r.gsc_pos || 0) };
                    });
                } else {
                    points = (d.history || []).filter(function(r) { return r.ya_clk !== null && r.ya_clk !== undefined; }).map(function(r) {
                        return { date: r.date, clk: Number(r.ya_clk || 0), imp: Number(r.ya_imp || 0), pos: Number(r.ya_pos || 0) };
                    });
                }

                var $chart = $('#ali-hist-chart');
                var $tbl   = $('#ali-hist-table-wrap');

                if (!points.length) {
                    $chart.html('<div style="padding:40px;text-align:center;color:#64748b;">Нет данных для выбранного режима. Нажмите «🔄» в строке таблицы, чтобы сохранить первый снимок.</div>');
                    $tbl.empty();
                    return;
                }

                var W = 760, H = 250, padL = 46, padR = 46, padT = 20, padB = 34;
                var plotW = W - padL - padR, plotH = H - padT - padB;
                var n = points.length;

                var maxClk = Math.max(1, Math.max.apply(null, points.map(function(p){ return p.clk; })));
                var maxImp = Math.max(1, Math.max.apply(null, points.map(function(p){ return p.imp; })));
                var posVals = points.map(function(p){ return p.pos; }).filter(function(v){ return v > 0; });
                var minPos = posVals.length ? Math.min.apply(null, posVals) : 1;
                var maxPos = posVals.length ? Math.max.apply(null, posVals) : 10;
                if (minPos === maxPos) { minPos = Math.max(1, minPos - 1); maxPos = maxPos + 1; }

                function xAt(i) { return n === 1 ? padL + plotW / 2 : padL + (i / (n - 1)) * plotW; }
                function yClk(v) { return padT + plotH - (v / maxClk) * plotH; }
                function yImp(v) { return padT + plotH - (v / maxImp) * plotH; }
                // Позиция инвертирована: меньшая цифра (Топ-1) выше!
                function yPos(v) {
                    if (!v || v <= 0) return padT + plotH;
                    return padT + ((v - minPos) / (maxPos - minPos)) * plotH;
                }

                var svg = '<svg viewBox="0 0 ' + W + ' ' + H + '" style="width:100%;height:auto;display:block;overflow:visible;">';
                // Сетка
                for (var g = 0; g <= 4; g++) {
                    var gy = padT + (g / 4) * plotH;
                    svg += '<line x1="' + padL + '" y1="' + gy + '" x2="' + (W - padR) + '" y2="' + gy + '" stroke="#e2e8f0" stroke-dasharray="3,3" />';
                }

                function buildLine(getter, color) {
                    var pts = [], dots = '';
                    points.forEach(function(p, i) {
                        var x = xAt(i).toFixed(1), y = getter(p).toFixed(1);
                        pts.push(x + ',' + y);
                        dots += '<circle cx="' + x + '" cy="' + y + '" r="3.5" fill="' + color + '" stroke="#fff" stroke-width="1.5" />';
                    });
                    return '<polyline fill="none" stroke="' + color + '" stroke-width="2.2" points="' + pts.join(' ') + '" />' + dots;
                }

                if (histState.showImp) svg += buildLine(function(p){ return yImp(p.imp); }, '#7c3aed');
                if (histState.showClk) svg += buildLine(function(p){ return yClk(p.clk); }, '#2563eb');
                if (histState.showPos && posVals.length) svg += buildLine(function(p){ return yPos(p.pos); }, '#f59e0b');

                // Подписи дат (первая, середина, последняя)
                var labelIdx = n <= 3 ? points.map(function(_, i){ return i; }) : [0, Math.floor((n - 1) / 2), n - 1];
                labelIdx.forEach(function(idx) {
                    svg += '<text x="' + xAt(idx).toFixed(1) + '" y="' + (H - 8) + '" text-anchor="middle" font-size="10" fill="#64748b">' + points[idx].date + '</text>';
                });

                // Невидимые зоны наведения для тултипа
                var colW = Math.max(12, plotW / Math.max(1, n));
                points.forEach(function(p, i) {
                    var rx = (xAt(i) - colW / 2).toFixed(1);
                    svg += '<rect class="ali-hist-hover" data-idx="' + i + '" x="' + rx + '" y="' + padT + '" width="' + colW.toFixed(1) + '" height="' + plotH + '" fill="transparent" style="cursor:crosshair;" />';
                });
                svg += '</svg>';

                $chart.html(svg);
                $chart.data('points', points);

                // Компактная таблица последних замеров (до 10 последних сверху)
                var recent = points.slice().reverse().slice(0, 12);
                var thtml = '<table class="widefat striped" style="margin-top:12px;font-size:12px;"><thead><tr><th>Дата</th><th>Клики</th><th>Показы</th><th>CTR</th><th>Позиция</th></tr></thead><tbody>';
                recent.forEach(function(p) {
                    var ctr = p.imp > 0 ? ((p.clk / p.imp) * 100).toFixed(1) + '%' : '—';
                    thtml += '<tr><td>' + p.date + '</td><td><b>' + formatNum(p.clk) + '</b></td><td>' + formatNum(p.imp) + '</td><td>' + ctr + '</td><td>' + (p.pos > 0 ? p.pos.toFixed(1) : '—') + '</td></tr>';
                });
                thtml += '</tbody></table>';
                $tbl.html(thtml);
            }

            $(document).on('click', '.ali-history-btn', function(e) {
                e.preventDefault();
                var $btn = $(this);
                var postId = $btn.data('id');
                var postUrl = $btn.data('url');

                $('#ali-hist-title').text('📈 Динамика страницы #' + postId);
                $('#ali-hist-url').text(postUrl);
                $('#ali-hist-chart').html('<div style="padding:40px;text-align:center;color:#64748b;">⏳ Загрузка истории и данных GSC...</div>');
                $('#ali-hist-table-wrap').empty();
                $('#ali-seo-history-modal').fadeIn(150);

                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    dataType: 'json',
                    data: { action: 'ali_seo_get_page_history', nonce: nonce, post_id: postId, url: postUrl },
                    success: function(resp) {
                        if (resp && resp.success && resp.data) {
                            histState.data = resp.data;
                            if (resp.data.title) $('#ali-hist-title').text('📈 ' + resp.data.title);
                            // Если GSC по дням пуст, но есть снимки — переключаемся на снимки
                            if ((!resp.data.gsc_daily || !resp.data.gsc_daily.length) && resp.data.history && resp.data.history.length) {
                                histState.mode = 'snapshots_ya';
                            } else {
                                histState.mode = 'gsc_daily';
                            }
                            $('.ali-hist-tab').removeClass('is-active').filter('[data-mode="' + histState.mode + '"]').addClass('is-active');
                            renderHistoryChart();
                        } else {
                            $('#ali-hist-chart').html('<div style="padding:30px;color:#dc2626;">Ошибка загрузки истории.</div>');
                        }
                    },
                    error: function() {
                        $('#ali-hist-chart').html('<div style="padding:30px;color:#dc2626;">Сетевая ошибка при загрузке графика.</div>');
                    }
                });
            });

            $(document).on('click', '.ali-hist-tab', function() {
                histState.mode = $(this).data('mode');
                $('.ali-hist-tab').removeClass('is-active');
                $(this).addClass('is-active');
                renderHistoryChart();
            });

            $(document).on('change', '#ali-chk-clk, #ali-chk-imp, #ali-chk-pos', function() {
                histState.showClk = $('#ali-chk-clk').is(':checked');
                histState.showImp = $('#ali-chk-imp').is(':checked');
                histState.showPos = $('#ali-chk-pos').is(':checked');
                renderHistoryChart();
            });

            $(document).on('mouseenter', '.ali-hist-hover', function() {
                var pts = $('#ali-hist-chart').data('points') || [];
                var p = pts[parseInt($(this).data('idx'), 10)];
                if (!p) return;
                var ctr = p.imp > 0 ? ((p.clk / p.imp) * 100).toFixed(1) + '%' : '—';
                $('#ali-hist-tooltip').html(
                    '<b>' + p.date + '</b> • Клики: <b>' + formatNum(p.clk) + '</b> • Показы: <b>' + formatNum(p.imp) + '</b> • CTR: <b>' + ctr + '</b> • Позиция: <b>' + (p.pos > 0 ? p.pos.toFixed(1) : '—') + '</b>'
                ).show();
            });

            $(document).on('click', '.ali-hist-close, .ali-hist-backdrop', function() {
                $('#ali-seo-history-modal').fadeOut(150);
            });
        });
        </script>

        <!-- Стили страницы каталога -->
        <style>
        .ali-pages-hub { margin-top: 20px; max-width: none; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #2c3338; }
        .ali-hub-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; margin-bottom: 20px; flex-wrap: wrap; }
        .ali-hub-title { font-size: 24px; font-weight: 800; color: #1d2327; margin: 0 0 6px 0; }
        .ali-hub-subtitle { margin: 0; color: #646970; font-size: 13px; max-width: 960px; line-height: 1.5; }
        .ali-batch-btn { background: #2271b1 !important; border-color: #2271b1 !important; font-weight: 700 !important; padding: 6px 14px !important; height: auto !important; }
        .ali-batch-btn:hover { background: #135e96 !important; }
        .ali-ga4-btn { background: #fff !important; border-color: #e37400 !important; color: #c25e00 !important; font-weight: 700 !important; padding: 6px 14px !important; height: auto !important; }
        .ali-ga4-btn:hover { background: #fff7ed !important; border-color: #c25e00 !important; }

        /* Прогресс-бар */
        .ali-batch-progress { background: #fff; border: 1px solid #c3c4c7; border-radius: 8px; padding: 12px 16px; margin-bottom: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); }
        .ali-batch-progress__bar { height: 10px; background: #f0f0f1; border-radius: 5px; overflow: hidden; margin-bottom: 8px; }
        .ali-batch-progress__fill { height: 100%; background: #28a745; transition: width 0.2s ease; }
        .ali-batch-progress__text { display: flex; justify-content: space-between; font-size: 12px; font-weight: 600; color: #2c3338; }

        /* Табы по разделам */
        .ali-hub-tabs { display: flex; gap: 8px; margin-bottom: 16px; flex-wrap: wrap; }
        .ali-hub-tab { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; background: #fff; border: 1px solid #c3c4c7; border-radius: 8px; text-decoration: none; color: #2c3338; font-size: 13px; font-weight: 600; transition: all 0.2s ease; box-shadow: 0 1px 2px rgba(0,0,0,0.03); }
        .ali-hub-tab:hover { background: #f6f7f7; border-color: #8c8f94; color: #1d2327; }
        .ali-hub-tab.is-active { background: #2271b1; border-color: #2271b1; color: #fff; }
        .ali-hub-tab__badge { background: #f0f0f1; color: #2c3338; padding: 2px 7px; border-radius: 12px; font-size: 11px; font-weight: 700; }
        .ali-hub-tab.is-active .ali-hub-tab__badge { background: rgba(255,255,255,0.25); color: #fff; }

        /* Тулбар фильтров */
        .ali-hub-toolbar { background: #fff; border: 1px solid #c3c4c7; border-radius: 8px; padding: 12px 16px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; gap: 15px; flex-wrap: wrap; box-shadow: 0 1px 2px rgba(0,0,0,0.02); }
        .ali-hub-toolbar__filters { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
        .ali-hub-filter-group { display: flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: #50575e; }
        .ali-hub-filter-group select { font-size: 12px; border-radius: 4px; padding: 2px 24px 2px 8px; height: 30px; }
        .ali-hub-toolbar__search { display: flex; align-items: center; gap: 6px; }
        .ali-hub-toolbar__search input { height: 30px; font-size: 12px; border-radius: 4px; }

        /* Таблица (просторная на широких мониторах) */
        .ali-hub-table-wrapper { background: #fff; border: 1px solid #c3c4c7; border-radius: 8px; overflow-x: auto; box-shadow: 0 1px 3px rgba(0,0,0,0.04); }
        .ali-hub-table { border: none !important; margin: 0 !important; width: 100%; min-width: 1100px; table-layout: auto; }
        .ali-hub-table thead th { background: #f6f7f7; font-weight: 700; font-size: 11px; color: #2c3338; padding: 10px 12px; border-bottom: 1px solid #c3c4c7; white-space: nowrap; }
        .ali-hub-table td { padding: 10px 12px; vertical-align: middle; border-bottom: 1px solid #f0f0f1; overflow-wrap: break-word; }
        .ali-hub-row:hover { background: #fbfbfc; }

        /* Сортировка в заголовках */
        .ali-sort-link { color: #2c3338; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; }
        .ali-sort-link:hover, .ali-sort-link.is-sorted { color: #2271b1; }
        .ali-sort-arrow { font-size: 11px; opacity: 0.75; }
        .ali-th-sort-group { display: flex; align-items: center; gap: 5px; flex-wrap: wrap; }
        .ali-sort-pill { display: inline-block; padding: 2px 6px; border-radius: 4px; background: #fff; border: 1px solid #c3c4c7; color: #2c3338; text-decoration: none; font-size: 10px; font-weight: 700; }
        .ali-sort-pill:hover { border-color: #2271b1; color: #2271b1; }
        .ali-sort-pill.is-sorted { background: #2271b1; border-color: #2271b1; color: #fff; }

        .ali-col-id { white-space: nowrap !important; }
        .ali-id-tag { background: #f1f5f9; color: #475569; padding: 3px 6px; border-radius: 4px; font-weight: 700; font-family: monospace; font-size: 11px; display: inline-block; white-space: nowrap; }

        /* Заголовок страницы */
        .ali-title-wrap { display: flex; flex-direction: column; gap: 4px; }
        .ali-post-title { font-size: 13px; color: #1d2327; text-decoration: none; line-height: 1.4; }
        .ali-post-title:hover { color: #2271b1; }
        .ali-post-url { font-size: 11px; }
        .ali-permalink { color: #646970; text-decoration: none; font-family: monospace; word-break: break-all; }
        .ali-permalink:hover { color: #2271b1; text-decoration: underline; }
        .ali-post-meta-sub { font-size: 11px; color: #8c8f94; display: flex; align-items: center; gap: 4px 6px; flex-wrap: wrap; }
        .ali-quick-edit { color: #2271b1; text-decoration: none; white-space: nowrap; }
        .ali-quick-edit:hover { text-decoration: underline; }
        .ali-sep { color: #c3c4c7; }

        /* Раздел */
        .ali-section-pill { display: inline-flex; align-items: center; gap: 4px; padding: 3px 7px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; font-size: 11px; font-weight: 600; color: #334155; max-width: 100%; box-sizing: border-box; }

        /* E-E-A-T компактный ярлычок */
        .ali-eeat-pill { display: inline-flex; align-items: center; gap: 3px; padding: 3px 8px; border-radius: 6px; font-size: 11px; font-weight: 700; white-space: nowrap; cursor: help; }
        .ali-eeat-pill.is-verified { background: #fff7ed; border: 1px solid #fed7aa; color: #c2410c; }
        .ali-eeat-pill.is-unverified { background: #f8fafc; border: 1px solid #e2e8f0; color: #64748b; font-weight: 500; }
        .ali-eeat-sub { font-size: 10px; color: #64748b; margin-top: 2px; padding-left: 2px; }

        /* Трафик Top-Page + GA4 */
        .ali-traffic-metrics { display: flex; gap: 5px; }
        .ali-metric-box { flex: 1; padding: 5px 6px; border-radius: 6px; text-align: center; background: #f8fafc; border: 1px solid #e2e8f0; min-width: 56px; }
        .ali-metric-box.is-active { background: #eff6ff; border-color: #bfdbfe; }
        .ali-metric-box.is-active .ali-metric-val { color: #1d4ed8; font-weight: 800; }
        .ali-metric-box.is-ga4 { background: #fff7ed; border-color: #fed7aa; }
        .ali-metric-box.is-ga4 .ali-metric-val { color: #c2410c; font-weight: 800; }
        .ali-metric-box.is-zero .ali-metric-val { color: #94a3b8; }
        .ali-metric-box.is-alltime { background: #f8fafc; border-color: #e2e8f0; }
        .ali-metric-label { font-size: 8.5px; font-weight: 700; color: #64748b; letter-spacing: 0.2px; margin-bottom: 2px; white-space: nowrap; }
        .ali-metric-val { font-size: 13px; font-weight: 700; color: #0f172a; }

        /* Ячейка индексации G + Я */
        .ali-index-cell-content { display: flex; align-items: center; }
        .ali-check-index-btn { font-size: 11px !important; padding: 3px 8px !important; height: auto !important; border-radius: 4px !important; white-space: nowrap; }
        .ali-idx-wrap { display: flex; flex-direction: column; gap: 3px; width: 100%; }
        .ali-idx-badge { font-size: 10.5px; padding: 2px 6px; border-radius: 4px; border: 1px solid transparent; white-space: nowrap; cursor: help; }
        .ali-idx-badge.is-ok { background: #dcfce7; color: #166534; border-color: #bbf7d0; }
        .ali-idx-badge.is-bad { background: #fee2e2; color: #991b1b; border-color: #fecaca; }
        .ali-idx-badge.is-unk { background: #f1f5f9; color: #64748b; border-color: #e2e8f0; }
        .ali-idx-footer { display: flex; align-items: center; justify-content: space-between; font-size: 10px; color: #94a3b8; }

        /* Поисковики SEO ячейка (горизонтальный компактный вид) */
        .ali-seo-cell-content { min-height: 38px; display: flex; align-items: center; }
        .ali-fetch-single-btn { font-size: 11px !important; padding: 4px 10px !important; height: auto !important; border-radius: 4px !important; white-space: nowrap; }
        .ali-seo-horiz-wrap { display: flex; flex-direction: column; gap: 4px; width: 100%; min-width: 0; }
        .ali-seo-line { display: flex; align-items: center; flex-wrap: nowrap; gap: 4px 6px; font-size: 11px; line-height: 1.4; white-space: nowrap; }
        .ali-se-tag { font-size: 10px; font-weight: 700; padding: 1px 6px; border-radius: 4px; display: inline-block; min-width: 46px; text-align: center; }
        .ali-se-tag.ya { background: #fee2e2; color: #dc2626; border: 1px solid #fecaca; }
        .ali-se-tag.gsc { background: #dbeafe; color: #2563eb; border: 1px solid #bfdbfe; }
        .ali-se-val { color: #374151; font-size: 11px; }
        .ali-se-val b { color: #111827; font-weight: 700; }
        .ali-se-sep { color: #cbd5e1; font-size: 10px; }
        .ali-se-empty { color: #9ca3af; font-size: 11px; font-style: italic; }
        .ali-seo-horiz-footer { display: flex; align-items: center; justify-content: space-between; margin-top: 2px; padding-top: 3px; border-top: 1px dashed #e2e8f0; font-size: 10px; color: #94a3b8; }
        .ali-seo-date { font-size: 10px; color: #94a3b8; }
        .ali-seo-actions { display: inline-flex; align-items: center; gap: 4px; }
        .ali-re-fetch-btn, .ali-history-btn { background: none; border: none; cursor: pointer; font-size: 12px; padding: 2px 4px; color: #64748b; border-radius: 3px; line-height: 1; transition: transform 0.2s; }
        .ali-re-fetch-btn:hover, .ali-history-btn:hover { color: #2563eb; transform: scale(1.15); }
        .ali-spin { display: inline-block; animation: ali-hub-spin 1s linear infinite; }
        @keyframes ali-hub-spin { 100% { transform: rotate(360deg); } }

        /* Модальное окно графика */
        #ali-seo-history-modal { position: fixed; inset: 0; z-index: 100050; }
        .ali-hist-backdrop { position: absolute; inset: 0; background: rgba(15, 23, 42, 0.55); }
        .ali-hist-dialog { position: relative; max-width: 840px; width: 92%; max-height: 88vh; overflow-y: auto; margin: 5vh auto 0; background: #fff; border-radius: 10px; padding: 20px 24px; box-shadow: 0 20px 40px rgba(0,0,0,0.25); }
        .ali-hist-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; border-bottom: 1px solid #e2e8f0; padding-bottom: 12px; margin-bottom: 14px; }
        .ali-hist-header h3 { margin: 0 0 4px 0; font-size: 16px; color: #0f172a; }
        #ali-hist-url { font-size: 12px; color: #64748b; font-family: monospace; word-break: break-all; }
        .ali-hist-close { background: none; border: none; font-size: 24px; line-height: 1; cursor: pointer; color: #64748b; }
        .ali-hist-controls { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 12px; }
        .ali-hist-tabs { display: flex; gap: 6px; flex-wrap: wrap; }
        .ali-hist-tab.is-active { background: #2271b1 !important; border-color: #2271b1 !important; color: #fff !important; }
        .ali-hist-toggles { display: flex; gap: 12px; font-size: 12px; font-weight: 600; }
        .ali-hist-chk.is-clk { color: #2563eb; }
        .ali-hist-chk.is-imp { color: #7c3aed; }
        .ali-hist-chk.is-pos { color: #d97706; }
        #ali-hist-chart { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px; }
        #ali-hist-tooltip { margin-top: 8px; padding: 6px 10px; background: #1e293b; color: #fff; border-radius: 6px; font-size: 12px; text-align: center; }

        /* Дельты и динамика показателей */
        .ali-delta { font-size: 10px; font-weight: 700; padding: 0 4px; border-radius: 3px; display: inline-flex; align-items: center; margin: 0 2px; cursor: help; }
        .ali-delta.is-up { background: #dcfce7; color: #15803d; }
        .ali-delta.is-down { background: #fee2e2; color: #b91c1c; }

        /* Пагинация */
        .ali-hub-pagination { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-top: 16px; padding: 12px 16px; background: #fff; border: 1px solid #c3c4c7; border-radius: 8px; box-shadow: 0 1px 2px rgba(0,0,0,0.03); }
        .ali-pagination-total { font-size: 13px; color: #50575e; }
        .ali-pagination-links { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        .ali-pagination-links .page-numbers { display: inline-flex; align-items: center; justify-content: center; min-width: 34px; height: 34px; padding: 0 10px; background: #fff; border: 1px solid #c3c4c7; border-radius: 6px; color: #2271b1; font-size: 13px; font-weight: 600; text-decoration: none; transition: all 0.15s ease; box-sizing: border-box; }
        .ali-pagination-links a.page-numbers:hover { background: #f0f6fc; border-color: #2271b1; color: #135e96; }
        .ali-pagination-links .page-numbers.current { background: #2271b1; border-color: #2271b1; color: #fff; cursor: default; }
        .ali-pagination-links .page-numbers.dots { border-color: transparent; background: transparent; color: #646970; min-width: 20px; padding: 0 4px; }
        </style>
        <?php
    }

    /**
     * Форматирование дельты показателей в процентах (рост / падение)
     */
    public static function format_delta( $current, $prev, $is_position = false, $unit = '' ) {
        if ( $prev === null || $prev === '' || ! is_numeric( $prev ) || ! is_numeric( $current ) ) {
            return '';
        }
        $curr_val = (float) $current;
        $prev_val = (float) $prev;

        if ( $curr_val == $prev_val ) {
            return '';
        }

        if ( $is_position ) {
            // Для позиции в SEO: меньшее число = лучше (рост в выдаче)
            $diff_points = round( $prev_val - $curr_val, 1 );
            if ( $prev_val > 0 ) {
                $pct = ( ( $prev_val - $curr_val ) / $prev_val ) * 100;
                $pct_fmt = ( abs( $pct ) >= 10 || round( $pct ) == $pct ) ? round( $pct ) : round( $pct, 1 );
            } else {
                $pct_fmt = 0;
            }

            if ( $diff_points > 0 ) {
                $txt = '+' . abs( $pct_fmt ) . '%';
                $tip = 'Позиция улучшилась с ' . esc_attr( $prev_val ) . ' до ' . esc_attr( $curr_val ) . ' (на +' . esc_attr( $diff_points ) . ' п.)';
                return '<span class="ali-delta is-up" title="' . esc_attr( $tip ) . '">▲ ' . esc_html( $txt ) . '</span>';
            } elseif ( $diff_points < 0 ) {
                $txt = '-' . abs( $pct_fmt ) . '%';
                $tip = 'Позиция снизилась с ' . esc_attr( $prev_val ) . ' до ' . esc_attr( $curr_val ) . ' (на ' . esc_attr( $diff_points ) . ' п.)';
                return '<span class="ali-delta is-down" title="' . esc_attr( $tip ) . '">▼ ' . esc_html( $txt ) . '</span>';
            }
            return '';
        }

        // Клики и показы
        $diff_val = round( $curr_val - $prev_val );
        if ( $prev_val > 0 ) {
            $pct = ( ( $curr_val - $prev_val ) / $prev_val ) * 100;
            $pct_fmt = ( abs( $pct ) >= 10 || round( $pct ) == $pct ) ? round( $pct ) : round( $pct, 1 );
        } else {
            $pct_fmt = 100;
        }

        $unit_str = ! empty( $unit ) ? ' ' . $unit : '';
        $diff_str = ( $diff_val > 0 ? '+' : '' ) . number_format( $diff_val, 0, '', ' ' ) . $unit_str;

        if ( $diff_val > 0 ) {
            $txt = '+' . abs( $pct_fmt ) . '%';
            $tip = 'Было: ' . number_format( $prev_val, 0, '', ' ' ) . ' (' . $diff_str . ')';
            return '<span class="ali-delta is-up" title="' . esc_attr( $tip ) . '">' . esc_html( $txt ) . ' ↗</span>';
        } elseif ( $diff_val < 0 ) {
            $txt = '-' . abs( $pct_fmt ) . '%';
            $tip = 'Было: ' . number_format( $prev_val, 0, '', ' ' ) . ' (' . $diff_str . ')';
            return '<span class="ali-delta is-down" title="' . esc_attr( $tip ) . '">' . esc_html( $txt ) . ' ↘</span>';
        }

        return '';
    }

    /**
     * Рендеринг кэшированных данных поисковиков (горизонтальный компактный вид с дельтами)
     */
    private static function render_seo_cell_data( $ya, $gsc, $stats_time, $post_id, $permalink, $ya_prev = null, $gsc_prev = null ) {
        $updated_txt = $stats_time ? date_i18n( 'j F H:i', strtotime( $stats_time ) ) : 'Ранее';
        $has_ya = ( $ya && ! isset( $ya['error'] ) );
        $has_gsc = ( $gsc && ! isset( $gsc['error'] ) );
        ?>
        <div class="ali-seo-horiz-wrap">
            <!-- Яндекс -->
            <div class="ali-seo-line ya">
                <span class="ali-se-tag ya">Яндекс</span>
                <?php if ( $has_ya ) : 
                    $ya_cl_delta  = ( $ya_prev && isset( $ya['clicks'], $ya_prev['clicks'] ) ) ? self::format_delta( $ya['clicks'], $ya_prev['clicks'], false, 'кл.' ) : '';
                    $ya_imp_delta = ( $ya_prev && isset( $ya['impressions'], $ya_prev['impressions'] ) ) ? self::format_delta( $ya['impressions'], $ya_prev['impressions'], false, 'пок.' ) : '';
                    $ya_pos_delta = ( $ya_prev && isset( $ya['pos'], $ya_prev['pos'] ) ) ? self::format_delta( $ya['pos'], $ya_prev['pos'], true ) : '';
                    $ya_imp       = intval( $ya['impressions'] ?? 0 );
                    $ya_clk       = intval( $ya['clicks'] ?? 0 );
                    $ya_ctr       = isset( $ya['ctr'] ) ? floatval( $ya['ctr'] ) : ( $ya_imp > 0 ? round( ( $ya_clk / $ya_imp ) * 100, 1 ) : 0 );
                    $ya_ctr_color = ( $ya_imp >= 100 && $ya_ctr < 3.0 ) ? '#c2410c' : ( $ya_ctr >= 5.0 ? '#15803d' : '#374151' );
                ?>
                    <span class="ali-se-val"><b><?php echo number_format( $ya_clk, 0, '', ' ' ); ?></b><?php echo $ya_cl_delta; ?> кл.</span>
                    <span class="ali-se-sep">•</span>
                    <span class="ali-se-val"><b><?php echo number_format( $ya_imp, 0, '', ' ' ); ?></b><?php echo $ya_imp_delta; ?> пок.</span>
                    <?php if ( $ya_imp > 0 ) : ?>
                        <span class="ali-se-sep">•</span>
                        <span class="ali-se-val" style="color:<?php echo esc_attr( $ya_ctr_color ); ?>;">CTR <b><?php echo esc_html( number_format( $ya_ctr, 1, '.', '' ) ); ?>%</b></span>
                    <?php endif; ?>
                    <?php if ( ! empty( $ya['pos'] ) ) : ?>
                        <span class="ali-se-sep">•</span>
                        <span class="ali-se-val">поз. <b><?php echo esc_html( round( $ya['pos'], 1 ) ); ?></b><?php echo $ya_pos_delta; ?></span>
                    <?php endif; ?>
                <?php else : ?>
                    <?php if ( isset( $gsc['error'] ) ) : ?>
                        <span class="ali-se-empty" style="color:#dc2626;white-space:normal;" title="<?php echo esc_attr( $gsc['error'] ); ?>">⚠️ <?php echo esc_html( $gsc['error'] ); ?></span>
                    <?php else : ?>
                        <span class="ali-se-empty">0 кликов • 0 показов</span>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <!-- Google GSC -->
            <div class="ali-seo-line gsc">
                <span class="ali-se-tag gsc">Google</span>
                <?php if ( $has_gsc ) : 
                    $gsc_cl_delta  = ( $gsc_prev && isset( $gsc['clicks'], $gsc_prev['clicks'] ) ) ? self::format_delta( $gsc['clicks'], $gsc_prev['clicks'], false, 'кл.' ) : '';
                    $gsc_imp_delta = ( $gsc_prev && isset( $gsc['impressions'], $gsc_prev['impressions'] ) ) ? self::format_delta( $gsc['impressions'], $gsc_prev['impressions'], false, 'пок.' ) : '';
                    $gsc_pos_delta = ( $gsc_prev && isset( $gsc['position'], $gsc_prev['position'] ) ) ? self::format_delta( $gsc['position'], $gsc_prev['position'], true ) : '';
                    $gsc_imp       = intval( $gsc['impressions'] ?? 0 );
                    $gsc_clk       = intval( $gsc['clicks'] ?? 0 );
                    $gsc_ctr       = isset( $gsc['ctr'] ) ? floatval( $gsc['ctr'] ) : ( $gsc_imp > 0 ? round( ( $gsc_clk / $gsc_imp ) * 100, 1 ) : 0 );
                    $gsc_ctr_color = ( $gsc_imp >= 100 && $gsc_ctr < 3.0 ) ? '#c2410c' : ( $gsc_ctr >= 5.0 ? '#15803d' : '#374151' );
                ?>
                    <span class="ali-se-val"><b><?php echo number_format( $gsc_clk, 0, '', ' ' ); ?></b><?php echo $gsc_cl_delta; ?> кл.</span>
                    <span class="ali-se-sep">•</span>
                    <span class="ali-se-val"><b><?php echo number_format( $gsc_imp, 0, '', ' ' ); ?></b><?php echo $gsc_imp_delta; ?> пок.</span>
                    <?php if ( $gsc_imp > 0 ) : ?>
                        <span class="ali-se-sep">•</span>
                        <span class="ali-se-val" style="color:<?php echo esc_attr( $gsc_ctr_color ); ?>;">CTR <b><?php echo esc_html( number_format( $gsc_ctr, 1, '.', '' ) ); ?>%</b></span>
                    <?php endif; ?>
                    <?php if ( ! empty( $gsc['position'] ) ) : ?>
                        <span class="ali-se-sep">•</span>
                        <span class="ali-se-val">поз. <b><?php echo esc_html( round( $gsc['position'], 1 ) ); ?></b><?php echo $gsc_pos_delta; ?></span>
                    <?php endif; ?>
                <?php else : ?>
                    <?php if ( isset( $gsc['error'] ) ) : ?>
                        <span class="ali-se-empty" style="color:#dc2626;white-space:normal;" title="<?php echo esc_attr( $gsc['error'] ); ?>">⚠️ <?php echo esc_html( $gsc['error'] ); ?></span>
                    <?php else : ?>
                        <span class="ali-se-empty">0 кликов • 0 показов</span>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <?php $genai_row = self::get_genai_for_url( $permalink ); ?>
            <?php if ( $genai_row ) : ?>
                <div class="ali-seo-line genai" style="background:#FFF4E8; border-radius:4px; padding:2px 6px; margin-top:3px;">
                    <span class="ali-se-tag" style="background:#FF6B00; color:#fff;">🤖 AI</span>
                    <span class="ali-se-val"><b><?php echo number_format( intval( $genai_row['clicks'] ), 0, '', ' ' ); ?></b> кл.</span>
                    <span class="ali-se-sep">•</span>
                    <span class="ali-se-val"><b><?php echo number_format( intval( $genai_row['impressions'] ), 0, '', ' ' ); ?></b> пок.</span>
                    <span class="ali-se-sep">•</span>
                    <span class="ali-se-val">CTR <b><?php echo esc_html( $genai_row['ctr'] ); ?>%</b></span>
                </div>
            <?php endif; ?>

            <div class="ali-seo-horiz-footer">
                <span class="ali-seo-date"><?php echo esc_html( $updated_txt ); ?></span>
                <span class="ali-seo-actions">
                    <button type="button" class="ali-history-btn" data-id="<?php echo esc_attr( $post_id ); ?>" data-url="<?php echo esc_url( $permalink ); ?>" title="График позиций, показов и кликов">📈</button>
                    <button type="button" class="ali-re-fetch-btn" data-id="<?php echo esc_attr( $post_id ); ?>" data-url="<?php echo esc_url( $permalink ); ?>" title="Обновить данные поисковиков">🔄</button>
                </span>
            </div>
        </div>
        <?php
    }
}
