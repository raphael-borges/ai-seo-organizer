<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_Image
{
    public static function get_post_images($post_id)
    {
        $ids = array();
        $thumb = get_post_thumbnail_id($post_id);
        if ($thumb) $ids[] = (int) $thumb;
        $children = get_children(array('post_parent' => $post_id, 'post_type' => 'attachment', 'post_mime_type' => 'image', 'numberposts' => -1));
        foreach ($children as $c) $ids[] = (int) $c->ID;
        $content = get_post_field('post_content', $post_id);
        if (preg_match_all('/<img[^>]+(?:src|data-src)\s*=\s*(["\'])(.*?)\1/i', $content, $m)) {
            foreach ($m[2] as $url) {
                $aid = attachment_url_to_postid($url);
                if ($aid) $ids[] = (int) $aid;
            }
        }
        return array_values(array_unique(array_filter($ids)));
    }

    public static function prepare_vision_image($aid, $max_bytes = 700 * 1024)
    {
        $aid = (int) $aid;
        if (!$aid || !wp_attachment_is_image($aid)) return null;
        $full_path = get_attached_file($aid);
        if (!$full_path || !file_exists($full_path)) return null;
        $dir  = dirname($full_path);
        $meta = wp_get_attachment_metadata($aid);
        $try = array('medium_large', 'medium', 'thumbnail', 'full');
        $chosen = null;
        foreach ($try as $size) {
            $candidate = null;
            if ($size === 'full') {
                $candidate = $full_path;
            } elseif (!empty($meta['sizes'][$size]['file'])) {
                $candidate = trailingslashit($dir) . $meta['sizes'][$size]['file'];
            }
            if ($candidate && file_exists($candidate)) {
                $sz = @filesize($candidate);
                if ($sz > 0 && $sz <= $max_bytes) { $chosen = $candidate; break; }
            }
        }
        if (!$chosen) return null;
        $info = @getimagesize($chosen);
        if (!$info || empty($info['mime'])) return null;
        $mime = $info['mime'];
        if (!in_array($mime, array('image/jpeg','image/png','image/webp','image/gif'), true)) return null;
        $data = @file_get_contents($chosen);
        if (!$data) return null;
        return 'data:' . $mime . ';base64,' . base64_encode($data);
    }

    public static function sanitize_alt_title($text)
    {
        $text = trim((string) $text);
        if ($text === '') return '';
        for ($pass = 0; $pass < 6; $pass++) {
            $before = $text;
            $bad_prefixes = array(
                'capa do artigo','capa do post','capa da matéria','capa da reportagem',
                'imagem do artigo','imagem do post','imagem ilustrativa',
                'foto do artigo','foto do post','foto ilustrativa',
                'ilustração do artigo','banner do artigo',
                'thumbnail do','miniatura do','cabeçalho do','print do','screenshot do',
            );
            $lower = mb_strtolower($text);
            foreach ($bad_prefixes as $bad) {
                if (strpos($lower, $bad) === 0) {
                    $text = mb_substr($text, mb_strlen($bad));
                    $text = ltrim($text, ' :,.-–—');
                    break;
                }
            }
            $text = preg_replace('/^\s*\d{1,4}[-\/\.]\d{1,2}(?:[-\/\.]\d{1,4})?\s*[-–—:.]?\s*/u', '', $text);
            $text = preg_replace('/^\s*[\[\(]\s*[^\]\)]{1,40}\s*[\]\)]\s*[-–—:.]?\s*/u', '', $text);
            $text = preg_replace('/\.(jpe?g|png|webp|gif|bmp|svg)\b/i', '', $text);
            $text = preg_replace('/\s+/', ' ', $text);
            if ($text === $before) break;
        }
        if (preg_match('/^[a-z0-9][a-z0-9_\-]{6,}$/i', $text) && preg_match('/[_\-]/', $text) && !preg_match('/\s/', $text)) {
            $text = str_replace(array('_','-'), ' ', $text);
        }
        return trim($text);
    }

    public static function alt_is_valid($text)
    {
        $text = trim((string) $text);
        if ($text === '') return false;
        if (mb_strlen($text) < 20) return false;
        if (preg_match('/^\d{1,4}[-\/\.]\d{1,2}/', $text)) return false;
        if (preg_match('/[\[\(]\s*(imagem|blog|foto|post|image|foto\s*\d+)/i', $text)) return false;
        if (preg_match('/\.(jpe?g|png|webp|gif|svg)\b/i', $text)) return false;
        if (preg_match('/^[a-z0-9][a-z0-9_\-]{6,}$/i', $text) && preg_match('/[_\-]/', $text) && !preg_match('/\s/', $text)) return false;
        if (preg_match('/^\s*(capa|imagem|foto|banner|thumbnail)\s+do\s+(artigo|post|blog)/i', $text)) return false;
        return true;
    }
}
