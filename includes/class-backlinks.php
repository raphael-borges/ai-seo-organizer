<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_Backlinks
{
    const META_APPLIED_AT  = '_ai_seo_backlinks_applied_at';
    const META_LINKS_ADDED = '_ai_seo_backlinks_links_added';

    private static $processing = false;
    private static $in_batch   = false;

    public static function rules()
    {
        $s = AI_SEO_Settings::get_all();
        return isset($s['backlinks']) && is_array($s['backlinks']) ? $s['backlinks'] : array();
    }

    public static function is_enabled()
    {
        $s = AI_SEO_Settings::get_all();
        return !empty($s['backlinks_enabled']);
    }

    public static function is_auto()
    {
        $s = AI_SEO_Settings::get_all();
        return !empty($s['backlinks_auto']);
    }

    public static function get_active_rules_for_type($post_type)
    {
        $out = array();
        foreach (self::rules() as $rule) {
            if (empty($rule['enabled'])) continue;
            if (empty($rule['term']) || empty($rule['url'])) continue;
            $types = isset($rule['post_types']) && is_array($rule['post_types']) ? $rule['post_types'] : array();
            if (!empty($types) && !in_array($post_type, $types, true)) continue;
            $out[] = $rule;
        }
        return $out;
    }

    public static function scope_post_types()
    {
        $types = array();
        foreach (self::rules() as $r) {
            if (empty($r['enabled'])) continue;
            $rtypes = isset($r['post_types']) && is_array($r['post_types']) ? $r['post_types'] : array();
            if (empty($rtypes)) {
                foreach (AI_SEO_Settings::selected_post_types() as $t) $types[] = $t;
            } else {
                foreach ($rtypes as $t) {
                    $t = sanitize_key($t);
                    if ($t && post_type_exists($t)) $types[] = $t;
                }
            }
        }
        $types = array_values(array_unique($types));
        return empty($types) ? AI_SEO_Settings::selected_post_types() : $types;
    }

    public static function sanitize_rules_from_post()
    {
        $posted = isset($_POST['backlinks']) && is_array($_POST['backlinks']) ? $_POST['backlinks'] : array();
        $valid_types = array_keys(AI_SEO_Settings::get_public_post_types());
        $out = array();

        foreach ($posted as $raw) {
            if (!is_array($raw)) continue;
            $term = sanitize_text_field(wp_unslash($raw['term'] ?? ''));
            $url  = esc_url_raw(wp_unslash($raw['url'] ?? ''));
            if ($term === '' || $url === '') continue;

            $types = array();
            if (!empty($raw['post_types']) && is_array($raw['post_types'])) {
                foreach ($raw['post_types'] as $pt) {
                    $pt = sanitize_key($pt);
                    if (in_array($pt, $valid_types, true)) $types[] = $pt;
                }
            }

            $out[] = array(
                'term'           => $term,
                'url'            => $url,
                'post_types'     => array_values(array_unique($types)),
                'enabled'        => !empty($raw['enabled'])        ? 1 : 0,
                'first_only'     => !empty($raw['first_only'])     ? 1 : 0,
                'max_per_post'   => max(1, min(10, (int) ($raw['max_per_post'] ?? 1))),
                'target_blank'   => !empty($raw['target_blank'])   ? 1 : 0,
                'nofollow'       => !empty($raw['nofollow'])       ? 1 : 0,
                'case_sensitive' => !empty($raw['case_sensitive']) ? 1 : 0,
            );
        }
        return $out;
    }

    // ═══════════════ APLICAR EM UM POST ═══════════════
    public static function apply_to_post($post_id)
    {
        $post = get_post($post_id);
        if (!$post) return array('ok' => false, 'changed' => false, 'message' => 'Post não encontrado.');
        if ($post->post_status !== 'publish') return array('ok' => false, 'changed' => false, 'message' => 'Não publicado.');
        if (!self::is_enabled()) return array('ok' => true, 'changed' => false, 'links_added' => 0);

        $rules = self::get_active_rules_for_type($post->post_type);
        if (empty($rules)) return array('ok' => true, 'changed' => false, 'links_added' => 0);

        $old = (string) $post->post_content;
        $new = self::process_content($old, $post->post_type);
        if ($new === $old) return array('ok' => true, 'changed' => false, 'links_added' => 0);

        $before_a = substr_count($old, '<a ');
        $after_a  = substr_count($new, '<a ');
        $links_added = max(0, $after_a - $before_a);

        self::$processing = true;
        try {
            wp_update_post(array('ID' => (int) $post_id, 'post_content' => $new));
        } finally {
            self::$processing = false;
        }

        // Persistência para a seção "Posts alterados"
        update_post_meta($post_id, self::META_APPLIED_AT,  current_time('mysql'));
        update_post_meta($post_id, self::META_LINKS_ADDED, $links_added);

        // Log individual só fora do lote (para não inundar o Log geral)
        if (!self::$in_batch) {
            AI_SEO_Logger::log(
                'backlinks',
                $post_id,
                'Aplicado: +' . $links_added . ' link(s)',
                0
            );
        }

        return array(
            'ok'          => true,
            'changed'     => true,
            'links_added' => $links_added,
        );
    }

    public static function on_save_post($post_id, $post, $update)
    {
        if (self::$processing) return;
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) return;
        if (!self::is_enabled() || !self::is_auto()) return;
        if (empty($post) || $post->post_status !== 'publish') return;
        if (empty(self::get_active_rules_for_type($post->post_type))) return;

        self::$processing = true;
        try {
            self::apply_to_post($post_id);
        } finally {
            self::$processing = false;
        }
    }

    // ═══════════════ ÚLTIMOS POSTS ALTERADOS ═══════════════
    public static function get_recent_changes($limit = 20)
    {
        $post_types = array_values(array_diff(
            get_post_types(array('public' => true)),
            array('attachment')
        ));

        $q = new WP_Query(array(
            'post_type'      => $post_types,
            'post_status'    => array('publish', 'draft', 'pending', 'private', 'future'),
            'posts_per_page' => $limit,
            'meta_key'       => self::META_APPLIED_AT,
            'orderby'        => 'meta_value',
            'order'          => 'DESC',
            'fields'         => 'ids',
            'ignore_sticky_posts'    => true,
            'no_found_rows'          => true,
            'cache_results'          => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ));

        $out = array();
        foreach ($q->posts as $pid) {
            $p = get_post($pid);
            if (!$p) continue;
            $out[] = array(
                'id'          => (int) $pid,
                'title'       => $p->post_title,
                'post_type'   => $p->post_type,
                'edit_url'    => get_edit_post_link($pid, 'raw'),
                'links_added' => (int) get_post_meta($pid, self::META_LINKS_ADDED, true),
                'applied_at'  => (string) get_post_meta($pid, self::META_APPLIED_AT, true),
            );
        }
        return $out;
    }

    // ═══════════════ ALGORITMO ═══════════════
    public static function process_content($content, $post_type)
    {
        if ($content === '' || stripos($content, '<') === false) return $content;

        $rules = self::get_active_rules_for_type($post_type);
        if (empty($rules)) return $content;

        $dom = new DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $wrapped = '<?xml encoding="UTF-8"><div id="__ai_seo_root__">' . $content . '</div>';
        $loaded  = $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        if (!$loaded) return $content;

        $xpath = new DOMXPath($dom);
        $root  = $xpath->query('//div[@id="__ai_seo_root__"]')->item(0);
        if (!$root) return $content;

        $existing_urls = array();
        foreach ($root->getElementsByTagName('a') as $a) {
            $href = trim((string) $a->getAttribute('href'));
            if ($href !== '') $existing_urls[$href] = true;
        }

        $total_added = 0;

        foreach ($rules as $rule) {
            $term = (string) $rule['term'];
            $url  = (string) $rule['url'];
            if ($term === '' || $url === '') continue;
            if (isset($existing_urls[$url])) continue;

            $max            = !empty($rule['first_only']) ? 1 : max(1, (int) $rule['max_per_post']);
            $case_sensitive = !empty($rule['case_sensitive']);

            $added = 0;
            while ($added < $max) {
                $inserted = false;
                $text_nodes = self::collect_text_nodes($root);

                foreach ($text_nodes as $text_node) {
                    if (!$text_node->parentNode) continue;
                    $text = $text_node->nodeValue;
                    if ($text === '' || $text === null) continue;

                    $pos = self::find_term($text, $term, $case_sensitive);
                    if ($pos === false) continue;

                    $matched = mb_substr($text, $pos, mb_strlen($term));
                    $before  = mb_substr($text, 0, $pos);
                    $after   = mb_substr($text, $pos + mb_strlen($term));

                    $anchor = $dom->createElement('a');
                    $anchor->setAttribute('href', $url);
                    $anchor->setAttribute('class', 'ai-seo-backlink');
                    if (!empty($rule['target_blank'])) {
                        $anchor->setAttribute('target', '_blank');
                        $anchor->setAttribute('rel', 'noopener');
                    }
                    if (!empty($rule['nofollow'])) {
                        $existing_rel = $anchor->getAttribute('rel');
                        $anchor->setAttribute('rel', trim($existing_rel . ' nofollow'));
                    }
                    $anchor->appendChild($dom->createTextNode($matched));

                    $frag = $dom->createDocumentFragment();
                    if ($before !== '') $frag->appendChild($dom->createTextNode($before));
                    $frag->appendChild($anchor);
                    if ($after !== '') $frag->appendChild($dom->createTextNode($after));

                    $text_node->parentNode->replaceChild($frag, $text_node);

                    $added++;
                    $inserted = true;
                    break;
                }
                if (!$inserted) break;
            }

            if ($added > 0) {
                $existing_urls[$url] = true;
                $total_added += $added;
            }
        }

        if ($total_added === 0) return $content;

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }
        return $out;
    }

    private static function collect_text_nodes($root)
    {
        $forbidden = array(
            'a',
            'script',
            'style',
            'code',
            'pre',
            'textarea',
            'button',
            'h1',
            'h2',
            'h3',
            'h4',
            'h5',
            'h6',
            'select',
            'option',
            'svg',
            'noscript',
        );
        $nodes = array();
        $stack = array($root);
        while (!empty($stack)) {
            $node = array_pop($stack);
            if (!$node || !$node->childNodes) continue;
            foreach ($node->childNodes as $child) {
                if ($child->nodeType === XML_TEXT_NODE) {
                    if (trim($child->nodeValue) !== '') $nodes[] = $child;
                } elseif ($child->nodeType === XML_ELEMENT_NODE) {
                    if (!in_array(strtolower($child->nodeName), $forbidden, true)) {
                        $stack[] = $child;
                    }
                }
            }
        }
        return $nodes;
    }

    private static function find_term($text, $term, $case_sensitive = false)
    {
        $term_len = mb_strlen($term);
        if ($term_len === 0) return false;

        $haystack = $case_sensitive ? $text : mb_strtolower($text);
        $needle   = $case_sensitive ? $term : mb_strtolower($term);

        $offset = 0;
        $len = mb_strlen($haystack);
        while ($offset < $len) {
            $pos = mb_strpos($haystack, $needle, $offset);
            if ($pos === false) return false;

            $before_char = $pos > 0 ? mb_substr($haystack, $pos - 1, 1) : '';
            $after_char  = ($pos + $term_len) < $len ? mb_substr($haystack, $pos + $term_len, 1) : '';

            $before_ok = ($before_char === '') || !preg_match('/[\p{L}\p{N}_]/u', $before_char);
            $after_ok  = ($after_char === '')  || !preg_match('/[\p{L}\p{N}_]/u', $after_char);

            if ($before_ok && $after_ok) return $pos;
            $offset = $pos + 1;
        }
        return false;
    }

    // ═══════════════ BATCH ═══════════════
    public static function ajax_batch()
    {
        check_ajax_referer('ai_seo_backlinks_batch', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Sem permissão.');
        if (!self::is_enabled()) wp_send_json_error('Backlinks desabilitado.');

        $offset = max(0, (int) ($_POST['offset'] ?? 0));
        $limit  = 10;

        $post_types = self::scope_post_types();
        if (empty($post_types)) {
            wp_send_json_success(array(
                'done' => true,
                'processed' => 0,
                'total' => 0,
                'offset' => 0,
                'changed' => 0,
                'links_added' => 0,
                'changed_posts' => array(),
            ));
        }

        $total = 0;
        foreach ($post_types as $pt) {
            $c = wp_count_posts($pt);
            $total += (int) ($c->publish ?? 0);
        }

        @set_time_limit(120);
        @ignore_user_abort(true);

        $q = new WP_Query(array(
            'post_type'      => $post_types,
            'post_status'    => 'publish',
            'posts_per_page' => $limit,
            'offset'         => $offset,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'fields'         => 'ids',
            'cache_results'          => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ));

        $processed     = 0;
        $changed       = 0;
        $links_total   = 0;
        $ids           = array();
        $changed_posts = array();

        self::$in_batch = true;
        try {
            if (!empty($q->posts)) {
                foreach ($q->posts as $pid) {
                    $r = self::apply_to_post((int) $pid);
                    if (!empty($r['changed'])) {
                        $changed++;
                        $links_total += (int) ($r['links_added'] ?? 0);

                        $p = get_post($pid);
                        $changed_posts[] = array(
                            'id'          => (int) $pid,
                            'title'       => $p ? $p->post_title : '',
                            'edit_url'    => get_edit_post_link($pid, 'raw'),
                            'links_added' => (int) $r['links_added'],
                            'applied_at'  => current_time('mysql'),
                        );
                    }
                    $processed++;
                    $ids[] = (int) $pid;
                }
            }
        } finally {
            self::$in_batch = false;
        }

        $new_offset = $offset + $processed;
        $done = ($processed === 0) || ($new_offset >= $total);

        if ($processed > 0 && $changed > 0) {
            AI_SEO_Logger::log(
                'backlinks_batch',
                0,
                "Lote: {$processed} posts · {$changed} alterados · {$links_total} links inseridos",
                0
            );
        }

        wp_send_json_success(array(
            'done'          => $done,
            'processed'     => $processed,
            'changed'       => $changed,
            'links_added'   => $links_total,
            'total'         => $total,
            'offset'        => $new_offset,
            'processed_ids' => $ids,
            'changed_posts' => $changed_posts,
        ));
    }
}
