<?php

use App\Domain\Jet\CashoutService;
use App\Domain\Jet\JetException;
use App\Domain\Jet\MultiplierCalculator;
use App\Domain\Jet\RoundRecoveryService;
use App\Domain\Jet\RoundScheduler;
use App\Domain\Jet\RoundService;
use App\Domain\Jet\SettlementService;
use App\Models\Customer;
use App\Models\JetBet;
use App\Models\JetRound;
use App\Models\Product;
use App\Models\Wager;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function () {
    setUpJet($this);
    $this->travelTo('2026-11-23 12:00:00');
    $this->player = Customer::factory()->create(['status' => 1]);
    Wallet::forceCreate(['customer_id' => $this->player->id, 'balance' => 1000]);
});

function jetError(callable $command): string
{
    try {
        $command();
    } catch (JetException $e) {
        return $e->errorCode;
    }

    throw new RuntimeException('Expected a JetException');
}

/**
 * Closes the window, starts the flight and moves the clock $seconds into it.
 */
function jetFly(JetRound $round, int $seconds): JetRound
{
    test()->travelTo($round->betting_closes_at);
    $round = app(RoundService::class)->startRound($round);
    test()->travel($seconds)->seconds();

    return $round;
}

function jetCrashAndSettle(JetRound $round): JetRound
{
    return app(SettlementService::class)->settle(app(RoundService::class)->crashRound($round));
}

it('replays a place with the same key and body, and refuses a changed body', function () {
    $round = jetBettingRound();

    $first = jetPlace($this->player, $round, '100.00', null, 'key-1');
    $replay = jetPlace($this->player, $round, '100.00', null, 'key-1');

    expect($replay)->toEqual($first)
        ->and(Wager::count())->toBe(1)
        ->and(JetBet::count())->toBe(1)
        ->and(jetBalance($this->player))->toBe('900.00')
        ->and(jetError(fn () => jetPlace($this->player, $round, '200.00', null, 'key-1')))->toBe('IDEMPOTENCY_CONFLICT')
        ->and(jetBalance($this->player))->toBe('900.00');
});

it('refuses a place the player cannot fund or above the stake limit, leaving no bet, wager or operation', function (string $stake, string $code) {
    $round = jetBettingRound();

    expect(jetError(fn () => jetPlace($this->player, $round, $stake)))->toBe($code)
        ->and(Wager::count())->toBe(0)
        ->and(JetBet::count())->toBe(0)
        ->and(DB::table('jet_operations')->count())->toBe(0)
        ->and(jetBalance($this->player))->toBe('1000.00');
})->with([
    'insufficient funds' => ['1500.00', 'INSUFFICIENT_FUNDS'],
    'above max stake' => ['2500.00', 'LIMIT_EXCEEDED'],
    'below min stake' => ['5.00', 'LIMIT_EXCEEDED'],
]);

it('refuses a place once the betting window has closed', function () {
    $round = jetBettingRound();
    $this->travelTo($round->betting_closes_at);

    expect(jetError(fn () => jetPlace($this->player, $round, '100.00')))->toBe('ROUND_CLOSED')
        ->and(Wager::count())->toBe(0);
});

it('pays a manual cash-out once, at the server multiplier, with winnings tax on the profit', function () {
    $round = jetBettingRound('2.00');
    $bet = jetPlace($this->player, $round, '100.00')['bet'];
    jetFly($round, 1);

    $receipt = jetCashOut($this->player, $bet['id']);

    // e^(0.25 × 1) = 1.2840…: gross 128.40, tax 20% × 28.40 = 5.68, net 122.72
    expect($receipt['bet'])->toMatchArray(['status' => 'won', 'cashout_multiplier' => '1.28', 'gross_payout' => '128.40', 'tax' => '5.68', 'payout' => '122.72'])
        ->and(jetBalance($this->player))->toBe('1022.72')
        ->and(jetError(fn () => jetCashOut($this->player, $bet['id'])))->toBe('ALREADY_SETTLED')
        ->and(jetBalance($this->player))->toBe('1022.72');
});

/**
 * A 1.90 round flown to $seconds after take-off and marked crashed by the loop (the crash moment is about 2.5675 s).
 *
 * @return array{0: JetRound, 1: array<string, mixed>, 2: array<string, mixed>}
 */
