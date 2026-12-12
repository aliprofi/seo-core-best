<?php
/**
 * Яндекс Метрика — Reporting API v1
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Seo_Core_Metrika {

    const API_BASE = 'https://api-metrika.yandex.net/stat/v1/data';

    private function get_token() {
        $token = Seo_Core_Options::get('ya_token', '');
        if ( empty( $token ) ) $token = Seo_Core_Options::get('metrika_api_token', '');
        return trim($token);
    }

    private function resolve_counter_id() {
        $id = Seo_Core_Options::get('tracking_metrika_id', '');
        if ( ! empty($id) ) return $id;

        $token = $this->get_token();
        if ( empty($token) ) return null;

        error_log("Metrika: Attempting auto-resolve...");
        // Запрашиваем список счетчиков у Яндекса
        $response = wp_remote_get( 'https://api-metrika.yandex.net/management/v1/counters', [
            'headers' => [ 'Authorization' => 'OAuth ' . $token ]
        ]);

        if ( ! is_wp_error($response) ) {
            $data = json_decode(wp_remote_retrieve_body($response), true);
            if ( ! empty($data['counters']) ) {
                $id = $data['counters'][0]['id'];
                // Сохраняем ТОЛЬКО если в базе пусто
                Seo_Core_Options::update_all(array('tracking_metrika_id' => $id ));
                error_log("Metrika: Auto-resolved Counter ID: " . $id);
                return $id;
            }
        }
        return null;
    }

    public function request( $token, $counter_id, $metrics, $dimensions = array(), $days = 30, $page_url = '' ) {
        $params = array(
            'ids'     => $counter_id,
            'metrics' => $metrics,
            'date1'   => $days . 'daysAgo',
            'date2'   => 'yesterday'
        );
        if ( ! empty( $dimensions ) ) { $params['dimensions'] = implode( ',', $dimensions ); $params['sort'] = $dimensions[0]; }
        
        if ( ! empty( $page_url ) ) {
            $path = parse_url( $page_url, PHP_URL_PATH );
            if ( $path && $path !== '/' ) {
                $trimmed_path = trim( $path, '/' );
                // Проверяем как точное совпадение, так и подстроку (на случай слешей в конце)
                $params['filters'] = "ym:s:startURLPath=='/" . $trimmed_path . "' OR ym:s:startURLPath=='/" . $trimmed_path . "/'";
            } else {
                // Для главной страницы
                $params['filters'] = "ym:s:startURLPath=='/' OR ym:s:startURLPath==''";
            }
        }
        
        $url = add_query_arg( $params, self::API_BASE );
        $response = wp_remote_get( $url, array(
            'timeout' => 25,
            'headers' => array( 'Authorization' => 'OAuth ' . $token, 'Accept' => 'application/x-yametrika+json' ),
        ) );
        if ( is_wp_error( $response ) ) return $response;
        return json_decode( wp_remote_retrieve_body( $response ), true );
    }

    public function get_summary( $days = 30, $page_url = '' ) {
        $token = $this->get_token(); $counter_id = $this->resolve_counter_id();
        if ( empty( $token ) || empty( $counter_id ) ) return null;
        
        // 1. Общая статистика
        $metrics = 'ym:s:visits,ym:s:users,ym:s:bounceRate,ym:s:avgVisitDurationSeconds';
        $current = $this->request( $token, $counter_id, $metrics, array(), $days, $page_url );
        
        // 2. Детализация по поисковикам (Яндекс vs Google)
        $params_se = array(
            'ids'        => $counter_id,
            'metrics'    => 'ym:s:visits',
            'dimensions' => 'ym:s:searchEngine',
            'date1'      => $days . 'daysAgo',
            'date2'      => 'yesterday',
            'filters'    => "ym:s:trafficSource=='organic'"
        );
        if ( ! empty( $page_url ) ) {
            $path = parse_url( $page_url, PHP_URL_PATH );
            if ( $path && $path !== '/' ) {
                $trimmed_path = trim( $path, '/' );
                $params_se['filters'] .= " AND (ym:s:startURLPath=='/" . $trimmed_path . "' OR ym:s:startURLPath=='/" . $trimmed_path . "/')";
            } else {
                $params_se['filters'] .= " AND (ym:s:startURLPath=='/' OR ym:s:startURLPath=='')";
            }
        }
        $url_se = add_query_arg( $params_se, self::API_BASE );
        $resp_se = wp_remote_get( $url_se, array(
            'headers' => array( 'Authorization' => 'OAuth ' . $token, 'Accept' => 'application/x-yametrika+json' ),
        ) );
        
        $ya_visits = 0;
        $go_visits = 0;
        
        if ( ! is_wp_error( $resp_se ) ) {
            $data_se = json_decode( wp_remote_retrieve_body( $resp_se ), true );
            if ( ! empty( $data_se['data'] ) ) {
                foreach ( $data_se['data'] as $row ) {
                    $se_name = strtolower( $row['dimensions'][0]['name'] ?? '' );
                    $v = (int) ( $row['metrics'][0] ?? 0 );
                    if ( strpos( $se_name, 'yandex' ) !== false ) $ya_visits += $v;
                    elseif ( strpos( $se_name, 'google' ) !== false ) $go_visits += $v;
                }
            }
        }

        if ( is_wp_error( $current ) || empty($current['totals']) ) return null;
        return array(
            'visits'               => (int) ( $current['totals'][0] ?? 0 ),
            'users'                => (int) ( $current['totals'][1] ?? 0 ),
            'bounce_rate'          => round( (float) ( $current['totals'][2] ?? 0 ), 1 ),
            'avg_time'             => (int) ( $current['totals'][3] ?? 0 ),
            'yandex_search_visits' => $ya_visits,
            'google_search_visits' => $go_visits
        );
    }

    public function get_search_engines_data( $days = 30 ) {
        $token = $this->get_token(); $counter_id = $this->resolve_counter_id();
        if ( empty( $token ) || empty( $counter_id ) ) return null;

        $params = array(
            'ids'     => $counter_id,
            'metrics' => 'ym:s:visits',
            'dimensions' => 'ym:s:searchEngine',
            'date1'   => $days . 'daysAgo',
            'date2'   => 'yesterday',
            'sort'    => '-ym:s:visits'
        );

        $url = add_query_arg( $params, self::API_BASE );
        $response = wp_remote_get( $url, array(
            'headers' => array( 'Authorization' => 'OAuth ' . $token, 'Accept' => 'application/x-yametrika+json' ),
        ) );

        if ( is_wp_error( $response ) ) return null;
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        
        $result = [ 'yandex' => 0, 'google' => 0, 'other' => 0 ];
        if ( ! empty( $data['data'] ) ) {
            foreach ( $data['data'] as $row ) {
                $name = strtolower($row['dimensions'][0]['name'] ?? '');
                $visits = (int)$row['metrics'][0];
                if (strpos($name, 'yandex') !== false) $result['yandex'] += $visits;
                elseif (strpos($name, 'google') !== false) $result['google'] += $visits;
                else $result['other'] += $visits;
            }
        }

        error_log( "Search Engines Data for Counter $counter_id: " . wp_json_encode( $result ) );
        return $result;
    }

    public function ajax_test() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_admin_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }
        $token = $this->get_token(); $cid = $this->resolve_counter_id();
        if (empty($cid)) wp_send_json_error('Счетчик не найден');
        $data = $this->request( $token, $cid, 'ym:s:visits', array(), 1 );
        if ( is_wp_error( $data ) ) wp_send_json_error( $data->get_error_message() );
        wp_send_json_success( "Связь OK! Счетчик: $cid" );
    }

    /**
     * ТОП страниц входа из поиска Яндекса
     */
    public function get_top_entry_pages($limit = 10, $days = 30) {
        $token = $this->get_token(); $counter_id = $this->resolve_counter_id();
        if ( empty( $token ) || empty( $counter_id ) ) return [];

        $params = array(
            'ids'         => $counter_id,
            'metrics'     => 'ym:s:visits',
            'dimensions'  => 'ym:s:startURLPath',
            'date1'       => $days . 'daysAgo',
            'date2'       => 'yesterday',
            'filters'     => "ym:s:lastSearchEngineRoot=='yandex'",
            'sort'        => '-ym:s:visits',
            'limit'       => $limit
        );

        $url = add_query_arg( $params, self::API_BASE );
        $response = wp_remote_get( $url, array(
            'headers' => array( 'Authorization' => 'OAuth ' . $token, 'Accept' => 'application/x-yametrika+json' ),
        ) );

        if ( is_wp_error( $response ) ) {
            error_log("Metrika Top Pages Error: " . $response->get_error_message());
            return [];
        }
        
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        error_log("Metrika Top Pages Count: " . (isset($data['data']) ? count($data['data']) : 0));
        
        $res = [];
        foreach ($data['data'] ?? [] as $row) {
            $res[] = [
                'url'    => home_url($row['dimensions'][0]['name']),
                'visits' => (int)$row['metrics'][0]
            ];
        }
        return $res;
    }

    public function get_chart_data( $days = 30, $page_url = '' ) {
        $token = $this->get_token(); $counter_id = $this->resolve_counter_id();
        if ( empty( $token ) || empty( $counter_id ) ) return array();
        $data = $this->request( $token, $counter_id, 'ym:s:visits', array( 'ym:s:date' ), $days, $page_url );
        if ( is_wp_error( $data ) || empty( $data['data'] ) ) return array();
        $chart = array();
        for ( $i = $days; $i >= 1; $i-- ) { $chart[date('Y-m-d', strtotime("-$i days"))] = 0; }
        foreach ( $data['data'] as $row ) {
            $date = $row['dimensions'][0]['name'] ?? '';
            if ( isset($chart[$date]) ) $chart[$date] = (int) ( $row['metrics'][0] ?? 0 );
        }
        $result = array();
        foreach ( $chart as $date => $val ) { $result[] = array( 'date' => $date, 'visits' => $val ); }
        return $result;
    }
}
