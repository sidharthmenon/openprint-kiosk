<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\PageRange;
use PHPUnit\Framework\TestCase;

class PageRangeTest extends TestCase
{
    public function test_it_follows_the_srs_grammar(): void
    {
        $this->assertSame([1, 2, 3], PageRange::select(null, 3));
        $this->assertSame([2, 3, 4, 9], PageRange::select('2-4,9', 10));
        $this->assertSame([2, 3, 4, 9], PageRange::select(' 9, 2-4 ,3 ', 10));
        $this->assertSame([8, 9, 10], PageRange::select('8-', 10));
        $this->assertSame([9, 10], PageRange::select('9-20', 10));
    }

    public function test_bad_or_empty_selections_are_rejected(): void
    {
        foreach (['abc', '0', '5-3', '1,,2', '-3', '11-12'] as $range) {
            $this->assertNull(PageRange::select($range, 10), $range);
        }
    }
}
