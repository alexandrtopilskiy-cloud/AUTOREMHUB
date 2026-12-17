<?php

declare(strict_types=1);

return [
    'base_url' => env('STO_INTEGRATION_BASE_URL', 'https://sto.autoremhub.ru/api/integrations/v1'),
    'revocation_worker' => env('ARH_STO_REVOCATION_WORKER', false),
    'reservation_flow' => env('ARH_STO_RESERVATION_FLOW', false),
    'reservation_worker' => env('ARH_STO_RESERVATION_WORKER', false),
    'bootstrap_token' => env('ARH_BOOTSTRAP_TOKEN'),
];
