<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_Prompt
{
    public static function build($post, $needs, $s, $vision_count = 0)
    {
        $content = wp_strip_all_tags(strip_shortcodes($post->post_content));
        $content = preg_replace('/\s+/', ' ', $content);
        $excerpt = mb_substr(trim($content), 0, (int) $s['excerpt']);

        $seo = AI_SEO_Detector::get($s['seo_plugin'] ?? 'auto');

        $lines = array();
        $ctx = trim((string) ($s['context'] ?? ''));
        if ($ctx !== '') {
            $lines[] = 'COMPANY_CONTEXT:';
            $lines[] = $ctx;
            $lines[] = '';
        }
        $lines[] = 'POST_TITLE: ' . $post->post_title;
        $lines[] = 'POST_SLUG: '  . $post->post_name;
        $lines[] = 'POST_EXCERPT: ' . $excerpt;

        $existing_fk = trim((string) $seo->get_focus_keyword($post->ID));
        if ($existing_fk !== '') $lines[] = 'FOCUS_KEYWORD: ' . $existing_fk;

        if ($needs['category']) {
            $cats = AI_SEO_Processor::get_categories_list();
            $pairs = array();
            foreach ($cats as $c) $pairs[] = $c->term_id . '=' . $c->name;
            if ($pairs) $lines[] = 'AVAILABLE_CATEGORIES: ' . implode(' | ', $pairs);
        }

        if (!empty($needs['images'])) {
            $img_data = array();
            $idx = 1;
            foreach ($needs['images'] as $aid) {
                $entry = array('id' => $aid, 'index' => $idx);
                if ($vision_count === 0) {
                    $entry['filename_hint'] = basename((string) get_attached_file($aid));
                }
                $img_data[] = $entry;
                $idx++;
            }
            $lines[] = 'IMAGES_TO_UPDATE: ' . wp_json_encode($img_data, JSON_UNESCAPED_UNICODE);

            if ($vision_count > 0) {
                $lines[] = 'ATTACHED_IMAGES: ' . $vision_count . ' image(s) attached in the same order as IMAGES_TO_UPDATE. LOOK at each one carefully.';
                $ids = array_slice($needs['images'], 0, $vision_count);
                $mapping = array();
                foreach ($ids as $k => $aid) $mapping[] = 'Image ' . ($k + 1) . ' → id ' . (int) $aid;
                $lines[] = implode(' | ', $mapping);
            } else {
                $lines[] = 'NOTE: no image attached. "filename_hint" is the RAW FILENAME — NEVER copy it. Extract at most meaningful words and rephrase.';
            }
        }

        $lines[] = '';
        $lines[] = 'Use COMPANY_CONTEXT (when present) to match brand tone.';
        $lines[] = 'If POST_SLUG contains a clear keyword (dashes → spaces) that is NOT obvious from POST_TITLE, prefer it as the focus keyword when it makes sense in pt-BR.';
        $lines[] = 'Return ONLY a JSON object:';
        if ($needs['focuskw'])  $lines[] = '- "focus_keyword": main keyword (2-4 words, pt-BR)';
        if ($needs['title'])    $lines[] = '- "meta_title": SEO title max 60 chars, pt-BR';
        if ($needs['desc'])     $lines[] = '- "meta_description": max 155 chars, pt-BR';
        if ($needs['category']) $lines[] = '- "category_id": integer id from AVAILABLE_CATEGORIES';

        if (!empty($needs['images'])) {
            $lines[] = '- "images": [{"id": <int>, "alt": "…", "title": "…"}]';
            $lines[] = '';
            $lines[] = 'RULES FOR "images":';
            $lines[] = '0) DESCRIBE what you SEE: composition, colors, visible text, objects, style.';
            $lines[] = '1) "alt": 80-125 chars, pt-BR.';
            $lines[] = '2) "title": max 60 chars.';
            $lines[] = '3) FORBIDDEN start: Capa, Imagem, Foto, Ilustração, Banner, Print, Screenshot, Thumbnail, Miniatura.';
            $lines[] = '4) FORBIDDEN: artigo, post, texto, conteúdo, publicação, matéria.';
            $lines[] = '5) FORBIDDEN: dates, [IMAGEM], [Blog], .jpg, underscores, ALL_CAPS, numeric prefixes.';
            $lines[] = '6) If FOCUS_KEYWORD defined and image relates, weave it naturally.';
        }
        return implode("\n", $lines);
    }
}
