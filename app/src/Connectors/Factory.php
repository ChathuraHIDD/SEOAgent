<?php

namespace SEOAgentApp\Connectors;

use SEOAgentApp\Site;

final class Factory
{
    /** Test seam: when set, returns the connector for every site. */
    public static ?\Closure $override = null;

    public static function for(Site $site): Connector
    {
        if (self::$override) {
            return (self::$override)($site);
        }
        $c = $site->credentials();
        return match ($site->platform()) {
            'wordpress' => !empty($c['username']) && !empty($c['app_password'])
                ? new WordPress($site->baseUrl(), $c['username'], $c['app_password'])
                : new Generic($site->baseUrl()),
            'shopify' => !empty($c['shop']) && !empty($c['access_token'])
                ? new Shopify($site->baseUrl(), $c['shop'], $c['access_token'])
                : new Generic($site->baseUrl()),
            default => new Generic($site->baseUrl()),
        };
    }
}
