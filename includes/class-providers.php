<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_Providers
{
    public static function presets()
    {
        return array(
            'groq' => array(
                'label'    => 'Groq (FREE)',
                'endpoint' => 'https://api.groq.com/openai/v1/chat/completions',
                'model'    => 'meta-llama/llama-4-scout-17b-16e-instruct',
                'note'     => 'Key grátis em console.groq.com/keys. Para VISION use meta-llama/llama-4-scout-17b-16e-instruct.',
            ),
            'deepseek' => array(
                'label'    => 'DeepSeek',
                'endpoint' => 'https://api.deepseek.com/v1/chat/completions',
                'model'    => 'deepseek-chat',
                'note'     => 'Key em platform.deepseek.com/api_keys. Sem vision.',
            ),
            'openai' => array(
                'label'    => 'OpenAI',
                'endpoint' => 'https://api.openai.com/v1/chat/completions',
                'model'    => 'gpt-4o-mini',
                'note'     => 'platform.openai.com/api-keys. gpt-4o-mini é barato e aceita VISION.',
            ),
            'openrouter' => array(
                'label'    => 'OpenRouter',
                'endpoint' => 'https://openrouter.ai/api/v1/chat/completions',
                'model'    => 'meta-llama/llama-3.3-70b-instruct:free',
                'note'     => 'openrouter.ai/keys — use "Buscar modelos".',
            ),
        );
    }

    public static function model_supports_vision($model)
    {
        $model = strtolower((string) $model);
        if ($model === '') return false;
        $known = array(
            'meta-llama/llama-4-scout-17b-16e-instruct',
            'meta-llama/llama-4-maverick-17b-128e-instruct',
            'qwen/qwen2.5-vl-72b-instruct',
            'qwen/qwen2-vl-72b-instruct',
            'gpt-4o-mini','gpt-4o','gpt-4.1-mini','gpt-4.1','gpt-4-turbo','gpt-4-vision-preview',
        );
        foreach ($known as $k) {
            if ($model === $k || strpos($model, $k) !== false) return true;
        }
        return (bool) preg_match('/(llama-4|vision|qwen.*vl|gpt-4o|gpt-4\.1|claude-3|claude-4|pixtral)/i', $model);
    }

    public static function get_ordered_providers()
    {
        $s = AI_SEO_Settings::get_all();
        $presets = self::presets();
        $list = array();
        for ($i = 1; $i <= 2; $i++) {
            $slot = $s['slots'][$i] ?? null;
            if (!$slot || empty($slot['enabled']) || empty($slot['api_key'])) continue;
            $type = $slot['type'] ?? 'groq';
            if (!isset($presets[$type])) continue;
            $list[] = array(
                'slot'     => $i,
                'provider' => $type,
                'api_key'  => $slot['api_key'],
                'model'    => $slot['model'] ?: $presets[$type]['model'],
                'endpoint' => $slot['endpoint'] ?: $presets[$type]['endpoint'],
            );
        }
        return $list;
    }

    public static function list_models($p)
    {
        if (empty($p['api_key']))  return new WP_Error('no_key', 'API key vazia.');
        if (empty($p['endpoint'])) return new WP_Error('no_cfg', 'Endpoint vazio.');
        $base = preg_replace('#/chat/completions/?$#', '', $p['endpoint']);
        if ($base === $p['endpoint']) $base = rtrim($p['endpoint'], '/');
        $url = $base . '/models';
        $res = wp_remote_get($url, array(
            'timeout' => 20,
            'headers' => array('Authorization' => 'Bearer ' . $p['api_key'], 'Accept' => 'application/json'),
        ));
        if (is_wp_error($res)) return $res;
        $code = wp_remote_retrieve_response_code($res);
        $raw  = wp_remote_retrieve_body($res);
        if ($code !== 200) return new WP_Error('http_' . $code, "HTTP $code em $url — " . mb_substr($raw, 0, 240));
        $json = json_decode($raw, true);
        if (!isset($json['data']) || !is_array($json['data'])) return new WP_Error('bad_response', 'Resposta inesperada.');
        $models = array();
        foreach ($json['data'] as $m) {
            if (!empty($m['id'])) $models[] = (string) $m['id'];
        }
        $models = array_values(array_unique($models));
        sort($models);
        return $models;
    }

    public static function ajax_list_models()
    {
        check_ajax_referer('ai_seo_admin', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Sem permissão.');
        $endpoint = sanitize_text_field(wp_unslash($_POST['endpoint'] ?? ''));
        $api_key  = sanitize_text_field(wp_unslash($_POST['api_key'] ?? ''));
        if ($api_key === '')  wp_send_json_error('Cole a API key antes de buscar.');
        if ($endpoint === '') wp_send_json_error('Endpoint vazio.');
        $models = self::list_models(array('endpoint' => $endpoint, 'api_key' => $api_key));
        if (is_wp_error($models)) wp_send_json_error($models->get_error_message());
        if (empty($models)) wp_send_json_error('A API não retornou nenhum modelo.');
        $with_vision = array();
        foreach ($models as $m) {
            if (self::model_supports_vision($m)) $with_vision[] = $m;
        }
        wp_send_json_success(array('models' => $models, 'vision_models' => $with_vision));
    }
}