function jetCrashedNearOneNinety(Customer $player, float $seconds = 2.6): array
{
    $round = jetBettingRound('1.90');
    $manual = jetPlace($player, $round, '100.00')['bet'];
    $auto = jetPlace($player, $round, '100.00', '1.95')['bet'];
    $round = jetFly($round, 0);
    test()->travelTo($round->started_at->copy()->addMilliseconds((int) ($seconds * 1000)));

    return [app(RoundService::class)->crashRound($round), $manual, $auto];
}

it('pays a cash-out that arrived before the crash but got the fence after the loop crashed the round, once, then settles the rest', function () {
    [$round, $manual, $auto] = jetCrashedNearOneNinety($this->player);
    $arrivedAt = $round->started_at->copy()->addMilliseconds(2500);
    $this->travelTo($round->started_at->copy()->addMilliseconds(2900));

    $receipt = jetCashOut($this->player, $manual['id'], null, $arrivedAt);

    // e^(0.25 × 2.5) = 1.86824…: both the multiplier and the gross are rounded down
    expect($receipt['bet'])->toMatchArray(['status' => 'won', 'cashout_multiplier' => '1.86', 'gross_payout' => '186.82']);

    $this->travelTo(app(CashoutService::class)->closesAt($round));
    $settled = app(SettlementService::class)->settle($round);
    $manualWager = Wager::where('reference', $manual['bet_reference'])->sole();

    expect($settled->status)->toBe(JetRound::STATUS_SETTLED)
        ->and(JetBet::find($manual['id']))->status->toBe(JetBet::STATUS_WON)->cashout_multiplier->toBe('1.86')
        ->and($manualWager->status)->toBe(Wager::STATUS_WON)
        ->and(DB::table('wager_settlements')->where('wager_id', $manualWager->id)->count())->toBe(1)
        ->and(JetBet::find($auto['id'])->status)->toBe(JetBet::STATUS_LOST);
});

it('refuses a cash-out that arrived at the crash moment, or got the fence after cash-outs closed, and logs it', function (string $arrival, string $lock) {
    Log::spy();
    [$round, $manual] = jetCrashedNearOneNinety($this->player);
    $crashesAt = app(MultiplierCalculator::class)->crashesAt($round->started_at, 0.25, 1.90);
    $closesAt = app(CashoutService::class)->closesAt($round);
    $at = fn (string $moment) => match ($moment) {
        'before crash' => $round->started_at->copy()->addMilliseconds(2500),
        'crash' => $crashesAt->copy(),
        'within grace' => $crashesAt->copy()->addMilliseconds(500),
        'closed' => $closesAt->copy(),
    };
    $this->travelTo($at($lock));

    expect(jetError(fn () => jetCashOut($this->player, $manual['id'], null, $at($arrival))))->toBe('ROUND_CLOSED')
        ->and(JetBet::find($manual['id'])->status)->toBe(JetBet::STATUS_ACTIVE)
        ->and(DB::table('wager_settlements')->count())->toBe(0)
        ->and(DB::table('jet_operations')->count())->toBe(2);

    Log::shouldHaveReceived('info')->once()->with('Jet cash-out refused', Mockery::on(fn (array $context) => $context['code'] === 'ROUND_CLOSED'
        && $context['bet_id'] === $manual['id']
        && $context['round_number'] === $round->round_number
        && $context['crash_multiplier'] === '1.90'
        && $context['arrived_at'] === $at($arrival)->format('Y-m-d\TH:i:s.uP')
        && ! array_diff(array_keys($context), ['code', 'bet_id', 'round_number', 'round_status', 'arrived_at', 'lock_acquired_at', 'crash_at', 'crash_multiplier', 'multiplier_at_arrival'])));
})->with([
    'arrived at the crash moment' => ['crash', 'within grace'],
    'arrived in time, fence taken after the grace' => ['before crash', 'closed'],
]);

it('refuses a cash-out on a settled round', function () {
    [$round, $manual] = jetCrashedNearOneNinety($this->player);
    $arrivedAt = $round->started_at->copy()->addMilliseconds(2500);
    $this->travelTo(app(CashoutService::class)->closesAt($round));
    app(SettlementService::class)->settle($round);

    expect(jetError(fn () => jetCashOut($this->player, $manual['id'], null, $arrivedAt)))->toBe('ALREADY_SETTLED')
        ->and(JetBet::find($manual['id'])->status)->toBe(JetBet::STATUS_LOST)
        ->and(jetBalance($this->player))->toBe('800.00');
});

