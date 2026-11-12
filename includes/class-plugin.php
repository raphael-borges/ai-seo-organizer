<?php
if (!defined('ABSPATH')) exit;

class AI_SEO_Plugin
{
    private static $instance = null;

    public static function instance()
    {
        if (self::$instance === null) self::$instance = new self();
        return self::$instance;
    }

    private function __construct()
    {
        add_action('admin_menu',            array('AI_SEO_Admin', 'add_menu'));
        add_action('admin_enqueue_scripts', array('AI_SEO_Admin', 'enqueue_assets'));

        add_action('wp_ajax_ai_seo_batch',              array('AI_SEO_Batch', 'ajax_batch'));
        add_action('wp_ajax_ai_seo_list_models',        array('AI_SEO_Providers', 'ajax_list_models'));
        add_action('wp_ajax_ai_seo_backlinks_batch',    array('AI_SEO_Backlinks', 'ajax_batch'));
        add_action('wp_ajax_ai_seo_tax_batch',          array('AI_SEO_Taxonomy_Batch', 'ajax_batch'));

        add_action('save_post', array('AI_SEO_Backlinks', 'on_save_post'), 20, 3);
    }
}
