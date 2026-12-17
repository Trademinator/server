# Trademinator Client two-order rule

M6.1A design record · Approved through 6.1A3.5 · 17 December 2026

These decisions describe intended behaviour for paper and live execution. Live testing remains deferred. The examples illustrate calculations only.

## 6.1A1 — Roles and eligibility

Each exchange account and market can have at most one Main and one Backup. Both must share a side. A new Backup requires an acknowledged Main. After rounding, a BUY Backup must be strictly cheaper than the Main and a SELL Backup strictly more expensive.

The Main has priority. Insufficient resources, invalid pricing or failed profitability checks for the Backup cannot block a valid Main. If the Main fills, leave the existing Backup in its original role until the next scheduled evaluation. Do not promote or replenish it on that fill. Reconcile actual fills before deciding what comes next.

## 6.1A2 — Main pricing and submission

Preserve existing Main pricing, precision, fees, profitability and Comptability checks. The Backup never changes the Main price. Both orders are limit orders. BUY uses GTD with GTC fallback. SELL uses GTC.

1. Reconcile orders and fills, run Comptability and evaluate intelligence.
2. Calculate Main price and quantity. Reserve its funds or inventory first.
3. Calculate the optional Backup using only remaining eligible resources. Validate each order independently.
4. Submit the Main first. Submit the Backup only after Main acknowledgement.

A failed or rejected Main blocks Backup submission. Reconcile an uncertain Main response before retrying. If the Backup fails, leave the accepted Main intact.

## 6.1A3 — Backup pricing

### 6.1A3.1 — Linear projection

Let Pm be the Main price, V the historical directional price speed in quote currency per unit of base asset per second, and T the seconds remaining until the next scheduled evaluation. Use the remaining interval even when it is shorter than the candle period.

- BUY projects Pb = Pm − |V| × T.
- SELL projects Pb = Pm + |V| × T.

For a BUY at 1.50 with a downward speed magnitude of 0.00002 and 1,800 seconds remaining, the projected distance is 0.036 and Pb is 1.464. This estimates a possible price excursion. It does not predict a fill.

### 6.1A3.2 — Directional history (C)

Estimate BUY speed from historical downward movement and SELL speed from historical upward movement. Keep the two estimates separate. A current rise does not rule out a BUY Backup, and a current decline does not rule out a SELL Backup.

### 6.1A3.3 — Order book adjustment

Look for significant liquidity concentrations near the projection on the same side of the book. Place a BUY one tick above a nearby bid concentration or a SELL one tick below a nearby ask concentration. If no significant concentration exists, retain the projected price subject to the remaining constraints.

| Bid price | Quantity |
| --- | ---: |
| 1.470 | 500 |
| 1.465 | 800 |
| 1.460 | 150,000 |
| 1.455 | 600 |

With a projected BUY of 1.464 and a tick of 0.001, the concentration at 1.460 suggests 1.461. For a SELL concentration at 1.540 with the same tick, the corresponding candidate is 1.539.

### 6.1A3.4 — Final validation

Use fresh market data. After book adjustment and exchange rounding, require a positive price within exchange limits, strictly better than the Main, within the volatility boundary and eligible under profitability and Comptability rules. Skip an invalid Backup and preserve the Main. A rounded tie with the Main fails validation.

### 6.1A3.5 — Extreme projections (C)

Cap the projected distance using historical volatility for the market over a horizon corresponding to T. This limits extrapolation on long intervals such as 4h or 1d. Book adjustment and rounding must respect the same cap.

## Open design questions

The speed estimator, lookback, volatility statistic, liquidity threshold, search radius and freshness limits remain open. Shorter closed candles are a candidate input for estimating near-term direction. Their use and effect on pricing have not been approved.
