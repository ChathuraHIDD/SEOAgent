<?php

namespace SEOAgent;

final class Plugin
{
    private static ?Plugin $instance = null;

    public static function instance(): Plugin
    {
        return self::$instance ??= new Plugin();
    }

    public function boot(): void
    {
        Installer::maybe_upgrade();

        Scheduler::register();
        Frontend\Output::register();
        Frontend\AiVisibility::register();
        Sources\IndexNow::register();

        if (is_admin()) {
            Admin\AdminUI::register();
        }

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('seo-agent', Cli::class);
        }
    }
}
