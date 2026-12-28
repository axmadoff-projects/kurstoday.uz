<?php
declare(strict_types=1);

return [
    'site_url'    => 'https://kurstoday.uz',
    // Editable from the admin panel (storage/settings.json overrides these).
    'settings'    => [
        'telegram_url' => '',
    ],
    'storage'     => __DIR__ . '/../storage',
    // Currencies shown in the bank table, in tab order.
    'currencies'  => ['USD', 'EUR', 'RUB', 'GBP', 'KZT'],
    // Extra CBU currencies shown in the top cards (bank table currencies come first).
    'cbu_cards'   => ['USD', 'EUR', 'RUB', 'GBP', 'KZT', 'CNY'],
    'sources' => [
        'cbu'  => 'https://cbu.uz/uz/arkhiv-kursov-valyut/json/',
        // %s = Y-m-d
        'cbu_by_date' => 'https://cbu.uz/uz/arkhiv-kursov-valyut/json/all/%s/',
        // Backups when cbu.uz does not answer, in order of trust (the exchange archive is added as the last resort).
        'cbu_mirrors' => [
            'uzrates.uz'     => 'https://uzrates.uz/kurs-ot-czb-uzbekistana/',
            'spot.uz'        => 'https://www.spot.uz/ru/currency/',
            'goldenpages.uz' => 'https://www.goldenpages.uz/kurs/',
        ],
        'bank' => 'https://bank.uz/currency',
        // Overpass mirrors, tried in order.
        'overpass' => [
            'https://overpass-api.de/api/interpreter',
            'https://overpass.private.coffee/api/interpreter',
            'https://overpass.openstreetmap.fr/api/interpreter',
            'https://maps.mail.ru/osm/tools/overpass/api/interpreter',
        ],
    ],
    // CBU history for charts: days kept, and how many missing days to backfill per cron run.
    'history_days'     => 30,
    'history_backfill' => 8,
    // CBU archive pages (/arxiv/): days kept, and how many old days to fetch per cron run.
    'archive_days'     => 400,
    'archive_backfill' => 25,
    // How long per-bank rate changes are kept (seconds): one week.
    'bank_history_seconds' => 400 * 86400,
    'branches_max_age' => 7 * 86400,
    'http_timeout' => 20,
    'user_agent'   => 'Mozilla/5.0 (compatible; KursTodayBot/1.0; +https://kurstoday.uz)',
    // Drop a bank quote that sells below / buys above the CBU rate by more than this share (source errors).
    'outlier_tolerance' => 0.03,
    // Data older than this (seconds) is shown with a "stale" warning.
    'stale_after'  => 6 * 3600,
];
