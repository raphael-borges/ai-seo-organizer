<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_Processor
{
    public static function get_categories_list()
    {
        $cats = get_categories(array('hide_empty' => false, 'orderby' => 'name'));
        return array_values(array_filter($cats, function ($c) {
            return $c->slug !== 'uncategorized';
        }));
    }

    public static function analyze_needs($post, $images, $s)
    {
        $seo = AI_SEO_Detector::get($s['seo_plugin'] ?? 'auto');
        $n = array('focuskw' => false, 'title' => false, 'desc' => false, 'category' => false, 'images' => array());
        $ov = !empty($s['overwrite']);
        if ($s['do_focuskw'] && ($ov || !$seo->get_focus_keyword($post->ID))) $n['focuskw'] = true;
        if ($s['do_title']   && ($ov || !$seo->get_meta_title($post->ID)))   $n['title']   = true;
        if ($s['do_desc']    && ($ov || !$seo->get_meta_description($post->ID))) $n['desc'] = true;
        if ($s['do_category']) {
            $has_real = false;
            foreach ((array) wp_get_post_categories($post->ID) as $cid) {
                $c = get_category($cid);
                if ($c && $c->slug !== 'uncategorized') {
                    $has_real = true;
                    break;
                }
            }
            if (!$has_real) $n['category'] = true;
        }
        if ($s['do_images']) {
            foreach ($images as $aid) {
                $att = get_post($aid);
                if (!$att) continue;
                $alt  = trim((string) get_post_meta($aid, '_wp_attachment_image_alt', true));
                $alt_looks_bad = false;
                if ($alt !== '') {
                    if (preg_match('/^\d{1,4}[-_.\/]\d{1,2}/', $alt)) $alt_looks_bad = true;
                    if (preg_match('/[\[\(]\s*(imagem|imagem\s*\d+|blog|foto|post|image)\s*[\]\)]/i', $alt)) $alt_looks_bad = true;
                    if (preg_match('/\.(jpe?g|png|webp|gif|svg)\b/i', $alt)) $alt_looks_bad = true;
                    if (preg_match('/^[a-z0-9][a-z0-9_\-]{6,}$/i', $alt) && preg_match('/[_\-]/', $alt) && !preg_match('/\s/', $alt)) $alt_looks_bad = true;
                }
                $need = $ov || empty($alt) || empty(trim($att->post_title)) || $alt_looks_bad;
                if ($need) $n['images'][] = $aid;
            }
        }
        return $n;
    }

    public static function needs_any($n)
    {
        return $n['focuskw'] || $n['title'] || $n['desc'] || $n['category'] || !empty($n['images']);
    }

    public static function apply_result($post_id, $data, $needs, $s)
    {
        $seo = AI_SEO_Detector::get($s['seo_plugin'] ?? 'auto');
        $applied = array();
        $ov = !empty($s['overwrite']);
        if ($needs['focuskw'] && !empty($data['focus_keyword'])) {
            $seo->set_focus_keyword($post_id, $data['focus_keyword']);
            $applied[] = 'focuskw';
        }
        if ($needs['title'] && !empty($data['meta_title'])) {
            $seo->set_meta_title($post_id, $data['meta_title']);
            $applied[] = 'title';
        }
        if ($needs['desc'] && !empty($data['meta_description'])) {
            $seo->set_meta_description($post_id, $data['meta_description']);
            $applied[] = 'desc';
        }
        if ($needs['category'] && !empty($data['category_id'])) {
            $cid = (int) $data['category_id'];
            if (get_category($cid)) {
                wp_set_post_categories($post_id, array($cid), false);
                $applied[] = 'category';
            }
        }
        if (!empty($needs['images']) && !empty($data['images']) && is_array($data['images'])) {
            $img_count = 0;
            foreach ($data['images'] as $img) {
                $aid = (int) ($img['id'] ?? 0);
                if (!in_array($aid, $needs['images'])) continue;
                $att = get_post($aid);
                if (!$att) continue;
                $old_alt   = get_post_meta($aid, '_wp_attachment_image_alt', true);
                $old_title = $att->post_title;
                $new_alt   = AI_SEO_Image::sanitize_alt_title($img['alt']   ?? '');
                $new_title = AI_SEO_Image::sanitize_alt_title($img['title'] ?? '');
                if ($new_alt !== '') {
                    if (AI_SEO_Image::alt_is_valid($new_alt)) {
                        if ($ov || empty($old_alt)) update_post_meta($aid, '_wp_attachment_image_alt', sanitize_text_field($new_alt));
                    } else {
                        AI_SEO_Logger::log('alt_rejected', $post_id, '#' . $aid . ' inválido: ' . mb_substr($new_alt, 0, 80), 0);
                    }
                }
                if ($new_title !== '' && ($ov || empty(trim($old_title)))) {
                    wp_update_post(array('ID' => $aid, 'post_title' => sanitize_text_field($new_title)));
                }
                if (!empty($img['filename']) && !empty($s['rename'])) {
                    self::rename_attachment($aid, sanitize_title($img['filename']));
                }
                $img_count++;
            }
            if ($img_count) $applied[] = "images({$img_count})";
        }
        return $applied;
    }

    public static function rename_attachment($aid, $new_base)
    {
        $old = get_attached_file($aid);
        if (!$old || !file_exists($old)) return false;
        $dir = dirname($old);
        $ext = strtolower(pathinfo($old, PATHINFO_EXTENSION));
        $new_base = sanitize_title($new_base);
        if (!$new_base) return false;
        if (pathinfo($old, PATHINFO_FILENAME) === $new_base) return true;
        $meta = wp_get_attachment_metadata($aid);
        if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
            foreach ($meta['sizes'] as $info) {
                if (!empty($info['file'])) {
                    $thumb = trailingslashit($dir) . $info['file'];
                    if (file_exists($thumb)) @unlink($thumb);
                }
            }
        }
        $new_name = wp_unique_filename($dir, $new_base . '.' . $ext);
        $new_path = trailingslashit($dir) . $new_name;
        if (!@rename($old, $new_path)) return false;
        update_attached_file($aid, $new_path);
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $new_meta = wp_generate_attachment_metadata($aid, $new_path);
        if ($new_meta) wp_update_attachment_metadata($aid, $new_meta);
        return true;
    }

    /**
     * @param int   $post_id
     * @param bool  $dry_run
     * @param array $overrides  Ex: array('overwrite' => 1) → força regenerar tudo.
     */
    public static function process_post($post_id, $dry_run = false, $overrides = array())
    {
        $post_id = (int) $post_id;
        $post = get_post($post_id);
        if (!$post) return array('ok' => false, 'post_id' => $post_id, 'message' => 'Post não encontrado.');

        $allowed_types = AI_SEO_Settings::selected_post_types();
        if (!in_array($post->post_type, $allowed_types, true)) {
            return array('ok' => false, 'post_id' => $post_id, 'message' => 'Post type "' . $post->post_type . '" não está selecionado.');
        }
        if ($post->post_status !== 'publish') {
            return array('ok' => false, 'post_id' => $post_id, 'message' => 'Post não está publicado.');
        }
        if (!$dry_run && get_post_meta($post_id, AI_SEO_Settings::META_DONE, true)) {
            return array('ok' => true, 'skipped' => true, 'post_id' => $post_id, 'message' => 'Já processado.');
        }

        $s = AI_SEO_Settings::get_all();
        if (!empty($overrides) && is_array($overrides)) {
            $s = array_merge($s, $overrides);
        }

        $images = AI_SEO_Image::get_post_images($post_id);
        $needs  = self::analyze_needs($post, $images, $s);

        if (!self::needs_any($needs)) {
            if (!$dry_run) {
                update_post_meta($post_id, AI_SEO_Settings::META_DONE, array('at' => current_time('mysql'), 'action' => 'no_changes_needed', 'tokens' => 0));
                AI_SEO_Logger::log('skip', $post_id, 'Nada a fazer (0 tokens).', 0);
            }
            return array('ok' => true, 'skipped' => true, 'post_id' => $post_id, 'message' => 'Nada a fazer (0 tokens).');
        }

        $vision_images = array();
        $vision_skipped = 0;
        if (!empty($s['vision']) && !empty($needs['images'])) {
            foreach ($needs['images'] as $aid) {
                $url = AI_SEO_Image::prepare_vision_image($aid);
                if ($url) $vision_images[] = array('id' => (int) $aid, 'data_url' => $url);
                else $vision_skipped++;
            }
        }
        $prompt = AI_SEO_Prompt::build($post, $needs, $s, count($vision_images));

        if ($dry_run) {
            return array(
                'ok' => true,
                'dry_run' => true,
                'post_id' => $post_id,
                'needs' => $needs,
                'prompt' => $prompt,
                'prompt_tokens_est' => (int) ceil(strlen($prompt) / 4),
                'vision_images' => count($vision_images),
                'vision_skipped' => $vision_skipped,
            );
        }

        if (empty(AI_SEO_Providers::get_ordered_providers())) {
            return array('ok' => false, 'post_id' => $post_id, 'message' => 'Nenhum provedor configurado/ativo.');
        }
        if ((int) $s['delay_ms'] > 0) usleep((int) $s['delay_ms'] * 1000);
        $result = AI_SEO_API::call_with_fallback($prompt, $s, $vision_images);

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
                $t = (int) get_post_meta($post_id, AI_SEO_Settings::META_TRANSIENT, true) + 1;
                update_post_meta($post_id, AI_SEO_Settings::META_TRANSIENT, $t);

                $retry_after = 15;
                if (is_array($err_data) && !empty($err_data['retry_after'])) {
                    $retry_after = max(5, min(60, (int) $err_data['retry_after']));
                }
                $gave_up = ($t >= AI_SEO_Settings::MAX_TRANSIENT_RETRY);

                AI_SEO_Logger::log(
                    $gave_up ? 'transient_gave_up' : 'rate_limit',
                    $post_id,
                    "Transitório ({$t}/" . AI_SEO_Settings::MAX_TRANSIENT_RETRY . "). Aguardar {$retry_after}s. " . mb_substr($err_msg, 0, 80),
                    0
                );

                return array(
                    'ok'                => false,
                    'post_id'           => $post_id,
                    'message'           => $err_msg,
                    'transient'         => true,
                    'rate_limit'        => $is_rate_limit,
                    'retry_after'       => $retry_after,
                    'transient_retries' => $t,
                    'gave_up'           => $gave_up,
                );
            }

            $retries = (int) get_post_meta($post_id, AI_SEO_Settings::META_RETRY, true) + 1;
            update_post_meta($post_id, AI_SEO_Settings::META_RETRY, $retries);
            update_post_meta($post_id, AI_SEO_Settings::META_ERR, $err_msg);
            AI_SEO_Logger::log('error', $post_id, $err_msg, 0);
            return array('ok' => false, 'post_id' => $post_id, 'message' => $err_msg, 'retries' => $retries);
        }

        $applied = self::apply_result($post_id, $result['data'], $needs, $s);
        update_post_meta($post_id, AI_SEO_Settings::META_DONE, array(
            'at' => current_time('mysql'),
            'action' => 'ai_seo',
            'provider' => $result['provider'] ?? '',
            'tokens' => $result['tokens'],
            'vision' => !empty($result['vision']),
            'applied' => $applied,
        ));
        delete_post_meta($post_id, AI_SEO_Settings::META_RETRY);
        delete_post_meta($post_id, AI_SEO_Settings::META_TRANSIENT);
        delete_post_meta($post_id, AI_SEO_Settings::META_ERR);

        $tag = '[' . ($result['provider'] ?? '?') . (!empty($result['vision']) ? '+vision' : '') . ']';
        AI_SEO_Logger::log('ai_seo', $post_id, $tag . ' Aplicado: ' . implode(', ', $applied), $result['tokens']);

        return array(
            'ok' => true,
            'post_id' => $post_id,
            'applied' => $applied,
            'tokens' => $result['tokens'],
            'provider' => $result['provider'] ?? '',
            'vision' => !empty($result['vision']),
        );
    }
}
