<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_Logger
{
    const SEQ_OPT = 'ai_seo_organizer_log_seq';

    private static $context = 'posts';

    public static function set_context($ctx)
    {
        self::$context = in_array($ctx, array('posts', 'tax'), true) ? $ctx : 'posts';
    }

    public static function get_context()
    {
        return self::$context;
    }

    public static function is_tax_action($action)
    {
        $action = (string) $action;
        return $action === 'ai_seo_tax' || strpos($action, 'tax_') === 0;
    }

    public static function log($action, $post_id, $msg, $tokens = 0, $extra = array())
    {
        $ambiguous = array('provider_fail', 'provider_retry', 'fallback_ok');
        if (self::$context === 'tax' && in_array($action, $ambiguous, true)) {
            $action = 'tax_' . $action;
        }

        $seq = (int) get_option(self::SEQ_OPT, 0) + 1;
        update_option(self::SEQ_OPT, $seq, false);

        $log = get_option(AI_SEO_Settings::LOG_OPT, array());
        if (!is_array($log)) $log = array();

        $entry = array(
            'id'      => $seq,
            'time'    => current_time('mysql'),
            'action'  => $action,
            'post_id' => (int) $post_id,
            'message' => $msg,
            'tokens'  => (int) $tokens,
            'user'    => get_current_user_id(),
        );
        if (!empty($extra['term_id']))  $entry['term_id']  = (int) $extra['term_id'];
        if (!empty($extra['taxonomy'])) $entry['taxonomy'] = sanitize_key($extra['taxonomy']);
        if (!empty($extra['edit_url'])) $entry['edit_url'] = esc_url_raw($extra['edit_url']);
        if (!empty($extra['label']))    $entry['label']    = sanitize_text_field($extra['label']);

        array_unshift($log, $entry);
        if (count($log) > AI_SEO_Settings::MAX_LOG) $log = array_slice($log, 0, AI_SEO_Settings::MAX_LOG);
        update_option(AI_SEO_Settings::LOG_OPT, $log, false);
    }

    public static function get_new_since($last_id, $limit = 50)
    {
        $log = get_option(AI_SEO_Settings::LOG_OPT, array());
        if (!is_array($log)) return array();

        $last_id = (int) $last_id;
        $out = array();
        foreach ($log as $entry) {
            if ((int) ($entry['id'] ?? 0) <= $last_id) break;
            $out[] = $entry;
            if (count($out) >= $limit) break;
        }

        foreach ($out as &$entry) {
            if (!empty($entry['edit_url'])) continue;
            $pid = (int) ($entry['post_id'] ?? 0);
            $tid = (int) ($entry['term_id'] ?? 0);
            if ($tid && !empty($entry['taxonomy'])) {
                $link = get_edit_term_link($tid, $entry['taxonomy']);
                $entry['edit_url'] = $link ? $link : '';
            } elseif ($pid && get_post($pid)) {
                $entry['edit_url'] = get_edit_post_link($pid);
            } else {
                $entry['edit_url'] = '';
            }
        }
        unset($entry);
        return array_reverse($out);
    }

    public static function clear_log_by_scope($scope)
    {
        $log = get_option(AI_SEO_Settings::LOG_OPT, array());
        if (!is_array($log)) $log = array();

        $keep = array();
        foreach ($log as $e) {
            $is_tax = self::is_tax_action($e['action'] ?? '');
            $entry_scope = $is_tax ? 'tax' : 'posts';
            if ($entry_scope !== $scope) $keep[] = $e;
        }
        update_option(AI_SEO_Settings::LOG_OPT, $keep, false);
    }

    /**
     * Reset completo: apaga metas e log.
     * NÃO apaga SEQ_OPT (o contador de log só cresce) — senão o lastLogId do
     * frontend fica maior que os novos IDs e o painel congela.
     */
    public static function reset_all()
    {
        global $wpdb;
        $wpdb->delete($wpdb->postmeta, array('meta_key' => AI_SEO_Settings::META_DONE));
        $wpdb->delete($wpdb->postmeta, array('meta_key' => AI_SEO_Settings::META_RETRY));
        $wpdb->delete($wpdb->postmeta, array('meta_key' => AI_SEO_Settings::META_TRANSIENT));
        $wpdb->delete($wpdb->postmeta, array('meta_key' => AI_SEO_Settings::META_ERR));
        $wpdb->delete($wpdb->termmeta, array('meta_key' => AI_SEO_Settings::TAX_META_DONE));
        $wpdb->delete($wpdb->termmeta, array('meta_key' => AI_SEO_Settings::TAX_META_RETRY));
        $wpdb->delete($wpdb->termmeta, array('meta_key' => AI_SEO_Settings::TAX_META_TRANSIENT));
        $wpdb->delete($wpdb->termmeta, array('meta_key' => AI_SEO_Settings::TAX_META_ERR));
        delete_option(AI_SEO_Settings::LOG_OPT);
        // NÃO apagar self::SEQ_OPT — o contador continua crescendo após o reset.
    }
}
