<?php
/**
 * Plugin Name:       SEO Agent – Autonomous AI SEO Specialist
 * Description:       An autonomous, Claude-powered SEO agent that monitors rankings, audits the site, analyses competitors, optimises pages and learns from the results. Every change is logged and reversible.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      8.1
 * Author:            SEO Agent
 * License:           GPL-2.0-or-later
 * Text Domain:       seo-agent
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SEO_AGENT_VERSION', '1.0.0');
define('SEO_AGENT_FILE', __FILE__);
define('SEO_AGENT_DIR', plugin_dir_path(__FILE__));
define('SEO_AGENT_URL', plugin_dir_url(__FILE__));

if (!file_exists(SEO_AGENT_DIR . 'vendor/autoload.php')) {
    add_action('admin_notices', static function () {
        echo '<div class="notice notice-error"><p><strong>SEO Agent:</strong> dependencies are missing. '
            . 'Install the packaged release zip, or run <code>composer install --no-dev</code> inside the plugin folder.</p></div>';
    });
    return;
}

require_once SEO_AGENT_DIR . 'vendor/autoload.php';

register_activation_hook(__FILE__, [\SEOAgent\Installer::class, 'activate']);
register_deactivation_hook(__FILE__, [\SEOAgent\Installer::class, 'deactivate']);

add_action('plugins_loaded', static function () {
    \SEOAgent\Plugin::instance()->boot();
});
