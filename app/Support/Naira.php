<?php

namespace App\Support;

class Naira
{
    /** Whole amounts drop the ".00" so prices stay short on a phone. */
    public static function format(float|int|string|null $amount): string
    {
        $amount = round((float) $amount, 2);

        return '₦'.number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2);
    }
}
