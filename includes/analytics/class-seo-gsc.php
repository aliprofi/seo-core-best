<?php
/**
 * Google Search Console API
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Seo_Core_GSC {

    // -------------------------------------------------------------------------
    // AJAX
    // -------------------------------------------------------------------------

    public function ajax_test() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_admin_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }
        $json_path = Seo_Core_Options::get('gsc_json_path', '');
        if ( empty( $json_path ) ) {
            wp_send_json_error( 'JSON файл не загружен.' );
        }
        $token = $this->get_access_token( $json_path );
        if ( is_wp_error( $token ) ) {
            wp_send_json_error( $token->get_error_message() );
        }
        $site_url = $this->resolve_site_url( $token );
        wp_send_json_success( 'GSC подключён. Сайт: ' . $site_url );
    }

    public function ajax_get_sites() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_admin_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }
        $json_path = Seo_Core_Options::get('gsc_json_path', '');
        if ( empty( $json_path ) ) {
            wp_send_json_error( 'JSON файл не загружен.' );
        }
        $token = $this->get_access_token( $json_path );
        if ( is_wp_error( $token ) ) {
            wp_send_json_error( $token->get_error_message() );
        }
        
        $sites = $this->get_sites( $token );
        if ( is_wp_error( $sites ) ) {
            wp_send_json_error( $sites->get_error_message() );
        }
        
        wp_send_json_success( $sites );
    }

    public function get_sites( $access_token ) {
        $response = wp_remote_get( 'https://www.googleapis.com/webmasters/v3/sites', array(
            'timeout' => 15,
            'headers' => array( 'Authorization' => 'Bearer ' . $access_token ),
        ) );
        
        if ( is_wp_error( $response ) ) return $response;
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        
        if ( isset( $data['error'] ) ) {
            return new WP_Error( 'gsc_api_error', $data['error']['message'] );
        }
        
        return $data['siteEntry'] ?? array();
    }

    public function ajax_upload_json() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_admin_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }
        if ( empty( $_FILES['gsc_json'] ) || $_FILES['gsc_json']['error'] !== UPLOAD_ERR_OK ) {
            wp_send_json_error( 'Ошибка загрузки файла.' );
        }
        $result = $this->save_json_file( $_FILES['gsc_json'], 'gsc_json_path' );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }
        wp_send_json_success( $result );
    }

    public function ajax_bulk_check() {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'ali_seo_bar', 'nonce', false ) ) {
            wp_send_json_error( 'Нет доступа.' );
        }
        
        $urls = isset( $_POST['urls'] ) ? (array) $_POST['urls'] : array();
        if ( empty( $urls ) ) {
            // Если URL не переданы, возвращаем весь список для инициализации
            $all_urls = $this->get_site_urls();
            wp_send_json_success( array( 'total' => count( $all_urls ), 'urls' => $all_urls ) );
        }

        $results = array();
        foreach ( $urls as $url ) {
            $url = esc_url_raw( $url );
            $res = $this->inspect_url( $url );
            $results[$url] = $res ?: array( 'verdict' => 'ERROR', 'is_indexed' => false, 'coverage_state' => 'Ошибка API' );
            
            // Сохраняем результат в мету поста, если это возможно
            $post_id = url_to_postid( $url );
            if ( $post_id && $res ) {
                update_post_meta( $post_id, '_ali_seo_gsc_status', $res['verdict'] );
                update_post_meta( $post_id, '_ali_seo_gsc_state', $res['coverage_state'] );
                update_post_meta( $post_id, '_ali_seo_gsc_check_date', current_time( 'mysql' ) );
            }
        }

        wp_send_json_success( $results );
    }

    public function get_site_urls() {
        $included_types = Seo_Core_Options::get( 'sitemap_post_types', array( 'post', 'page' ) );
        $included_taxs  = Seo_Core_Options::get( 'sitemap_taxonomies', array( 'category' ) );
        
        $urls = array();

        // 1. Сбор постов/страниц
        $args = array(
            'post_type'      => $included_types,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => array(
                'relation' => 'OR',
                array( 'key' => '_ali_seo_ignored', 'compare' => 'NOT EXISTS' ),
                array( 'key' => '_ali_seo_ignored', 'value' => 'yes', 'compare' => '!=' ),
            ),
        );
        $query = new WP_Query( $args );
        foreach ( $query->posts as $post_id ) {
            $urls[] = get_permalink( $post_id );
        }

        // 2. Сбор термов (рубрики, метки, страны)
        if ( ! empty( $included_taxs ) ) {
            $terms = get_terms( array(
                'taxonomy'   => $included_taxs,
                'hide_empty' => false,
                'fields'     => 'ids'
            ) );
            
            if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
                foreach ( $terms as $term_id ) {
                    // Проверка игнорирования для термов (хранится в term_meta)
                    $is_ignored = get_term_meta( $term_id, '_ali_seo_ignored', true );
                    if ( $is_ignored === 'yes' ) continue;

                    $link = get_term_link( (int) $term_id );
                    if ( ! is_wp_error( $link ) ) {
                        $urls[] = $link;
                    }
                }
            }
        }

        return array_unique( $urls );
    }

    // -------------------------------------------------------------------------
    // Сохранение JSON файла
    // -------------------------------------------------------------------------

    public function save_json_file( $file, $option_key ) {
        $ext = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
        if ( $ext !== 'json' ) {
            return new WP_Error( 'bad_ext', 'Разрешены только .json файлы' );
        }
        $content = file_get_contents( $file['tmp_name'] );
        $sa      = json_decode( $content, true );
        if ( json_last_error() !== JSON_ERROR_NONE ) {
            return new WP_Error( 'bad_json', 'Файл не является валидным JSON' );
        }
        if ( empty( $sa['type'] ) || $sa['type'] !== 'service_account' ) {
            return new WP_Error( 'bad_type', 'Это не Service Account JSON (type != service_account)' );
        }
        if ( empty( $sa['private_key'] ) || empty( $sa['client_email'] ) ) {
            return new WP_Error( 'bad_fields', 'В файле нет private_key или client_email' );
        }

        $upload_dir = WP_CONTENT_DIR . '/ali-seo-keys';
        if ( ! is_dir( $upload_dir ) ) {
            wp_mkdir_p( $upload_dir );
        }
        $htaccess = $upload_dir . '/.htaccess';
        if ( ! file_exists( $htaccess ) ) {
            file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n" );
        }
        $index = $upload_dir . '/index.php';
        if ( ! file_exists( $index ) ) {
            file_put_contents( $index, '<?php // silence' );
        }

        $prefix = ( $option_key === 'ga4_json_path' ) ? 'ga4' : 'gsc';
        $dest   = $upload_dir . '/' . $prefix . '-service-account.json';

        if ( ! move_uploaded_file( $file['tmp_name'], $dest ) ) {
            return new WP_Error( 'move_fail', 'Не удалось сохранить файл. Проверь права на папку wp-content.' );
        }
        Seo_Core_Options::update_all( array( $option_key => $dest ) );

        return array(
            'filename'     => $prefix . '-service-account.json',
            'client_email' => $sa['client_email'],
        );
    }

    // -------------------------------------------------------------------------
    // Токен
    // -------------------------------------------------------------------------

    public function get_access_token( $json_path, $scope = 'https://www.googleapis.com/auth/webmasters.readonly' ) {
        if ( ! file_exists( $json_path ) ) {
            return new WP_Error( 'no_file', 'Файл не найден: ' . $json_path );
        }
        $sa = json_decode( file_get_contents( $json_path ), true );
        if ( empty( $sa['private_key'] ) || empty( $sa['client_email'] ) ) {
            return new WP_Error( 'bad_json', 'Неверный формат JSON — нет private_key или client_email' );
        }

        $now    = time();
        $header  = $this->jwt_base64( json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
        $payload = $this->jwt_base64( json_encode( array(
            'iss'   => $sa['client_email'],
            'scope' => $scope,
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $now,
            'exp'   => $now + 3600,
        ) ) );

        $signing_input = $header . '.' . $payload;
        $key = openssl_pkey_get_private( $sa['private_key'] );
        if ( ! $key ) {
            return new WP_Error( 'bad_key', 'Не удалось прочитать private_key из JSON' );
        }
        $signature = '';
        if ( ! openssl_sign( $signing_input, $signature, $key, 'SHA256' ) ) {
            return new WP_Error( 'sign_fail', 'Ошибка подписи JWT' );
        }
        $jwt = $signing_input . '.' . $this->jwt_base64( $signature );

        $response = wp_remote_post( 'https://oauth2.googleapis.com/token', array(
            'timeout' => 15,
            'body'    => array(
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt,
            ),
        ) );
        if ( is_wp_error( $response ) ) return $response;

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $data['access_token'] ) ) {
            $msg = $data['error_description'] ?? $data['error'] ?? 'Не удалось получить access_token';
            return new WP_Error( 'token_fail', $msg );
        }
        return $data['access_token'];
    }

    /**
     * Поиск страниц с высоким потенциалом (много показов, но низкий CTR)
     */
    public function get_low_ctr_pages( $limit = 5 ) {
        $json_path = Seo_Core_Options::get('gsc_json_path', '');
        if ( ! $json_path ) return array();
        
        $token = $this->get_access_token( $json_path );
        if ( is_wp_error( $token ) ) return array();

        $site_url = $this->resolve_site_url( $token );
        $api_url  = 'https://www.googleapis.com/webmasters/v3/sites/' . urlencode( $site_url ) . '/searchAnalytics/query';

        $response = wp_remote_post( $api_url, [
            'timeout' => 30,
            'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ],
            'body' => json_encode( [
                'startDate'  => date( 'Y-m-d', strtotime( '-30 days' ) ),
                'endDate'    => date( 'Y-m-d', strtotime( '-1 day' ) ),
                'dimensions' => [ 'page' ],
                'rowLimit'   => 100, // Анализируем ТОП-100 страниц
            ] ),
        ] );

        if ( is_wp_error( $response ) ) return array();
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $data['rows'] ) ) return array();

        $low_ctr = array();
        foreach ( $data['rows'] as $row ) {
            $ctr = $row['ctr'] * 100;
            // Критерий: Более 1000 показов и CTR меньше 2%
            if ( $row['impressions'] > 500 && $ctr < 2.5 ) {
                $low_ctr[] = array(
                    'url'   => $row['keys'][0],
                    'impr'  => $row['impressions'],
                    'ctr'   => round($ctr, 2),
                    'pos'   => round($row['position'], 1)
                );
            }
        }

        // Сортируем по показам (самые охватные в начале)
        usort($low_ctr, fn($a, $b) => $b['impr'] <=> $a['impr']);

        return array_slice($low_ctr, 0, $limit);
    }

    private function jwt_base64( $data ) {
        return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
    }

    // -------------------------------------------------------------------------
    // API методы
    // -------------------------------------------------------------------------

    public function resolve_site_url( $access_token, $force_discover = false ) {
        $stored_site = trim( (string) Seo_Core_Options::get( 'gsc_site_url', '' ) );
        // Fix accidental esc_url_raw prefix on sc-domain:
        $stored_site = preg_replace( '#^https?://(sc-domain:)#i', '$1', $stored_site );
        if ( ! $force_discover && ! empty( $stored_site ) ) {
            // URL-prefix properties in GSC always end with /
            if ( 0 !== strpos( $stored_site, 'sc-domain:' ) && '/' !== substr( $stored_site, -1 ) ) {
                $stored_site .= '/';
            }
            return $stored_site;
        }

        $configured_host = home_url();

        $response = wp_remote_get( 'https://www.googleapis.com/webmasters/v3/sites', array(
            'timeout' => 15,
            'headers' => array( 'Authorization' => 'Bearer ' . $access_token ),
        ) );

        if ( is_wp_error( $response ) ) return trailingslashit( $configured_host );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $data['siteEntry'] ) ) return trailingslashit( $configured_host );

        $clean_host = preg_replace( '/^www\./', '', str_replace( array( 'https://', 'http://', '/' ), '', strtolower( parse_url( $configured_host, PHP_URL_HOST ) ?: $configured_host ) ) );

        $best_site = '';
        foreach ( $data['siteEntry'] as $site ) {
            $perm = $site['permissionLevel'] ?? '';
            if ( 'siteUnverifiedUser' === $perm ) {
                continue;
            }
            $current_site  = $site['siteUrl'];
            $clean_current = preg_replace( '/^www\./', '', str_replace( array( 'https://', 'http://', '/', 'sc-domain:' ), '', strtolower( $current_site ) ) );

            if ( $clean_current === $clean_host ) {
                // Prefer sc-domain: if available, otherwise URL-prefix
                if ( 0 === strpos( $current_site, 'sc-domain:' ) ) {
                    $best_site = $current_site;
                    break;
                }
                if ( empty( $best_site ) ) {
                    $best_site = $current_site;
                }
            }
        }

        if ( ! empty( $best_site ) ) {
            Seo_Core_Options::update_all( array( 'gsc_site_url' => $best_site ) );
            return $best_site;
        }

        return ! empty( $stored_site ) ? $stored_site : trailingslashit( $configured_host );
    }

    public function query( $dimension, $limit = 20, $extra_filter = array(), $days = 30 ) {
        $json_path = Seo_Core_Options::get('gsc_json_path', '');
        if ( empty( $json_path ) ) return new WP_Error( 'no_gsc', 'GSC JSON не загружен.' );
        $token = $this->get_access_token( $json_path );
        if ( is_wp_error( $token ) ) return $token;
        $site_url = $this->resolve_site_url( $token );
        return $this->query_with_token( $token, $site_url, $dimension, $limit, $extra_filter, $days );
    }

    public function query_with_token( $token, $site_url, $dimension, $limit = 20, $extra_filter = array(), $days = 30 ) {
        $api_url = 'https://www.googleapis.com/webmasters/v3/sites/' . urlencode( $site_url ) . '/searchAnalytics/query';
        $body = array(
            'startDate'  => date( 'Y-m-d', strtotime( "-{$days} days" ) ),
            'endDate'    => date( 'Y-m-d', strtotime( '-1 day' ) ),
            'dimensions' => array( $dimension ),
            'rowLimit'   => $limit,
        );
        if ( ! empty( $extra_filter ) ) {
            $body['dimensionFilterGroups'] = array( array( 'filters' => array( $extra_filter ) ) );
        }
        $response = wp_remote_post( $api_url, array(
            'timeout' => 30,
            'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
            'body'    => json_encode( $body ),
        ) );
        if ( is_wp_error( $response ) ) return $response;
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( isset( $data['error'] ) ) return new WP_Error( 'gsc_error', $data['error']['message'] );
        return $data['rows'] ?? array();
    }

    public function get_top_pages( $token, $site_url, $limit = 20, $days = 30 ) {
        $api_url = 'https://www.googleapis.com/webmasters/v3/sites/' . urlencode( $site_url ) . '/searchAnalytics/query';
        $response = wp_remote_post( $api_url, array(
            'timeout' => 30,
            'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
            'body'    => json_encode( array(
                'startDate'  => date( 'Y-m-d', strtotime( "-{$days} days" ) ),
                'endDate'    => date( 'Y-m-d', strtotime( '-1 day' ) ),
                'dimensions' => array( 'page' ),
                'rowLimit'   => $limit,
                'orderBy'    => array( array( 'fieldName' => 'clicks', 'sortOrder' => 'DESCENDING' ) ),
            ) ),
        ) );
        if ( is_wp_error( $response ) ) return $response;
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( isset( $data['error'] ) ) return new WP_Error( 'gsc_api_error', $data['error']['message'] );
        return $data['rows'] ?? array();
    }

    public function get_search_analytics( $token, $site_url, $post_id = 0, $page_url_override = '', $days = 30 ) {
        $api_url = 'https://www.googleapis.com/webmasters/v3/sites/' . urlencode( $site_url ) . '/searchAnalytics/query';
        $body = array(
            'startDate'  => date( 'Y-m-d', strtotime( "-{$days} days" ) ),
            'endDate'    => date( 'Y-m-d', strtotime( '-1 day' ) ),
            'dimensions' => array( 'query' ),
            'rowLimit'   => 500,
        );
        $page_url = ! empty( $page_url_override ) ? $page_url_override : ( $post_id > 0 ? get_permalink( $post_id ) : '' );
        if ( ! empty( $page_url ) ) {
            $body['dimensionFilterGroups'] = array( array( 'filters' => array( array(
                'dimension'  => 'page',
                'expression' => $page_url,
            ) ) ) );
        }
        $response = wp_remote_post( $api_url, array(
            'timeout' => 30,
            'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
            'body'    => json_encode( $body ),
        ) );
        if ( is_wp_error( $response ) ) return $response;
        $status   = wp_remote_retrieve_response_code( $response );
        $raw_body = wp_remote_retrieve_body( $response );
        $data     = json_decode( $raw_body, true );
        if ( is_null( $data ) && ! empty( $raw_body ) ) {
            return new WP_Error( 'gsc_api_invalid_json', 'Status: ' . $status . ' Body: ' . substr( $raw_body, 0, 500 ) );
        }
        if ( isset( $data['error'] ) ) {
            return new WP_Error( 'gsc_api_error', $data['error']['message'] );
        }
        return $data;
    }

    /**
     * Получить сводные данные сайта за N дней (для Analytics Bar)
     * Возвращает: clicks, impressions, ctr, position
     */
    public function get_site_summary( $days = 7, $page_url = '', $force_refresh = false ) {
        $cache_key = 'ali_seo_gsc_summary_v3_' . $days . '_' . md5( $page_url );
        if ( ! $force_refresh ) {
            $cached = get_transient( $cache_key );
            if ( $cached !== false ) return $cached;
        }

        $json_path = Seo_Core_Options::get('gsc_json_path', '');
        if ( empty( $json_path ) ) {
            return array( 'error' => 'GSC JSON ключ не загружен' );
        }

        $token = $this->get_access_token( $json_path );
        if ( is_wp_error( $token ) ) {
            return array( 'error' => $token->get_error_message() );
        }

        $site_url = $this->resolve_site_url( $token );
        $api_url  = 'https://www.googleapis.com/webmasters/v3/sites/' . urlencode( $site_url ) . '/searchAnalytics/query';

        // Если URL не передан — общая сводка по всему сайту
        if ( empty( $page_url ) ) {
            $body = array(
                'startDate' => date( 'Y-m-d', strtotime( "-{$days} days" ) ),
                'endDate'   => date( 'Y-m-d', strtotime( '-1 day' ) ),
                'rowLimit'  => 1,
            );
            $response = wp_remote_post( $api_url, array(
                'timeout' => 20,
                'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
                'body'    => json_encode( $body ),
            ) );
            if ( ! is_wp_error( $response ) ) {
                $data = json_decode( wp_remote_retrieve_body( $response ), true );
                if ( ! empty( $data['rows'] ) ) {
                    $row = $data['rows'][0];
                    $result = array(
                        'clicks'      => (int) $row['clicks'],
                        'impressions' => (int) $row['impressions'],
                        'ctr'         => round( $row['ctr'] * 100, 2 ),
                        'position'    => round( $row['position'], 1 ),
                    );
                    set_transient( $cache_key, $result, HOUR_IN_SECONDS );
                    return $result;
                }
            }
            return null;
        }

        // Пробуем варианты URL: как есть, со слешем, без слеша и urldecode
        $decoded = urldecode( $page_url );
        $urls_to_try = array_unique( array_filter( array(
            $page_url,
            trailingslashit( $page_url ),
            untrailingslashit( $page_url ),
            $decoded,
            trailingslashit( $decoded ),
            untrailingslashit( $decoded ),
        ) ) );

        foreach ( $urls_to_try as $url ) {
            $body = array(
                'startDate' => date( 'Y-m-d', strtotime( "-{$days} days" ) ),
                'endDate'   => date( 'Y-m-d', strtotime( '-1 day' ) ),
                'rowLimit'  => 1,
                'dimensionFilterGroups' => array( array( 'filters' => array( array(
                    'dimension'  => 'page',
                    'operator'   => 'equals',
                    'expression' => $url,
                ) ) ) ),
            );

            $response = wp_remote_post( $api_url, array(
                'timeout' => 20,
                'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
                'body'    => json_encode( $body ),
            ) );

            if ( is_wp_error( $response ) ) continue;
            $data = json_decode( wp_remote_retrieve_body( $response ), true );

            if ( isset( $data['error'] ) ) {
                $err_msg = $data['error']['message'] ?? 'GSC API Error';
                // If permission error on stored site_url, auto-discover the valid site_url once and retry
                if ( false !== stripos( $err_msg, 'sufficient permission' ) ) {
                    $discovered = $this->resolve_site_url( $token, true );
                    if ( $discovered && $discovered !== $site_url ) {
                        $site_url = $discovered;
                        $api_url  = 'https://www.googleapis.com/webmasters/v3/sites/' . urlencode( $site_url ) . '/searchAnalytics/query';
                        $retry    = wp_remote_post( $api_url, array(
                            'timeout' => 20,
                            'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
                            'body'    => json_encode( $body ),
                        ) );
                        if ( ! is_wp_error( $retry ) ) {
                            $data = json_decode( wp_remote_retrieve_body( $retry ), true );
                        }
                    }
                }
                if ( isset( $data['error'] ) ) {
                    return array( 'error' => $data['error']['message'] ?? $err_msg );
                }
            }

            if ( ! empty( $data['rows'] ) ) {
                $row = $data['rows'][0];
                $result = array(
                    'clicks'       => (int) $row['clicks'],
                    'impressions'  => (int) $row['impressions'],
                    'ctr'          => round( $row['ctr'] * 100, 2 ),
                    'position'     => round( $row['position'], 1 ),
                    'resolved_url' => $url,
                );
                set_transient( $cache_key, $result, HOUR_IN_SECONDS );
                return $result;
            }
        }

        // Fallback: поиск по пути (contains) на случай http/https, www или разного регистра %D0
        $path = trim( (string) parse_url( $page_url, PHP_URL_PATH ), '/' );
        if ( ! empty( $path ) ) {
            $body = array(
                'startDate' => date( 'Y-m-d', strtotime( "-{$days} days" ) ),
                'endDate'   => date( 'Y-m-d', strtotime( '-1 day' ) ),
                'rowLimit'  => 1,
                'dimensionFilterGroups' => array( array( 'filters' => array( array(
                    'dimension'  => 'page',
                    'operator'   => 'contains',
                    'expression' => '/' . $path,
                ) ) ) ),
            );
            $response = wp_remote_post( $api_url, array(
                'timeout' => 20,
                'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
                'body'    => json_encode( $body ),
            ) );
            if ( ! is_wp_error( $response ) ) {
                $data = json_decode( wp_remote_retrieve_body( $response ), true );
                if ( ! empty( $data['rows'] ) ) {
                    $row = $data['rows'][0];
                    $result = array(
                        'clicks'       => (int) $row['clicks'],
                        'impressions'  => (int) $row['impressions'],
                        'ctr'          => round( $row['ctr'] * 100, 2 ),
                        'position'     => round( $row['position'], 1 ),
                        'resolved_url' => $page_url,
                    );
                    set_transient( $cache_key, $result, HOUR_IN_SECONDS );
                    return $result;
                }
            }
        }

        return null;
    }

    public function get_top_queries( $limit = 10, $days = 30 ) {
        $json_path = Seo_Core_Options::get('gsc_json_path', '');
        if ( ! $json_path ) return array();
        $token = $this->get_access_token( $json_path );
        if ( is_wp_error( $token ) ) return array();
        $site_url = $this->resolve_site_url( $token );

        $rows = $this->query_with_token( $token, $site_url, 'query', $limit, array(), $days );
        if ( is_wp_error( $rows ) || empty( $rows ) ) return array();

        $res = [];
        foreach ($rows as $row) {
            $res[] = [
                'query' => $row['keys'][0],
                'clicks' => (int)$row['clicks'],
                'impr' => (int)$row['impressions'],
                'ctr' => round($row['ctr'] * 100, 1),
                'pos' => round($row['position'], 1)
            ];
        }
        return $res;
    }

    /**
     * Данные по дням для sparkline графика
     */
    public function get_chart_data( $days = 30, $page_url = '' ) {
        $cache_key = 'ali_seo_gsc_chart_v2_' . $days . '_' . md5( $page_url );
        $cached    = get_transient( $cache_key );
        if ( $cached !== false ) return $cached;

        $json_path = Seo_Core_Options::get('gsc_json_path', '');
        if ( empty( $json_path ) ) return array();

        $token = $this->get_access_token( $json_path );
        if ( is_wp_error( $token ) ) return array();

        $site_url = $this->resolve_site_url( $token );
        
        $extra_filter = array();
        if ( ! empty( $page_url ) ) {
            $extra_filter = array(
                'dimension'  => 'page',
                'operator'   => 'equals',
                'expression' => $page_url,
            );
        }

        $rows = $this->query_with_token( $token, $site_url, 'date', $days, $extra_filter, $days );

        if ( is_wp_error( $rows ) || empty( $rows ) ) return array();

        $result = array();
        foreach ( $rows as $row ) {
            $result[] = array(
                'date'        => $row['keys'][0] ?? '',
                'clicks'      => (int) ( $row['clicks'] ?? 0 ),
                'impressions' => (int) ( $row['impressions'] ?? 0 ),
                'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
            );
        }

        set_transient( $cache_key, $result, HOUR_IN_SECONDS );
        return $result;
    }

    /**
     * Проверка индексации страницы в Google через URL Inspection API
     * Возвращает: array | null
     */
    public function inspect_url( $page_url ) {
        if ( empty( $page_url ) ) return null;

        $json_path = Seo_Core_Options::get('gsc_json_path', '');
        if ( empty( $json_path ) ) return null;

        $token = $this->get_access_token( $json_path );
        if ( is_wp_error( $token ) ) {
            error_log("GSC inspect token error: " . $token->get_error_message());
            return null;
        }

        $site_url = $this->resolve_site_url( $token );
        
        $api_url = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

        $body = array(
            'inspectionUrl' => $page_url,
            'siteUrl'       => $site_url,
            'languageCode'  => 'ru-RU',
        );

        $response = wp_remote_post( $api_url, array(
            'timeout' => 15,
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
            ),
            'body'    => json_encode( $body ),
        ) );

        if ( is_wp_error( $response ) ) {
            error_log("GSC inspect network error: " . $response->get_error_message());
            return null;
        }

        $status = wp_remote_retrieve_response_code( $response );
        $raw_body = wp_remote_retrieve_body( $response );
        $data = json_decode( $raw_body, true );

        if ( $status !== 200 || isset( $data['error'] ) ) {
            $msg = $data['error']['message'] ?? 'Unknown API error';
            error_log("GSC inspect failed (HTTP $status): " . $msg);
            return null;
        }

        if ( isset( $data['inspectionResult']['indexStatusResult'] ) ) {
            $res = $data['inspectionResult']['indexStatusResult'];
            return array(
                'verdict'        => $res['verdict'] ?? 'VERDICT_UNSPECIFIED',
                'coverage_state' => $res['coverageState'] ?? '—',
                'indexing_state' => $res['indexingState'] ?? '—',
                'is_indexed'     => isset( $res['verdict'] ) && $res['verdict'] === 'PASS',
            );
        }

        return null;
    }

    /**
     * Fetch (query, page) pairs from GSC Search Analytics for cannibalization analysis.
     *
     * @param int  $days          Lookback period in days (default 30).
     * @param int  $row_limit     Max rows to fetch (up to 25000).
     * @param bool $force_refresh Bypass transient cache.
     * @return array|WP_Error
     */
    public function get_query_page_pairs( $days = 30, $row_limit = 10000, $force_refresh = false ) {
        $days      = max( 7, min( 180, intval( $days ) ) );
        $row_limit = max( 500, min( 25000, intval( $row_limit ) ) );
        $cache_key = 'seo_core_gsc_qp_v1_' . $days . '_' . $row_limit;

        if ( ! $force_refresh ) {
            $cached = get_transient( $cache_key );
            if ( false !== $cached && is_array( $cached ) ) {
                return $cached;
            }
        }

        $json_path = Seo_Core_Options::get( 'gsc_json_path', '' );
        if ( empty( $json_path ) ) {
            return new WP_Error( 'no_gsc', 'GSC JSON не загружен. Настройте подключение во вкладке «Счётчики и Аналитика → Подключение API».' );
        }

        $token = $this->get_access_token( $json_path );
        if ( is_wp_error( $token ) ) {
            return $token;
        }

        $site_url = $this->resolve_site_url( $token );
        $api_url  = 'https://www.googleapis.com/webmasters/v3/sites/' . urlencode( $site_url ) . '/searchAnalytics/query';

        $body = array(
            'startDate'  => date( 'Y-m-d', strtotime( "-{$days} days" ) ),
            'endDate'    => date( 'Y-m-d', strtotime( '-1 day' ) ),
            'dimensions' => array( 'query', 'page' ),
            'rowLimit'   => $row_limit,
        );

        $response = wp_remote_post( $api_url, array(
            'timeout' => 45,
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
            ),
            'body'    => wp_json_encode( $body ),
        ) );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( isset( $data['error'] ) ) {
            return new WP_Error( 'gsc_api_error', $data['error']['message'] ?? 'Ошибка GSC API' );
        }

        $rows = isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : array();
        set_transient( $cache_key, $rows, 6 * HOUR_IN_SECONDS );

        return $rows;
    }

    /**
     * Fetch summary metrics (clicks, impressions, ctr) exclusively from Google Generative AI features
     * (AI Overviews, AI Mode) via Search Analytics API `scope: generativeAi`.
     *
     * @param int  $days
     * @param bool $force_refresh
     * @return array
     */
    public function get_generative_ai_summary( $days = 30, $force_refresh = false ) {
        $days      = max( 7, min( 180, intval( $days ) ) );
        $cache_key = 'seo_core_gsc_genai_sum_v1_' . $days;

        if ( ! $force_refresh ) {
            $cached = get_transient( $cache_key );
            if ( false !== $cached && is_array( $cached ) ) {
                return $cached;
            }
        }

        $empty = array( 'clicks' => 0, 'impressions' => 0, 'ctr' => 0 );

        $json_path = Seo_Core_Options::get( 'gsc_json_path', '' );
        if ( empty( $json_path ) ) {
            return $empty;
        }
        $token = $this->get_access_token( $json_path );
        if ( is_wp_error( $token ) ) {
            return $empty;
        }

        $site_url = $this->resolve_site_url( $token );
        $api_url  = 'https://www.googleapis.com/webmasters/v3/sites/' . urlencode( $site_url ) . '/searchAnalytics/query';

        $response = wp_remote_post( $api_url, array(
            'timeout' => 25,
            'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
            'body'    => wp_json_encode( array(
                'startDate'  => date( 'Y-m-d', strtotime( "-{$days} days" ) ),
                'endDate'    => date( 'Y-m-d', strtotime( '-1 day' ) ),
                'type'       => 'web',
                'scope'      => 'generativeAi',
                'dimensions' => array( 'date' ),
                'rowLimit'   => $days + 5,
            ) ),
        ) );

        if ( is_wp_error( $response ) ) {
            return $empty;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $data['rows'] ) || ! is_array( $data['rows'] ) ) {
            set_transient( $cache_key, $empty, 6 * HOUR_IN_SECONDS );
            return $empty;
        }

        $clicks = 0;
        $impr   = 0;
        foreach ( $data['rows'] as $row ) {
            $clicks += intval( $row['clicks'] ?? 0 );
            $impr   += intval( $row['impressions'] ?? 0 );
        }
        $ctr = $impr > 0 ? round( ( $clicks / $impr ) * 100, 2 ) : 0;

        $summary = array(
            'clicks'      => $clicks,
            'impressions' => $impr,
            'ctr'         => $ctr,
        );
        set_transient( $cache_key, $summary, 6 * HOUR_IN_SECONDS );

        return $summary;
    }

    /**
     * Fetch top pages appearing in Google Generative AI features (AI Overviews / AI Mode).
     *
     * @param int  $limit
     * @param int  $days
     * @param bool $force_refresh
     * @return array
     */
    public function get_generative_ai_pages( $limit = 15, $days = 30, $force_refresh = false ) {
        $limit     = max( 5, min( 500, intval( $limit ) ) );
        $days      = max( 7, min( 180, intval( $days ) ) );
        $cache_key = 'seo_core_gsc_genai_pages_v1_' . $limit . '_' . $days;

        if ( ! $force_refresh ) {
            $cached = get_transient( $cache_key );
            if ( false !== $cached && is_array( $cached ) ) {
                return $cached;
            }
        }

        $json_path = Seo_Core_Options::get( 'gsc_json_path', '' );
        if ( empty( $json_path ) ) {
            return array();
        }
        $token = $this->get_access_token( $json_path );
        if ( is_wp_error( $token ) ) {
            return array();
        }

        $site_url = $this->resolve_site_url( $token );
        $api_url  = 'https://www.googleapis.com/webmasters/v3/sites/' . urlencode( $site_url ) . '/searchAnalytics/query';

        $response = wp_remote_post( $api_url, array(
            'timeout' => 25,
            'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
            'body'    => wp_json_encode( array(
                'startDate'  => date( 'Y-m-d', strtotime( "-{$days} days" ) ),
                'endDate'    => date( 'Y-m-d', strtotime( '-1 day' ) ),
                'type'       => 'web',
                'scope'      => 'generativeAi',
                'dimensions' => array( 'page' ),
                'rowLimit'   => $limit,
                'orderBy'    => array( array( 'fieldName' => 'impressions', 'sortOrder' => 'DESCENDING' ) ),
            ) ),
        ) );

        if ( is_wp_error( $response ) ) {
            return array();
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $data['rows'] ) || ! is_array( $data['rows'] ) ) {
            set_transient( $cache_key, array(), 6 * HOUR_IN_SECONDS );
            return array();
        }

        $pages = array();
        foreach ( $data['rows'] as $row ) {
            $pages[] = array(
                'url'         => $row['keys'][0] ?? '',
                'clicks'      => intval( $row['clicks'] ?? 0 ),
                'impressions' => intval( $row['impressions'] ?? 0 ),
                'ctr'         => round( floatval( $row['ctr'] ?? 0 ) * 100, 2 ),
            );
        }

        set_transient( $cache_key, $pages, 6 * HOUR_IN_SECONDS );
        return $pages;
    }
}
