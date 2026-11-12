<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_Admin
{
    public static function add_menu()
    {
        add_management_page('AI SEO Organizer', 'AI SEO', 'manage_options', 'ai-seo-organizer', array(__CLASS__, 'admin_page'));
    }

    public static function enqueue_assets($hook)
    {
        if (strpos($hook, 'ai-seo-organizer') === false) return;
        wp_enqueue_style('ai-seo-admin', AI_SEO_ORG_URL . 'assets/admin.css', array(), AI_SEO_ORG_VERSION);
        wp_enqueue_script('ai-seo-admin', AI_SEO_ORG_URL . 'assets/admin.js', array(), AI_SEO_ORG_VERSION, true);

        $presets = AI_SEO_Providers::presets();
        $pdata = array();
        foreach ($presets as $k => $p) {
            $pdata[$k] = array('model' => $p['model'], 'endpoint' => $p['endpoint']);
        }

        $pt_list = array();
        foreach (AI_SEO_Settings::get_public_post_types() as $slug => $info) {
            $pt_list[] = array('slug' => $slug, 'label' => $info['label']);
        }

        $initial_tab = 'options';
        $valid_tabs = array('options', 'optimization', 'backlinks', 'taxonomies');
        if (!empty($_POST['_ai_seo_form']) && in_array($_POST['_ai_seo_form'], $valid_tabs, true)) {
            $initial_tab = sanitize_key($_POST['_ai_seo_form']);
        }

        wp_localize_script('ai-seo-admin', 'AISEO', array(
            'ajaxUrl'        => admin_url('admin-ajax.php'),
            'adminNonce'     => wp_create_nonce('ai_seo_admin'),
            'batchNonce'     => wp_create_nonce('ai_seo_batch'),
            'backlinksNonce' => wp_create_nonce('ai_seo_backlinks_batch'),
            'taxBatchNonce'  => wp_create_nonce('ai_seo_tax_batch'),
            'presets'        => $pdata,
            'postTypes'      => $pt_list,
            'initialTab'     => $initial_tab,
        ));
    }

    private static function handle_actions(&$test_results, &$single_result)
    {
        $test_results  = array();
        $single_result = null;
        if (empty($_POST)) return;
        if (!check_admin_referer('ai_seo_admin')) return;

        if (isset($_POST['save_settings'])) {
            AI_SEO_Settings::save(AI_SEO_Settings::collect_from_post());
            $form = sanitize_key($_POST['_ai_seo_form'] ?? '');
            if ($form === 'optimization')   $label = 'Seleção de post types salva.';
            elseif ($form === 'backlinks')  $label = 'Regras de backlinks salvas.';
            elseif ($form === 'taxonomies') $label = 'Configuração de taxonomias salva.';
            else                            $label = 'Opções salvas.';
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($label) . '</p></div>';
        }
        if (isset($_POST['test_slot'])) {
            $presets = AI_SEO_Providers::presets();
            $s = AI_SEO_Settings::get_all();
            $i = (int) $_POST['test_slot'];
            if (isset($s['slots'][$i])) {
                $slot = $s['slots'][$i];
                $type = $slot['type'] ?? 'groq';
                $p = array(
                    'provider' => $type,
                    'api_key'  => $slot['api_key'],
                    'model'    => $slot['model'] ?: $presets[$type]['model'],
                    'endpoint' => $slot['endpoint'] ?: $presets[$type]['endpoint'],
                );
                $test_results[$i] = AI_SEO_API::test_provider($p);
            }
        }
        if (isset($_POST['clear_log'])) {
            $scope = sanitize_key($_POST['log_scope'] ?? '');
            if ($scope === 'tax' || $scope === 'posts') {
                AI_SEO_Logger::clear_log_by_scope($scope);
                $msg = $scope === 'tax' ? 'Log de taxonomias limpo.' : 'Log de posts limpo.';
            } else {
                delete_option(AI_SEO_Settings::LOG_OPT);
                $msg = 'Log limpo.';
            }
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($msg) . '</p></div>';
        }
        if (isset($_POST['retry_failed'])) {
            $n = AI_SEO_Batch::retry_failed();
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($n . ' post(s) voltaram para a fila.') . '</p></div>';
        }
        if (isset($_POST['tax_retry_failed'])) {
            $n = AI_SEO_Taxonomy_Batch::retry_failed();
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($n . ' termo(s) voltaram para a fila.') . '</p></div>';
        }
        if (isset($_POST['reset_all'])) {
            AI_SEO_Logger::reset_all();
            echo '<div class="notice notice-success is-dismissible"><p>Reset completo.</p></div>';
        }
        if (isset($_POST['preview_post']))    $single_result = AI_SEO_Processor::process_post((int) ($_POST['post_id_input'] ?? 0), true);
        if (isset($_POST['run_post']))        $single_result = AI_SEO_Processor::process_post((int) ($_POST['post_id_input'] ?? 0), false);
        if (isset($_POST['preview_term']))    $single_result = AI_SEO_Taxonomy_Processor::process_term((int) ($_POST['term_id_input'] ?? 0), sanitize_key($_POST['term_taxonomy_input'] ?? 'category'), true);
        if (isset($_POST['run_term']))        $single_result = AI_SEO_Taxonomy_Processor::process_term((int) ($_POST['term_id_input'] ?? 0), sanitize_key($_POST['term_taxonomy_input'] ?? 'category'), false);
    }

    public static function admin_page()
    {
        if (!current_user_can('manage_options')) return;

        $test_results  = array();
        $single_result = null;
        self::handle_actions($test_results, $single_result);

        $s = AI_SEO_Settings::get_all();
        $stats = AI_SEO_Batch::get_stats();
        $tax_stats = AI_SEO_Taxonomy_Batch::get_stats();
        $log = get_option(AI_SEO_Settings::LOG_OPT, array());
        if (!is_array($log)) $log = array();
        $active_providers = AI_SEO_Providers::get_ordered_providers();
        $presets = AI_SEO_Providers::presets();
        $post_types_all = AI_SEO_Settings::get_public_post_types();
        $taxonomies_all = AI_SEO_Settings::get_public_taxonomies();

        $has_any_provider = !empty($active_providers);
        $vision_providers = array();
        foreach ($active_providers as $p) {
            if (AI_SEO_Providers::model_supports_vision($p['model'])) $vision_providers[] = $p['provider'];
        }
        $has_vision = !empty($vision_providers);
        $seo_active = AI_SEO_Detector::detected();
?>
        <div class="wrap ai-seo-wrap">
            <h1>AI SEO Organizer <small style="font-size:12px;color:#666">v<?php echo esc_html(AI_SEO_ORG_VERSION); ?></small></h1>
            <p>Multi-provedor com fallback e vision. SEO detectado: <strong><?php echo esc_html($seo_active); ?></strong></p>

            <div class="ai-seo-stats">
                <div><strong>Provedores:</strong> <?php echo esc_html(count($active_providers)); ?></div>
                <div><strong>Vision:</strong> <?php echo esc_html(count($vision_providers)); ?></div>
                <div><strong>Posts pub.:</strong> <?php echo esc_html($stats['total']); ?></div>
                <div><strong>Posts feitos:</strong> <?php echo esc_html($stats['done']); ?></div>
                <div><strong>Posts pend.:</strong> <?php echo esc_html($stats['pending']); ?></div>
                <div><strong>Tax total:</strong> <?php echo esc_html($tax_stats['total']); ?></div>
                <div><strong>Tax feitos:</strong> <?php echo esc_html($tax_stats['done']); ?></div>
                <div><strong>Tax pend.:</strong> <?php echo esc_html($tax_stats['pending']); ?></div>
                <div><strong>Tokens:</strong> <?php echo esc_html(number_format_i18n($stats['tokens'])); ?></div>
            </div>

            <?php if (!empty($s['vision']) && !$has_vision && $has_any_provider) : ?>
                <div class="notice notice-warning">
                    <p><strong>⚠ Vision ligado, mas nenhum provedor ativo suporta imagens.</strong> Use <code>meta-llama/llama-4-scout-17b-16e-instruct</code> ou <code>gpt-4o-mini</code>.</p>
                </div>
            <?php endif; ?>

            <h2 class="nav-tab-wrapper ai-seo-tabs">
                <a href="#ai-seo-tab-options" class="nav-tab" data-tab="options">⚙️ Opções</a>
                <a href="#ai-seo-tab-optimization" class="nav-tab" data-tab="optimization">⚡ Otimização</a>
                <a href="#ai-seo-tab-taxonomies" class="nav-tab" data-tab="taxonomies">🏷️ Taxonomias</a>
                <a href="#ai-seo-tab-backlinks" class="nav-tab" data-tab="backlinks">🔗 Backlinks</a>
            </h2>

            <div id="ai-seo-tab-options" class="ai-seo-tab-panel" style="display:none">
                <form method="post">
                    <?php wp_nonce_field('ai_seo_admin'); ?>
                    <input type="hidden" name="_ai_seo_form" value="options">
                    <?php self::render_providers($s, $presets, $test_results); ?>
                    <?php self::render_context($s); ?>
                    <?php self::render_options($s); ?>
                    <p><button class="button button-primary" name="save_settings" value="1">Salvar opções</button></p>
                </form>
            </div>

            <div id="ai-seo-tab-optimization" class="ai-seo-tab-panel" style="display:none">
                <form method="post">
                    <?php wp_nonce_field('ai_seo_admin'); ?>
                    <input type="hidden" name="_ai_seo_form" value="optimization">
                    <?php self::render_post_types($s, $post_types_all); ?>
                    <p><button class="button button-primary" name="save_settings" value="1">Salvar seleção</button></p>
                </form>

                <?php self::render_tester($single_result); ?>
                <?php self::render_batch($has_any_provider, $stats); ?>
                <?php self::render_log($log, 'posts'); ?>
                <?php self::render_reset(); ?>
            </div>

            <div id="ai-seo-tab-taxonomies" class="ai-seo-tab-panel" style="display:none">
                <form method="post">
                    <?php wp_nonce_field('ai_seo_admin'); ?>
                    <input type="hidden" name="_ai_seo_form" value="taxonomies">
                    <?php self::render_taxonomy_options($s, $taxonomies_all); ?>
                    <p><button class="button button-primary" name="save_settings" value="1">Salvar configuração</button></p>
                </form>

                <?php self::render_tax_tester($single_result, $s); ?>
                <?php self::render_tax_batch($has_any_provider, $tax_stats); ?>
                <?php self::render_tax_reset(); ?>
                <?php self::render_log($log, 'tax'); ?>
            </div>

            <div id="ai-seo-tab-backlinks" class="ai-seo-tab-panel" style="display:none">
                <?php self::render_backlinks($s, $post_types_all); ?>
            </div>
        </div>
    <?php
    }

    // ═══════════════ TAXONOMIAS ═══════════════
    private static function render_taxonomy_options($s, $all)
    {
        $selected = (array) $s['taxonomies'];
    ?>
        <h2>1. Taxonomias a otimizar</h2>
        <p>Escolha quais taxonomias (categorias, tags, CPT tax) terão meta title, meta description e focus keyword gerados.</p>
        <div class="ai-seo-pt-list">
            <?php foreach ($all as $slug => $info) : ?>
                <label class="ai-seo-pt-item">
                    <input type="checkbox" name="taxonomies[]" value="<?php echo esc_attr($slug); ?>" <?php checked(in_array($slug, $selected, true)); ?>>
                    <strong><?php echo esc_html($info['label']); ?></strong>
                    <code><?php echo esc_html($slug); ?></code>
                </label>
            <?php endforeach; ?>
        </div>

        <h2 style="margin-top:24px">2. O que preencher</h2>
        <table class="form-table">
            <tr>
                <th>Campos</th>
                <td>
                    <label><input type="checkbox" name="tax_do_focuskw" value="1" <?php checked(!empty($s['tax_do_focuskw'])); ?>> Focus keyword</label><br>
                    <label><input type="checkbox" name="tax_do_title" value="1" <?php checked(!empty($s['tax_do_title'])); ?>> Meta title</label><br>
                    <label><input type="checkbox" name="tax_do_desc" value="1" <?php checked(!empty($s['tax_do_desc'])); ?>> Meta description</label>
                </td>
            </tr>
            <tr>
                <th>Avançado</th>
                <td>
                    <label><input type="checkbox" name="tax_overwrite" value="1" <?php checked(!empty($s['tax_overwrite'])); ?>> Sobrescrever valores existentes</label>
                </td>
            </tr>
        </table>
    <?php
    }

    private static function render_tax_tester($single_result, $s)
    {
        $taxes = AI_SEO_Settings::selected_taxonomies();
    ?>
        <h2>3. Testar / aplicar em um termo</h2>
        <form method="post">
            <?php wp_nonce_field('ai_seo_admin'); ?>
            <input type="hidden" name="_ai_seo_form" value="taxonomies">
            <p>
                <label>Taxonomia:
                    <select name="term_taxonomy_input">
                        <?php foreach ($taxes as $t) : ?>
                            <option value="<?php echo esc_attr($t); ?>"><?php echo esc_html($t); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label style="margin-left:12px">ID do termo: <input type="number" name="term_id_input" min="1" class="small-text" value="<?php echo esc_attr($single_result['term_id'] ?? ($_POST['term_id_input'] ?? '')); ?>"></label>
                <button class="button" name="preview_term" value="1">Preview</button>
                <button class="button button-primary" name="run_term" value="1" onclick="return confirm('Chamar IA e aplicar neste termo?');">Executar agora</button>
            </p>
        </form>
        <?php if ($single_result && isset($single_result['taxonomy'])) : ?>
            <div class="notice <?php echo !empty($single_result['ok']) ? 'notice-info' : 'notice-error'; ?> inline">
                <?php if (empty($single_result['ok'])) : ?>
                    <p><strong>Termo #<?php echo esc_html($single_result['term_id'] ?? '-'); ?> (<?php echo esc_html($single_result['taxonomy']); ?>)</strong> — <?php echo esc_html($single_result['message'] ?? 'falha'); ?></p>
                <?php elseif (!empty($single_result['dry_run'])) : ?>
                    <p><strong>Preview #<?php echo esc_html($single_result['term_id']); ?> (<?php echo esc_html($single_result['taxonomy']); ?>) — <?php echo esc_html($single_result['term_name'] ?? ''); ?></strong> — ~<?php echo esc_html($single_result['prompt_tokens_est'] ?? 0); ?> tokens</p>
                    <details>
                        <summary><strong>Ver prompt</strong></summary>
                        <pre class="ai-seo-prompt-preview"><?php echo esc_html($single_result['prompt'] ?? ''); ?></pre>
                    </details>
                <?php else : ?>
                    <p><strong>#<?php echo esc_html($single_result['term_id']); ?> (<?php echo esc_html($single_result['taxonomy']); ?>)</strong> — <?php echo !empty($single_result['skipped']) ? '<em>' . esc_html($single_result['message']) . '</em>' : 'Provedor: ' . esc_html($single_result['provider'] ?? '-') . ' · Aplicado: ' . esc_html(implode(', ', $single_result['applied'] ?? array())) . ' · ' . esc_html($single_result['tokens'] ?? 0) . ' tokens'; ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php
    }

    private static function render_tax_batch($has_any_provider, $stats)
    {
        $has_failed = !empty($stats['gave_up']) && $stats['gave_up'] > 0;
        $has_done   = !empty($stats['done'])    && $stats['done'] > 0;
    ?>
        <h2>4. Processar todos os termos pendentes</h2>
        <p>Processa <strong>um por vez</strong>. O log atualiza em tempo real.</p>

        <?php if ($has_done) : ?>
            <div class="notice notice-info inline" style="margin:10px 0;padding:10px 14px">
                <label style="display:block">
                    <input type="checkbox" id="ai-tax-force-overwrite">
                    <strong>♻️ Regenerar tudo</strong>
                    <small style="color:#666">— reseta o progresso e sobrescreve os campos existentes nos termos.</small>
                </label>
            </div>
        <?php endif; ?>

        <?php if ($has_failed) : ?>
            <div class="notice notice-warning inline" style="margin:10px 0;padding:10px 14px">
                <p style="margin:0 0 8px">⚠ <strong><?php echo esc_html($stats['gave_up']); ?></strong> termo(s) desistiram.</p>
                <label style="display:block">
                    <input type="checkbox" id="ai-tax-include-failed" checked>
                    <strong>Reprocessar automaticamente no próximo lote</strong>
                </label>
            </div>
        <?php endif; ?>

        <p>
            <button id="ai-tax-start" class="button button-primary" <?php echo $has_any_provider ? '' : 'disabled'; ?>>Iniciar / continuar</button>
            <span id="ai-tax-text"></span>
        </p>
        <div class="ai-seo-progress-bar">
            <div id="ai-tax-bar"></div>
        </div>
        <p id="ai-tax-status"></p>
    <?php
    }

    private static function render_tax_reset()
    {
    ?>
        <h2>5. Reset de taxonomias</h2>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">
            <form method="post" style="margin:0"
                onsubmit="return confirm('Zerar contadores dos termos que desistiram?');">
                <?php wp_nonce_field('ai_seo_admin'); ?>
                <input type="hidden" name="_ai_seo_form" value="taxonomies">
                <button class="button" name="tax_retry_failed" value="1">🔄 Retry nos falhados (tax)</button>
            </form>
        </div>
    <?php
    }

    // ═══════════════ POSTS ═══════════════
    private static function render_post_types($s, $all)
    {
        $selected = (array) $s['post_types'];
    ?>
        <h2>1. Post types a otimizar</h2>
        <p>Escolha quais tipos de conteúdo a IA deve processar no lote e no teste individual.</p>
        <div class="ai-seo-pt-list">
            <?php foreach ($all as $slug => $info) : ?>
                <label class="ai-seo-pt-item">
                    <input type="checkbox" name="post_types[]" value="<?php echo esc_attr($slug); ?>" <?php checked(in_array($slug, $selected, true)); ?>>
                    <strong><?php echo esc_html($info['label']); ?></strong>
                    <code><?php echo esc_html($slug); ?></code>
                </label>
            <?php endforeach; ?>
        </div>
    <?php
    }

    private static function render_providers($s, $presets, $test_results)
    {
    ?>
        <h2>1. Provedores de IA</h2>
        <p class="ai-seo-tip"><strong>⚠ Modelos mudam com frequência.</strong> Se der <code>model_not_found</code>, clique em <strong>🔄 Buscar modelos disponíveis</strong>.</p>
        <div class="ai-seo-providers-grid">
            <?php for ($i = 1; $i <= 2; $i++) :
                $slot = $s['slots'][$i];
                $type = $slot['type'] ?? 'groq';
                $preset = $presets[$type] ?? $presets['groq'];
                $cur_vision = AI_SEO_Providers::model_supports_vision($slot['model']);
                $is_primary = ($i === 1);
            ?>
                <div class="ai-seo-provider-card <?php echo $is_primary ? 'primary' : 'fallback'; ?>">
                    <div class="ai-seo-provider-header">
                        <h3>Provedor <?php echo esc_html($i); ?></h3>
                        <span class="ai-seo-badge <?php echo $is_primary ? 'bg-primary' : 'bg-gray'; ?>"><?php echo $is_primary ? '1º — principal' : '2º — fallback'; ?></span>
                    </div>
                    <label><input type="checkbox" name="slots[<?php echo esc_attr($i); ?>][enabled]" value="1" <?php checked($slot['enabled']); ?>> <strong>Ativo</strong></label>
                    <label><strong>Tipo</strong></label>
                    <select name="slots[<?php echo esc_attr($i); ?>][type]" class="ai-slot-type" data-slot="<?php echo esc_attr($i); ?>">
                        <?php foreach ($presets as $k => $pp) : ?>
                            <option value="<?php echo esc_attr($k); ?>" <?php selected($type, $k); ?>><?php echo esc_html($pp['label']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label><strong>🔑 Chave da API <?php echo esc_html(strtoupper($type)); ?></strong></label>
                    <input type="password" name="slots[<?php echo esc_attr($i); ?>][api_key]" value="<?php echo esc_attr($slot['api_key']); ?>" placeholder="Cole a chave aqui" autocomplete="new-password">
                    <label>
                        <strong>Modelo</strong>
                        <span class="ai-seo-model-badge <?php echo $cur_vision ? 'vision' : 'text'; ?>" data-slot-badge="<?php echo esc_attr($i); ?>">
                            <?php echo $cur_vision ? '👁 vision' : 'só texto'; ?>
                        </span>
                    </label>
                    <input type="text" name="slots[<?php echo esc_attr($i); ?>][model]" value="<?php echo esc_attr($slot['model']); ?>" data-slot-model="<?php echo esc_attr($i); ?>" placeholder="Clique em 'Buscar modelos' →">

                    <div class="ai-seo-models-panel" id="ai-models-panel-<?php echo esc_attr($i); ?>" style="display:none">
                        <div class="ai-seo-models-header">
                            <input type="text" class="ai-seo-models-search" placeholder="Filtrar modelos…">
                            <span class="ai-seo-models-count"></span>
                            <button type="button" class="ai-seo-models-close" aria-label="Fechar">×</button>
                        </div>
                        <div class="ai-seo-models-list"></div>
                    </div>

                    <div class="ai-seo-provider-actions">
                        <button type="button" class="button ai-fetch-models" data-slot="<?php echo esc_attr($i); ?>">🔄 Buscar modelos</button>
                        <span id="ai-fetch-status-<?php echo esc_attr($i); ?>" class="ai-seo-status"></span>
                    </div>
                    <label><strong>Endpoint</strong></label>
                    <input type="url" name="slots[<?php echo esc_attr($i); ?>][endpoint]" value="<?php echo esc_attr($slot['endpoint']); ?>" data-slot-endpoint="<?php echo esc_attr($i); ?>">
                    <p><button type="submit" name="test_slot" value="<?php echo esc_attr($i); ?>" class="button">Testar este provedor</button></p>
                    <p class="ai-seo-provider-note"><?php echo esc_html($preset['note']); ?></p>
                    <?php if (isset($test_results[$i])) :
                        $r = $test_results[$i];
                        $is_err = is_wp_error($r);
                        $msg = $is_err ? $r->get_error_message() : ('✓ OK. Tokens: ' . $r['tokens']);
                        $is_model_err = $is_err && (stripos($msg, 'model_not_found') !== false || stripos($msg, 'does not exist') !== false);
                    ?>
                        <div class="notice <?php echo $is_err ? 'notice-error' : 'notice-success'; ?> inline">
                            <p><?php echo esc_html($msg); ?></p>
                            <?php if ($is_model_err) : ?><p><small>💡 Use "🔄 Buscar modelos".</small></p><?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endfor; ?>
        </div>
    <?php
    }

    private static function render_context($s)
    {
    ?>
        <h2>2. Contexto para SEO</h2>
        <p>Texto que a IA usa como base para tom de voz, produtos e termos.</p>
        <textarea name="context" rows="12" class="large-text code ai-seo-context"><?php echo esc_textarea($s['context']); ?></textarea>
        <p class="description">
            <span id="ctx-count"><?php echo esc_html(mb_strlen($s['context'])); ?></span> caracteres.
            <button type="button" class="button button-small" id="ctx-reset">Restaurar contexto Zoox</button>
        </p>
        <textarea id="ctx-default" style="display:none"><?php echo esc_textarea(AI_SEO_Settings::default_context()); ?></textarea>
    <?php
    }

    private static function render_options($s)
    {
    ?>
        <h2>3. Opções de processamento</h2>
        <table class="form-table">
            <tr>
                <th>SEO Plugin</th>
                <td>
                    <select name="seo_plugin">
                        <option value="auto" <?php selected($s['seo_plugin'], 'auto'); ?>>Auto-detectar (<?php echo esc_html(AI_SEO_Detector::detected()); ?>)</option>
                        <option value="yoast" <?php selected($s['seo_plugin'], 'yoast'); ?>>Forçar Yoast SEO</option>
                        <option value="rankmath" <?php selected($s['seo_plugin'], 'rankmath'); ?>>Forçar Rank Math</option>
                    </select>
                </td>
            </tr>
            <tr>
                <th>Delay entre chamadas (ms)</th>
                <td><input type="number" name="delay_ms" min="0" max="10000" step="100" value="<?php echo esc_attr($s['delay_ms']); ?>"></td>
            </tr>
            <tr>
                <th>Excerpt (chars)</th>
                <td><input type="number" name="excerpt" min="100" max="2000" step="50" value="<?php echo esc_attr($s['excerpt']); ?>"></td>
            </tr>
            <tr>
                <th>Modo JSON</th>
                <td><label><input type="checkbox" name="json_mode" value="1" <?php checked($s['json_mode']); ?>> Usar response_format=json_object</label></td>
            </tr>
            <tr>
                <th>Vision</th>
                <td>
                    <label><input type="checkbox" name="vision" value="1" <?php checked($s['vision']); ?>> <strong>Enviar imagens para a IA ver</strong></label>
                </td>
            </tr>
            <tr>
                <th>O que preencher (posts)</th>
                <td>
                    <label><input type="checkbox" name="do_focuskw" value="1" <?php checked($s['do_focuskw']); ?>> Focus keyword</label><br>
                    <label><input type="checkbox" name="do_title" value="1" <?php checked($s['do_title']); ?>> Meta title</label><br>
                    <label><input type="checkbox" name="do_desc" value="1" <?php checked($s['do_desc']); ?>> Meta description</label><br>
                    <label><input type="checkbox" name="do_images" value="1" <?php checked($s['do_images']); ?>> Imagens: alt + title</label><br>
                    <label><input type="checkbox" name="do_category" value="1" <?php checked($s['do_category']); ?>> Categoria</label>
                </td>
            </tr>
            <tr>
                <th>Avançado (posts)</th>
                <td>
                    <label><input type="checkbox" name="rename" value="1" <?php checked($s['rename']); ?>> Renomear arquivo (⚠ quebra URLs)</label><br>
                    <label><input type="checkbox" name="overwrite" value="1" <?php checked($s['overwrite']); ?>> Sobrescrever valores existentes</label>
                </td>
            </tr>
        </table>
    <?php
    }

    private static function render_tester($single_result)
    {
        if ($single_result && isset($single_result['taxonomy'])) return;
    ?>
        <h2>2. Testar / aplicar em um post</h2>
        <form method="post">
            <?php wp_nonce_field('ai_seo_admin'); ?>
            <input type="hidden" name="_ai_seo_form" value="optimization">
            <p>
                <label>ID do post: <input type="number" name="post_id_input" min="1" class="small-text" value="<?php echo esc_attr($single_result['post_id'] ?? ($_POST['post_id_input'] ?? '')); ?>"></label>
                <button class="button" name="preview_post" value="1">Preview</button>
                <button class="button button-primary" name="run_post" value="1" onclick="return confirm('Chamar IA e aplicar?');">Executar agora</button>
            </p>
        </form>
        <?php if ($single_result && !isset($single_result['taxonomy'])) : ?>
            <div class="notice <?php echo !empty($single_result['ok']) ? 'notice-info' : 'notice-error'; ?> inline">
                <?php if (empty($single_result['ok'])) : ?>
                    <p><strong>Post #<?php echo esc_html($single_result['post_id'] ?? '-'); ?></strong> — <?php echo esc_html($single_result['message'] ?? 'falha'); ?></p>
                <?php elseif (!empty($single_result['dry_run'])) : ?>
                    <p><strong>Preview #<?php echo esc_html($single_result['post_id']); ?></strong> — ~<?php echo esc_html($single_result['prompt_tokens_est'] ?? 0); ?> tokens</p>
                    <details>
                        <summary><strong>Ver prompt</strong></summary>
                        <pre class="ai-seo-prompt-preview"><?php echo esc_html($single_result['prompt'] ?? ''); ?></pre>
                    </details>
                <?php else : ?>
                    <p><strong>#<?php echo esc_html($single_result['post_id']); ?></strong> — <?php echo !empty($single_result['skipped']) ? '<em>' . esc_html($single_result['message']) . '</em>' : 'Provedor: ' . esc_html($single_result['provider'] ?? '-') . ' · Aplicado: ' . esc_html(implode(', ', $single_result['applied'] ?? array())) . ' · ' . esc_html($single_result['tokens'] ?? 0) . ' tokens'; ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php
    }

    private static function render_batch($has_any_provider, $stats)
    {
        $has_failed  = !empty($stats['gave_up']) && $stats['gave_up'] > 0;
        $has_done    = !empty($stats['done'])    && $stats['done'] > 0;
    ?>
        <h2>3. Processar todos os posts pendentes</h2>
        <p>Processa <strong>um por vez</strong>. O log atualiza em tempo real.</p>

        <?php if ($has_done) : ?>
            <div class="notice notice-info inline" style="margin:10px 0;padding:10px 14px">
                <label style="display:block">
                    <input type="checkbox" id="ai-force-overwrite">
                    <strong>♻️ Regenerar tudo</strong>
                    <small style="color:#666">— reseta o progresso e sobrescreve os campos já preenchidos.</small>
                </label>
            </div>
        <?php endif; ?>

        <?php if ($has_failed) : ?>
            <div class="notice notice-warning inline" style="margin:10px 0;padding:10px 14px">
                <p style="margin:0 0 8px">⚠ <strong><?php echo esc_html($stats['gave_up']); ?></strong> post(s) desistiram.</p>
                <label style="display:block">
                    <input type="checkbox" id="ai-include-failed" checked>
                    <strong>Reprocessar automaticamente no próximo lote</strong>
                </label>
            </div>
        <?php endif; ?>

        <p>
            <button id="ai-start" class="button button-primary" <?php echo $has_any_provider ? '' : 'disabled'; ?>>Iniciar / continuar</button>
            <span id="ai-text"></span>
        </p>
        <div class="ai-seo-progress-bar">
            <div id="ai-bar"></div>
        </div>
        <p id="ai-status"></p>
    <?php
    }

    /**
     * @param array  $log    Log completo.
     * @param string $scope  'posts' | 'tax'.
     */
    private static function render_log($log, $scope = 'posts')
    {
        $filtered = array();
        foreach ($log as $e) {
            $is_tax = AI_SEO_Logger::is_tax_action($e['action'] ?? '');
            if ($scope === 'tax') {
                if ($is_tax) $filtered[] = $e;
            } else {
                if (!$is_tax) $filtered[] = $e;
            }
        }

        $has      = !empty($filtered);
        $tableId  = $scope === 'tax' ? 'ai-seo-tax-log-table'  : 'ai-seo-log-table';
        $bodyId   = $scope === 'tax' ? 'ai-seo-tax-log-body'   : 'ai-seo-log-body';
        $emptyId  = $scope === 'tax' ? 'ai-seo-tax-log-empty'  : 'ai-seo-log-empty';
        $sectionId = $scope === 'tax' ? 'ai-seo-tax-log-section' : 'ai-seo-log-section';
        $title    = $scope === 'tax' ? '6. Log de taxonomias' : '4. Log';
        $empty_txt = $scope === 'tax'
            ? 'Nenhuma operação de taxonomia registrada.'
            : 'Nenhuma operação registrada.';
        $form_scope = $scope === 'tax' ? 'taxonomies' : 'optimization';
    ?>
        <h2><?php echo esc_html($title); ?></h2>
        <div id="<?php echo esc_attr($sectionId); ?>">
            <p id="<?php echo esc_attr($emptyId); ?>" <?php if ($has) echo ' style="display:none"'; ?>>
                <?php echo esc_html($empty_txt); ?>
            </p>
            <table id="<?php echo esc_attr($tableId); ?>" class="widefat striped" <?php if (!$has) echo ' style="display:none"'; ?>>
                <thead>
                    <tr>
                        <th>Data</th>
                        <th>Ação</th>
                        <th>Alvo</th>
                        <th>Tokens</th>
                        <th>Mensagem</th>
                    </tr>
                </thead>
                <tbody id="<?php echo esc_attr($bodyId); ?>">
                    <?php foreach (array_slice($filtered, 0, 200) as $e) : ?>
                        <tr data-log-id="<?php echo esc_attr($e['id'] ?? 0); ?>">
                            <td><?php echo esc_html($e['time']); ?></td>
                            <td><?php echo esc_html($e['action']); ?></td>
                            <td><?php echo self::format_log_target($e); ?></td>
                            <td><?php echo esc_html($e['tokens']); ?></td>
                            <td><?php echo esc_html($e['message']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <form method="post" style="margin-top:8px">
                <?php wp_nonce_field('ai_seo_admin'); ?>
                <input type="hidden" name="_ai_seo_form" value="<?php echo esc_attr($form_scope); ?>">
                <input type="hidden" name="log_scope" value="<?php echo esc_attr($scope); ?>">
                <button class="button" name="clear_log" value="1" onclick="return confirm('Limpar este log?');">Limpar log</button>
            </form>
        </div>
    <?php
    }

    /**
     * Formata a coluna "Alvo" — link de termo, link de post, ou "—".
     * Retorna HTML já escapado internamente.
     */
    private static function format_log_target($e)
    {
        $tid = (int) ($e['term_id'] ?? 0);
        $tax = (string) ($e['taxonomy'] ?? '');
        $label = (string) ($e['label'] ?? '');

        if ($tid && $tax !== '') {
            $url = $e['edit_url'] ?? '';
            if ($url === '') {
                $link = get_edit_term_link($tid, $tax);
                $url  = $link ? $link : '';
            }
            $text = '#' . $tid . ' (' . $tax . ')' . ($label !== '' ? ' — ' . $label : '');
            if ($url !== '') {
                return '<a href="' . esc_url($url) . '" target="_blank">' . esc_html($text) . '</a>';
            }
            return esc_html($text);
        }

        $pid = (int) ($e['post_id'] ?? 0);
        if ($pid && get_post($pid)) {
            $url = $e['edit_url'] ?? get_edit_post_link($pid);
            if ($url) return '<a href="' . esc_url($url) . '">#' . esc_html($pid) . '</a>';
        }
        return $pid ? '#' . esc_html($pid) : '—';
    }

    private static function render_reset()
    {
    ?>
        <h2>5. Reset de posts</h2>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">
            <form method="post" style="margin:0"
                onsubmit="return confirm('Zerar contadores dos posts que desistiram?');">
                <?php wp_nonce_field('ai_seo_admin'); ?>
                <input type="hidden" name="_ai_seo_form" value="optimization">
                <button class="button" name="retry_failed" value="1">🔄 Retry nos falhados</button>
            </form>
            <form method="post" style="margin:0"
                onsubmit="return confirm('Apaga metas e log. Todos os posts voltam a pendentes. Continuar?');">
                <?php wp_nonce_field('ai_seo_admin'); ?>
                <input type="hidden" name="_ai_seo_form" value="optimization">
                <button class="button" name="reset_all" value="1"
                    style="border-color:#d63638;color:#d63638">Resetar tudo</button>
            </form>
        </div>
    <?php
    }

    // ═══════════════ BACKLINKS ═══════════════
    private static function render_backlinks($s, $post_types_all)
    {
        $rules   = (array) $s['backlinks'];
        $enabled = !empty($s['backlinks_enabled']);
        $auto    = !empty($s['backlinks_auto']);
        $fallback_types = AI_SEO_Settings::selected_post_types();
        $recent  = AI_SEO_Backlinks::get_recent_changes(20);
        $recent_has = !empty($recent);
    ?>
        <form method="post">
            <?php wp_nonce_field('ai_seo_admin'); ?>
            <input type="hidden" name="_ai_seo_form" value="backlinks">

            <h2>Status</h2>
            <table class="form-table">
                <tr>
                    <th>Ativar backlinks</th>
                    <td><label><input type="checkbox" name="backlinks_enabled" value="1" <?php checked($enabled); ?>> <strong>Habilitado</strong></label></td>
                </tr>
                <tr>
                    <th>Aplicar ao salvar</th>
                    <td>
                        <label><input type="checkbox" name="backlinks_auto" value="1" <?php checked($auto); ?>> Aplicar automaticamente quando o post for publicado/atualizado</label>
                        <p class="description">Se desligado, use o botão "Aplicar em todos" abaixo.</p>
                    </td>
                </tr>
            </table>

            <h2 style="margin-top:28px">Regras de backlinks</h2>
            <p>
                Cada regra procura um <strong>termo</strong> no conteúdo do post
                (excluindo <code>&lt;a&gt;</code>, <code>&lt;h1-h6&gt;</code>, <code>&lt;code&gt;</code>, <code>&lt;script&gt;</code>) e insere
                <code>&lt;a href="URL"&gt;termo&lt;/a&gt;</code> na <strong>primeira ocorrência</strong>.
            </p>

            <div id="ai-seo-bl-rules">
                <?php if (empty($rules)) : ?>
                    <p class="ai-seo-bl-empty">Nenhuma regra cadastrada. Clique em "Adicionar regra" abaixo.</p>
                <?php else : ?>
                    <?php foreach ($rules as $i => $r) :
                        $rtype = isset($r['post_types']) && is_array($r['post_types']) ? $r['post_types'] : array();
                        $no_type = empty($rtype);
                    ?>
                        <div class="ai-seo-bl-card" data-rule-index="<?php echo esc_attr($i); ?>">
                            <div class="ai-seo-bl-grid">
                                <label><strong>Termo</strong>
                                    <input type="text" name="backlinks[<?php echo esc_attr($i); ?>][term]" value="<?php echo esc_attr($r['term'] ?? ''); ?>" placeholder="Ex: Zoox Eye">
                                </label>
                                <label><strong>URL de destino</strong>
                                    <input type="url" name="backlinks[<?php echo esc_attr($i); ?>][url]" value="<?php echo esc_attr($r['url'] ?? ''); ?>" placeholder="https://site.com/pagina">
                                </label>
                            </div>

                            <div class="ai-seo-bl-pt-list">
                                <?php foreach ($post_types_all as $slug => $info) : ?>
                                    <label class="ai-seo-bl-pt-item">
                                        <input type="checkbox" name="backlinks[<?php echo esc_attr($i); ?>][post_types][]" value="<?php echo esc_attr($slug); ?>" <?php checked(in_array($slug, $rtype, true)); ?>>
                                        <?php echo esc_html($info['label']); ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <p class="ai-seo-bl-pt-hint">
                                <?php if ($no_type) : ?>
                                    <span style="color:#d63638">⚠ Nenhum marcado → aplicará aos post types selecionados em <strong>Otimização</strong> (<?php echo esc_html(implode(', ', $fallback_types)); ?>).</span>
                                <?php else : ?>
                                    Aplicar somente nos post types marcados acima.
                                <?php endif; ?>
                            </p>

                            <div class="ai-seo-bl-flags">
                                <label><input type="checkbox" name="backlinks[<?php echo esc_attr($i); ?>][enabled]" value="1" <?php checked(!empty($r['enabled'])); ?>> Ativa</label>
                                <label><input type="checkbox" name="backlinks[<?php echo esc_attr($i); ?>][first_only]" value="1" <?php checked(!empty($r['first_only']) || empty($r['max_per_post'])); ?>> Apenas 1ª ocorrência</label>
                                <label class="ai-seo-bl-max"><span>Máx:</span>
                                    <input type="number" name="backlinks[<?php echo esc_attr($i); ?>][max_per_post]" min="1" max="10" value="<?php echo esc_attr(max(1, (int) ($r['max_per_post'] ?? 1))); ?>">
                                </label>
                                <label><input type="checkbox" name="backlinks[<?php echo esc_attr($i); ?>][target_blank]" value="1" <?php checked(!empty($r['target_blank'])); ?>> Nova aba</label>
                                <label><input type="checkbox" name="backlinks[<?php echo esc_attr($i); ?>][nofollow]" value="1" <?php checked(!empty($r['nofollow'])); ?>> Nofollow</label>
                                <label><input type="checkbox" name="backlinks[<?php echo esc_attr($i); ?>][case_sensitive]" value="1" <?php checked(!empty($r['case_sensitive'])); ?>> Case-sensitive</label>
                                <button type="button" class="button ai-seo-bl-remove" onclick="return confirm('Remover esta regra?');">Remover</button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <p style="margin-top:16px">
                <button type="button" class="button" id="ai-seo-bl-add">➕ Adicionar regra</button>
                <button class="button button-primary" name="save_settings" value="1" style="margin-left:8px">Salvar regras</button>
            </p>
        </form>

        <h2 style="margin-top:28px">Aplicar em posts existentes</h2>
        <p>Processa <strong>todos os posts publicados</strong> dos post types referenciados nas regras acima. Idempotente — não duplica links.</p>
        <p>
            <button id="ai-seo-bl-batch" class="button button-primary" <?php echo $enabled ? '' : 'disabled'; ?>>Aplicar em todos os posts</button>
            <span id="ai-seo-bl-text" style="margin-left:12px"></span>
        </p>
        <div class="ai-seo-progress-bar">
            <div id="ai-seo-bl-bar"></div>
        </div>
        <p id="ai-seo-bl-status"></p>

        <h2 style="margin-top:28px">Posts alterados</h2>
        <p>Últimos 20 posts que receberam backlinks. Durante o processamento em lote, novas alterações aparecem aqui em tempo real.</p>

        <div id="ai-seo-bl-changed-section">
            <p id="ai-seo-bl-changed-empty" class="ai-seo-bl-empty" <?php if ($recent_has) echo ' style="display:none"'; ?>>Nenhum post alterado ainda.</p>
            <table id="ai-seo-bl-changed-table" class="widefat striped" <?php if (!$recent_has) echo ' style="display:none"'; ?>>
                <thead>
                    <tr>
                        <th style="width:160px">Quando</th>
                        <th>Post</th>
                        <th style="width:120px">Links inseridos</th>
                    </tr>
                </thead>
                <tbody id="ai-seo-bl-changed-body">
                    <?php foreach ($recent as $r) : ?>
                        <tr data-post-id="<?php echo esc_attr($r['id']); ?>">
                            <td><?php echo esc_html($r['applied_at']); ?></td>
                            <td>
                                <?php if (!empty($r['edit_url'])) : ?>
                                    <a href="<?php echo esc_url($r['edit_url']); ?>" target="_blank">#<?php echo esc_html($r['id']); ?> — <?php echo esc_html($r['title']); ?></a>
                                <?php else : ?>
                                    #<?php echo esc_html($r['id']); ?> — <?php echo esc_html($r['title']); ?>
                                <?php endif; ?>
                            </td>
                            <td><strong>+<?php echo (int) $r['links_added']; ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <script type="text/template" id="ai-seo-bl-template">
            <div class="ai-seo-bl-card" data-rule-index="__i__">
                <div class="ai-seo-bl-grid">
                    <label><strong>Termo</strong>
                        <input type="text" name="backlinks[__i__][term]" value="" placeholder="Ex: Zoox Eye">
                    </label>
                    <label><strong>URL de destino</strong>
                        <input type="url" name="backlinks[__i__][url]" value="" placeholder="https://site.com/pagina">
                    </label>
                </div>
                <div class="ai-seo-bl-pt-list"><?php foreach ($post_types_all as $slug => $info) : ?>
                    <label class="ai-seo-bl-pt-item">
                        <input type="checkbox" name="backlinks[__i__][post_types][]" value="<?php echo esc_attr($slug); ?>">
                        <?php echo esc_html($info['label']); ?>
                    </label>
                <?php endforeach; ?></div>
                <p class="ai-seo-bl-pt-hint">Deixe desmarcado para aplicar aos post types selecionados em <strong>Otimização</strong>.</p>
                <div class="ai-seo-bl-flags">
                    <label><input type="checkbox" name="backlinks[__i__][enabled]" value="1" checked> Ativa</label>
                    <label><input type="checkbox" name="backlinks[__i__][first_only]" value="1" checked> Apenas 1ª ocorrência</label>
                    <label class="ai-seo-bl-max"><span>Máx:</span>
                        <input type="number" name="backlinks[__i__][max_per_post]" min="1" max="10" value="1">
                    </label>
                    <label><input type="checkbox" name="backlinks[__i__][target_blank]" value="1"> Nova aba</label>
                    <label><input type="checkbox" name="backlinks[__i__][nofollow]" value="1"> Nofollow</label>
                    <label><input type="checkbox" name="backlinks[__i__][case_sensitive]" value="1"> Case-sensitive</label>
                    <button type="button" class="button ai-seo-bl-remove" onclick="return confirm('Remover esta regra?');">Remover</button>
                </div>
            </div>
        </script>
<?php
    }
}
