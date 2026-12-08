<?php

/**
 * SEO Agent dashboard. Serve this folder only (php -S 127.0.0.1:8787 -t public).
 */

require dirname(__DIR__) . '/vendor/autoload.php';

(new SEOAgentApp\Web\Controller())->handle();
