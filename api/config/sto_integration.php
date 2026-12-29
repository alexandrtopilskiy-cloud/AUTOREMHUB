<?php

declare(strict_types=1);

return [
    'base_url' => env('STO_INTEGRATION_BASE_URL', 'https://sto.autoremhub.ru/api/integrations/v1'),
    'revocation_worker' => env('ARH_STO_REVOCATION_WORKER', false),
    'reservation_flow' => env('ARH_STO_RESERVATION_FLOW', false),
    'production_flow' => env('ARH_STO_PRODUCTION_FLOW', false),
    'reservation_expiry' => env('ARH_STO_RESERVATION_EXPIRY', false),
    'reservation_worker' => env('ARH_STO_RESERVATION_WORKER', false),
    'technology_rules_json' => env('ARH_STO_TECH_RULES_JSON'),
    'bootstrap_token' => env('ARH_BOOTSTRAP_TOKEN'),
];

