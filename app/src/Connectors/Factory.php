<?php

namespace SEOAgentApp\Connectors;

use SEOAgentApp\Site;

final class Factory
{
    public static function for(Site $site): Connector
    {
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
