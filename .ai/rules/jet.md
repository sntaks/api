---
paths:
  - 'app/Domain/Jet/**'
---

# Jet

## Kadi Jet: lock order and money only through the wager services
Every Jet write, round transition and snapshot read runs inside JetLock::run (jet_contract_state FIRST), then jet_rounds -> jet_bets -> WagerService/WagerRoundService (wager round -> wagers -> wallets -> house). Never touch wallets or the ledger from Jet code. Place and manual cash-out call WagerService inside the fence (a refusal throws JetException and rolls back the jet row and operation). Round settle/void call WagerRoundService OUTSIDE the fence (settle only after CashoutService::closesAt, behind one JetLock barrier, so no manual cash-out can still change the bets; a voiding round's bets cannot change; the service is idempotent), then copy outcomes to jet_bets under the fence. Payouts passed to wagers are GROSS (stake x multiplier); winnings tax comes from products.winnings_tax_rate. Each bet's cap_multiplier = floor(max_payout / stake) keeps every winner within max_payout, because one winner above it makes WagerRoundService refuse the whole round. Equality loses: a target must be strictly below the crash point.

## Never throw inside RoundRecoveryService::fenced for an expected state
fenced() renews the loop lease in the same JetLock transaction as its callback, so an exception from the callback also rolls back the renewal; repeated errors lapse the 15 s lease and jet:run exits with LOOP_LEASE_LOST (production churned every ~20 s on 2026-11-24 because a missing jet_classic product threw in tick). Treat expected states (product missing, unavailable) as "no round" and return null; jet:run renews the lease on its own after a failed iteration. RoundRecoveryService is a container singleton: jet:run and RoundScheduler must share its lease owner.

## Manual cash-outs are priced at arrival and close at crash moment + grace
JetPlayerController::cashout takes the arrival time from $_SERVER['REQUEST_TIME_FLOAT'] (set by PHP, never a client value; capped at now). CashoutService prices at M(arrivedAt), wins only if M(arrivedAt) < crash, and accepts a round that is running, or crashed while lockedAt < closesAt() (crash moment started_at + ln(crash)/k, plus config jet.cashout_grace_ms, max 1000). RoundRecoveryService::tick settles a crashed round only once now >= closesAt, and SettlementService::settle passes JetLock once before computing winners, so every cash-out that locked in time has committed. A bet can therefore stay active on a crashed round for up to the grace. Below-target payouts are rounded DOWN with bcmath (multiplier and gross), so a receipt never reaches the crash point. Every ROUND_CLOSED/ALREADY_SETTLED refusal logs one info line, 'Jet cash-out refused', with no player data and with the crash point only once the flight is over.
