<?php
declare(strict_types=1);

return [
    'site_url'    => 'https://kurstoday.uz',
    'storage'     => __DIR__ . '/../storage',
    // Currencies shown in the bank table, in tab order.
    'currencies'  => ['USD', 'EUR', 'RUB', 'GBP', 'KZT'],
    // Extra CBU currencies shown in the top cards (bank table currencies come first).
    'cbu_cards'   => ['USD', 'EUR', 'RUB', 'GBP', 'KZT', 'CNY'],
    'sources' => [
        'cbu'  => 'https://cbu.uz/uz/arkhiv-kursov-valyut/json/',
        'bank' => 'https://bank.uz/currency',
    ],
    'http_timeout' => 20,
    'user_agent'   => 'Mozilla/5.0 (compatible; KursTodayBot/1.0; +https://kurstoday.uz)',
    // Data older than this (seconds) is shown with a "stale" warning.
    'stale_after'  => 6 * 3600,
];