it('lets the loop settle a crashed round only once manual cash-outs have closed', function () {
    $recovery = app(RoundRecoveryService::class);
    $recovery->acquire();
    $round = jetBettingRound('1.90');
    $this->travelTo($round->betting_closes_at);
    $round = $recovery->tick();
    $closesAt = app(CashoutService::class)->closesAt($round);

    $this->travelTo($round->started_at->copy()->addMilliseconds(2600));
    expect($recovery->tick()->status)->toBe(JetRound::STATUS_CRASHED);

    $this->travelTo($closesAt->copy()->subMillisecond());
    expect($recovery->tick()->status)->toBe(JetRound::STATUS_CRASHED);

    $this->travelTo($closesAt);
    expect($recovery->tick()->status)->toBe(JetRound::STATUS_SETTLED);
});

it('lets the loop finish a round voided during the cash-out grace', function () {
    [$round, $manual] = jetCrashedNearOneNinety($this->player);
    $recovery = app(RoundRecoveryService::class);
    $recovery->acquire();
    // An admin void has taken the round out of play while the loop still holds it as crashed
    DB::table('jet_rounds')->where('id', $round->id)->update(['status' => JetRound::STATUS_VOIDING, 'void_reason' => 'admin test', 'voided_by' => 'admin']);
    $this->travelTo(app(CashoutService::class)->closesAt($round));

    expect(app(SettlementService::class)->settle($round)->status)->toBe(JetRound::STATUS_VOIDING)
        ->and($recovery->tick()->status)->toBe(JetRound::STATUS_VOIDED)
        ->and(JetBet::find($manual['id'])->status)->toBe(JetBet::STATUS_VOID);
});

it('settles auto cash-outs: strictly below the crash wins at the target, exactly at the crash loses', function () {
    $round = jetBettingRound('2.00');
    $below = jetPlace($this->player, $round, '100.00', '1.99')['bet'];
    $atCrash = jetPlace($this->player, $round, '100.00', '2.00')['bet'];
    $round = jetFly($round, 3);

    jetCrashAndSettle($round);

    // 199.00 gross, tax 20% × 99 = 19.80, net 179.20; the other stake is lost
    expect(JetBet::find($below['id']))->status->toBe(JetBet::STATUS_WON)->cashout_multiplier->toBe('1.99')->net_payout->toBe('179.20')
        ->and(JetBet::find($atCrash['id']))->status->toBe(JetBet::STATUS_LOST)
        ->and(Wager::where('reference', $atCrash['bet_reference'])->value('status'))->toBe(Wager::STATUS_LOST)
        ->and(jetBalance($this->player))->toBe('979.20');
});

it('settles a crashed round exactly once, even when settlement runs again', function () {
    $round = jetBettingRound('3.00');
    jetPlace($this->player, $round, '100.00', '1.50');
    $round = app(RoundService::class)->crashRound(jetFly($round, 5));

    $settled = app(SettlementService::class)->settle($round);
    DB::table('jet_rounds')->where('id', $round->id)->update(['status' => JetRound::STATUS_CRASHED]);
    app(SettlementService::class)->settle($round->fresh());

    // 150.00 gross, tax 20% × 50 = 10, net 140 credited once
    expect($settled->status)->toBe(JetRound::STATUS_SETTLED)
        ->and(jetBalance($this->player))->toBe('1040.00')
        ->and(DB::table('wager_settlements')->count())->toBe(1);
});

it('caps a bet with no auto target at the product max payout', function () {
    $this->jetProduct->update(['max_payout' => 300]);
    $round = jetBettingRound('5.00');
    $bet = jetPlace($this->player, $round, '100.00')['bet'];

    jetCrashAndSettle(jetFly($round, 10));

    // Capped at 300 / 100 = 3.00x: gross 300, tax 20% × 200 = 40, net 260
    expect($bet['cap_multiplier'])->toBe('3.00')
        ->and(JetBet::find($bet['id']))->status->toBe(JetBet::STATUS_WON)->payout->toBe('300.00')->net_payout->toBe('260.00')
        ->and(jetBalance($this->player))->toBe('1160.00');
});

