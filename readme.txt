=== AI SEO Organizer ===
Contributors: você
Tags: seo, yoast, rank-math, ai, openai, groq, gemini, images, alt
Requires at least: 5.5
Tested up to: 6.5
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPLv2 or later

Multi-provedor de IA para preencher Yoast SEO / Rank Math, alt/title de imagens e categorias.

== Description ==

- Suporta **Yoast SEO** e **Rank Math** (detecção automática, com override manual).
- Suporta **N post types públicos** (você escolhe quais processar).
- Fallback entre 2 provedores (Groq, DeepSeek, OpenAI, OpenRouter).
- **Vision**: envia imagens para a IA ver de verdade (sem "capa do artigo").
- Processamento em lote com barra de progresso.
- Sanitização agressiva de alt/title.

== Changelog ==

= 2.0.0 =
* Adicionado suporte a Rank Math SEO (além de Yoast).
* Adicionado seletor de post types (antes só "post").
* Código reestruturado em classes separadas (includes/).
* CSS/JS movidos para assets/.

= 1.6.1 =
* Versão original monolítica.
