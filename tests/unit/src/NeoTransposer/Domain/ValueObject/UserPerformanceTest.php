<?php

namespace NeoTransposer\Tests\Domain\ValueObject;

use Illuminate\Foundation\Testing\TestCase;
use NeoTransposer\Domain\ValueObject\UserPerformance;

class UserPerformanceTest extends TestCase
{
    public function test_group_limits(): void
    {
        // [positive feedbacks, all feedbacks, expected group]
        $cases = [
            [0, 0, 'none'],
            [0, 1, '0-24'],
            [249, 1000, '0-24'],
            [1, 4, '25-49'],
            [499, 1000, '25-49'],
            [1, 2, '50-74'],
            [749, 1000, '50-74'],
            [3, 4, '75-99'],
            [999, 1000, '75-99'],
            [1, 1, '100'],
            [7, 7, '100'],
        ];

        foreach ($cases as [$positive, $all, $expected]) {
            $sut = new UserPerformance($all, $all ? $positive / $all : 0);
            $this->assertSame($expected, $sut->group(), "$positive positive of $all");
        }
    }
}
