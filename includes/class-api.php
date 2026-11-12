<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_API
{
    public static function call_single($messages, $p, $opts = array())
    {
        if (empty($p['api_key'])) return new WP_Error('no_key', 'API key vazia.');
        if (empty($p['endpoint']) || empty($p['model'])) return new WP_Error('no_cfg', 'Endpoint/modelo vazios.');

        $body = array(
            'model'       => $p['model'],
            'messages'    => $messages,
            'temperature' => $opts['temperature'] ?? 0.4,
            'max_tokens'  => $opts['max_tokens'] ?? 900,
        );
        if (!empty($opts['json_mode'])) $body['response_format'] = array('type' => 'json_object');

        $res = wp_remote_post($p['endpoint'], array(
            'timeout' => $opts['timeout'] ?? 60,
            'headers' => array('Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $p['api_key']),
            'body'    => wp_json_encode($body),
        ));
        if (is_wp_error($res)) return $res;

        $code = wp_remote_retrieve_response_code($res);
        $raw  = wp_remote_retrieve_body($res);

        // ── 429: rate limit ────────────────────────────────────────
        if ($code === 429) {
            $retry_after = 15;
            $header_val  = wp_remote_retrieve_header($res, 'retry-after');
            if ($header_val !== '' && is_numeric($header_val)) {
                $retry_after = max(1, (int) $header_val);
            } elseif (preg_match('/try again in\s*([\d.]+)\s*s/i', $raw, $m)) {
                $retry_after = max(1, (int) ceil((float) $m[1]));
            } elseif (preg_match('/retry after[^0-9]*([\d.]+)/i', $raw, $m)) {
                $retry_after = max(1, (int) ceil((float) $m[1]));
            }
            $retry_after = min($retry_after, 60);
            return new WP_Error(
                'rate_limit',
                "HTTP 429: rate limit (retry em {$retry_after}s)",
                array('retry_after' => $retry_after, 'raw' => mb_substr($raw, 0, 260))
            );
        }

        if ($code !== 200) {
            return new WP_Error('http_' . $code, "HTTP $code: " . mb_substr($raw, 0, 260));
        }

        $json = json_decode($raw, true);
        if (!isset($json['choices'][0]['message']['content'])) {
            return new WP_Error('no_content', 'Sem content: ' . mb_substr($raw, 0, 150));
        }
        $content = $json['choices'][0]['message']['content'];
        if (is_array($content)) {
            $parts = array();
            foreach ($content as $part) {
                if (isset($part['text'])) $parts[] = $part['text'];
            }
            $content = implode("\n", $parts);
        }
        return array(
            'content' => trim((string) $content),
            'tokens'  => isset($json['usage']['total_tokens']) ? (int) $json['usage']['total_tokens'] : 0,
        );
    }

    public static function parse_json($content)
    {
        $content = trim((string) $content);
        if ($content === '') return null;
        $content = preg_replace('/^```(?:json)?\s*/i', '', $content);
        $content = preg_replace('/\s*```$/i', '', $content);
        $content = trim($content);
        $data = json_decode($content, true);
        if (is_array($data)) return $data;
        $start = strpos($content, '{');
        if ($start === false) return null;
        $depth = 0;
        $in_str = false;
        $esc = false;
        $len = strlen($content);
        for ($i = $start; $i < $len; $i++) {
            $ch = $content[$i];
            if ($in_str) {
                if ($esc) {
                    $esc = false;
                    continue;
                }
                if ($ch === '\\') {
                    $esc = true;
                    continue;
                }
                if ($ch === '"') $in_str = false;
                continue;
            }
            if ($ch === '"') {
                $in_str = true;
                continue;
            }
            if ($ch === '{') {
                $depth++;
                continue;
            }
            if ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    $candidate = substr($content, $start, $i - $start + 1);
                    $data = json_decode($candidate, true);
                    return is_array($data) ? $data : null;
                }
            }
        }
        return null;
    }

    public static function call_with_fallback($prompt, $s, $vision_images = array())
    {
        $providers = AI_SEO_Providers::get_ordered_providers();
        if (empty($providers)) return new WP_Error('no_key', 'Nenhum provedor configurado/ativo.');

        $sys = 'You are an SEO assistant with VISION. When images are attached, LOOK at each one and describe what you SEE. Never say "capa do artigo". Return ONLY valid JSON.';
        $errors = array();
        $max_retry_after = 0;

        foreach ($providers as $p) {
            $supports_vision = AI_SEO_Providers::model_supports_vision($p['model']);
            $use_vision = $supports_vision && !empty($vision_images);

            $user_content = $prompt;
            if ($use_vision) {
                $user_content = array(array('type' => 'text', 'text' => $prompt));
                foreach ($vision_images as $vi) {
                    $user_content[] = array('type' => 'image_url', 'image_url' => array('url' => $vi['data_url']));
                }
            }
            $messages = array(
                array('role' => 'system', 'content' => $sys),
                array('role' => 'user',   'content' => $user_content),
            );
            $attempts = array(!empty($s['json_mode']));
            if (!empty($s['json_mode'])) $attempts[] = false;
            $provider_failed = false;
            $last_err = '';

            foreach ($attempts as $try_idx => $use_json) {
                $res = self::call_single($messages, $p, array(
                    'json_mode'   => $use_json,
                    'max_tokens'  => 900,
                    'temperature' => 0.4,
                    'timeout'     => 60,
                ));

                if (is_wp_error($res)) {
                    $last_err = $res->get_error_message();
                    $err_data = $res->get_error_data();
                    if (is_array($err_data) && !empty($err_data['retry_after'])) {
                        $max_retry_after = max($max_retry_after, (int) $err_data['retry_after']);
                    }

                    $is_json_err = (stripos($last_err, 'json_validate_failed') !== false || stripos($last_err, 'Failed to validate JSON') !== false);
                    if ($is_json_err && $try_idx === 0 && !empty($s['json_mode'])) continue;

                    $is_vision_err = (stripos($last_err, 'image') !== false || stripos($last_err, 'vision') !== false || stripos($last_err, 'multimodal') !== false);
                    if ($is_vision_err && $use_vision) {
                        $messages[1]['content'] = $prompt;
                        $use_vision = false;
                        continue;
                    }
                    // 429 / rate limit: não tenta o fallback no mesmo segundo — retorna já
                    if ($res->get_error_code() === 'rate_limit') {
                        $provider_failed = true;
                        break;
                    }
                    $provider_failed = true;
                    break;
                }

                $data = self::parse_json($res['content']);
                if ($data === null) {
                    $last_err = 'JSON inválido: ' . mb_substr($res['content'], 0, 120);
                    if ($try_idx === 0 && !empty($s['json_mode'])) continue;
                    $provider_failed = true;
                    break;
                }

                if (!empty($errors)) AI_SEO_Logger::log('fallback_ok', 0, 'Fallback para ' . $p['provider'], 0);
                return array(
                    'data'     => $data,
                    'tokens'   => $res['tokens'],
                    'provider' => $p['provider'],
                    'vision'   => $use_vision,
                );
            }

            if ($provider_failed) {
                $errors[] = $p['provider'] . ' (' . $p['model'] . '): ' . $last_err;
                AI_SEO_Logger::log('provider_fail', 0, $p['provider'] . ': ' . mb_substr($last_err, 0, 180), 0);
                // Se foi rate limit, para o loop — tentar outro provider agora pode piorar
                if ($max_retry_after > 0) break;
            }
        }

        $err_data = $max_retry_after > 0 ? array('retry_after' => $max_retry_after) : array();
        return new WP_Error('all_failed', 'Todos falharam → ' . implode(' | ', $errors), $err_data);
    }

    public static function test_provider($p)
    {
        $messages = array(
            array('role' => 'system', 'content' => 'Return only JSON: {"ok":true}.'),
            array('role' => 'user',   'content' => 'Say ok.'),
        );
        $res = self::call_single($messages, $p, array('json_mode' => true, 'max_tokens' => 50, 'temperature' => 0.1, 'timeout' => 20));
        if (!is_wp_error($res)) return $res;
        $err = $res->get_error_message();
        if (stripos($err, 'json') !== false) {
            $res2 = self::call_single($messages, $p, array('json_mode' => false, 'max_tokens' => 50, 'temperature' => 0.1, 'timeout' => 20));
            if (!is_wp_error($res2)) return $res2;
            return new WP_Error('json_mode_unsupported', $err . ' (sem JSON: ' . $res2->get_error_message() . ')');
        }
        return $res;
    }
}
