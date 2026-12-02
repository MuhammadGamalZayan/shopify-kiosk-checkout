<?php

/*
| CORS is switched off on purpose: the kiosk page calls its own store domain
| (/apps/kiosk/...) and Shopify forwards the request to Laravel server-to-server,
| so no browser ever calls this application cross-origin.
*/
return [

    'paths' => [],

    'allowed_methods' => [],

    'allowed_origins' => [],

    'allowed_origins_patterns' => [],

    'allowed_headers' => [],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
