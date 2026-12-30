<?php

namespace Leela\Ops\Blessings;

/** The levels of the blessings scheme: 1 strip = 1 point. Gifts are given once per level and member. */
final class Levels
{
    /** level => points needed, lowest first */
    public const POINTS = ['spark' => 10, 'glow' => 25, 'flame' => 50, 'radiance' => 100];

    public const GIFTS = [
        'spark' => 'A blessing by name', 'glow' => 'Sample sticks', 'flame' => '50 g pouch', 'radiance' => 'Leela souvenir (incense holder)',
    ];

    /** @return list<string> every level reached with this many points */
    public static function reached(int $points): array
    {
        return array_keys(array_filter(self::POINTS, fn (int $needed) => $points >= $needed));
    }
}
