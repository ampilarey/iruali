<?php

/*
|--------------------------------------------------------------------------
| Travel eSIMs through eSIM Access (docs/ESIM_PLAN.md)
|--------------------------------------------------------------------------
|
| The access code and secret key are saved in Admin → eSIM (encrypted); the two .env names below are
| a fallback. Prices from eSIM Access are in 1/10,000 of a US dollar.
|
*/

return [
    'base_url' => env('ESIM_ACCESS_URL', 'https://api.esimaccess.com'),
    'access_code' => env('ESIM_ACCESS_CODE'),
    'secret_key' => env('ESIM_ACCESS_SECRET'),

    // eSIM Access allows 8 requests a second
    'timeout' => 20,

    // The plan list is read again this often (esim:sync), and on demand from Admin → eSIM
    'sync_hours' => 6,

    // Until the owner sets them in Admin → eSIM
    'defaults' => ['usd_rate' => 15.42, 'margin_percent' => 25, 'round_to' => 1],

    // Shown first on /esim until the owner chooses (Admin → eSIM)
    'featured' => ['SA', 'IN', 'MY', 'LK'],

    // Where Maldivians travel most, in this order: the first countries of "All destinations" on /esim, before
    // "Show all" is pressed (the featured ones are already shown above as cards). The rest follow A to Z.
    'common' => ['LK', 'IN', 'MY', 'TH', 'SG', 'AE', 'SA', 'TR', 'ID', 'CN', 'QA', 'GB', 'AU', 'JP', 'EG', 'BD', 'NP', 'PK'],
];
