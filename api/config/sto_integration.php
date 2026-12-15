<?php

declare(strict_types=1);

return [
    'revocation_worker' => env('ARH_STO_REVOCATION_WORKER', false),
    'bootstrap_token' => env('ARH_BOOTSTRAP_TOKEN'),
];
