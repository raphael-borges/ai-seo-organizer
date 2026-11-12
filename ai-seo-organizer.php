<?php

/**
 * Plugin Name: AI SEO Organizer
 * Description: Multi-provedor com fallback e vision. SEO de posts e taxonomias (categoria/tag/CPT tax). Backlinks automáticos. Suporta Yoast e Rank Math.
 * Version: 2.2.1
 * Author: Você
 * Text Domain: ai-seo-organizer
 */

if (!defined('ABSPATH')) exit;

define('AI_SEO_ORG_VERSION', '2.2.0');
define('AI_SEO_ORG_FILE', __FILE__);
define('AI_SEO_ORG_DIR',  plugin_dir_path(__FILE__));
define('AI_SEO_ORG_URL',  plugin_dir_url(__FILE__));

require_once AI_SEO_ORG_DIR . 'includes/class-settings.php';
require_once AI_SEO_ORG_DIR . 'includes/class-seo.php';
require_once AI_SEO_ORG_DIR . 'includes/class-image.php';
require_once AI_SEO_ORG_DIR . 'includes/class-prompt.php';
require_once AI_SEO_ORG_DIR . 'includes/class-providers.php';
require_once AI_SEO_ORG_DIR . 'includes/class-api.php';
require_once AI_SEO_ORG_DIR . 'includes/class-processor.php';
require_once AI_SEO_ORG_DIR . 'includes/class-batch.php';
require_once AI_SEO_ORG_DIR . 'includes/class-logger.php';
require_once AI_SEO_ORG_DIR . 'includes/class-backlinks.php';
require_once AI_SEO_ORG_DIR . 'includes/class-taxonomy-processor.php';
require_once AI_SEO_ORG_DIR . 'includes/class-taxonomy-batch.php';
require_once AI_SEO_ORG_DIR . 'includes/class-admin.php';
require_once AI_SEO_ORG_DIR . 'includes/class-plugin.php';

AI_SEO_Plugin::instance();
