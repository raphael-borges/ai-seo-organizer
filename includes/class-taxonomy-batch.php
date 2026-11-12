<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_Taxonomy_Batch
{
    /**
     * Contagem via SQL direto (sem N+1).
     */
    public static function count_pending()
    {
        global $wpdb;
        $taxes = AI_SEO_Settings::selected_taxonomies();
        if (empty($taxes)) return 0;

        $ph = implode(',', array_fill(0, count($taxes), '%s'));
        $args = array_merge(
            array(
                AI_SEO_Settings::TAX_META_DONE,
                AI_SEO_Settings::TAX_META_RETRY,
                AI_SEO_Settings::TAX_META_TRANSIENT,
            ),
            $taxes,
            array(
                AI_SEO_Settings::MAX_RETRY,
                AI_SEO_Settings::MAX_TRANSIENT_RETRY,
            )
        );

        $sql = $wpdb->prepare(
            "SELECT COUNT(DISTINCT tt.term_id)
             FROM {$wpdb->term_taxonomy} tt
             LEFT JOIN {$wpdb->termmeta} td ON (td.term_id = tt.term_id AND td.meta_key = %s)
             LEFT JOIN {$wpdb->termmeta} tr ON (tr.term_id = tt.term_id AND tr.meta_key = %s)
             LEFT JOIN {$wpdb->termmeta} pt ON (pt.term_id = tt.term_id AND pt.meta_key = %s)
             WHERE tt.taxonomy IN ($ph)
               AND td.meta_id IS NULL
               AND (tr.meta_id IS NULL OR CAST(tr.meta_value AS UNSIGNED) < %d)
               AND (pt.meta_id IS NULL OR CAST(pt.meta_value AS UNSIGNED) < %d)",
            $args
        );
        return (int) $wpdb->get_var($sql);
    }

    /**
     * Primeiro termo pendente — SQL direto, SEM limite artificial (bug anterior).
     */
    public static function next_pending_term()
    {
        global $wpdb;
        $taxes = AI_SEO_Settings::selected_taxonomies();
        if (empty($taxes)) return null;

        $ph = implode(',', array_fill(0, count($taxes), '%s'));
        $args = array_merge(
            array(
                AI_SEO_Settings::TAX_META_DONE,
                AI_SEO_Settings::TAX_META_RETRY,
                AI_SEO_Settings::TAX_META_TRANSIENT,
            ),
            $taxes,
            array(
                AI_SEO_Settings::MAX_RETRY,
                AI_SEO_Settings::MAX_TRANSIENT_RETRY,
            )
        );

        $sql = $wpdb->prepare(
            "SELECT tt.term_id, tt.taxonomy
             FROM {$wpdb->term_taxonomy} tt
             LEFT JOIN {$wpdb->termmeta} td ON (td.term_id = tt.term_id AND td.meta_key = %s)
             LEFT JOIN {$wpdb->termmeta} tr ON (tr.term_id = tt.term_id AND tr.meta_key = %s)
             LEFT JOIN {$wpdb->termmeta} pt ON (pt.term_id = tt.term_id AND pt.meta_key = %s)
             WHERE tt.taxonomy IN ($ph)
               AND td.meta_id IS NULL
               AND (tr.meta_id IS NULL OR CAST(tr.meta_value AS UNSIGNED) < %d)
               AND (pt.meta_id IS NULL OR CAST(pt.meta_value AS UNSIGNED) < %d)
             ORDER BY tt.term_id ASC
             LIMIT 1",
            $args
        );

        $row = $wpdb->get_row($sql);
        if (!$row) return null;
        return get_term((int) $row->term_id, $row->taxonomy);
    }

    /**
     * Apaga progresso de todos os termos das taxonomias selecionadas.
     */
    public static function reset_progress()
    {
        global $wpdb;
        $taxes = AI_SEO_Settings::selected_taxonomies();
        if (empty($taxes)) return;

        $ph = implode(',', array_fill(0, count($taxes), '%s'));
        $term_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ($ph)",
            $taxes
        ));
        if (empty($term_ids)) return;

        $id_ph = implode(',', array_fill(0, count($term_ids), '%d'));
        $keys  = array(
            AI_SEO_Settings::TAX_META_DONE,
            AI_SEO_Settings::TAX_META_RETRY,
            AI_SEO_Settings::TAX_META_TRANSIENT,
            AI_SEO_Settings::TAX_META_ERR,
        );
        $key_ph = implode(',', array_fill(0, count($keys), '%s'));

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->termmeta}
             WHERE term_id IN ($id_ph) AND meta_key IN ($key_ph)",
            array_merge($term_ids, $keys)
        ));
    }

    /**
     * Zera contadores dos termos que "desistiram".
     * @return int termos reincluídos.
     */
    public static function retry_failed()
    {
        global $wpdb;
        $taxes = AI_SEO_Settings::selected_taxonomies();
        if (empty($taxes)) return 0;

        $ph = implode(',', array_fill(0, count($taxes), '%s'));
        $args = array_merge(
            $taxes,
            array(
                AI_SEO_Settings::TAX_META_DONE,
                AI_SEO_Settings::TAX_META_RETRY,
                AI_SEO_Settings::MAX_RETRY,
                AI_SEO_Settings::TAX_META_TRANSIENT,
                AI_SEO_Settings::MAX_TRANSIENT_RETRY,
            )
        );

        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT tt.term_id
             FROM {$wpdb->term_taxonomy} tt
             WHERE tt.taxonomy IN ($ph)
               AND NOT EXISTS (SELECT 1 FROM {$wpdb->termmeta} WHERE term_id = tt.term_id AND meta_key = %s)
               AND (
                   EXISTS (SELECT 1 FROM {$wpdb->termmeta} WHERE term_id = tt.term_id AND meta_key = %s AND CAST(meta_value AS UNSIGNED) >= %d)
                   OR EXISTS (SELECT 1 FROM {$wpdb->termmeta} WHERE term_id = tt.term_id AND meta_key = %s AND CAST(meta_value AS UNSIGNED) >= %d)
               )",
            $args
        ));

        if (empty($ids)) return 0;

        $id_ph = implode(',', array_fill(0, count($ids), '%d'));
        $keys  = array(
            AI_SEO_Settings::TAX_META_RETRY,
            AI_SEO_Settings::TAX_META_TRANSIENT,
            AI_SEO_Settings::TAX_META_ERR,
        );
        $key_ph = implode(',', array_fill(0, count($keys), '%s'));

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->termmeta}
             WHERE term_id IN ($id_ph) AND meta_key IN ($key_ph)",
            array_merge($ids, $keys)
        ));
        return count($ids);
    }

    /**
     * Estatísticas via SQL direto.
     */
    public static function get_stats()
    {
        global $wpdb;
        $taxes = AI_SEO_Settings::selected_taxonomies();
        if (empty($taxes)) return array('total' => 0, 'done' => 0, 'gave_up' => 0, 'pending' => 0);

        $ph = implode(',', array_fill(0, count($taxes), '%s'));

        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ($ph)",
            $taxes
        ));

        $done = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT tt.term_id)
             FROM {$wpdb->term_taxonomy} tt
             INNER JOIN {$wpdb->termmeta} td ON (td.term_id = tt.term_id AND td.meta_key = %s)
             WHERE tt.taxonomy IN ($ph)",
            array_merge(array(AI_SEO_Settings::TAX_META_DONE), $taxes)
        ));

        $gave_up = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT tt.term_id)
             FROM {$wpdb->term_taxonomy} tt
             LEFT JOIN {$wpdb->termmeta} td ON (td.term_id = tt.term_id AND td.meta_key = %s)
             WHERE tt.taxonomy IN ($ph)
               AND td.meta_id IS NULL
               AND (
                   EXISTS (SELECT 1 FROM {$wpdb->termmeta} WHERE term_id = tt.term_id AND meta_key = %s AND CAST(meta_value AS UNSIGNED) >= %d)
                   OR EXISTS (SELECT 1 FROM {$wpdb->termmeta} WHERE term_id = tt.term_id AND meta_key = %s AND CAST(meta_value AS UNSIGNED) >= %d)
               )",
            array_merge(
                array(AI_SEO_Settings::TAX_META_DONE),
                $taxes,
                array(
                    AI_SEO_Settings::TAX_META_RETRY,
                    AI_SEO_Settings::MAX_RETRY,
                    AI_SEO_Settings::TAX_META_TRANSIENT,
                    AI_SEO_Settings::MAX_TRANSIENT_RETRY,
                )
            )
        ));

        return array(
            'total'   => $total,
            'done'    => $done,
            'gave_up' => $gave_up,
            'pending' => max(0, $total - $done - $gave_up),
        );
    }

    public static function ajax_batch()
    {
        check_ajax_referer('ai_seo_tax_batch', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Sem permissão.');
        if (empty(AI_SEO_Providers::get_ordered_providers())) wp_send_json_error('Nenhum provedor ativo.');

        @set_time_limit(180);
        @ini_set('memory_limit', '512M');
        @ignore_user_abort(true);

        $last_log_id     = (int) ($_POST['last_log_id'] ?? 0);
        $include_failed  = !empty($_POST['include_failed']);
        $force_reset     = !empty($_POST['force_reset']);
        $force_overwrite = !empty($_POST['force_overwrite']);

        if ($include_failed) {
            $n = self::retry_failed();
            if ($n > 0) {
                AI_SEO_Logger::log('tax_retry_reset', 0, "Reincluídos {$n} termo(s) que haviam desistido.", 0);
            }
        }

        if ($force_reset) {
            self::reset_progress();
            AI_SEO_Logger::log('tax_force_reset', 0, 'Regenerar tudo (tax) ativado — progresso resetado.', 0);
        }

        $before = self::count_pending();
        if ($before === 0) {
            wp_send_json_success(array(
                'processed'     => 0,
                'remaining'     => 0,
                'done'          => true,
                'message'       => 'Nada pendente.',
                'processed_ids' => array(),
                'new_logs'      => AI_SEO_Logger::get_new_since($last_log_id),
            ));
        }

        $term = self::next_pending_term();
        if (!$term) {
            // NÃO retornar done:true aqui se still pending — é estado inconsistente.
            wp_send_json_success(array(
                'processed'     => 0,
                'remaining'     => $before,
                'done'          => false,
                'message'       => 'Nenhum termo retornado, mas há pendentes no banco. Rode "Retry nos falhados (tax)".',
                'processed_ids' => array(),
                'new_logs'      => AI_SEO_Logger::get_new_since($last_log_id),
            ));
            return;
        }

        $overrides = array();
        if ($force_overwrite) $overrides['tax_overwrite'] = 1;

        $result = AI_SEO_Taxonomy_Processor::process_term((int) $term->term_id, $term->taxonomy, false, $overrides);
        $after  = self::count_pending();

        if (!empty($result['rate_limit']) && empty($result['gave_up'])) {
            wp_send_json_success(array(
                'processed'     => 0,
                'results'       => array($result),
                'processed_ids' => array(),
                'before'        => $before,
                'remaining'     => $after,
                'done'          => false,
                'rate_limit'    => true,
                'retry_after'   => isset($result['retry_after']) ? (int) $result['retry_after'] : 15,
                'new_logs'      => AI_SEO_Logger::get_new_since($last_log_id),
            ));
            return;
        }

        wp_send_json_success(array(
            'processed'     => 1,
            'results'       => array($result),
            'processed_ids' => array((int) $term->term_id),
            'before'        => $before,
            'remaining'     => $after,
            'done'          => ($after === 0),
            'new_logs'      => AI_SEO_Logger::get_new_since($last_log_id),
        ));
    }
}
