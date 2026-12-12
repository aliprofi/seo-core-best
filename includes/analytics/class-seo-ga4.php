<?php
/**
 * Google Analytics 4 — Data API v1beta
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Seo_Core_GA4 {

    const API_BASE = 'https://analyticsdata.googleapis.com/v1beta/properties/';
    const SCOPE    = 'https://www.googleapis.com/auth/analytics.readonly';

    public function ajax_upload_json() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_admin_nonce', 'nonce', false ) ) wp_send_json_error( 'Нет доступа.' );
        if ( empty( $_FILES['ga4_json'] ) || $_FILES['ga4_json']['error'] !== UPLOAD_ERR_OK ) wp_send_json_error( 'Ошибка загрузки файла.' );
        $gsc = new Seo_Core_GSC(); $result = $gsc->save_json_file( $_FILES['ga4_json'], 'ga4_json_path' );
        if ( is_wp_error( $result ) ) wp_send_json_error( $result->get_error_message() );
        wp_send_json_success( $result );
    }

    /**
     * РАСШИРЕННЫЙ ТЕСТ: Проверяем реальное получение данных
     */
    public function ajax_test() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_admin_nonce', 'nonce', false ) ) wp_send_json_error( 'Нет доступа.' );
        $property_id = Seo_Core_Options::get('ga4_property_id', '');
        if ( empty( $property_id ) ) wp_send_json_error( 'GA4 Property ID не указан.' );
        
        $token = $this->get_access_token(); 
        if ( is_wp_error( $token ) ) wp_send_json_error( 'Ошибка токена: ' . $token->get_error_message() );

        // Запрашиваем данные за вчера для всего ресурса
        $data = $this->run_report( $token, $property_id, array( 'screenPageViews', 'sessions' ), array(), 1 );
        
        if ( is_wp_error( $data ) ) {
            wp_send_json_error( $data->get_error_message() );
        }

        if ( empty( $data['rows'] ) ) {
            wp_send_json_success( 'Связь есть, но данных за вчера нет (0 просмотров). Проверьте ID ресурса.' );
        } else {
            $views = $data['rows'][0]['metricValues'][0]['value'];
            $sess  = $data['rows'][0]['metricValues'][1]['value'];
            wp_send_json_success( "Связь OK! За вчера: $views просм., $sess сессий. API видит ваш сайт." );
        }
    }

    public function get_access_token() {
        $json_path = Seo_Core_Options::get('ga4_json_path', '');
        if ( empty( $json_path ) || ! file_exists( $json_path ) ) $json_path = Seo_Core_Options::get('gsc_json_path', '');
        if ( empty( $json_path ) ) return new WP_Error( 'no_json', 'JSON не загружен.' );
        $gsc = new Seo_Core_GSC(); return $gsc->get_access_token( $json_path, self::SCOPE );
    }

    public function run_report( $token, $property_id, $metrics, $dimensions = array(), $days = 30, $page_url = '', $limit = 0 ) {
        $url = self::API_BASE . $property_id . ':runReport';
        $body = array(
            'dateRanges' => array( array( 'startDate' => date( 'Y-m-d', strtotime( "-{$days} days" ) ), 'endDate' => 'yesterday' ) ),
            'metrics'    => array_map( fn($m) => array('name' => $m), $metrics ),
        );
        if ( ! empty( $dimensions ) ) $body['dimensions'] = array_map( fn($d) => array('name' => $d), $dimensions );
        if ( $limit > 0 ) $body['limit'] = intval( $limit );
        
        if ( ! empty( $page_url ) ) {
            $path = parse_url( $page_url, PHP_URL_PATH );
            if ( $path ) {
                $body['dimensionFilter'] = array(
                    'filter' => array(
                        'fieldName' => 'pagePath',
                        'stringFilter' => array( 'value' => rtrim($path, '/'), 'matchType' => 'CONTAINS' )
                    )
                );
            }
        }

        $response = wp_remote_post( $url, array(
            'timeout' => 20,
            'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
            'body'    => json_encode( $body ),
        ) );
        if ( is_wp_error( $response ) ) return $response;
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( isset( $data['error'] ) ) return new WP_Error( 'ga4_error', $data['error']['message'] );
        return $data;
    }

    public function get_page_summary( $days = 30, $page_url = '' ) {
        $property_id = Seo_Core_Options::get('ga4_property_id', '');
        if ( empty( $property_id ) ) return null;
        $token = $this->get_access_token(); if ( is_wp_error( $token ) ) return null;
        $metrics = array( 'sessions', 'screenPageViews', 'engagementRate', 'bounceRate', 'userEngagementDuration' );
        $data = $this->run_report( $token, $property_id, $metrics, array(), $days, $page_url );
        if ( is_wp_error( $data ) || empty( $data['rows'] ) ) return null;
        $vals = $data['rows'][0]['metricValues']; $sess = (int) $vals[0]['value'];
        return array(
            'sessions'    => $sess,
            'views'       => (int) $vals[1]['value'],
            'eng_rate'    => round($vals[2]['value'] * 100, 1),
            'bounce_rate' => round($vals[3]['value'] * 100, 1),
            'avg_time'    => ($sess > 0) ? round($vals[4]['value'] / $sess) : 0
        );
    }

    public function get_summary( $days = 30 ) {
        $property_id = Seo_Core_Options::get('ga4_property_id', '');
        if ( empty( $property_id ) ) return null;
        $token = $this->get_access_token(); if ( is_wp_error( $token ) ) return null;
        $data = $this->run_report( $token, $property_id, array( 'sessions', 'activeUsers' ), array(), $days );
        if ( is_wp_error( $data ) || empty( $data['rows'] ) ) return null;
        return array(
            'sessions' => (int) $data['rows'][0]['metricValues'][0]['value'],
            'users'    => (int) $data['rows'][0]['metricValues'][1]['value']
        );
    }

    public function get_chart_data( $days = 30, $page_url = '' ) {
        $property_id = Seo_Core_Options::get('ga4_property_id', '');
        if ( empty( $property_id ) ) return array();
        $token = $this->get_access_token(); if ( is_wp_error( $token ) ) return array();
        $data = $this->run_report( $token, $property_id, array( 'sessions' ), array( 'date' ), $days, $page_url );
        if ( is_wp_error( $data ) || empty( $data['rows'] ) ) return array();
        $result = array();
        foreach ( $data['rows'] as $row ) {
            $date = $row['dimensionValues'][0]['value'];
            $result[] = array( 'date' => substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2), 'sessions' => (int) $row['metricValues'][0]['value'] );
        }
        usort($result, fn($a, $b) => strcmp($a['date'], $b['date']));
        return $result;
    }

    /**
     * Массовая выгрузка посещаемости всех страниц за N дней из GA4
     *
     * @param int $days
     * @param int $limit
     * @return array|WP_Error Ассоциативный массив [ normalized_path => ['views' => int, 'users' => int] ]
     */
    public function get_all_pages_views( $days = 30, $limit = 10000 ) {
        $property_id = Seo_Core_Options::get( 'ga4_property_id', '' );
        if ( empty( $property_id ) ) {
            return new WP_Error( 'no_property', 'GA4 Property ID не задан в настройках Аналитики.' );
        }

        $token = $this->get_access_token();
        if ( is_wp_error( $token ) ) {
            return $token;
        }

        $data = $this->run_report(
            $token,
            $property_id,
            array( 'screenPageViews', 'activeUsers' ),
            array( 'pagePath' ),
            $days,
            '',
            $limit
        );

        if ( is_wp_error( $data ) ) {
            return $data;
        }

        $pages = array();
        if ( ! empty( $data['rows'] ) && is_array( $data['rows'] ) ) {
            foreach ( $data['rows'] as $row ) {
                $raw_path = isset( $row['dimensionValues'][0]['value'] ) ? (string) $row['dimensionValues'][0]['value'] : '';
                if ( '' === $raw_path ) {
                    continue;
                }
                $clean_path = parse_url( $raw_path, PHP_URL_PATH );
                $norm_path  = '/' . ltrim( trim( (string) $clean_path ), '/' );
                if ( '/' !== $norm_path ) {
                    $norm_path = trailingslashit( $norm_path );
                }

                $views = isset( $row['metricValues'][0]['value'] ) ? (int) $row['metricValues'][0]['value'] : 0;
                $users = isset( $row['metricValues'][1]['value'] ) ? (int) $row['metricValues'][1]['value'] : 0;

                if ( ! isset( $pages[ $norm_path ] ) ) {
                    $pages[ $norm_path ] = array( 'views' => 0, 'users' => 0 );
                }
                $pages[ $norm_path ]['views'] += $views;
                $pages[ $norm_path ]['users'] += $users;
            }
        }

        return $pages;
    }
}
