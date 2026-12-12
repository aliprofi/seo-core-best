<?php
/**
 * Яндекс Вебмастер API
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Seo_Core_Yandex {

    public function get_page_summary( $days = 30, $page_url = '' ) {
        $token = Seo_Core_Options::get('ya_token', '');
        if ( empty( $token ) ) return null;

        $user_id = $this->get_user_id( $token );
        if ( is_wp_error( $user_id ) ) return null;

        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id  = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error( $host_id ) ) return null;

        // 1. ПОИСК КЛИКОВ И ПОКАЗОВ (Чистый Вебмастер)
        $clicks = 0; $impressions = 0; $is_indexed = false; $queries_list = []; $pos = 0;
        
        $stats = $this->get_search_analytics( $token, $user_id, $host_id, $page_url );
        if ( $stats ) {
            $clicks = $stats['clicks'];
            $impressions = $stats['impressions'];
            $pos = $stats['pos'] ?? 0;
            $queries_list = $stats['queries_list'] ?? [];
        }

        // 2. ОФИЦИАЛЬНАЯ ПРОВЕРКА ИНДЕКСАЦИИ (Через Important URLs)
        // Пытаемся получить данные из списка важных страниц
        $important_data = $this->get_important_url_data( $page_url );
        
        if ( $important_data ) {
            $is_indexed = (bool) ($important_data['searchable'] ?? false);
            error_log("Yandex API (Important URLs) for $page_url: " . ($is_indexed ? 'INDEXED' : 'NOT INDEXED'));
        } else {
            // Если страницы нет в списке важных, пробуем быстрый метод проверки URL
            $url_id = rtrim( strtr( base64_encode( untrailingslashit( $page_url ) ), '+/', '-_' ), '=' );
            $check_endpoint = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/{$host_id}/urls/{$url_id}";
            $resp = wp_remote_get( $check_endpoint, [ 'timeout' => 10, 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ] );
            
            if ( ! is_wp_error( $resp ) ) {
                $code = wp_remote_retrieve_response_code( $resp );
                if ( $code === 200 ) {
                    $is_indexed = true;
                    error_log("Yandex API (Quick Check) for $page_url: INDEXED");
                } else {
                    error_log("Yandex API (Quick Check) for $page_url: NOT INDEXED (HTTP $code)");
                }
            }
        }

        // 3. ССЫЛКИ НА СТРАНИЦУ
        $links_count = 0;
        $links_label = 'Вх. ссылки (→)';
        if ( ! empty( $page_url ) ) {
            $inlinks_url  = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/{$host_id}/links/internal/in-links/samples?url=" . urlencode( $page_url ) . "&limit=1";
            $inlinks_resp = wp_remote_get( $inlinks_url, [ 'timeout' => 10, 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ] );
            if ( ! is_wp_error( $inlinks_resp ) && wp_remote_retrieve_response_code( $inlinks_resp ) === 200 ) {
                $inlinks_data = json_decode( wp_remote_retrieve_body( $inlinks_resp ), true );
                if ( isset( $inlinks_data['count'] ) ) {
                    $links_count = (int) $inlinks_data['count'];
                }
            }
        }
        
        if ( $links_count === 0 ) {
            $links_label     = 'Внешн. (сайт)';
            $links_hist_url  = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/{$host_id}/links/external/history?indicator=LINKS_TOTAL_COUNT";
            $links_hist_resp = wp_remote_get( $links_hist_url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ] );
            if ( ! is_wp_error( $links_hist_resp ) ) {
                $links_data    = json_decode( wp_remote_retrieve_body( $links_hist_resp ), true );
                $links_history = $links_data['indicators']['LINKS_TOTAL_COUNT'] ?? [];
                if ( ! empty( $links_history ) ) {
                    $latest      = end( $links_history );
                    $links_count = (int) ( $latest['value'] ?? 0 );
                }
            }
        }

        return [
            'clicks'       => $clicks,
            'impressions'  => $impressions,
            'ctr'          => ($impressions > 0) ? round(($clicks / $impressions) * 100, 2) : 0,
            'pos'          => $pos,
            'links'        => $links_count,
            'links_label'  => $links_label,
            'is_indexed'   => $is_indexed,
            'queries_list' => $queries_list,
            'important'    => $important_data
        ];
    }

    /**
     * Статусы исключения на русском
     */
    public function map_exclusion_status( $status ) {
        $map = [
            'NOTHING_FOUND'      => 'Не в индексе (еще не обойдена)',
            'DUPLICATE'          => 'Исключена: Дубликат',
            'NO_INDEX'           => 'Исключена: Noindex',
            'ROBOTS_URL_ERROR'   => 'Исключена: Robots.txt',
            'LOW_QUALITY'        => 'Исключена: Малоценная',
            'HTTP_ERROR'         => 'Ошибка HTTP (код ошибки)',
            'NOT_CANONICAL'      => 'Исключена: Не каноническая',
            'REDIRECT'           => 'Исключена: Редирект',
            'DISALLOWED_BY_USER' => 'Запрещено пользователем',
            'BAD_QUALITY'        => 'Недостаточно качественная',
        ];
        return $map[$status] ?? $status;
    }

    /**
     * Добавление URL на мониторинг "Важные страницы"
     */
    public function add_important_url( $url ) {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id  = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error( $host_id ) ) return $host_id;

        $endpoint = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/{$host_id}/important-urls";
        $response = wp_remote_post( $endpoint, [
            'timeout' => 15,
            'headers' => [ 'Authorization' => 'OAuth ' . $token, 'Content-Type' => 'application/json' ],
            'body'    => json_encode( [ 'url' => $url ] )
        ] );

        if ( is_wp_error( $response ) ) return $response;
        $code = wp_remote_retrieve_response_code( $response );
        
        // 201 Created или 409 Conflict (уже есть) — считаем успехом
        if ( $code === 201 || $code === 409 ) return true;
        
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        return new WP_Error( 'ya_api_error', $data['error_message'] ?? 'Ошибка API Яндекса' );
    }

    /**
     * Получение данных "Важных страниц"
     */
    public function get_important_urls_data() {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id  = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error( $host_id ) ) return [];

        $endpoint = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/{$host_id}/important-urls";
        $response = wp_remote_get( $endpoint, [
            'timeout' => 20,
            'headers' => [ 'Authorization' => 'OAuth ' . $token ]
        ] );

        if ( is_wp_error( $response ) ) return [];
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        return $data['important_urls'] ?? [];
    }

    /**
     * Получение данных конкретной важной страницы
     */
    public function get_important_url_data( $url ) {
        $all = $this->get_important_urls_data();
        if ( empty( $all ) ) return null;

        $target = untrailingslashit( $url );
        foreach ( $all as $item ) {
            if ( untrailingslashit( $item['url'] ) === $target ) {
                return $item;
            }
        }
        return null;
    }

    /**
     * Получение истории изменений статуса
     */
    public function get_important_url_history( $url ) {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id  = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error( $host_id ) ) return [];

        $endpoint = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/{$host_id}/important-urls/history?url=" . rawurlencode( $url );
        $response = wp_remote_get( $endpoint, [
            'timeout' => 20,
            'headers' => [ 'Authorization' => 'OAuth ' . $token ]
        ] );

        if ( is_wp_error( $response ) ) return [];
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        return $data['history'] ?? [];
    }

    public function get_user_id( $token ) {
        if ( empty( $token ) ) {
            return new WP_Error( 'no_token', 'Токен Яндекса не установлен' );
        }
        $response = wp_remote_get( 'https://api.webmaster.yandex.net/v4/user/', array(
            'timeout' => 15,
            'headers' => array( 'Authorization' => 'OAuth ' . trim( $token ) ),
        ) );
        if ( is_wp_error( $response ) ) return $response;
        $code = wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );
        if ( ! empty( $data['user_id'] ) ) {
            return $data['user_id'];
        }
        $ya_err = $data['error_message'] ?? ( $data['error_code'] ?? "HTTP {$code}" );
        return new WP_Error( 'no_user_id', "Не удалось получить user_id ({$ya_err}). Сбросьте токен и получите новый с правами webmaster:hostinfo и webmaster:verify." );
    }

    public function get_host_id( $token, $user_id, $site_url ) {
        if ( is_wp_error( $user_id ) ) {
            return $user_id;
        }
        $response = wp_remote_get( "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/", array(
            'headers' => array( 'Authorization' => 'OAuth ' . $token ),
        ) );
        if ( is_wp_error( $response ) ) return $response;
        $data   = json_decode( wp_remote_retrieve_body( $response ), true );
        $target = str_replace(['https://', 'http://', '/'], '', strtolower($site_url));
        foreach ( $data['hosts'] ?? array() as $host ) {
            $current = str_replace(['https://', 'http://', '/', ':443', ':80'], '', strtolower($host['unicode_host_url']));
            if ( $current === $target ) return $host['host_id'];
        }
        return new WP_Error( 'host_not_found', 'Хост ' . $target . ' не найден' );
    }

    public function get_search_analytics( $token, $user_id, $host_id, $page_url = '' ) {
        // Если передан конкретный URL страницы — получаем точные данные именно по этой странице
        if ( ! empty( $page_url ) ) {
            return $this->get_page_search_analytics( $token, $user_id, $host_id, $page_url );
        }

        // Если URL не передан — получаем сводку популярных запросов по всему хосту (сайту)
        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id )
             . "/search-queries/popular?order_by=TOTAL_CLICKS&query_indicator=TOTAL_CLICKS&query_indicator=TOTAL_SHOWS&query_indicator=AVG_CLICK_POSITION&limit=500";
        $response = wp_remote_get( $url, array(
            'timeout' => 20,
            'headers' => array( 'Authorization' => 'OAuth ' . $token ),
        ) );
        if ( is_wp_error( $response ) ) return null;
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $data['queries'] ) ) return null;

        $queries_list = []; $total_clicks = 0; $total_impressions = 0;
        foreach ( $data['queries'] as $q ) {
            $c = (int) ( $q['indicators']['TOTAL_CLICKS'] ?? 0 );
            $i = (int) ( $q['indicators']['TOTAL_SHOWS'] ?? 0 );
            $p = round( (float) ( $q['indicators']['AVG_CLICK_POSITION'] ?? 0 ), 1 );
            $total_clicks += $c;
            $total_impressions += $i;
            $queries_list[] = [ 'query' => $q['query_text'], 'clicks' => $c, 'impressions' => $i, 'ctr' => ($i > 0) ? round(($c / $i) * 100, 2) : 0, 'pos' => $p ];
        }

        return [
            'clicks'       => $total_clicks,
            'impressions'  => $total_impressions,
            'ctr'          => ($total_impressions > 0) ? round(($total_clicks / $total_impressions) * 100, 2) : 0,
            'pos'          => (count($queries_list) > 0) ? round(array_sum(array_column($queries_list, 'pos')) / count($queries_list), 1) : 0,
            'queries_list' => array_slice($queries_list, 0, 50)
        ];
    }

    /**
     * Точные поисковые показатели Яндекса для конкретного URL страницы:
     * 1. Query Analytics API Вебмастера (клики, показы, позиция по URL)
     * 2. Яндекс Метрика API (точные переходы из поиска Яндекса на этот URL)
     */
    public function get_page_search_analytics( $token, $user_id, $host_id, $page_url ) {
        $path = parse_url( $page_url, PHP_URL_PATH );
        $slug = trim( (string) $path, '/' );

        $clicks       = 0;
        $impressions  = 0;
        $positions    = [];
        $queries_list = [];

        // 1. Запрос в Вебмастер: Query Analytics по URL
        $url_qa = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id ) . "/query-analytics/list";

        $body = [
            'limit'                 => 50,
            'text_indicator'        => 'URL',
            'device_type_indicator' => 'ALL',
            'search_location'       => 'WEB_LOCATION',
        ];

        // Фильтр по URL (если не главная страница)
        if ( ! empty( $slug ) ) {
            $body['filters'] = [
                'text_filters' => [
                    [
                        'text_indicator' => 'URL',
                        'operation'      => 'TEXT_CONTAINS',
                        'value'          => '/' . $slug,
                    ]
                ]
            ];
        }

        $response = wp_remote_post( $url_qa, [
            'headers' => [
                'Authorization' => 'OAuth ' . $token,
                'Content-Type'  => 'application/json; charset=UTF-8',
            ],
            'body'    => json_encode( $body ),
            'timeout' => 15,
        ] );

        // Если с фильтром вернулась ошибка, пробуем без фильтра (взять топ URL и отфильтровать по точному пути)
        if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
            unset( $body['filters'] );
            $body['limit'] = 100;
            $response = wp_remote_post( $url_qa, [
                'headers' => [
                    'Authorization' => 'OAuth ' . $token,
                    'Content-Type'  => 'application/json; charset=UTF-8',
                ],
                'body'    => json_encode( $body ),
                'timeout' => 15,
            ] );
        }

        if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === 200 ) {
            $data = json_decode( wp_remote_retrieve_body( $response ), true );
            foreach ( $data['text_indicator_to_statistics'] ?? [] as $item ) {
                $item_url  = $item['text_indicator']['value'] ?? '';
                $item_path = trim( (string) parse_url( $item_url, PHP_URL_PATH ), '/' );

                $match = empty( $slug ) ? ( $item_path === '' ) : ( $item_path === $slug );
                if ( $match ) {
                    $top_query = $item['popular_complementary_indicator']['value'] ?? '';
                    $item_clicks = 0;
                    $item_impr   = 0;
                    foreach ( $item['statistics'] ?? [] as $stat ) {
                        $field = $stat['field'] ?? '';
                        $val   = (float) ( $stat['value'] ?? 0 );
                        if ( $field === 'CLICKS' ) {
                            $item_clicks += (int) $val;
                        } elseif ( $field === 'IMPRESSIONS' ) {
                            $item_impr += (int) $val;
                        } elseif ( $field === 'POSITION' && $val > 0 ) {
                            $positions[] = $val;
                        }
                    }
                    $clicks      += $item_clicks;
                    $impressions += $item_impr;
                    if ( ! empty( $top_query ) && $top_query !== '—' ) {
                        $queries_list[] = [
                            'query'       => $top_query,
                            'clicks'      => $item_clicks,
                            'impressions' => $item_impr,
                            'pos'         => ! empty( $positions ) ? end( $positions ) : 0,
                        ];
                    }
                }
            }
        }

        // 2. Дополнительно: поисковые запросы именно по этой странице (text_indicator = QUERY)
        if ( ! empty( $slug ) ) {
            $q_body = [
                'limit'                 => 10,
                'text_indicator'        => 'QUERY',
                'device_type_indicator' => 'ALL',
                'search_location'       => 'WEB_LOCATION',
                'filters'               => [
                    'text_filters' => [
                        [
                            'text_indicator' => 'URL',
                            'operation'      => 'TEXT_CONTAINS',
                            'value'          => '/' . $slug,
                        ]
                    ]
                ]
            ];
            $q_resp = wp_remote_post( $url_qa, [
                'headers' => [
                    'Authorization' => 'OAuth ' . $token,
                    'Content-Type'  => 'application/json; charset=UTF-8',
                ],
                'body'    => json_encode( $q_body ),
                'timeout' => 10,
            ] );
            if ( ! is_wp_error( $q_resp ) && wp_remote_retrieve_response_code( $q_resp ) === 200 ) {
                $q_data = json_decode( wp_remote_retrieve_body( $q_resp ), true );
                foreach ( $q_data['text_indicator_to_statistics'] ?? [] as $q_item ) {
                    $q_text = $q_item['text_indicator']['value'] ?? '';
                    $qc = 0; $qi = 0; $qp = [];
                    foreach ( $q_item['statistics'] ?? [] as $stat ) {
                        if ( $stat['field'] === 'CLICKS' ) $qc += (int) $stat['value'];
                        elseif ( $stat['field'] === 'IMPRESSIONS' ) $qi += (int) $stat['value'];
                        elseif ( $stat['field'] === 'POSITION' && (float) $stat['value'] > 0 ) $qp[] = (float) $stat['value'];
                    }
                    if ( ! empty( $q_text ) ) {
                        $queries_list[] = [
                            'query'       => $q_text,
                            'clicks'      => $qc,
                            'impressions' => $qi,
                            'pos'         => ! empty( $qp ) ? round( array_sum( $qp ) / count( $qp ), 1 ) : 0,
                        ];
                    }
                }
            }
        }

        // 3. Интеграция с Яндекс Метрикой (точные визиты из органического поиска Яндекса)
        if ( class_exists( 'Seo_Core_Metrika' ) ) {
            $metrika = new Seo_Core_Metrika();
            $met_data = $metrika->get_summary( 30, $page_url );
            if ( $met_data && isset( $met_data['yandex_search_visits'] ) ) {
                $ya_search_visits = (int) $met_data['yandex_search_visits'];
                if ( $ya_search_visits > $clicks ) {
                    $clicks = $ya_search_visits;
                }
                if ( $impressions < $clicks ) {
                    $impressions = $clicks;
                }
            }
        }

        $avg_pos = 0;
        if ( ! empty( $positions ) ) {
            $avg_pos = round( array_sum( $positions ) / count( $positions ), 1 );
        } elseif ( ! empty( $queries_list ) ) {
            $pos_vals = array_filter( array_column( $queries_list, 'pos' ) );
            if ( ! empty( $pos_vals ) ) {
                $avg_pos = round( array_sum( $pos_vals ) / count( $pos_vals ), 1 );
            }
        }

        return [
            'clicks'       => $clicks,
            'impressions'  => $impressions,
            'ctr'          => ( $impressions > 0 ) ? round( ( $clicks / $impressions ) * 100, 2 ) : 0,
            'pos'          => $avg_pos,
            'queries_list' => array_slice( $queries_list, 0, 50 ),
        ];
    }

    public function get_site_diagnostics() {
        $token = Seo_Core_Options::get('ya_token', '');
        if ( ! $token ) return null;
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id  = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error($host_id) ) return null;

        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/{$host_id}/diagnostics/";
        $response = wp_remote_get( $url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ]);
        if ( is_wp_error( $response ) ) return null;
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        return $data['problems'] ?? null;
    }

    public function ajax_test() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_admin_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }
        $token = Seo_Core_Options::get('ya_token', '');
        if ( empty( $token ) ) wp_send_json_error( 'Токен Яндекса не установлен' );
        $user_id = $this->get_user_id( $token );
        if ( is_wp_error( $user_id ) ) wp_send_json_error( 'Ошибка User ID: ' . $user_id->get_error_message() );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error( $host_id ) ) wp_send_json_error( $host_id->get_error_message() );
        wp_send_json_success( 'Связь с Вебмастером OK! Хост найден: ' . $host_id );
    }

    public function get_top_queries($limit = 10) {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error($host_id) ) return [];
        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id ) . "/search-queries/popular?order_by=TOTAL_CLICKS&query_indicator=TOTAL_CLICKS&query_indicator=TOTAL_SHOWS&query_indicator=AVG_CLICK_POSITION&limit=" . $limit;
        $response = wp_remote_get( $url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ]);
        if ( is_wp_error( $response ) ) return [];
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        $res = [];
        foreach ($data['queries'] ?? [] as $q) {
            $res[] = [ 'query' => $q['query_text'], 'clicks' => (int)$q['indicators']['TOTAL_CLICKS'], 'impr' => (int)$q['indicators']['TOTAL_SHOWS'], 'pos' => round((float)($q['indicators']['AVG_CLICK_POSITION'] ?? 0), 1) ];
        }
        return $res;
    }

    public function get_site_low_ctr_pages($limit = 6) {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error($host_id) ) return [];
        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id ) . "/search-queries/popular?order_by=TOTAL_SHOWS&query_indicator=TOTAL_CLICKS&query_indicator=TOTAL_SHOWS&query_indicator=AVG_CLICK_POSITION&limit=100";
        $response = wp_remote_get( $url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ]);
        if ( is_wp_error( $response ) ) return [];
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        $candidates = [];
        foreach ($data['queries'] ?? [] as $q) {
            $clicks = (int)$q['indicators']['TOTAL_CLICKS']; $impr = (int)$q['indicators']['TOTAL_SHOWS']; $ctr = ($impr > 0) ? ($clicks / $impr) * 100 : 0;
            if ($impr > 50 && $ctr < 3.0) {
                $candidates[] = [ 'query' => $q['query_text'], 'impr' => $impr, 'ctr' => round($ctr, 2), 'pos' => round((float)($q['indicators']['AVG_CLICK_POSITION'] ?? 0), 1) ];
            }
        }
        usort($candidates, fn($a, $b) => $b['impr'] <=> $a['impr']);
        return array_slice($candidates, 0, $limit);
    }

    public function get_recent_links($limit = 10) {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error($host_id) ) return [];
        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id ) . "/links/external/samples?limit=50";
        $response = wp_remote_get( $url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ]);
        if ( is_wp_error( $response ) ) return [];
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        return array_slice($data['links'] ?? [], 0, $limit);
    }

    public function get_links_history() {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error($host_id) ) return [];
        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id ) . "/links/external/history?indicator=LINKS_TOTAL_COUNT";
        $response = wp_remote_get( $url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ]);
        if ( is_wp_error( $response ) ) return [];
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        return $data['indicators']['LINKS_TOTAL_COUNT'] ?? [];
    }

    public function get_indexing_summary() {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error($host_id) ) return null;
        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id ) . "/summary";
        $response = wp_remote_get( $url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ]);
        if ( is_wp_error( $response ) ) return null;
        return json_decode( wp_remote_retrieve_body( $response ), true );
    }

    public function get_exclusion_causes() {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error($host_id) ) return [];
        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id ) . "/indexing/excluded";
        $response = wp_remote_get( $url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ]);
        if ( is_wp_error( $response ) ) return [];
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        return $data['excluded_pages'] ?? [];
    }

    public function get_excluded_samples($limit = 50) {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error($host_id) ) return [];
        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id ) . "/indexing/samples?indexing_indicator=NOT_INDEXED_USER_ERROR&limit=" . $limit;
        $response = wp_remote_get( $url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ]);
        if ( is_wp_error( $response ) ) return [];
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        $res = [];
        foreach ($data['samples'] ?? [] as $s) {
            $res[] = [ 'url' => $s['url'], 'code' => $s['http_code'] ?? '???' ];
        }
        return $res;
    }

    public function get_broken_pages_samples() {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error($host_id) ) return [];
        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id ) . "/indexing/samples?indexing_indicator=NOT_INDEXED_ERROR";
        $response = wp_remote_get( $url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ]);
        if ( is_wp_error( $response ) ) return [];
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        $res = [];
        foreach ($data['samples'] ?? [] as $s) {
            $res[] = [ 'url' => $s['url'], 'code' => $s['http_code'] ?? '???' ];
        }
        return $res;
    }

    public function get_indexing_history() {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error($host_id) ) return [];
        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id ) . "/indexing/history";
        $response = wp_remote_get( $url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token ] ]);
        if ( is_wp_error( $response ) ) return [];
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        return $data['indicators'] ?? [];
    }

    public function get_analytics_history($limit = 50, $type = 'QUERY') {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error($host_id) ) return [];
        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id ) . "/query-analytics/list";
        $body = [ 'limit' => $limit, 'text_indicator' => $type, 'device_type_indicator' => 'ALL', 'search_location' => 'WEB_LOCATION' ];
        $response = wp_remote_post( $url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token, 'Content-Type' => 'application/json; charset=UTF-8' ], 'body' => json_encode($body), 'timeout' => 20 ]);
        if ( is_wp_error( $response ) ) return [];
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        $results = [];
        foreach ($data['text_indicator_to_statistics'] ?? [] as $item) {
            $val = $item['text_indicator']['value'];
            $complementary = $item['popular_complementary_indicator']['value'] ?? '';
            $history = [];
            foreach ($item['statistics'] as $stat) { if ($stat['field'] === 'POSITION') $history[$stat['date']] = $stat['value']; }
            ksort($history);
            $results[] = [ 'target' => $val, 'complementary' => $complementary, 'history' => $history, 'current_pos' => end($history), 'prev_pos' => prev($history) ?: end($history) ];
        }
        return $results;
    }

    public function get_detailed_query_analytics($limit = 10) {
        $token = Seo_Core_Options::get('ya_token', '');
        $user_id = $this->get_user_id( $token );
        $site_url = Seo_Core_Options::get('ya_host', get_site_url() );
        $host_id = $this->get_host_id( $token, $user_id, $site_url );
        if ( is_wp_error($host_id) ) return [];
        $url = "https://api.webmaster.yandex.net/v4/user/{$user_id}/hosts/" . urlencode( $host_id ) . "/query-analytics/list";
        $body = [ 'limit' => $limit, 'text_indicator' => 'URL', 'device_type_indicator' => 'ALL', 'search_location' => 'WEB_LOCATION' ];
        $response = wp_remote_post( $url, [ 'headers' => [ 'Authorization' => 'OAuth ' . $token, 'Content-Type' => 'application/json; charset=UTF-8' ], 'body' => json_encode($body), 'timeout' => 20 ]);
        if ( is_wp_error( $response ) ) return [];
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        $results = [];
        foreach ($data['text_indicator_to_statistics'] ?? [] as $item) {
            $page_url = $item['text_indicator']['value'];
            $top_query = $item['popular_complementary_indicator']['value'] ?? '—';
            $clicks = 0; $impr = 0;
            foreach ($item['statistics'] as $stat) {
                if ($stat['field'] === 'CLICKS') $clicks += $stat['value'];
                if ($stat['field'] === 'IMPRESSIONS') $impr += $stat['value'];
            }
            $results[] = [ 'url' => $page_url, 'query' => $top_query, 'clicks' => $clicks, 'impr' => $impr, 'ctr' => ($impr > 0) ? round(($clicks / $impr) * 100, 2) : 0 ];
        }
        return $results;
    }

    public function ajax_exchange_code() {
        check_ajax_referer( 'seo_core_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Нет прав доступа' );
        }

        $code = isset( $_POST['code'] ) ? sanitize_text_field( trim( $_POST['code'] ) ) : '';
        if ( empty( $code ) ) {
            wp_send_json_error( 'Код подтверждения пуст' );
        }

        $client_id = Seo_Core_Options::get('ya_client_id', '');
        $client_secret = Seo_Core_Options::get('ya_client_secret', '');

        if ( empty( $client_id ) || empty( $client_secret ) ) {
            wp_send_json_error( 'Заполните Client ID и Client Secret в настройках и сохраните их перед получением токена' );
        }

        $response = wp_remote_post( 'https://oauth.yandex.ru/token', [
            'timeout' => 15,
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            'body' => [
                'grant_type'    => 'authorization_code',
                'code'          => $code,
                'client_id'     => $client_id,
                'client_secret' => $client_secret,
            ]
        ] );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( 'Ошибка отправки запроса в Яндекс: ' . $response->get_error_message() );
        }

        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );

        if ( isset( $data['error'] ) ) {
            $desc = isset( $data['error_description'] ) ? $data['error_description'] : $data['error'];
            wp_send_json_error( 'Ошибка Яндекса: ' . $desc );
        }

        if ( empty( $data['access_token'] ) ) {
            wp_send_json_error( 'Не удалось получить access_token от Яндекса' );
        }

        $token = sanitize_text_field( $data['access_token'] );
        Seo_Core_Options::update_all(array('ya_token' => $token ));

        if ( ! empty( $data['refresh_token'] ) ) {
            Seo_Core_Options::update_all(array('ya_refresh_token' => sanitize_text_field( $data['refresh_token'] )) );
        }

        wp_send_json_success( 'Токен успешно получен и сохранен!' );
    }

    public function oauth_callback() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Access denied' );
        }

        $code = isset( $_GET['code'] ) ? sanitize_text_field( $_GET['code'] ) : '';
        if ( ! empty( $code ) ) {
            $client_id = Seo_Core_Options::get('ya_client_id', '');
            $client_secret = Seo_Core_Options::get('ya_client_secret', '');

            if ( ! empty( $client_id ) && ! empty( $client_secret ) ) {
                $response = wp_remote_post( 'https://oauth.yandex.ru/token', [
                    'timeout' => 15,
                    'headers' => [
                        'Content-Type' => 'application/x-www-form-urlencoded',
                    ],
                    'body' => [
                        'grant_type'    => 'authorization_code',
                        'code'          => $code,
                        'client_id'     => $client_id,
                        'client_secret' => $client_secret,
                    ]
                ] );

                if ( ! is_wp_error( $response ) ) {
                    $data = json_decode( wp_remote_retrieve_body( $response ), true );
                    if ( ! empty( $data['access_token'] ) ) {
                        Seo_Core_Options::update_all(array('ya_token' => sanitize_text_field( $data['access_token'] )) );
                        if ( ! empty( $data['refresh_token'] ) ) {
                            Seo_Core_Options::update_all(array('ya_refresh_token' => sanitize_text_field( $data['refresh_token'] )) );
                        }
                    }
                }
            }
        }

        wp_redirect( admin_url( 'admin.php?page=seo-core-best-analytics&tab=api' ) );
        exit;
    }

    public function ajax_reset_token() {
        check_ajax_referer( 'seo_core_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Нет прав доступа' );
        }

        Seo_Core_Options::update_all( array( 'ya_token' => '', 'ya_refresh_token' => '' ) );
        delete_option( 'ali_seo_yandex_token' );
        delete_option( 'ali_seo_ya_refresh_token' );

        wp_send_json_success( 'Авторизация сброшена, токен успешно удален!' );
    }
}
