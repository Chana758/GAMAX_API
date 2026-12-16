<?php

/*
| Proxies in front of the app (Render, a load balancer...). Their X-Forwarded-* headers give the
| visitor's real address, which the rate limits need. Comma list; REMOTE_ADDR = whoever connects.
| Leave it empty when visitors reach the web server directly (the VPS setup in docs/DEPLOY.md).
*/

return [
    'proxies' => env('TRUSTED_PROXIES'),
];
