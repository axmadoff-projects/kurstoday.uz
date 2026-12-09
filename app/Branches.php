<?php
declare(strict_types=1);

/**
 * Bank branches from OpenStreetMap (Overpass API), matched to bank.uz slugs by name.
 */
final class Branches
{
    public const QUERY = '[out:json][timeout:120];area["ISO3166-1"="UZ"][admin_level=2]->.uz;'
        . '(node["amenity"="bank"](area.uz);way["amenity"="bank"](area.uz););out center tags;';

    /** slug => regex (lowercase, Latin and Cyrillic spellings seen in OSM). */
    public const ALIASES = [
        'kapitalbank'            => '/kapital|капитал/u',
        'nbu'                    => '/\bnbu\b|нбу|milliy bank|национальн|national bank|milliybank|нацбанк/u',
        'xalq-bank'              => '/xalq|халк|халқ|народный банк|\bhalk/u',
        'asaka-bank'             => '/asaka|асака/u',
        'ipoteka-bank'           => '/ipoteka|ипотека/u',
        'agrobank'               => '/agro ?bank|агро ?банк/u',
        'hamkorbank'             => '/hamkor|хамкор|ҳамкор/u',
        'ipakyulibank'           => '/ipak ?yo|ипак йу|ипак йў|ipakyuli/u',
        'invest-finance-bank'    => '/infin|инфин|invest ?finance/u',
        'anor-bank'              => '/anor ?bank|анор ?банк/u',
        'apexbank'               => '/apex|апекс/u',
        'hayot-bank'             => '/hayot|ҳаёт|хаёт/u',
        'universalbank'          => '/universal ?bank|универсал ?банк/u',
        'orient-finans-bank'     => '/orient ?fin|ориент ?фин/u',
        'qishloq-qurilish-bank'  => '/qishloq|кишлок|қишлоқ|\bbrb\b|бизнесни ривож|business development/u',
        'sanoat-qurilish-bank'   => '/sanoat|саноат|promstroy|промстрой|\bsqb\b/u',
        'ravnaq-bank'            => '/octo ?bank|окто ?банк|ravnaq|равнак|равнақ/u',
        'savdogar-bank'          => '/garant ?bank|гарант ?банк|savdogar|савдогар/u',
        'aloqabank'              => '/aloqa|алока|алоқа/u',
        'turonbank'              => '/turon|турон/u',
        'tenge-bank'             => '/tenge|тенге/u',
        'ziraat-bank-uzbekistan' => '/ziraat|зираат/u',
        'poytaxtbank'            => '/poytaxt|пойтахт/u',
        'mikrokreditbank'        => '/mikrokredit|микрокредит|mkbank/u',
        'uzkdb-bank'             => '/\bkdb\b/u',
        'trastbank'              => '/trast ?bank|траст ?банк/u',
        'davr-bank'              => '/davr|давр/u',
        'asia-alliance-bank'     => '/asia ?alliance|азия ?альянс|осиё альянс/u',
        'smartbank'              => '/open ?bank|опен ?банк|smart ?bank/u',
    ];

    public static function matchSlug(array $tags): ?string
    {
        $text = mb_strtolower(implode(' | ', array_filter([
            $tags['brand'] ?? null, $tags['name'] ?? null, $tags['operator'] ?? null,
            $tags['name:ru'] ?? null, $tags['name:uz'] ?? null, $tags['name:en'] ?? null,
        ])));
        if ($text === '') {
            return null;
        }
        foreach (self::ALIASES as $slug => $re) {
            if (preg_match($re, $text)) {
                return $slug;
            }
        }
        return null;
    }

    /** @return list<array{slug:string, name:string, lat:float, lon:float, addr:string, hours:string}> */
    public static function parse(string $json): array
    {
        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($data['elements'] ?? [] as $el) {
            $tags = $el['tags'] ?? [];
            $lat = $el['lat'] ?? $el['center']['lat'] ?? null;
            $lon = $el['lon'] ?? $el['center']['lon'] ?? null;
            $slug = self::matchSlug($tags);
            if ($slug === null || $lat === null || $lon === null) {
                continue;
            }
            $addr = trim(implode(', ', array_filter([
                $tags['addr:city'] ?? null,
                trim(($tags['addr:street'] ?? '') . ' ' . ($tags['addr:housenumber'] ?? '')),
            ])));
            $out[] = [
                'slug'  => $slug,
                'name'  => (string) ($tags['name'] ?? $tags['brand'] ?? ''),
                'lat'   => round((float) $lat, 6),
                'lon'   => round((float) $lon, 6),
                'addr'  => $addr,
                'hours' => (string) ($tags['opening_hours'] ?? ''),
            ];
        }
        if (count($out) < 20) {
            throw new RuntimeException('branches: only ' . count($out) . ' matched, keeping the old list');
        }
        return $out;
    }
}
