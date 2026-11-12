/* global AISEO */
(function () {
  'use strict';
  var cfg = window.AISEO || {};

  // TABS
  (function () {
    var tabs = document.querySelectorAll('.ai-seo-tabs .nav-tab');
    var panels = document.querySelectorAll('.ai-seo-tab-panel');
    if (!tabs.length || !panels.length) return;
    function activate(name) {
      tabs.forEach(function (t) { t.classList.toggle('nav-tab-active', t.dataset.tab === name); });
      panels.forEach(function (p) { p.style.display = (p.id === 'ai-seo-tab-' + name) ? '' : 'none'; });
      try { localStorage.setItem('aiSeoTab', name); } catch (e) { }
      if (history.replaceState) history.replaceState(null, '', '#ai-seo-tab-' + name);
    }
    tabs.forEach(function (t) {
      t.addEventListener('click', function (e) { e.preventDefault(); activate(t.dataset.tab); });
    });
    var initial = cfg.initialTab || '';
    if (!initial) initial = (location.hash || '').replace('#ai-seo-tab-', '');
    if (!initial) { try { initial = localStorage.getItem('aiSeoTab') || ''; } catch (e) { } }
    if (!initial || !document.getElementById('ai-seo-tab-' + initial)) initial = 'options';
    activate(initial);
  })();

  function escapeHtml(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function escapeAttr(s) { return escapeHtml(s); }
  function isVisionModel(m) {
    m = (m || '').toLowerCase();
    return /(llama-4|vision|qwen.*vl|gpt-4o|gpt-4\.1|claude-3|claude-4|pixtral)/.test(m);
  }
  function pad2(n) { return n < 10 ? '0' + n : '' + n; }
  function nowStamp() {
    var d = new Date();
    return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate()) +
      ' ' + pad2(d.getHours()) + ':' + pad2(d.getMinutes()) + ':' + pad2(d.getSeconds());
  }

  // BADGE
  function updateBadge(i, val) {
    var badge = document.querySelector('[data-slot-badge="' + i + '"]');
    if (!badge) return;
    if (isVisionModel(val)) { badge.textContent = '👁 vision'; badge.className = 'ai-seo-model-badge vision'; }
    else { badge.textContent = 'só texto'; badge.className = 'ai-seo-model-badge text'; }
  }
  document.querySelectorAll('[data-slot-model]').forEach(function (inp) {
    var i = inp.dataset.slotModel;
    inp.addEventListener('input', function () { updateBadge(i, inp.value); });
    inp.addEventListener('change', function () { updateBadge(i, inp.value); });
  });

  // MODEL PANEL
  function renderModelPanel(slot, models, visionList) {
    var panel = document.getElementById('ai-models-panel-' + slot);
    if (!panel) return;
    var listEl = panel.querySelector('.ai-seo-models-list');
    var countEl = panel.querySelector('.ai-seo-models-count');
    var searchEl = panel.querySelector('.ai-seo-models-search');
    panel.style.display = 'block';
    countEl.textContent = models.length + ' modelos';
    function draw(filter) {
      filter = (filter || '').toLowerCase();
      var html = ''; var shown = 0;
      for (var k = 0; k < models.length; k++) {
        var m = models[k];
        if (filter && m.toLowerCase().indexOf(filter) === -1) continue;
        if (shown >= 300) break; shown++;
        var isV = visionList.indexOf(m) !== -1;
        html += '<div class="ai-seo-model-item" data-model="' + escapeAttr(m) + '">' +
          '<span class="ai-seo-model-name">' + escapeHtml(m) + '</span>' +
          (isV ? '<span class="ai-seo-model-badge vision">👁 vision</span>' : '') +
          '</div>';
      }
      if (shown === 0) html = '<div class="ai-seo-model-empty">Nenhum modelo corresponde.</div>';
      if (shown >= 300 && models.length > 300) {
        html += '<div class="ai-seo-model-more">Mostrando 300 de ' + models.length + '. Refine com o filtro.</div>';
      }
      listEl.innerHTML = html;
      listEl.querySelectorAll('.ai-seo-model-item').forEach(function (item) {
        item.addEventListener('click', function () {
          var input = document.querySelector('[data-slot-model="' + slot + '"]');
          if (input) { input.value = item.dataset.model; updateBadge(slot, item.dataset.model); }
          panel.style.display = 'none';
        });
      });
    }
    searchEl.value = '';
    searchEl.oninput = function () { draw(searchEl.value); };
    panel.querySelector('.ai-seo-models-close').onclick = function () { panel.style.display = 'none'; };
    draw('');
  }

  document.querySelectorAll('.ai-fetch-models').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var i = btn.dataset.slot;
      var endpoint = document.querySelector('[data-slot-endpoint="' + i + '"]');
      var apiKey = document.querySelector('[name="slots[' + i + '][api_key]"]');
      var status = document.getElementById('ai-fetch-status-' + i);
      if (!apiKey || !apiKey.value.trim()) {
        if (status) { status.textContent = '⚠ Cole a API key primeiro.'; status.style.color = '#d63638'; }
        return;
      }
      btn.disabled = true; var old = btn.textContent; btn.textContent = 'Buscando…';
      if (status) status.textContent = '';
      var fd = new FormData();
      fd.append('action', 'ai_seo_list_models');
      fd.append('nonce', cfg.adminNonce);
      fd.append('endpoint', endpoint.value);
      fd.append('api_key', apiKey.value);
      fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          btn.disabled = false; btn.textContent = old;
          if (!res || !res.success) {
            if (status) { status.textContent = '❌ ' + (res && res.data ? res.data : 'falha'); status.style.color = '#d63638'; }
            return;
          }
          var models = res.data.models || [];
          var vis = res.data.vision_models || [];
          if (status) {
            status.textContent = '✓ ' + models.length + ' modelos · ' + vis.length + ' com 👁 — clique para escolher.';
            status.style.color = '#00a32a';
          }
          renderModelPanel(i, models, vis);
        })
        .catch(function (err) {
          btn.disabled = false; btn.textContent = old;
          if (status) { status.textContent = '❌ ' + err.message; status.style.color = '#d63638'; }
        });
    });
  });

  document.querySelectorAll('.ai-slot-type').forEach(function (sel) {
    sel.addEventListener('change', function () {
      var i = sel.dataset.slot;
      var p = cfg.presets && cfg.presets[sel.value];
      if (!p) return;
      var m = document.querySelector('[data-slot-model="' + i + '"]');
      var e = document.querySelector('[data-slot-endpoint="' + i + '"]');
      if (m) m.value = p.model;
      if (e) e.value = p.endpoint;
      updateBadge(i, p.model);
      var panel = document.getElementById('ai-models-panel-' + i);
      if (panel) panel.style.display = 'none';
    });
  });

  // CONTEXTO
  var ctx = document.querySelector('textarea[name="context"]');
  var cnt = document.getElementById('ctx-count');
  var btnReset = document.getElementById('ctx-reset');
  var def = document.getElementById('ctx-default');
  if (ctx && cnt) ctx.addEventListener('input', function () { cnt.textContent = ctx.value.length; });
  if (btnReset && ctx && def) btnReset.addEventListener('click', function () {
    if (!confirm('Substituir pelo texto padrão?')) return;
    ctx.value = def.value; cnt.textContent = ctx.value.length;
  });

  // BACKLINKS REPEATER
  (function () {
    var container = document.getElementById('ai-seo-bl-rules');
    var addBtn = document.getElementById('ai-seo-bl-add');
    var template = document.getElementById('ai-seo-bl-template');
    if (!container || !addBtn || !template) return;
    var nextIdx = container.querySelectorAll('.ai-seo-bl-card').length;
    function reindex() {
      var cards = container.querySelectorAll('.ai-seo-bl-card');
      cards.forEach(function (card, i) {
        card.dataset.ruleIndex = i;
        card.querySelectorAll('[name]').forEach(function (el) {
          el.name = el.name.replace(/backlinks\[\d+\]/, 'backlinks[' + i + ']');
        });
      });
      nextIdx = cards.length;
    }
    container.addEventListener('click', function (e) {
      var btn = e.target.closest('.ai-seo-bl-remove');
      if (!btn) return;
      e.preventDefault();
      var card = btn.closest('.ai-seo-bl-card');
      if (card) { card.remove(); reindex(); }
      if (!container.querySelector('.ai-seo-bl-card')) {
        container.innerHTML = '<p class="ai-seo-bl-empty">Nenhuma regra cadastrada. Clique em "Adicionar regra" abaixo.</p>';
      }
    });
    addBtn.addEventListener('click', function () {
      var empty = container.querySelector('.ai-seo-bl-empty');
      if (empty) empty.remove();
      var html = template.innerHTML.replace(/__i__/g, String(nextIdx));
      var div = document.createElement('div');
      div.innerHTML = html.trim();
      container.appendChild(div.firstChild);
      nextIdx++;
    });
  })();

  // BACKLINKS LIVE
  function appendChangedPosts(posts) {
    if (!posts || !posts.length) return;
    var body = document.getElementById('ai-seo-bl-changed-body');
    var table = document.getElementById('ai-seo-bl-changed-table');
    var empty = document.getElementById('ai-seo-bl-changed-empty');
    if (!body) return;
    if (table) table.style.display = '';
    if (empty) empty.style.display = 'none';
    posts.forEach(function (p) {
      var existing = body.querySelector('tr[data-post-id="' + p.id + '"]');
      if (existing) existing.remove();
      var tr = document.createElement('tr');
      tr.dataset.postId = p.id;
      tr.className = 'ai-seo-log-new';
      var when = p.applied_at || nowStamp();
      var postCell = p.edit_url
        ? '<a href="' + escapeAttr(p.edit_url) + '" target="_blank">#' + p.id + ' — ' + escapeHtml(p.title) + '</a>'
        : '#' + p.id + ' — ' + escapeHtml(p.title);
      tr.innerHTML = '<td>' + escapeHtml(when) + '</td><td>' + postCell + '</td><td><strong>+' + (p.links_added || 0) + '</strong></td>';
      body.insertBefore(tr, body.firstChild);
    });
    while (body.children.length > 20) body.removeChild(body.lastChild);
  }

  // BACKLINKS BATCH
  (function () {
    var btn = document.getElementById('ai-seo-bl-batch');
    if (!btn) return;
    var bar = document.getElementById('ai-seo-bl-bar');
    var text = document.getElementById('ai-seo-bl-text');
    var status = document.getElementById('ai-seo-bl-status');
    var running = false;
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      if (running || btn.disabled) return;
      running = true; btn.disabled = true;
      bar.style.width = '0%'; text.textContent = ''; status.textContent = 'Iniciando…';
      var offset = 0, total_processed = 0, total_changed = 0, total_links = 0;
      function step() {
        var fd = new FormData();
        fd.append('action', 'ai_seo_backlinks_batch');
        fd.append('nonce', cfg.backlinksNonce);
        fd.append('offset', String(offset));
        fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
          .then(function (r) { return r.json(); })
          .then(function (res) {
            if (!res || !res.success) { status.textContent = 'Erro: ' + (res && res.data ? res.data : 'falha'); running = false; btn.disabled = false; return; }
            var d = res.data;
            total_processed += d.processed || 0;
            total_changed += d.changed || 0;
            total_links += d.links_added || 0;
            offset = d.offset || 0;
            if (d.changed_posts && d.changed_posts.length) appendChangedPosts(d.changed_posts);
            var pct = (d.total > 0) ? Math.round(100 * offset / d.total) : 100;
            if (d.done) pct = 100;
            bar.style.width = pct + '%';
            text.textContent = '(' + total_processed + '/' + d.total + ' posts · ' + total_changed + ' alterados · ' + total_links + ' links)';
            if (d.done) { status.textContent = 'Concluído! ' + total_processed + ' posts, ' + total_links + ' links inseridos.'; running = false; btn.disabled = false; return; }
            setTimeout(step, 100);
          })
          .catch(function (err) { status.textContent = 'Falhou: ' + err.message; running = false; btn.disabled = false; });
      }
      step();
    });
  })();

  // ═══════════════ LOG helpers — posts + tax ═══════════════
  var logBody = document.getElementById('ai-seo-log-body');
  var logTable = document.getElementById('ai-seo-log-table');
  var logEmpty = document.getElementById('ai-seo-log-empty');
  var taxLogBody = document.getElementById('ai-seo-tax-log-body');
  var taxLogTable = document.getElementById('ai-seo-tax-log-table');
  var taxLogEmpty = document.getElementById('ai-seo-tax-log-empty');

  // lastLogId = MAX de ambos os escopos (evita pular entradas)
  var lastLogId = 0;
  document.querySelectorAll('#ai-seo-log-body tr[data-log-id], #ai-seo-tax-log-body tr[data-log-id]')
    .forEach(function (r) {
      var id = parseInt(r.dataset.logId, 10) || 0;
      if (id > lastLogId) lastLogId = id;
    });

  function isTaxAction(action) {
    action = action || '';
    return action === 'ai_seo_tax' || action.indexOf('tax_') === 0;
  }

  function appendLogs(logs) {
    if (!logs || !logs.length) return;

    logs.forEach(function (log) {
      var isTax = isTaxAction(log.action);
      var body = isTax ? taxLogBody : logBody;
      var table = isTax ? taxLogTable : logTable;
      var empty = isTax ? taxLogEmpty : logEmpty;
      if (!body) return;

      if (body.querySelector('tr[data-log-id="' + log.id + '"]')) return;

      if (table) table.style.display = '';
      if (empty) empty.style.display = 'none';

      var tr = document.createElement('tr');
      tr.dataset.logId = log.id;
      tr.className = 'ai-seo-log-new';

      // Alvo: termo > post > "—"
      var targetCell;
      if (log.term_id && log.taxonomy) {
        var text = '#' + log.term_id + ' (' + log.taxonomy + ')' +
          (log.label ? ' — ' + log.label : '');
        targetCell = log.edit_url
          ? '<a href="' + escapeAttr(log.edit_url) + '" target="_blank">' + escapeHtml(text) + '</a>'
          : escapeHtml(text);
      } else if (log.post_id) {
        targetCell = log.edit_url
          ? '<a href="' + escapeAttr(log.edit_url) + '">#' + log.post_id + '</a>'
          : '#' + log.post_id;
      } else {
        targetCell = '—';
      }

      tr.innerHTML =
        '<td>' + escapeHtml(log.time || '') + '</td>' +
        '<td>' + escapeHtml(log.action || '') + '</td>' +
        '<td>' + targetCell + '</td>' +
        '<td>' + (log.tokens || 0) + '</td>' +
        '<td>' + escapeHtml(log.message || '') + '</td>';

      body.insertBefore(tr, body.firstChild);
      if (log.id > lastLogId) lastLogId = log.id;
    });
  }

  // ═══════════════ BATCH IA — POSTS ═══════════════
  (function () {
    var startBtn = document.getElementById('ai-start');
    if (!startBtn) return;

    var bar = document.getElementById('ai-bar');
    var text = document.getElementById('ai-text');
    var stat = document.getElementById('ai-status');

    var running = false;
    var acc = 0;
    var totalInicial = 0;
    var lastId = 0;
    var lastProcessedId = 0;
    var zeroProgressCount = 0;
    var MAX_ZERO_PROGRESS = 5;
    var MAX_TOTAL_ITER = 10000; // guarda-chuva
    var iter = 0;

    startBtn.addEventListener('click', function (e) {
      e.preventDefault();
      if (running || startBtn.disabled) return;
      running = true;
      startBtn.disabled = true;

      acc = 0;
      totalInicial = 0;
      lastId = 0;
      lastProcessedId = 0;
      zeroProgressCount = 0;
      iter = 0;

      var includeFailedEl = document.getElementById('ai-include-failed');
      var forceOverwriteEl = document.getElementById('ai-force-overwrite');
      var includeFailed = !!(includeFailedEl && includeFailedEl.checked);
      var forceOverwrite = !!(forceOverwriteEl && forceOverwriteEl.checked);
      var forceReset = forceOverwrite;

      bar.style.width = '0%';
      text.textContent = '';
      if (forceReset) stat.textContent = '♻️ Regenerando tudo — resetando progresso…';
      else if (includeFailed) stat.textContent = '♻️ Reincluindo desistentes…';
      else stat.textContent = 'Iniciando…';

      step(includeFailed, forceReset);
    });

    function step(includeFailed, forceReset) {
      iter++;
      if (iter > MAX_TOTAL_ITER) {
        stat.textContent = '⚠ Limite de iterações atingido (' + MAX_TOTAL_ITER + '). Abortando.';
        running = false; startBtn.disabled = false;
        return;
      }

      if (!forceReset && !includeFailed) {
        stat.textContent = 'Processando' + (lastId ? ' #' + lastId + '…' : '…');
      }

      var forceOverwriteEl = document.getElementById('ai-force-overwrite');
      var forceOverwrite = !!(forceOverwriteEl && forceOverwriteEl.checked);

      var fd = new FormData();
      fd.append('action', 'ai_seo_batch');
      fd.append('nonce', cfg.batchNonce);
      fd.append('last_log_id', String(lastLogId));
      fd.append('last_processed_id', String(lastProcessedId));
      if (includeFailed) fd.append('include_failed', '1');
      if (forceReset) fd.append('force_reset', '1');
      if (forceOverwrite) fd.append('force_overwrite', '1');

      // Timeout generoso — deepseek/openai podem levar 60s por chamada
      var ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
      var timeoutId = setTimeout(function () {
        if (ctrl) ctrl.abort();
      }, 90000);

      fetch(cfg.ajaxUrl, {
        method: 'POST',
        credentials: 'same-origin',
        body: fd,
        signal: ctrl ? ctrl.signal : undefined
      })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          clearTimeout(timeoutId);

          if (!res || !res.success) {
            var msg = (res && res.data) ? res.data : 'falha';
            stat.textContent = 'Erro: ' + msg + ' — clique em Iniciar para retomar.';
            running = false; startBtn.disabled = false;
            return;
          }

          var d = res.data;

          // Log em tempo real
          appendLogs(d.new_logs);

          // Warning (loop detectado, inconsistência, etc.)
          if (d.warning) {
            console.warn('[AI SEO] ' + d.warning);
            zeroProgressCount++;
            if (zeroProgressCount >= MAX_ZERO_PROGRESS) {
              stat.textContent = '⚠ ' + d.warning;
              running = false; startBtn.disabled = false;
              return;
            }
            stat.textContent = '⚠ ' + d.warning + ' (retry ' + zeroProgressCount + '/' + MAX_ZERO_PROGRESS + ')';
            setTimeout(function () { step(false, false); }, 1500);
            return;
          }

          // Guarda último ID processado (do servidor — mais confiável)
          if (typeof d.last_processed_id !== 'undefined') {
            lastProcessedId = parseInt(d.last_processed_id, 10) || 0;
          }

          // Rate limit
          if (d.rate_limit) {
            zeroProgressCount = 0;
            var wait = Math.max(5, parseInt(d.retry_after, 10) || 15);
            var pid = (d.results && d.results[0] && d.results[0].post_id) ? d.results[0].post_id : '';
            stat.textContent = '⏳ Rate limit. Aguardando ' + wait + 's antes de retentar #' + pid + '…';
            text.textContent = '(' + acc + ' feitos, ' + d.remaining + ' restantes) · ⏳ ' + wait + 's';
            setTimeout(function () { step(false, false); }, wait * 1000);
            return;
          }

          // Progresso do total
          if (totalInicial === 0 && typeof d.before !== 'undefined' && d.before > 0) {
            totalInicial = d.before;
          }

          var processed = d.processed || 0;
          var remaining = (typeof d.remaining !== 'undefined') ? d.remaining : null;

          if (processed > 0) {
            zeroProgressCount = 0;
            acc += processed;
            if (d.processed_ids && d.processed_ids.length) {
              lastId = d.processed_ids[d.processed_ids.length - 1];
            }
          } else if (remaining !== null && remaining > 0) {
            // ⚠ processed=0 mas ainda tem pendentes → possível inconsistência
            zeroProgressCount++;
            console.warn('[AI SEO] processed=0, remaining=' + remaining + ' (retry ' + zeroProgressCount + '/' + MAX_ZERO_PROGRESS + ')');
            if (zeroProgressCount >= MAX_ZERO_PROGRESS) {
              stat.textContent = '⚠ Sem progresso após ' + MAX_ZERO_PROGRESS + ' tentativas (remaining=' + remaining + '). Rode "Retry nos falhados".';
              running = false; startBtn.disabled = false;
              return;
            }
            stat.textContent = 'Aguardando próxima leitura… (retry ' + zeroProgressCount + '/' + MAX_ZERO_PROGRESS + ')';
            setTimeout(function () { step(false, false); }, 1500);
            return;
          }

          // Barra de progresso
          var pct;
          if (d.done) pct = 100;
          else if (totalInicial > 0) pct = Math.min(99, Math.round(100 * acc / totalInicial));
          else pct = 0;
          bar.style.width = pct + '%';

          // Info do post
          var info = '';
          if (d.results && d.results.length) {
            var r = d.results[0];
            if (r && r.post_id) {
              if (r.skipped) info = ' · #' + r.post_id + ' ⏭';
              else if (r.ok) info = ' · #' + r.post_id + ' ✓ ' + (r.provider || '') + (r.vision ? ' 👁' : '') + (r.tokens ? ' · ' + r.tokens + ' tok' : '');
              else info = ' · #' + r.post_id + ' ✗ ' + (r.message ? String(r.message).substring(0, 60) : 'erro');
            }
          }

          if (remaining !== null) {
            text.textContent = '(' + acc + ' feitos, ' + remaining + ' restantes)' + info;
          } else {
            text.textContent = '(' + acc + ' feitos)' + info;
          }

          // Fim real
          if (d.done || (processed === 0 && (remaining === 0 || remaining === null))) {
            bar.style.width = '100%';
            if (acc === 0 && d.message) {
              stat.textContent = d.message;
            } else {
              stat.textContent = 'Concluído! ' + acc + ' posts processados.';
            }
            running = false; startBtn.disabled = false;
            return;
          }

          // Continua
          setTimeout(function () { step(false, false); }, 500);
        })
        .catch(function (err) {
          clearTimeout(timeoutId);
          if (err && err.name === 'AbortError') {
            stat.textContent = '⏱ Timeout de 90s no AJAX. Abortando.';
          } else {
            stat.textContent = 'Falhou: ' + (err && err.message ? err.message : 'erro de rede') + ' — clique em Iniciar para retomar.';
          }
          running = false; startBtn.disabled = false;
        });
    }
  })();

  // BATCH IA — TAXONOMIAS
  (function () {
    var startBtn = document.getElementById('ai-tax-start');
    if (!startBtn) return;
    var bar = document.getElementById('ai-tax-bar');
    var text = document.getElementById('ai-tax-text');
    var stat = document.getElementById('ai-tax-status');
    var running = false, acc = 0, totalInicial = 0, lastId = 0;

    startBtn.addEventListener('click', function (e) {
      e.preventDefault();
      if (running || startBtn.disabled) return;
      running = true; startBtn.disabled = true;
      acc = 0; totalInicial = 0; lastId = 0;
      var includeFailedEl = document.getElementById('ai-tax-include-failed');
      var forceOverwriteEl = document.getElementById('ai-tax-force-overwrite');
      var includeFailed = !!(includeFailedEl && includeFailedEl.checked);
      var forceOverwrite = !!(forceOverwriteEl && forceOverwriteEl.checked);
      var forceReset = forceOverwrite;
      bar.style.width = '0%'; text.textContent = '';
      if (forceReset) stat.textContent = '♻️ Regenerando tudo (tax) — resetando progresso…';
      else if (includeFailed) stat.textContent = '♻️ Reincluindo desistentes (tax)…';
      else stat.textContent = 'Iniciando…';
      step(includeFailed, forceReset);
    });

    function step(includeFailed, forceReset) {
      if (!forceReset && !includeFailed) stat.textContent = 'Processando' + (lastId ? ' #' + lastId + '…' : '…');
      var forceOverwriteEl = document.getElementById('ai-tax-force-overwrite');
      var forceOverwrite = !!(forceOverwriteEl && forceOverwriteEl.checked);
      var fd = new FormData();
      fd.append('action', 'ai_seo_tax_batch');
      fd.append('nonce', cfg.taxBatchNonce);
      fd.append('last_log_id', String(lastLogId));
      if (includeFailed) fd.append('include_failed', '1');
      if (forceReset) fd.append('force_reset', '1');
      if (forceOverwrite) fd.append('force_overwrite', '1');
      fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (!res || !res.success) {
            stat.textContent = 'Erro: ' + (res && res.data ? res.data : 'falha') + ' — clique em Iniciar para retomar.';
            running = false; startBtn.disabled = false; return;
          }
          var d = res.data;
          appendLogs(d.new_logs);
          if (d.rate_limit) {
            var wait = Math.max(5, parseInt(d.retry_after, 10) || 15);
            var pid = (d.results && d.results[0] && d.results[0].term_id) ? d.results[0].term_id : '';
            stat.textContent = '⏳ Rate limit. Aguardando ' + wait + 's antes de retentar termo #' + pid + '…';
            text.textContent = '(' + acc + ' feitos, ' + d.remaining + ' restantes) · ⏳ ' + wait + 's';
            setTimeout(function () { step(false, false); }, wait * 1000);
            return;
          }
          if (totalInicial === 0 && typeof d.before !== 'undefined' && d.before > 0) totalInicial = d.before;
          acc += (d.processed || 0);
          if (d.processed_ids && d.processed_ids.length) lastId = d.processed_ids[d.processed_ids.length - 1];
          var pct;
          if (d.done) pct = 100;
          else if (totalInicial > 0) pct = Math.min(99, Math.round(100 * acc / totalInicial));
          else pct = 0;
          bar.style.width = pct + '%';
          var info = '';
          if (d.results && d.results.length) {
            var r = d.results[0];
            if (r && r.term_id) {
              if (r.skipped) info = ' · termo #' + r.term_id + ' ⏭ ' + (r.message || '').substring(0, 30);
              else if (r.ok) info = ' · termo #' + r.term_id + ' ✓ ' + (r.provider || '') + (r.tokens ? ' · ' + r.tokens + ' tok' : '');
              else info = ' · termo #' + r.term_id + ' ✗ ' + (r.message ? String(r.message).substring(0, 60) : 'erro');
            }
          }
          text.textContent = '(' + acc + ' feitos, ' + d.remaining + ' restantes)' + info;
          if (d.done || d.processed === 0) {
            bar.style.width = '100%';
            stat.textContent = (acc === 0 && d.message) ? d.message : ('Concluído! ' + acc + ' termos processados.');
            running = false; startBtn.disabled = false;
            return;
          }
          setTimeout(function () { step(false, false); }, 250);
        })
        .catch(function (err) {
          stat.textContent = 'Falhou: ' + err.message + ' — clique em Iniciar para retomar.';
          running = false; startBtn.disabled = false;
        });
    }
  })();
})();