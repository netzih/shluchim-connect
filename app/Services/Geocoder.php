<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Turns a ZIP code or "City, State" into coordinates and a time zone, using Open-Meteo's free geocoding API.
 */
class Geocoder
{
    private const US_STATES = [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California', 'CO' => 'Colorado',
        'CT' => 'Connecticut', 'DE' => 'Delaware', 'DC' => 'District of Columbia', 'FL' => 'Florida', 'GA' => 'Georgia',
        'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas',
        'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland', 'MA' => 'Massachusetts',
        'MI' => 'Michigan', 'MN' => 'Minnesota', 'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana',
        'NE' => 'Nebraska', 'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico',
        'NY' => 'New York', 'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma',
        'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island', 'SC' => 'South Carolina', 'SD' => 'South Dakota',
        'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington',
        'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
    ];

    /**
     * @return array{label: string, latitude: float, longitude: float, timezone: string, in_israel: bool}|null
     */
    public function lookup(string $query): ?array
    {
        $query = trim($query);

        if ($query === '') {
            return null;
        }

        $isUsZip = (bool) preg_match('/^\d{5}(-\d{4})?$/', $query);
        $parts = array_map('trim', explode(',', $query));
        $name = $isUsZip ? substr($query, 0, 5) : $parts[0];
        $qualifier = $isUsZip ? null : ($parts[1] ?? null);

        $results = Http::timeout(10)
            ->get('https://geocoding-api.open-meteo.com/v1/search', array_filter([
                'name' => $name,
                'count' => 10,
                'language' => 'en',
                'format' => 'json',
                'countryCode' => $isUsZip ? 'US' : null,
            ]))
            ->throw()
            ->json('results') ?? [];

        if ($qualifier) {
            $wanted = strtolower(self::US_STATES[strtoupper($qualifier)] ?? $qualifier);
            $results = array_values(array_filter($results, fn (array $r): bool => in_array($wanted, array_map('strtolower', array_filter([
                $r['admin1'] ?? null, $r['country'] ?? null, $r['country_code'] ?? null,
            ])), true)));
        }

        $match = $results[0] ?? null;

        if (! $match || ! isset($match['latitude'], $match['longitude'], $match['timezone'])) {
            return null;
        }

        return [
            'label' => implode(', ', array_filter([$match['name'] ?? null, $match['admin1'] ?? null, $match['country_code'] ?? null])),
            'latitude' => round((float) $match['latitude'], 6),
            'longitude' => round((float) $match['longitude'], 6),
            'timezone' => $match['timezone'],
            'in_israel' => ($match['country_code'] ?? null) === 'IL',
        ];
    }
}
