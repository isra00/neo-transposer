<?php

namespace NeoTransposer\Domain\ValueObject;

final class UserPerformance
{
    public function __construct(
        protected int $reports,
        protected float $score)
    {
    }

    public function reports(): int
    {
        return $this->reports;
    }

    public function score(): float
    {
        return $this->score;
    }

    /**
     * The score as a range of percentages, to compare groups of users in Google Analytics.
     */
    public function group(): string
    {
        return match (true) {
            $this->reports === 0 => 'none',
            $this->score < 0.25  => '0-24',
            $this->score < 0.5   => '25-49',
            $this->score < 0.75  => '50-74',
            $this->score < 1     => '75-99',
            default              => '100',
        };
    }
}
