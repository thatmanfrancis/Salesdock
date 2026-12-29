<?php

namespace App\Support;

class AccentColor
{
    private const DEFAULT = '#16a34a';

    private const READABLE = 4.5;

    /**
     * Shops pick any colour, so buttons and links are adjusted until their text can be read.
     *
     * @return array{fill: string, ink: string, text: string}
     */
    public static function palette(?string $hex): array
    {
        $accent = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $hex) ? strtolower((string) $hex) : self::DEFAULT;
        $text = self::darkenUntilReadable($accent);
        $isLight = self::contrastWithWhite($accent) < 2.5;

        return [
            'fill' => $isLight ? $accent : $text,
            'ink' => $isLight ? '#111827' : '#ffffff',
            'text' => $text,
        ];
    }

    public static function contrastWithWhite(string $hex): float
    {
        $channels = array_map(function (int $value): float {
            $channel = $value / 255;

            return $channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));

        return 1.05 / (0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2] + 0.05);
    }

    private static function darkenUntilReadable(string $hex): string
    {
        while (self::contrastWithWhite($hex) < self::READABLE) {
            $hex = vsprintf('#%02x%02x%02x', array_map(fn (int $value): int => (int) floor($value * 0.95), self::rgb($hex)));
        }

        return $hex;
    }

    /** @return list<int> */
    private static function rgb(string $hex): array
    {
        return array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    }
}
