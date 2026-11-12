<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_Taxonomy_Processor
{
    public static function analyze_needs($term, $s)
    {
        $seo = AI_SEO_Tax_Detector::get($s['seo_plugin'] ?? 'auto');
        $n = array('focuskw' => false, 'title' => false, 'desc' => false);
        $ov = !empty($s['tax_overwrite']);
        $tid  = (int) $term->term_id;
        $tax  = $term->taxonomy;

        if (!empty($s['tax_do_focuskw']) && ($ov || !$seo->get_focus_keyword($tid, $tax))) $n['focuskw'] = true;
        if (!empty($s['tax_do_title'])   && ($ov || !$seo->get_meta_title($tid, $tax)))     $n['title']   = true;
        if (!empty($s['tax_do_desc'])    && ($ov || !$seo->get_meta_description($tid, $tax))) $n['desc']  = true;
        return $n;
    }

    public static function needs_any($n)
    {
        return $n['focuskw'] || $n['title'] || $n['desc'];
    }

    public static function build_prompt($term, $needs, $s)
    {
        $name  = $term->name;
        $desc  = (string) $term->description;
        $count = (int) $term->count;

        $lines = array();
        $ctx = trim((string) ($s['context'] ?? ''));
        if ($ctx !== '') {
            $lines[] = 'COMPANY_CONTEXT:';
            $lines[] = $ctx;
            $lines[] = '';
        }

        $lines[] = 'TAXONOMY_TYPE: ' . $term->taxonomy;
        $lines[] = 'TERM_NAME: ' . $name;
        $lines[] = 'TERM_SLUG: ' . $term->slug;
        if ($desc !== '') $lines[] = 'TERM_DESCRIPTION: ' . mb_substr(wp_strip_all_tags($desc), 0, 500);
        if ($count > 0)   $lines[] = 'POSTS_USING_THIS_TERM: ' . $count;

        $seo = AI_SEO_Tax_Detector::get($s['seo_plugin'] ?? 'auto');
        $existing_fk = trim((string) $seo->get_focus_keyword((int) $term->term_id, $term->taxonomy));
        if ($existing_fk !== '') $lines[] = 'FOCUS_KEYWORD: ' . $existing_fk;

        $lines[] = '';
        $lines[] = 'Use COMPANY_CONTEXT (when present) to match brand tone.';
        $lines[] = 'If TERM_SLUG contains a clear keyword (dashes → spaces) that is NOT obvious from TERM_NAME, prefer it as the focus keyword when it makes sense in pt-BR.';
        $lines[] = 'Return ONLY a JSON object:';
        if ($needs['focuskw']) $lines[] = '- "focus_keyword": main keyword (2-4 words, pt-BR)';
        if ($needs['title'])   $lines[] = '- "meta_title": SEO title max 60 chars, pt-BR';
        if ($needs['desc'])    $lines[] = '- "meta_description": max 155 chars, pt-BR, compelling';

        return implode("\n", $lines);
    }

    public static function apply_result($term, $data, $needs, $s)
    {
        $seo = AI_SEO_Tax_Detector::get($s['seo_plugin'] ?? 'auto');
        $tid = (int) $term->term_id;
        $tax = $term->taxonomy;
        $applied = array();

        if ($needs['focuskw'] && !empty($data['focus_keyword'])) {
            $seo->set_focus_keyword($tid, $tax, $data['focus_keyword']);
            $applied[] = 'focuskw';
        }
        if ($needs['title'] && !empty($data['meta_title'])) {
            $seo->set_meta_title($tid, $tax, $data['meta_title']);
            $applied[] = 'title';
        }
        if ($needs['desc'] && !empty($data['meta_description'])) {
            $seo->set_meta_description($tid, $tax, $data['meta_description']);
            $applied[] = 'desc';
        }
        return $applied;
    }

    private static function log_extra($term)
    {
        $tid = (int) $term->term_id;
        $tax = $term->taxonomy;
        $link = get_edit_term_link($tid, $tax);
        return array(
            'term_id'  => $tid,
            'taxonomy' => $tax,
            'edit_url' => $link ? $link : '',
            'label'    => $term->name,
        );
    }

    public static function process_term($term_id, $taxonomy, $dry_run = false, $overrides = array())
    {
        $term_id  = (int) $term_id;
        $taxonomy = sanitize_key($taxonomy);
        $term = get_term($term_id, $taxonomy);
        if (!$term || is_wp_error($term)) {
            return array('ok' => false, 'term_id' => $term_id, 'taxonomy' => $taxonomy, 'message' => 'Termo não encontrado.');
        }

        $allowed = AI_SEO_Settings::selected_taxonomies();
        if (!in_array($taxonomy, $allowed, true)) {
            return array('ok' => false, 'term_id' => $term_id, 'taxonomy' => $taxonomy, 'message' => 'Taxonomia "' . $taxonomy . '" não está selecionada.');
        }

        if (!$dry_run && get_term_meta($term_id, AI_SEO_Settings::TAX_META_DONE, true)) {
            return array('ok' => true, 'skipped' => true, 'term_id' => $term_id, 'taxonomy' => $taxonomy, 'message' => 'Já processado.');
        }

        $s = AI_SEO_Settings::get_all();
        if (!empty($overrides) && is_array($overrides)) $s = array_merge($s, $overrides);

        $needs = self::analyze_needs($term, $s);
        $extra = self::log_extra($term);

        if (!self::needs_any($needs)) {
            if (!$dry_run) {
                update_term_meta($term_id, AI_SEO_Settings::TAX_META_DONE, array('at' => current_time('mysql'), 'action' => 'no_changes_needed', 'tokens' => 0));
                AI_SEO_Logger::log('tax_skip', 0, 'Nada a fazer (0 tokens).', 0, $extra);
            }
            return array('ok' => true, 'skipped' => true, 'term_id' => $term_id, 'taxonomy' => $taxonomy, 'message' => 'Nada a fazer (0 tokens).');
        }

        $prompt = self::build_prompt($term, $needs, $s);

        if ($dry_run) {
            return array(
                'ok' => true,
                'dry_run' => true,
                'term_id' => $term_id,
                'taxonomy' => $taxonomy,
                'term_name' => $term->name,
                'needs' => $needs,
                'prompt' => $prompt,
                'prompt_tokens_est' => (int) ceil(strlen($prompt) / 4),
            );
        }

        if (empty(AI_SEO_Providers::get_ordered_providers())) {
            return array('ok' => false, 'term_id' => $term_id, 'taxonomy' => $taxonomy, 'message' => 'Nenhum provedor configurado/ativo.');
        }
        if ((int) $s['delay_ms'] > 0) usleep((int) $s['delay_ms'] * 1000);

        // Marca o contexto para que provider_fail / fallback_ok / provider_retry
        // vindos de dentro do call_with_fallback sejam roteados como tax.
        AI_SEO_Logger::set_context('tax');
        $result = AI_SEO_API::call_with_fallback($prompt, $s, array());
        AI_SEO_Logger::set_context('posts');

        if (is_wp_error($result)) {
            $err_msg  = $result->get_error_message();
            $err_data = $result->get_error_data();
            $err_code = $result->get_error_code();

            $is_rate_limit = ($err_code === 'rate_limit')
                || (stripos($err_msg, 'HTTP 429') !== false)
                || (stripos($err_msg, 'rate limit') !== false)
                || (stripos($err_msg, 'try again in') !== false);

            $is_transient = $is_rate_limit
                || in_array($err_code, array('http_502', 'http_503', 'http_504', 'http_500'), true);

            if ($is_transient) {
                $t = (int) get_term_meta($term_id, AI_SEO_Settings::TAX_META_TRANSIENT, true) + 1;
                update_term_meta($term_id, AI_SEO_Settings::TAX_META_TRANSIENT, $t);
                $retry_after = 15;
                if (is_array($err_data) && !empty($err_data['retry_after'])) $retry_after = max(5, min(60, (int) $err_data['retry_after']));
                $gave_up = ($t >= AI_SEO_Settings::MAX_TRANSIENT_RETRY);

                AI_SEO_Logger::log(
                    $gave_up ? 'tax_transient_gave_up' : 'tax_rate_limit',
                    0,
                    "Transitório ({$t}/" . AI_SEO_Settings::MAX_TRANSIENT_RETRY . "), aguardar {$retry_after}s. " . mb_substr($err_msg, 0, 80),
                    0,
                    $extra
                );

                return array(
                    'ok' => false,
                    'term_id' => $term_id,
                    'taxonomy' => $taxonomy,
                    'message' => $err_msg,
                    'transient' => true,
                    'rate_limit' => $is_rate_limit,
                    'retry_after' => $retry_after,
                    'transient_retries' => $t,
                    'gave_up' => $gave_up,
                );
            }

            $retries = (int) get_term_meta($term_id, AI_SEO_Settings::TAX_META_RETRY, true) + 1;
            update_term_meta($term_id, AI_SEO_Settings::TAX_META_RETRY, $retries);
            update_term_meta($term_id, AI_SEO_Settings::TAX_META_ERR, $err_msg);
            AI_SEO_Logger::log('tax_error', 0, mb_substr($err_msg, 0, 180), 0, $extra);
            return array('ok' => false, 'term_id' => $term_id, 'taxonomy' => $taxonomy, 'message' => $err_msg, 'retries' => $retries);
        }

        $applied = self::apply_result($term, $result['data'], $needs, $s);
        update_term_meta($term_id, AI_SEO_Settings::TAX_META_DONE, array(
            'at' => current_time('mysql'),
            'action' => 'ai_seo_tax',
            'provider' => $result['provider'] ?? '',
            'tokens' => $result['tokens'],
            'applied' => $applied,
        ));
        delete_term_meta($term_id, AI_SEO_Settings::TAX_META_RETRY);
        delete_term_meta($term_id, AI_SEO_Settings::TAX_META_TRANSIENT);
        delete_term_meta($term_id, AI_SEO_Settings::TAX_META_ERR);

        $tag = '[' . ($result['provider'] ?? '?') . ']';
        AI_SEO_Logger::log(
            'ai_seo_tax',
            0,
            $tag . ' Aplicado: ' . implode(', ', $applied),
            $result['tokens'],
            $extra
        );

        return array(
            'ok' => true,
            'term_id' => $term_id,
            'taxonomy' => $taxonomy,
            'term_name' => $term->name,
            'applied' => $applied,
            'tokens' => $result['tokens'],
            'provider' => $result['provider'] ?? '',
        );
    }
}
