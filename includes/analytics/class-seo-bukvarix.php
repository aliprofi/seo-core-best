<?php
/**
 * Букварикс API
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Seo_Core_Bukvarix {

    public function ajax_test() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_admin_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }
        $key = sanitize_text_field( $_POST['key'] ?? '' );
        if ( empty( $key ) ) {
            wp_send_json_error( 'Ключ не введён. Для бесплатного режима введите "free"' );
        }
        
        $url = add_query_arg( array( 'q' => 'тест', 'api_key' => $key, 'format' => 'json', 'num' => 1 ), 'https://api.bukvarix.com/v1/keywords/' );
        $response = wp_remote_get( $url, array( 'timeout' => 10 ) );
        if ( is_wp_error( $response ) ) {
            wp_send_json_error( $response->get_error_message() );
        }
        $code = wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $code === 200 && (isset( $data['data'] ) || isset($data['search_info'])) ) {
            $count = isset($data['data']) ? count($data['data']) : 0;
            wp_send_json_success( 'Связь с Буквариксом установлена. Режим: ' . ($key === 'free' ? 'Free' : 'Pro') );
        } elseif ( isset( $data['error'] ) ) {
            wp_send_json_error( $data['error'] );
        } else {
            wp_send_json_error( 'HTTP ' . $code );
        }
    }

    public function get_keywords( $query, $limit = 30 ) {
        $api_key = Seo_Core_Options::get('bukvarix_api_key', '');
        if ( empty( $api_key ) ) {
            return new WP_Error( 'no_key', 'API ключ Букварикса не настроен. Используйте "free" для бесплатного режима.' );
        }
        $url = add_query_arg( array( 'q' => $query, 'api_key' => $api_key, 'format' => 'json', 'num' => $limit ), 'https://api.bukvarix.com/v1/keywords/' );
        $response = wp_remote_get( $url, array( 'timeout' => 15 ) );
        if ( is_wp_error( $response ) ) return $response;
        $code = wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $code !== 200 ) return new WP_Error( 'bukvarix_error', 'HTTP ' . $code );
        if ( isset( $data['error'] ) ) return new WP_Error( 'bukvarix_error', $data['error'] );
        if ( empty( $data['data'] ) ) return new WP_Error( 'bukvarix_empty', 'Нет данных' );
        return $data['data'];
    }
}
