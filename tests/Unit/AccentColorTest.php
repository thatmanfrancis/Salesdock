<?php

namespace Tests\Unit;

use App\Support\AccentColor;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class AccentColorTest extends TestCase
{
    #[TestWith(['#16a34a', '#ffffff'])]
    #[TestWith(['#fde047', '#111827'])]
    #[TestWith(['#7c3aed', '#ffffff'])]
    #[TestWith([null, '#ffffff'])]
    public function test_text_stays_readable_on_any_shop_colour(?string $accent, string $ink): void
    {
        $palette = AccentColor::palette($accent);

        $this->assertSame($ink, $palette['ink']);
        $this->assertGreaterThanOrEqual(4.5, AccentColor::contrastWithWhite($palette['text']));
    }
}
