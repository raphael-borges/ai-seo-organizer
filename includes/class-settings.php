<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_Settings
{
    const OPT        = 'ai_seo_organizer_settings';
    const LOG_OPT    = 'ai_seo_organizer_log';
    const META_DONE  = '_ai_seo_organizer_done';
    const META_RETRY = '_ai_seo_organizer_retry';
    const META_ERR   = '_ai_seo_organizer_last_error';
    const META_TRANSIENT     = '_ai_seo_organizer_transient_retry';
    const MAX_LOG    = 500;
    const MAX_RETRY  = 3;
    const MAX_TRANSIENT_RETRY = 20;

    // Metas de taxonomia (prefixo único para não colidir com post meta)
    const TAX_META_DONE      = '_ai_seo_tax_done';
    const TAX_META_RETRY     = '_ai_seo_tax_retry';
    const TAX_META_ERR       = '_ai_seo_tax_last_error';
    const TAX_META_TRANSIENT = '_ai_seo_tax_transient_retry';

    public static function default_context()
    {
        return <<<'TXT'
Zoox Smart Data — resumo corporativo

Sobre
- Empresa brasileira, a mais completa AI-Datatech do Brasil.
- CEO: Rafael de Albuquerque.
- Missão: levar valor e contribuir para o crescimento e a estratégia de milhares de empresas.
- Alma empreendedora, inovadora e disruptiva. Obcecados por resultados.

Linha do tempo
- 2010: criada como "Zoox Soluções em Conectividade".
- 2016: expansão para varejo e transporte.
- 2018: expansão internacional (+27 países, +1700 clientes).
- 2020: criação do Zoox Eye.
- 2024: eleita melhor plataforma de Dados e AI do Brasil.

Soluções
- Gestão de Wi-Fi.
- Zoox Eye (Dados e IA).
- Soluções de dados para diversos segmentos.

Tagline: "Transforme dados em motores de decisão."
TXT;
    }

    public static function defaults()
    {
        $presets = AI_SEO_Providers::presets();
        return array(
            'slots' => array(
                1 => array('enabled' => 1, 'type' => 'groq',     'api_key' => '', 'model' => $presets['groq']['model'],     'endpoint' => $presets['groq']['endpoint']),
                2 => array('enabled' => 1, 'type' => 'deepseek', 'api_key' => '', 'model' => $presets['deepseek']['model'], 'endpoint' => $presets['deepseek']['endpoint']),
            ),
            'context'      => self::default_context(),
            'delay_ms'     => 1200,
            'excerpt'      => 500,
            'json_mode'    => 1,
            'vision'       => 1,
            'do_focuskw'   => 1,
            'do_title'     => 1,
            'do_desc'      => 1,
            'do_images'    => 1,
            'do_category'  => 1,
            'rename'       => 0,
            'overwrite'    => 0,
            'post_types'   => array('post'),
            'seo_plugin'   => 'auto',
            'backlinks'          => array(),
            'backlinks_enabled'  => 1,
            'backlinks_auto'     => 0,
            // ── Taxonomias ──
            'taxonomies'        => array('category'),
            'tax_do_focuskw'    => 1,
            'tax_do_title'      => 1,
            'tax_do_desc'       => 1,
            'tax_overwrite'     => 0,
        );
    }

    public static function get_all()
    {
        $defaults = self::defaults();
        $saved = get_option(self::OPT, array());
        if (!is_array($saved)) $saved = array();

        if (!empty($saved['slots']) && is_array($saved['slots'])) {
            foreach ($saved['slots'] as $idx => $v) {
                if (isset($defaults['slots'][$idx]) && is_array($v)) {
                    $defaults['slots'][$idx] = array_merge($defaults['slots'][$idx], $v);
                }
            }
        }
        $fields = array(
            'context',
            'delay_ms',
            'excerpt',
            'json_mode',
            'vision',
            'do_focuskw',
            'do_title',
            'do_desc',
            'do_images',
            'do_category',
            'rename',
            'overwrite',
            'post_types',
            'seo_plugin',
            'backlinks',
            'backlinks_enabled',
            'backlinks_auto',
            'taxonomies',
            'tax_do_focuskw',
            'tax_do_title',
            'tax_do_desc',
            'tax_overwrite'
        );
        foreach ($fields as $f) {
            if (array_key_exists($f, $saved)) $defaults[$f] = $saved[$f];
        }
        if (!is_array($defaults['post_types']) || empty($defaults['post_types'])) {
            $defaults['post_types'] = array('post');
        }
        if (!is_array($defaults['backlinks'])) $defaults['backlinks'] = array();
        if (!is_array($defaults['taxonomies']) || empty($defaults['taxonomies'])) {
            $defaults['taxonomies'] = array('category');
        }
        return $defaults;
    }

    public static function get($key, $default = null)
    {
        $s = self::get_all();
        return array_key_exists($key, $s) ? $s[$key] : $default;
    }

    public static function save($data)
    {
        update_option(self::OPT, $data, false);
    }

    public static function collect_from_post()
    {
        $existing = self::get_all();
        $form     = sanitize_key($_POST['_ai_seo_form'] ?? '');
        $presets  = AI_SEO_Providers::presets();
        $out      = $existing;

        if ($form === 'options') {
            $out['context']     = sanitize_textarea_field(wp_unslash($_POST['context'] ?? ''));
            $out['delay_ms']    = max(0, (int) ($_POST['delay_ms'] ?? 1200));
            $out['excerpt']     = max(100, min(2000, (int) ($_POST['excerpt'] ?? 500)));
            $out['json_mode']   = !empty($_POST['json_mode'])   ? 1 : 0;
            $out['vision']      = !empty($_POST['vision'])      ? 1 : 0;
            $out['do_focuskw']  = !empty($_POST['do_focuskw'])  ? 1 : 0;
            $out['do_title']    = !empty($_POST['do_title'])    ? 1 : 0;
            $out['do_desc']     = !empty($_POST['do_desc'])     ? 1 : 0;
            $out['do_images']   = !empty($_POST['do_images'])   ? 1 : 0;
            $out['do_category'] = !empty($_POST['do_category']) ? 1 : 0;
            $out['rename']      = !empty($_POST['rename'])      ? 1 : 0;
            $out['overwrite']   = !empty($_POST['overwrite'])   ? 1 : 0;

            $seo_pref = sanitize_key($_POST['seo_plugin'] ?? 'auto');
            $out['seo_plugin'] = in_array($seo_pref, array('auto', 'yoast', 'rankmath'), true) ? $seo_pref : 'auto';

            $out['slots'] = array();
            $posted = isset($_POST['slots']) && is_array($_POST['slots']) ? $_POST['slots'] : array();
            for ($i = 1; $i <= 2; $i++) {
                $sv = isset($posted[$i]) && is_array($posted[$i]) ? $posted[$i] : array();
                $type = sanitize_text_field(wp_unslash($sv['type'] ?? 'groq'));
                if (!isset($presets[$type])) $type = 'groq';
                $out['slots'][$i] = array(
                    'enabled'  => !empty($sv['enabled']) ? 1 : 0,
                    'type'     => $type,
                    'api_key'  => sanitize_text_field(wp_unslash($sv['api_key'] ?? '')),
                    'model'    => sanitize_text_field(wp_unslash($sv['model'] ?? '')) ?: $presets[$type]['model'],
                    'endpoint' => sanitize_text_field(wp_unslash($sv['endpoint'] ?? '')) ?: $presets[$type]['endpoint'],
                );
            }
        } elseif ($form === 'optimization') {
            $valid = array_keys(self::get_public_post_types());
            $posted_types = isset($_POST['post_types']) && is_array($_POST['post_types'])
                ? $_POST['post_types'] : array();
            $out['post_types'] = array();
            foreach ($posted_types as $pt) {
                $pt = sanitize_key($pt);
                if (in_array($pt, $valid, true)) $out['post_types'][] = $pt;
            }
            if (empty($out['post_types'])) $out['post_types'] = array('post');
        } elseif ($form === 'backlinks') {
            $out['backlinks_enabled'] = !empty($_POST['backlinks_enabled']) ? 1 : 0;
            $out['backlinks_auto']    = !empty($_POST['backlinks_auto'])    ? 1 : 0;
            $out['backlinks']         = AI_SEO_Backlinks::sanitize_rules_from_post();
        } elseif ($form === 'taxonomies') {
            $out['tax_do_focuskw'] = !empty($_POST['tax_do_focuskw']) ? 1 : 0;
            $out['tax_do_title']   = !empty($_POST['tax_do_title'])   ? 1 : 0;
            $out['tax_do_desc']    = !empty($_POST['tax_do_desc'])    ? 1 : 0;
            $out['tax_overwrite']  = !empty($_POST['tax_overwrite'])  ? 1 : 0;

            $valid = array_keys(self::get_public_taxonomies());
            $posted_tax = isset($_POST['taxonomies']) && is_array($_POST['taxonomies'])
                ? $_POST['taxonomies'] : array();
            $out['taxonomies'] = array();
            foreach ($posted_tax as $tx) {
                $tx = sanitize_key($tx);
                if (in_array($tx, $valid, true)) $out['taxonomies'][] = $tx;
            }
            if (empty($out['taxonomies'])) $out['taxonomies'] = array('category');
        }

        return $out;
    }

    public static function get_public_post_types()
    {
        $types = get_post_types(array('public' => true), 'objects');
        $out = array();
        foreach ($types as $slug => $obj) {
            if ($slug === 'attachment') continue;
            $out[$slug] = array(
                'slug'     => $slug,
                'label'    => $obj->labels->name,
                'singular' => $obj->labels->singular_name,
            );
        }
        return $out;
    }

    public static function selected_post_types()
    {
        $s = self::get_all();
        $all = array_keys(self::get_public_post_types());
        $picked = array_values(array_intersect((array) $s['post_types'], $all));
        return empty($picked) ? array('post') : $picked;
    }

    public static function get_public_taxonomies()
    {
        $taxes = get_taxonomies(array('public' => true), 'objects');
        $out = array();
        foreach ($taxes as $slug => $obj) {
            if ($slug === 'post_format' || $slug === 'nav_menu' || $slug === 'link_category') continue;
            $out[$slug] = array(
                'slug'     => $slug,
                'label'    => $obj->labels->name,
                'singular' => $obj->labels->singular_name,
            );
        }
        return $out;
    }

    public static function selected_taxonomies()
    {
        $s = self::get_all();
        $all = array_keys(self::get_public_taxonomies());
        $picked = array_values(array_intersect((array) $s['taxonomies'], $all));
        return empty($picked) ? array('category') : $picked;
    }
}
