<?php
if (!defined('ABSPATH')) exit;

abstract class AI_SEO_Adapter
{
    abstract public function get_name();
    abstract public function get_focus_keyword($post_id);
    abstract public function set_focus_keyword($post_id, $value);
    abstract public function get_meta_title($post_id);
    abstract public function set_meta_title($post_id, $value);
    abstract public function get_meta_description($post_id);
    abstract public function set_meta_description($post_id, $value);
}

class AI_SEO_Yoast_Adapter extends AI_SEO_Adapter
{
    public function get_name()
    {
        return 'Yoast SEO';
    }
    public function get_focus_keyword($post_id)
    {
        return (string) get_post_meta($post_id, '_yoast_wpseo_focuskw', true);
    }
    public function get_meta_title($post_id)
    {
        return (string) get_post_meta($post_id, '_yoast_wpseo_title', true);
    }
    public function get_meta_description($post_id)
    {
        return (string) get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
    }
    public function set_focus_keyword($post_id, $v)
    {
        update_post_meta($post_id, '_yoast_wpseo_focuskw', sanitize_text_field($v));
    }
    public function set_meta_title($post_id, $v)
    {
        update_post_meta($post_id, '_yoast_wpseo_title', sanitize_text_field($v));
    }
    public function set_meta_description($post_id, $v)
    {
        update_post_meta($post_id, '_yoast_wpseo_metadesc', sanitize_textarea_field($v));
    }
}

class AI_SEO_RankMath_Adapter extends AI_SEO_Adapter
{
    public function get_name()
    {
        return 'Rank Math';
    }
    public function get_focus_keyword($post_id)
    {
        $v = (string) get_post_meta($post_id, 'rank_math_focus_keyword', true);
        if ($v === '') return '';
        $parts = array_filter(array_map('trim', explode(',', $v)));
        return $parts ? (string) reset($parts) : '';
    }
    public function get_meta_title($post_id)
    {
        return (string) get_post_meta($post_id, 'rank_math_title', true);
    }
    public function get_meta_description($post_id)
    {
        return (string) get_post_meta($post_id, 'rank_math_description', true);
    }
    public function set_focus_keyword($post_id, $v)
    {
        update_post_meta($post_id, 'rank_math_focus_keyword', sanitize_text_field($v));
    }
    public function set_meta_title($post_id, $v)
    {
        update_post_meta($post_id, 'rank_math_title', sanitize_text_field($v));
    }
    public function set_meta_description($post_id, $v)
    {
        update_post_meta($post_id, 'rank_math_description', sanitize_textarea_field($v));
    }
}

class AI_SEO_Detector
{
    public static function is_rankmath_active()
    {
        return defined('RANK_MATH_VERSION') || class_exists('RankMath') || class_exists('RankMath\\Helper');
    }

    public static function is_yoast_active()
    {
        return defined('WPSEO_VERSION') || class_exists('WPSEO_Options') || class_exists('WPSEO_Admin');
    }

    public static function get($preference = 'auto')
    {
        if ($preference === 'rankmath') return new AI_SEO_RankMath_Adapter();
        if ($preference === 'yoast')    return new AI_SEO_Yoast_Adapter();
        if (self::is_rankmath_active()) return new AI_SEO_RankMath_Adapter();
        if (self::is_yoast_active())    return new AI_SEO_Yoast_Adapter();
        return new AI_SEO_Yoast_Adapter();
    }

    public static function detected()
    {
        if (self::is_rankmath_active() && self::is_yoast_active()) return 'Ambos (Rank Math tem prioridade)';
        if (self::is_rankmath_active()) return 'Rank Math';
        if (self::is_yoast_active())    return 'Yoast SEO';
        return 'Nenhum detectado';
    }
}

// ═══════════════ TAXONOMY ADAPTERS ═══════════════
abstract class AI_SEO_Tax_Adapter
{
    abstract public function get_name();
    abstract public function get_focus_keyword($term_id, $taxonomy);
    abstract public function set_focus_keyword($term_id, $taxonomy, $value);
    abstract public function get_meta_title($term_id, $taxonomy);
    abstract public function set_meta_title($term_id, $taxonomy, $value);
    abstract public function get_meta_description($term_id, $taxonomy);
    abstract public function set_meta_description($term_id, $taxonomy, $value);
}