it('voids a broken round: open bets are refunded and a cash-out keeps its win', function () {
    $other = Customer::factory()->create(['status' => 1]);
    Wallet::forceCreate(['customer_id' => $other->id, 'balance' => 1000]);
    $round = jetBettingRound('5.00');
    $open = jetPlace($this->player, $round, '100.00')['bet'];
    $cashed = jetPlace($other, $round, '100.00')['bet'];
    $round = jetFly($round, 1);
    jetCashOut($other, $cashed['id']);

    $voided = app(SettlementService::class)->void($round, 'Loop stalled', 'ops');

    expect($voided->status)->toBe(JetRound::STATUS_VOIDED)
        ->and(JetBet::find($open['id'])->status)->toBe(JetBet::STATUS_VOID)
        ->and(jetBalance($this->player))->toBe('1000.00')
        ->and(JetBet::find($cashed['id'])->status)->toBe(JetBet::STATUS_WON)
        ->and(jetBalance($other))->toBe('1022.72')
        ->and(jetError(fn () => app(SettlementService::class)->void($voided, 'again', 'ops')))->toBe('ALREADY_SETTLED');
});

it('reports jet_classic as a house-banked product in finance', function () {
    $round = jetBettingRound('2.00');
    jetPlace($this->player, $round, '100.00', '1.50');
    jetPlace($this->player, $round, '100.00');
    jetCrashAndSettle(jetFly($round, 3));
    Cache::flush();

    $report = $this->getJson('/api/v1/finance/house-banked?from=2026-11-23&to=2026-11-23', apiHeaders(createApiKey('finance-key')->key))
        ->assertOk()->json('data');
    $row = collect($report['by_product'])->firstWhere('product', 'jet_classic');

    // Turnover 200; the 1.50x target wins 150 gross, the bet with no target (capped far above 2.00x) loses
    expect($row)->not->toBeNull()
        ->and((float) $row['turnover'])->toBe(200.0)
        ->and((float) $row['payouts'])->toBe(150.0);
});

it('runs a round from creation to settlement, and starts none while jet_classic is suspended', function () {
    $recovery = app(RoundRecoveryService::class);
    $recovery->acquire();
    $this->jetProduct->update(['status' => Product::STATUS_SUSPENDED]);

    expect($recovery->tick(true))->toBeNull()
        ->and(JetRound::count())->toBe(0);

    $this->jetProduct->update(['status' => Product::STATUS_ACTIVE]);
    $round = $recovery->tick(true);
    expect($round->status)->toBe(JetRound::STATUS_BETTING);
    $round->forceFill(['crash_multiplier' => '2.00'])->save();

    // Each clock jump outlives the 15 s lease, so the loop takes it again, as after a restart
    $this->travelTo($round->betting_closes_at);
    $recovery->release();
    $recovery->acquire();
    expect($recovery->tick()->status)->toBe(JetRound::STATUS_RUNNING);

    $this->travel(3600)->seconds();
    $recovery->release();
    $recovery->acquire();

    expect($recovery->tick()->status)->toBe(JetRound::STATUS_SETTLED);
});

it('lets the scheduler run under the lease the game loop took', function () {
    config(['jet.post_round_pause_seconds' => 0]);
    $this->jetProduct->update(['status' => Product::STATUS_SUSPENDED]);

    // As jet:run does: take the lease, then drive rounds through the scheduler
    expect(app(RoundRecoveryService::class)->acquire())->toBeTrue()
        ->and(app(RoundScheduler::class)->runOnce())->toBeNull()
        ->and(DB::table('jet_contract_state')->value('loop_owner'))->not->toBeNull();
});

it('keeps renewing the lease while the jet_classic product does not exist yet', function () {
    $this->jetProduct->delete();
    $recovery = app(RoundRecoveryService::class);
    $recovery->acquire();

    $this->travel(10)->seconds();
    expect($recovery->tick(true))->toBeNull();

    // Without the renewal the lease would have lapsed 15 s after it was taken
    $this->travel(10)->seconds();
    expect($recovery->tick(true))->toBeNull()
        ->and(JetRound::count())->toBe(0);
});
