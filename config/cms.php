<?php

// Environment-driven CMS settings only. Everything structural (models,
// resources, builder blocks, site discovery, menu locations) is registered in
// code via Mmoollllee\Cms\Cms in a service provider, and panel options (path,
// vite theme, …) live on the Panel in the app's PanelProvider — see
// docs/CUSTOMIZATION.md. These defaults merge UNDER the app config; publishing
// this file is optional since every value is env-backed.

return [

    /*
    | Tenant whose branding is inherited by tenants without own values.
    | Defaults to lowest-id tenant.
    */
    'default_branding_tenant_id' => env('CMS_BRANDING_TENANT_ID'),

    /*
    | Local-dev only: credentials the panel login form prefills when
    | APP_ENV=local (null = never prefill). Credentials belong in the
    | environment, not in code.
    */
    'dev_login' => [
        'email' => env('CMS_DEV_LOGIN_EMAIL'),
        'password' => env('CMS_DEV_LOGIN_PASSWORD'),
    ],

    /*
    | Redirects & 404 management (redirection.me-style). All lookups are served from a
    | per-tenant cached map so valid pages add no DB queries; 404 logging + hit counting
    | happen after the response is flushed (deferred) and throttled.
    |
    | enabled            master switch for active-redirect resolution.
    | log_not_found      collect unmatched paths into not_found_logs.
    | count_hits         maintain redirect/404 hit counters (deferred).
    | auto_redirect      auto-redirect the visitor when the fuzzy resolver is very confident.
    | auto_threshold     score (0..1) at/above which a match auto-redirects.
    | suggest_threshold  score (0..1) at/above which a match is offered as "Meinten Sie?".
    | max_suggestions    how many "Meinten Sie?" links to show.
    | min_hits           only persist an auto/suggested redirect once a path has been seen this
    |                    many times (anti-bot; the current visitor is still redirected).
    | auto_status        HTTP status for machine-created redirects (302 = temporary/revertible).
    | confirmed_status   status of a redirect saved without one of its own, and the one an
    |                    automatic redirect is promoted to once an admin edits it.
    | on_rename          'keep' leaves a permanent redirect behind whenever a page's path
    |                    moves — from the panel, a revision restore, Duplizieren, a reorder,
    |                    an import or the console alike, since the move is what costs the
    |                    address and none of those can be asked. 'never' writes none.
    |                    Taking an address BACK from a redirect is the editor's decision and
    |                    is offered on the Pfad field itself.
    | prune_after_days   delete low-traffic 404 logs older than this many days.
    | prune_min_hits     404 logs with fewer hits than this are eligible for pruning.
    | ignore_extensions  request paths ending in these are never logged (bot/probe noise).
    | ignore_paths       Str::is() wildcards (case-insensitive, `*` crosses slashes) for
    |                    probe paths that are never logged: dotfiles and dot-directories
    |                    (.env*, .git, .well-known), script probes (.php7, .php~), URL
    |                    schemes and phone numbers resolved as paths (tel:, /+49…), the
    |                    "null"/"undefined" of script-running crawlers, WordPress, Joomla,
    |                    Drupal and shop internals, and exploit endpoints (/graphql, /shell).
    |                    Generic words a person might type (/admin, /login) stay logged:
    |                    a redirect is the better answer there. So do uploads and theme
    |                    assets under /wp-content, since after a relaunch those are real old
    |                    links worth a redirect. A request whose referer is its own URL on
    |                    the same host (a scanner guessing "/blog" from "/blog/") is never
    |                    logged either.
    |                    The daily prune also deletes rows these rules match, so extending
    |                    them cleans up the log.
    */
    'redirects' => [
        'enabled' => true,
        'log_not_found' => true,
        'count_hits' => true,
        'auto_redirect' => true,
        'auto_threshold' => 0.92,
        'suggest_threshold' => 0.5,
        'max_suggestions' => 3,
        'min_hits' => 2,
        'auto_status' => 302,
        'confirmed_status' => 301,
        'on_rename' => 'keep',
        'prune_after_days' => 90,
        'prune_min_hits' => 3,
        'ignore_extensions' => [
            'php', 'env', 'asp', 'aspx', 'cgi', 'jsp', 'sql', 'bak',
            'map', 'txt', 'ini', 'log', 'yml', 'yaml', 'sh', 'old', 'swp', 'json',
            'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar',
        ],
        'ignore_paths' => [
            '*/.*',
            '*.php.*',
            '*.php~',
            '*:*',
            '*/+*',
            '*/%2b*',
            '*/null',
            '*/undefined',
            '/_*',
            '/wp',
            '/wordpress',
            '/wp-content',
            '/wp-content/uploads',
            '*/wp-admin*',
            '*/wp-includes/*',
            '*/wp-content/plugins/*',
            '*/wp-json*',
            '*/wp-login*',
            '/administrator*',
            '/components/com_*',
            '/admin/*',
            '/admin_*',
            '/adminpanel*',
            '/sites/default/*',
            '/magento_version',
            '/sales_order',
            '/key/index',
            '/index/key',
            '/graphql',
            '/rest',
            '/ip',
            '/shell',
            '/webshell',
            '/media/system/*',
            '/cgi-bin/*',
            '/phpmyadmin*',
            '/phpinfo*',
            '/env',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenant invitations
    |--------------------------------------------------------------------------
    | expires_after_days  how long an invitation link stays valid. It bounds the
    |        signed accept URL as well as the model check, so a lapsed link is
    |        refused by the signature before any row is read. An expired
    |        invitation stays in the panel list and can be re-sent.
    */
    'invitations' => [
        'expires_after_days' => (int) env('CMS_INVITATIONS_EXPIRE_DAYS', 14),
    ],

];
