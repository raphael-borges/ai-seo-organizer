<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_Batch
{
    public static function batch_query($per_page = 1)
    {
        return new WP_Query(array(
            'post_type'      => AI_SEO_Settings::selected_post_types(),
            'post_status'    => 'publish',
            'posts_per_page' => $per_page,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'cache_results'          => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'meta_query' => array(
                'relation' => 'AND',
                array('key' => AI_SEO_Settings::META_DONE, 'compare' => 'NOT EXISTS'),
                array(
                    'relation' => 'OR',
                    array('key' => AI_SEO_Settings::META_RETRY, 'compare' => 'NOT EXISTS'),
                    array('key' => AI_SEO_Settings::META_RETRY, 'value' => AI_SEO_Settings::MAX_RETRY, 'compare' => '<', 'type' => 'NUMERIC'),
                ),
                array(
                    'relation' => 'OR',
                    array('key' => AI_SEO_Settings::META_TRANSIENT, 'compare' => 'NOT EXISTS'),
                    array('key' => AI_SEO_Settings::META_TRANSIENT, 'value' => AI_SEO_Settings::MAX_TRANSIENT_RETRY, 'compare' => '<', 'type' => 'NUMERIC'),
                ),
            ),
        ));
    }

    public static function count_pending()
    {
        global $wpdb;
        $post_types = AI_SEO_Settings::selected_post_types();
        if (empty($post_types)) return 0;

        $ph = implode(',', array_fill(0, count($post_types), '%s'));
        $args = array_merge(
            array(
                AI_SEO_Settings::META_DONE,
                AI_SEO_Settings::META_RETRY,
                AI_SEO_Settings::META_TRANSIENT,
            ),
            $post_types,
            array(
                AI_SEO_Settings::MAX_RETRY,
                AI_SEO_Settings::MAX_TRANSIENT_RETRY,
            )
        );

        $sql = $wpdb->prepare(
            "SELECT COUNT(DISTINCT p.ID)
             FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} pd ON (pd.post_id = p.ID AND pd.meta_key = %s)
             LEFT JOIN {$wpdb->postmeta} pr ON (pr.post_id = p.ID AND pr.meta_key = %s)
             LEFT JOIN {$wpdb->postmeta} pt ON (pt.post_id = p.ID AND pt.meta_key = %s)
             WHERE p.post_type IN ($ph)
               AND p.post_status = 'publish'
               AND pd.meta_id IS NULL
               AND (pr.meta_id IS NULL OR CAST(pr.meta_value AS UNSIGNED) < %d)
               AND (pt.meta_id IS NULL OR CAST(pt.meta_value AS UNSIGNED) < %d)",
            $args
        );
        return (int) $wpdb->get_var($sql);
    }

    public static function reset_progress()
    {
        global $wpdb;
        $wpdb->delete($wpdb->postmeta, array('meta_key' => AI_SEO_Settings::META_DONE));
        $wpdb->delete($wpdb->postmeta, array('meta_key' => AI_SEO_Settings::META_RETRY));
        $wpdb->delete($wpdb->postmeta, array('meta_key' => AI_SEO_Settings::META_TRANSIENT));
        $wpdb->delete($wpdb->postmeta, array('meta_key' => AI_SEO_Settings::META_ERR));
    }

    public static function ajax_batch()
    {
        check_ajax_referer('ai_seo_batch', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Sem permissão.');
        if (empty(AI_SEO_Providers::get_ordered_providers())) wp_send_json_error('Nenhum provedor ativo.');

        @set_time_limit(180);
        @ini_set('memory_limit', '512M');
        @ignore_user_abort(true);

        $last_log_id       = (int) ($_POST['last_log_id'] ?? 0);
        $last_processed_id = (int) ($_POST['last_processed_id'] ?? 0);
        $include_failed    = !empty($_POST['include_failed']);
        $force_reset       = !empty($_POST['force_reset']);
        $force_overwrite   = !empty($_POST['force_overwrite']);

        if ($include_failed) {
            $reset = self::retry_failed();
            if ($reset > 0) {
                AI_SEO_Logger::log('retry_reset', 0, "Reincluídos {$reset} post(s) que haviam desistido.", 0);
            }
        }

        if ($force_reset) {
            self::reset_progress();
            AI_SEO_Logger::log('force_reset', 0, 'Regenerar tudo ativado — progresso resetado.', 0);
        }

        $before = self::count_pending();
        if ($before === 0) {
            wp_send_json_success(array(
                'processed'         => 0,
                'remaining'         => 0,
                'done'              => true,
                'message'           => 'Nada pendente.',
                'processed_ids'     => array(),
                'last_processed_id' => $last_processed_id,
                'new_logs'          => AI_SEO_Logger::get_new_since($last_log_id),
            ));
            return;
        }

        $q = self::batch_query(1);
        if (empty($q->posts)) {
            // ⚠ INCONSISTÊNCIA: count_pending diz que há pendentes mas WP_Query não acha
            wp_send_json_success(array(
                'processed'         => 0,
                'remaining'         => $before,
                'done'              => false,
                'warning'           => 'count_pending=' . $before . ' mas batch_query=0. Rode "Retry nos falhados".',
                'processed_ids'     => array(),
                'last_processed_id' => $last_processed_id,
                'new_logs'          => AI_SEO_Logger::get_new_since($last_log_id),
            ));
            return;
        }

        $id = (int) $q->posts[0];

        // ⚠ Detecção de loop — mesmo post processado consecutivamente sem force_reset
        if ($last_processed_id === $id && !$force_reset) {
            wp_send_json_success(array(
                'processed'         => 0,
                'remaining'         => $before,
                'done'              => false,
                'warning'           => 'Loop detectado no post #' . $id . ' — META_DONE não foi gravado? Rode "Retry nos falhados".',
                'processed_ids'     => array(),
                'last_processed_id' => $last_processed_id,
                'new_logs'          => AI_SEO_Logger::get_new_since($last_log_id),
            ));
            return;
        }

        $overrides = array();
        if ($force_overwrite) $overrides['overwrite'] = 1;

        $result = AI_SEO_Processor::process_post($id, false, $overrides);
        $after  = self::count_pending();

        // Rate limit: espera e retoma o MESMO post depois
        if (!empty($result['rate_limit']) && empty($result['gave_up'])) {
            wp_send_json_success(array(
                'processed'         => 0,
                'results'           => array($result),
                'processed_ids'     => array(),
                'last_processed_id' => $id,
                'before'            => $before,
                'remaining'         => $after,
                'done'              => false,
                'rate_limit'        => true,
                'retry_after'       => isset($result['retry_after']) ? (int) $result['retry_after'] : 15,
                'new_logs'          => AI_SEO_Logger::get_new_since($last_log_id),
            ));
            return;
        }

        wp_send_json_success(array(
            'processed'         => 1,
            'results'           => array($result),
            'processed_ids'     => array($id),
            'last_processed_id' => $id,
            'before'            => $before,
            'remaining'         => $after,
            'done'              => ($after === 0),
            'new_logs'          => AI_SEO_Logger::get_new_since($last_log_id),
        ));
    }

    public static function get_stats()
    {
        $post_types = AI_SEO_Settings::selected_post_types();
        $total = 0;
        foreach ($post_types as $pt) {
            $counts = wp_count_posts($pt);
            $total += (int) ($counts->publish ?? 0);
        }
        $done = new WP_Query(array(
            'post_type' => $post_types,
            'post_status' => 'publish',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_query' => array(array('key' => AI_SEO_Settings::META_DONE, 'compare' => 'EXISTS')),
        ));
        $gave_up = new WP_Query(array(
            'post_type' => $post_types,
            'post_status' => 'publish',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_query' => array(
                'relation' => 'AND',
                array('key' => AI_SEO_Settings::META_DONE, 'compare' => 'NOT EXISTS'),
                array(
                    'relation' => 'OR',
                    array('key' => AI_SEO_Settings::META_RETRY,     'value' => AI_SEO_Settings::MAX_RETRY,           'compare' => '>=', 'type' => 'NUMERIC'),
                    array('key' => AI_SEO_Settings::META_TRANSIENT, 'value' => AI_SEO_Settings::MAX_TRANSIENT_RETRY, 'compare' => '>=', 'type' => 'NUMERIC'),
                ),
            ),
        ));
        $log = get_option(AI_SEO_Settings::LOG_OPT, array());
        if (!is_array($log)) $log = array();
        $tokens = 0;
        foreach ($log as $e) $tokens += (int) ($e['tokens'] ?? 0);

        return array(
            'total'    => $total,
            'done'     => (int) $done->found_posts,
            'gave_up'  => (int) $gave_up->found_posts,
            'pending'  => max(0, $total - (int) $done->found_posts - (int) $gave_up->found_posts),
            'tokens'   => $tokens,
        );
    }

    public static function retry_failed()
    {
        global $wpdb;
        $post_types = AI_SEO_Settings::selected_post_types();
        if (empty($post_types)) return 0;

        $ph = implode(',', array_fill(0, count($post_types), '%s'));
        $args = array_merge(
            $post_types,
            array(
                AI_SEO_Settings::META_DONE,
                AI_SEO_Settings::META_RETRY,
                AI_SEO_Settings::MAX_RETRY,
                AI_SEO_Settings::META_TRANSIENT,
                AI_SEO_Settings::MAX_TRANSIENT_RETRY,
            )
        );

        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID
             FROM {$wpdb->posts} p
             WHERE p.post_type IN ($ph)
               AND p.post_status = 'publish'
               AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = %s)
               AND (
                   EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = %s AND CAST(meta_value AS UNSIGNED) >= %d)
                   OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = %s AND CAST(meta_value AS UNSIGNED) >= %d)
               )",
            $args
        ));

        $count = 0;
        foreach ($ids as $pid) {
            delete_post_meta((int) $pid, AI_SEO_Settings::META_RETRY);
            delete_post_meta((int) $pid, AI_SEO_Settings::META_TRANSIENT);
            delete_post_meta((int) $pid, AI_SEO_Settings::META_ERR);
            $count++;
        }
        return $count;
    }
}
