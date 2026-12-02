<?php

namespace App\Domain\Jet;

use App\Models\Customer;
use App\Models\JetBet;
use App\Models\JetRound;
use App\Models\WagerSettlement;
use App\Services\WagerService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;

/**
 * A player's manual cash-out during the flight. Runs inside OperationService (Jet fence held): round, bet, then
 * WagerService::settle v1 won (wager, wallet, house). It is priced at the moment the request reached the server
 * (never a client-supplied time or multiplier), so waiting on the fence costs the player nothing: a cash-out that
 * arrived before the crash moment wins even if the loop marked the round crashed meanwhile, as long as it gets the
 * fence before cash-outs close (crash moment + grace; the loop settles the round only after that). A bet whose own
 * target was already passed is paid at that target, as it would have been at settlement.
 */
class CashoutService
{
    public function __construct(private WagerService $wagers, private JetContext $context, private MultiplierCalculator $calculator) {}

    public function cashOut(Customer $customer, int $betId, CarbonInterface $arrivedAt): JetBet
    {
        $found = JetBet::whereKey($betId)->where('customer_id', $customer->id)->first()
            ?? throw new JetException('NOT_FOUND', 404);

        $round = JetRound::whereKey($found->jet_round_id)->lockForUpdate()->firstOrFail();
        $bet = JetBet::whereKey($found->id)->lockForUpdate()->firstOrFail();
        $lockedAt = Date::now();

        if ($bet->status !== JetBet::STATUS_ACTIVE) {
            $this->refuse('ALREADY_SETTLED', $bet, $round, $arrivedAt, $lockedAt);
        }

        if (! $this->isOpen($round, $lockedAt)) {
            $this->refuse('ROUND_CLOSED', $bet, $round, $arrivedAt, $lockedAt);
        }

        $crash = (float) $round->crash_multiplier;
        $live = $this->calculator->currentMultiplier($round->started_at, (float) $round->acceleration_k, $crash, $arrivedAt);

        if (! is_finite($live) || $live < 1 || $live >= $crash) {
            $this->refuse('ROUND_CLOSED', $bet, $round, $arrivedAt, $lockedAt);
        }

        $target = $bet->targetMultiplier();

        if ($live >= (float) $target) {
            $multiplier = $target;
            $gross = Money::grossPayout((string) $bet->stake, $target);
        } else {
            // Rounded down (bcmath truncates), so the receipt never reaches the crash point: equality loses
            $exact = number_format($live, 10, '.', '');
            $multiplier = bcadd($exact, '0', 2);
            $gross = bcmul((string) $bet->stake, $exact, 2);
        }

        $settled = $this->wagers->settle($this->context->wagerKey(), $this->context->productCode(), $bet->wager_reference, [
            'version' => 1,
            'outcome' => WagerSettlement::OUTCOME_WON,
            'payout' => $gross,
            'bonus' => 0,
        ]);

        if ($settled->isRefused()) {
            throw WagerErrorMap::toException($settled);
        }

        $bet->forceFill([
            'status' => JetBet::STATUS_WON,
            'revision' => $bet->revision + 1,
            'cashout_multiplier' => $multiplier,
            'payout' => $settled->settlement->payout,
            'tax' => $settled->settlement->tax,
            'net_payout' => Money::fromHundredths(Money::toHundredths($settled->settlement->payout) - Money::toHundredths($settled->settlement->tax)),
            'cashed_out_at' => $arrivedAt,
            'settled_at' => now(),
        ])->save();

        EventPublisher::changed($customer->id);

        return $bet;
    }

    /**
     * When manual cash-outs on a started round stop being accepted: the crash moment plus the grace.
     */
    public function closesAt(JetRound $round): CarbonInterface
    {
        return $this->crashesAt($round)->addMilliseconds((int) config('jet.cashout_grace_ms'));
    }

    private function isOpen(JetRound $round, CarbonInterface $lockedAt): bool
    {
        if (! $round->started_at) {
            return false;
        }

        return $round->status === JetRound::STATUS_RUNNING
            || ($round->status === JetRound::STATUS_CRASHED && $lockedAt->lessThan($this->closesAt($round)));
    }

    private function crashesAt(JetRound $round): CarbonInterface
    {
        return $this->calculator->crashesAt($round->started_at, (float) $round->acceleration_k, (float) $round->crash_multiplier);
    }

    /**
     * One log line per refused cash-out (the operation rolls back, so nothing else records it). The crash point is
     * logged only once the flight is over; no player data beyond the bet id.
     */
    private function refuse(string $code, JetBet $bet, JetRound $round, CarbonInterface $arrivedAt, CarbonInterface $lockedAt): never
    {
        $crashesAt = $round->started_at ? $this->crashesAt($round) : null;
        $flown = $crashesAt !== null && ($round->crashRevealed() || $lockedAt->greaterThanOrEqualTo($crashesAt));

        Log::info('Jet cash-out refused', [
            'code' => $code,
            'bet_id' => $bet->id,
            'round_number' => $round->round_number,
            'round_status' => $round->status,
            'arrived_at' => $arrivedAt->format('Y-m-d\TH:i:s.uP'),
            'lock_acquired_at' => $lockedAt->format('Y-m-d\TH:i:s.uP'),
            'crash_at' => $flown ? $crashesAt->format('Y-m-d\TH:i:s.uP') : null,
            'crash_multiplier' => $flown ? (string) $round->crash_multiplier : null,
            'multiplier_at_arrival' => $flown ? round($this->calculator->currentMultiplier($round->started_at, (float) $round->acceleration_k, (float) $round->crash_multiplier, $arrivedAt), 4) : null,
        ]);

        throw new JetException($code, 409, 'reconcile');
    }
}
