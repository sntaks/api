<?php

namespace App\Domain\Jet;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;

/**
 * The closed-form flight curve M(t) = e^(k·t), unchanged from the crash server.
 */
class MultiplierCalculator
{
    public function crashDelaySeconds(float $crashMultiplier, float $k): float
    {
        return log($crashMultiplier) / $k;
    }

    /**
     * The moment the curve reaches the crash point: the flight's true end, which the loop only observes later.
     */
    public function crashesAt(CarbonInterface $startedAt, float $k, float $crashMultiplier): CarbonInterface
    {
        return $startedAt->copy()->addMicroseconds((int) round($this->crashDelaySeconds($crashMultiplier, $k) * 1_000_000));
    }

    public function currentMultiplier(CarbonInterface $startedAt, float $k, float $crashMultiplier, ?CarbonInterface $now = null): float
    {
        $now ??= Date::now();
        $elapsedSeconds = max(0, $startedAt->diffInMilliseconds($now, false) / 1000);

        return min(exp($k * $elapsedSeconds), $crashMultiplier);
    }
}