class AI_SEO_Yoast_Tax_Adapter extends AI_SEO_Tax_Adapter
{
    public function get_name()
    {
        return 'Yoast SEO';
    }

    private function get_all($taxonomy)
    {
        $all = get_option('wpseo_taxonomy_meta', array());
        return isset($all[$taxonomy]) && is_array($all[$taxonomy]) ? $all[$taxonomy] : array();
    }

    public function get_focus_keyword($term_id, $taxonomy)
    {
        $m = $this->get_all($taxonomy);
        return isset($m[$term_id]['wpseo_focuskw']) ? (string) $m[$term_id]['wpseo_focuskw'] : '';
    }
    public function get_meta_title($term_id, $taxonomy)
    {
        $m = $this->get_all($taxonomy);
        return isset($m[$term_id]['wpseo_title']) ? (string) $m[$term_id]['wpseo_title'] : '';
    }
    public function get_meta_description($term_id, $taxonomy)
    {
        $m = $this->get_all($taxonomy);
        return isset($m[$term_id]['wpseo_desc']) ? (string) $m[$term_id]['wpseo_desc'] : '';
    }

    private function set_field($term_id, $taxonomy, $field, $value)
    {
        $all = get_option('wpseo_taxonomy_meta', array());
        if (!is_array($all)) $all = array();
        if (!isset($all[$taxonomy]) || !is_array($all[$taxonomy])) $all[$taxonomy] = array();
        if (!isset($all[$taxonomy][$term_id]) || !is_array($all[$taxonomy][$term_id])) $all[$taxonomy][$term_id] = array();
        $all[$taxonomy][$term_id][$field] = $value;
        update_option('wpseo_taxonomy_meta', $all, false);
    }

    public function set_focus_keyword($term_id, $taxonomy, $v)
    {
        $this->set_field($term_id, $taxonomy, 'wpseo_focuskw', sanitize_text_field($v));
    }
    public function set_meta_title($term_id, $taxonomy, $v)
    {
        $this->set_field($term_id, $taxonomy, 'wpseo_title',   sanitize_text_field($v));
    }
    public function set_meta_description($term_id, $taxonomy, $v)
    {
        $this->set_field($term_id, $taxonomy, 'wpseo_desc',    sanitize_textarea_field($v));
    }
}

class AI_SEO_RankMath_Tax_Adapter extends AI_SEO_Tax_Adapter
{
    public function get_name()
    {
        return 'Rank Math';
    }
    public function get_focus_keyword($term_id, $taxonomy)
    {
        $v = (string) get_term_meta($term_id, 'rank_math_focus_keyword', true);
        if ($v === '') return '';
        $parts = array_filter(array_map('trim', explode(',', $v)));
        return $parts ? (string) reset($parts) : '';
    }
    public function get_meta_title($term_id, $taxonomy)
    {
        return (string) get_term_meta($term_id, 'rank_math_title', true);
    }
    public function get_meta_description($term_id, $taxonomy)
    {
        return (string) get_term_meta($term_id, 'rank_math_description', true);
    }
    public function set_focus_keyword($term_id, $taxonomy, $v)
    {
        update_term_meta($term_id, 'rank_math_focus_keyword', sanitize_text_field($v));
    }
    public function set_meta_title($term_id, $taxonomy, $v)
    {
        update_term_meta($term_id, 'rank_math_title', sanitize_text_field($v));
    }
    public function set_meta_description($term_id, $taxonomy, $v)
    {
        update_term_meta($term_id, 'rank_math_description', sanitize_textarea_field($v));
    }
}

class AI_SEO_Tax_Detector
{
    public static function get($preference = 'auto')
    {
        if ($preference === 'rankmath') return new AI_SEO_RankMath_Tax_Adapter();
        if ($preference === 'yoast')    return new AI_SEO_Yoast_Tax_Adapter();
        if (AI_SEO_Detector::is_rankmath_active()) return new AI_SEO_RankMath_Tax_Adapter();
        if (AI_SEO_Detector::is_yoast_active())    return new AI_SEO_Yoast_Tax_Adapter();
        return new AI_SEO_Yoast_Tax_Adapter();
    }
}
