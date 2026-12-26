<?php

namespace App\Support;

class Kenya
{
    public const COUNTIES = ['Baringo', 'Bomet', 'Bungoma', 'Busia', 'Elgeyo-Marakwet', 'Embu', 'Garissa', 'Homa Bay', 'Isiolo', 'Kajiado', 'Kakamega',
        'Kericho', 'Kiambu', 'Kilifi', 'Kirinyaga', 'Kisii', 'Kisumu', 'Kitui', 'Kwale', 'Laikipia', 'Lamu', 'Machakos', 'Makueni', 'Mandera', 'Marsabit',
        'Meru', 'Migori', 'Mombasa', "Murang'a", 'Nairobi', 'Nakuru', 'Nandi', 'Narok', 'Nyamira', 'Nyandarua', 'Nyeri', 'Samburu', 'Siaya', 'Taita-Taveta',
        'Tana River', 'Tharaka-Nithi', 'Trans Nzoia', 'Turkana', 'Uasin Gishu', 'Vihiga', 'Wajir', 'West Pokot'];

    /**
     * Reads a Google Maps link, or "latitude, longitude", into the columns that hold it.
     * Short links (maps.app.goo.gl) carry no coordinates, so only the link is kept.
     *
     * @return array{map_url: ?string, latitude: ?float, longitude: ?float}|null null when it is neither
     */
    public static function location(?string $text): ?array
    {
        $text = trim((string) $text);
        $out = ['map_url' => null, 'latitude' => null, 'longitude' => null];
        if ($text === '') {
            return $out;
        }
        $number = '(-?\d{1,3}(?:\.\d+)?)';
        if (preg_match("/^$number\s*,\s*$number$/", $text, $m)) {
            return self::inKenya((float) $m[1], (float) $m[2]) ? ['latitude' => (float) $m[1], 'longitude' => (float) $m[2]] + $out : null;
        }
        $host = strtolower((string) parse_url($text, PHP_URL_HOST));
        if (parse_url($text, PHP_URL_SCHEME) !== 'https' || ! preg_match('/^((www\.|maps\.)?google\.(com|co\.ke)|maps\.app\.goo\.gl|goo\.gl|g\.co)$/', $host)) {
            return null;
        }
        $out['map_url'] = $text;
        // The pin itself comes first; "@" is only where the map was centred.
        foreach (["/!3d$number!4d$number/", "/[?&](?:q|query|ll)=$number(?:,|%2C)$number/i", "/@$number,$number/"] as $pattern) {
            if (preg_match($pattern, $text, $m) && self::inKenya((float) $m[1], (float) $m[2])) {
                return ['latitude' => (float) $m[1], 'longitude' => (float) $m[2]] + $out;
            }
        }

        return $out;
    }

    /** A generous box around the country, to catch swapped or mistyped numbers. */
    public static function inKenya(float $lat, float $lng): bool
    {
        return $lat >= -5 && $lat <= 5.6 && $lng >= 33.8 && $lng <= 42;
    }
}