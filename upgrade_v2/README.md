# upgrade_v2

Rule engine + resumable historical backfill + three read-only analysis pages.
Only SQL/PHP files in this folder are involved; the original system is untouched except where noted in the
main change log.

**Time model (important):** CSV times are Unix; they are converted to **IST** immediately. Every stored time
(`signal_generation_ist`, `signal_evaluation`) is an IST wall-clock `DATETIME` for the real trading day —
never "now". The signal window is a fixed 12:50–21:00 IST and trades must resolve by 21:30 IST.

## Files

| File | Purpose |
|---|---|
| `config.php` | GitHub repo owner/prefix, local dir, pairs, signal window, session end |
| `core.php` | validation rules 1–4, price target, win/loss/MTG1 evaluator |
| `source.php` | GitHub download (temp file, deleted right away) / local file for the current month; Unix→IST |
| `engine.php` | one pair-day → signals + outcomes; `db_values()` = exactly what gets stored |
| `backfill.php` | resumable day-by-day backfill; writes to the DB **only with `commit=1`** |
| `db_preview.php` | shows the exact rows `backfill.php` *would* insert (writes nothing) |
| `test.php` / `chart.php` | dry-run page with a candle chart per signal (C1–C5, B, WIN/LOSS, news) |
| **`health.php`** | **new** – data-health audit (see below) |
| **`insights.php`** | **new** – Edge Explorer (see below) |
| **`simulator.php`** | **new** – money/drawdown/Monte-Carlo simulator |
| **`context.php`** | **new** – news-day / crowding / momentum / speed analysis |
| **`grader.php`** | **new** – A–D grade for a setup from similar history (+ JSON mode) |
| **`mtg_lab.php`** | **new** – MTG1 lab (candle shapes, rule tester) + `?view=explore` pattern explorer + `?view=scan&budget=40` one-off entry-path scanner (streak, 1h/5h trend, consolidation) |
| **`stable.php`** | **new** – pair×hour heat-map + train/test overfitting check |
| `tests/run_tests.php` | unit tests for `core.php` |
| `add_reason_column.sql`, `add_win_type_column.sql`, `rename_time_columns.sql`, `recommended_indexes.sql` | one-time DB setup |

## One-time database setup (phpMyAdmin)

1. `add_reason_column.sql` – `reason` text on `prediction_trade_data`
2. `rename_time_columns.sql` – the IST column names + duplicate-check index
3. `add_win_type_column.sql` – `trade_outcome_details.win_type` (`Direct` / `MTG1`)
4. `recommended_indexes.sql` – indexes for fast range queries on the IST columns
5. The `trg_prediction_before_insert` trigger must use the new names and must **not** overwrite a supplied
   `signal_evaluation` (it should only fill it when NULL).

## Run

```
php tests/run_tests.php
php backfill.php start=2026-03-03 end=2026-03-06 pairs=AUDCAD,GBPUSD            # dry run, writes nothing
php backfill.php start=2016-01-01 end=2026-05-31 commit=1 budget=45             # writes to the DB
```
Browser: `upgrade_v2/backfill.php?start=2016-01-01&end=2026-05-31&commit=1&budget=45` – keep the tab open, it
refreshes itself until it prints `DONE`. Close the tab and reopen the same URL to resume.

* Leave out `pairs=` to run all 20 pairs **in one run** (ids then grow chronologically, which the old pages assume).
* Position is saved after every pair-day in `backfill_state.json`; a different URL/parameter set starts fresh.
  If you wipe the tables and rerun the *same* URL, delete `backfill_state.json` first.
* Each signal is written in **one transaction** (raw + prediction + outcome). A DB or network error stops the run
  with the position kept; fix the cause and run again.
* Signals already stored are skipped. "pending" signals (today / unresolved) are never stored.

**Progress line (new):** every batch ends with, for example
`PROGRESS 41.3% (reached 2021-03-11 of 2016-01-01..2026-05-31) | this run: 91 pair-days in 25s = 3.6/s | ETA ~ 3h 12m`
The ETA is an estimate (≈5 of 7 calendar days are trading days × number of pairs).

## What gets stored

| Table | Columns that matter |
|---|---|
| `raw_trade_data` | the 5 setup candles, `signal_generation_ist` |
| `prediction_trade_data` | pair, `price_target`, direction, `trade_result` (`win` / `loss` / `setup_not_formed`), `reason`, `signal_generation_ist`, `signal_evaluation` |
| `trade_outcome_details` | wins/losses only: `win_type` (`Direct`/`MTG1`), `signal_evaluation`, `win_loss_price` |

`signal_evaluation` = the moment the result was decided: trade/MTG candle for win/loss, the invalidating candle for
"streak interrupted", the break candle for "broken too fast", and 21:30 IST for "never broken / no valid streak".

---

## New feature 1 — Data Health audit (`health.php`)

Open `upgrade_v2/health.php` after every backfill and before trusting a report. It only runs `SELECT`s.

**19 integrity checks**, each shown as OK / WARN / FAIL with a count and the first 15 offending rows:

* orphans: raw without prediction, prediction without raw, outcome without prediction, win/loss without outcome row
* prediction result ≠ outcome result
* impossible times: result decided *before* the signal, on a *different day*, or *after 21:30 IST*
* signal outside 12:50–21:00 IST, or on a weekend
* **result time equals signal time** on a win/loss – the classic sign that a trigger/evaluator overwrote the real time
* duplicate signals (same pair + same time), missing/zero price target, NULL times
* wins without `win_type`, losses with one, win/loss without a result price
* unknown `trade_result` values, signals stuck "pending" for 2+ days

**Coverage heat-map** – signals per year × month. A red `0` inside the stored range means a gap (dataset hole or a
stopped backfill). **Per-pair table** – signals, wins, losses, win rate, first/last signal.

How to read it: the verdict card should say **ALL OK**. Any FAIL is real data damage – open the examples,
fix the cause, re-run. WARNs are worth a look but not always wrong (e.g. a weekend signal from a live alert).

## New feature 2 — Edge Explorer (`insights.php`)

Slices every resolved trade and tells you whether a slice has a real edge or just luck.

`insights.php?dim=hour_season&pair=USDJPY&from=2016-01-01&to=2026-05-31&payout=0.85&min_n=30`

| Setting | Meaning |
|---|---|
| Slice by | hour (IST), **hour × season**, pair, setup type (`UP-weak`, `DOWN-2c-c2-high` …), direction, weekday, month, year, season |
| Pair / From / To | filter |
| Payout | profit per unit stake on a win (0.85 = 85%). **Break-even win rate = 1 / (1 + payout)** (54.1% at 0.85) |
| Min trades | slices with fewer resolved trades are not judged |

For each slice: signals, resolved trades, wins, losses, how many setups never formed, the **win rate**, its
**95% confidence range** (Wilson score interval) drawn as a bar next to a red break-even line, and a verdict:

* **edge** – the *whole* confidence range is above break-even
* **below break-even** – the whole range is below it
* **inconclusive** – the range straddles the line (not enough data to tell)
* **too few trades** – below "Min trades"

Why this matters: a slice with 8 wins in 9 trades is "89%" but its true rate could be anywhere from ~57% to
~98%; the explorer will not call that an edge. `download CSV` exports the current table.

**Direct vs MTG1 panel** – counts wins by how they were achieved and shows the *Direct-only* win rate (MTG1 wins
treated as losses). If the full win rate clears break-even but the Direct-only rate does not, the strategy
depends on the second (martingale) attempt.

**Settles the daylight-saving question with data:** choose *Hour x season* – it shows each IST hour separately for
Summer (Apr–Sep) and Winter (Oct–Mar). If, say, the 12:00 hour is clearly worse only in winter, a seasonal
signal window is justified; if the two seasons look alike, the fixed IST window is fine.

## New feature 3 — Money & Risk Simulator (`simulator.php`)

`simulator.php?pair=USDJPY&from=2020-01-01&payout=0.85&mtg=2&stake=10&bank=1000&runs=500`

Replays every stored win/loss in time order with a stake model: Direct win = +payout, MTG1 win = −1 + mtg×payout,
loss = −(1 + mtg) (both attempts lost). Shows net result, **expectancy per trade**, **max drawdown** (also as % of
bankroll), longest losing streak, longest time under water, an equity curve with its running peak, and a per-year
table. The **Monte Carlo** panel reshuffles the same trades (default 500 times) to show the typical and the
bad-luck (95%) drawdown and the **risk of ruin** for your bankroll - plan the bankroll from those, not from the lucky
historical order. Set payout / MTG1 size to match your broker.

## New feature 4 — Stable Edge Finder (`stable.php`)

`stable.php?split=2021-01-01&payout=0.85&min_n=20`

1. **Heat-map** of win rate per pair × IST hour (green above break-even, red below, grey too few trades).
2. **Overfitting test**: history is cut at the split date (default: the middle). Every pair+hour cell that beat
   break-even in the *train* half is re-checked in the *test* half and labelled *holds (confirmed)*, *holds (not yet
   certain)* or *faded*. The cards show how many "edges" were luck and the pooled test win rate of the train winners.
   If that stays near break-even, picking bright cells is not an edge.

## New feature 5 — Context Lab (`context.php`)

`context.php?pair=EURUSD&from=2020-01-01&payout=0.85` - four tables, each with a 95% range and a verdict:

1. **News days** - win rate by the highest news impact on the signal day (needs `economic_events`).
2. **Crowding** - win rate when 1, 2 or 3+ pairs signal in the same candle, how often 3+ signals *all* lost together,
   and the worst clusters (correlated risk: size them as one bet).
3. **Momentum** - win rate after a win / a loss / two losses on the same pair (are results independent?).
4. **Speed** - win rate by minutes from signal to result.

## New feature 6 — Signal Grader (`grader.php`)

`grader.php?pair=EURUSD&case=UP-2a-c3-wick&time=15:35&as_of=2025-01-01` grades one setup **A–D** from similar past trades.
The chain *all trades → this setup type → + hour → + pair* is shrunk level by level toward the wider average
(empirical Bayes, strength `k`, default 20), so a few lucky trades on a rare pair+hour cannot give an A.
A = whole 95% range above break-even, B = estimate above break-even, C = within 3 points, D = below.
`as_of` uses only trades before that date (no look-ahead). Add `&json=1` to get
`{"grade":"B","estimate":0.58,...}` for scripts - e.g. the live alert sender could print the grade in the Telegram
message. The page also has a cheat-sheet of the best and worst setup-type + hour combinations.

## New feature 7 — MTG1 Lab v2 (`mtg_lab.php`)

Goal: **more Direct wins, less dependence on the 2nd attempt.** Every resolved trade is classified D (Direct win), M (needed MTG1) or L (loss) and described by ~45 properties known at entry time, from the 5 stored candles: setup type, hour, weekday, pair, pullback candles, target distance, volatility regime, trend strength/acceleration, retracement, and **candle shape of C1-C5** - body size, trend-side wick and counter-side wick (relative to the average C1-C3 range, and to the candle's own range).

* **A. Manual rule tester** - type e.g. `wtf4<0.15; vol>=1.0; hour in 19,20` (keep or skip). Shows Train / TEST / all history and a year-by-year table. Judge on TEST and the years.
* **1. Ranking** - z-score per property for the Direct share and for the MTG1 share of wins (z>=3 = not luck).
* **2. Profile** - median value of every property for Direct vs MTG1 vs loss trades, with t-tests: "what is common in MTG1 trades".
* **3. Learned skip rules** - single and two-property rules learned on old trades, tested on newer ones (rules removing >60% of trades are rejected).
* **4. Detail tables** - every bucket with train/test Direct % and a "stable / flips" flag.

`&csv=1` downloads every trade with all raw properties. Money model: `payout`, `mtg`.

## New feature 8 - Pattern Explorer (`mtg_lab.php?view=explore`, same file as the MTG1 Lab)

Tests ideas beyond single candle numbers, all known at signal time: **news** (minutes since/until the nearest impact 2-3 event - any, impact 3, or naming the pair currencies - and news-heavy days), **sequence** (previous result on the pair, loss run, time gap, 1st/2nd signal of the day, pairs signalling in the same candle, day so far, base/quote currency, month), **candle patterns** (a compact name per candle sequence; the best/worst patterns of the OLD period are re-checked on the NEW period) and **look-alikes** (for each trade the K most similar earlier, already finished trades vote; trades are grouped by that vote and the actual Direct rate per group shows whether similarity carries information). Currency matching of events is keyword based because `economic_events` has no currency column.

## New feature 9 - Entry-path scanner (`mtg_lab.php?view=scan&budget=40`, same file)

The database keeps only the 5 setup candles, so the 3+ candle streak that triggers the trade, the last hour / 5 hours of price action and the position inside the day's range were invisible to every analysis. `mtg_lab.php?view=scan&budget=40` (keep the tab open; resumable; `&reset=1` restarts; add `&from=2016-01-01&to=2016-06-30` to scan only a test range - a different range or a full run replaces `entry_context.csv`) re-reads the candle files **only for pair-days that have a stored win/loss**, replays the strategy with the normal engine and writes 28 numbers known (17 about the streak / day, 11 about consolidation before the setup: prior-range width, efficiency ratio, chop, squeeze, breakout vs inside-range, distance and slope of moving averages) on the close of the trigger candle to `entry_context.csv` (it writes nothing to the database). `mtg_lab.php` then adds them as properties tagged *entry path* - ranking, rule tester, learned rules and old-vs-new checks all use them. Add `&noctx=1` to the lab URL to switch them off.

## New feature 10 - one-run A-Z report (`mtg_lab.php`, sections 1-7)

After the entry-path scan the lab page is the single report: **1** ranking (z for Direct share, MTG1 share of wins, and *2nd candle wins after the 1st failed*), **2** Direct vs MTG1 vs loss profile, **3** learned skip rules (old data -> new data), **4** detail tables with old/new stability, **5 WAIT-one-candle policies** (skip the first trade candle and bet candle 2/3/4 only under stated conditions, as single bets, from the real candles after the trigger: does waiting turn MTG1 outcomes into profitable bets?), **6** cheat sheet of buckets that behaved the same way in both periods (best / worst), **7** outcome mix by year. The scanner stores `nx1..nx4` (did candle 1-4 after the trigger close in the winning colour) for section 5; they are outcomes only and are never used as filters. Re-run the scanner once after upgrading (the file format changed).

## New feature 11 - indicators, news and sequence in the rule tester

The scanner now also stores classic indicators computed from the real candles at the close of the trigger candle, oriented to your bet (for an UP bet a low RSI / stochastic / %B means the streak is exhausted): RSI(14), RSI(7), RSI(14) at C3, Stochastic %K(14), Bollinger %B and width, MACD histogram and its 3-candle change, ADX(14), +DI minus -DI, CCI(20), 10-candle rate of change, distance to EMA50 / EMA100. The lab also computes, from the database only, news proximity (`nw_prev`, `nw_next`, `nw_prev3`, `nw_next3` in minutes, 720 = none), sequence properties (`gap_prev`, `nth_today`, `same_ts`, `day_net`) and `base` / `quote` currency - all usable in the rule tester, the ranking and the learned rules, e.g. `quote != CAD; nth_today<1; rsi14<35`. Two-property rules are opt-in and use only the 40 strongest properties. A self-check line compares the scanner's real candle colours with the stored Direct/MTG1/loss result (should be ~100%). Re-run the scanner once (`&reset=1`) because the column set changed.

## New feature 12 - Advanced statistics (`mtg_lab.php?view=adv`)

Research-grade view that tries to separate a real signal from what random data looks like after searching ~100 properties. Targets: `direct` (Direct win), `win` (any win), `second` (MTG1 leg wins given the 1st candle failed). Sections: (1) design effect from same-day clustering (ICC), effective sample size and a power table (smallest detectable edge for a bucket of n trades); (2) binomial test vs break-even with clustering adjustment, linear trend, structural-break test (max likelihood-ratio change-point with permutation p-value), runs test, yearly table; (3) every bucket of every property tested against the overall rate with Benjamini-Hochberg FDR and Bonferroni counts and old/new sign check; (4) walk-forward (expanding window by calendar year, feature selection inside each training set) L2 logistic regression and gradient-boosted decision stumps: out-of-sample AUC with Hanley-McNeil interval and permutation p-value, log-loss / Brier skill vs baseline, calibration deciles, feature importance with sign stability; (5) honest trading simulation: top q% of each year by model score, EV per bet with a day-clustered bootstrap 95% interval. The auto-generated summary at the top states whether anything survived. Run it after the entry-path scan so indicators, streak and consolidation properties are included; use the three targets in turn. Runtime is roughly 1-3 minutes.

## New feature 13 - fast parallel scanner and market-regime matrix

The entry-path scanner (`mtg_lab.php?view=scan&budget=45&reset=1`) now downloads about 10 day files at the same time (`&par=10`, 1-24) with curl_multi; any file that fails falls back to the normal retrying download, and the position is still saved after every batch. It also stores 11 market-regime measures: efficiency ratio over 48 / 96 candles, Choppiness index, Lo-MacKinlay variance ratio (q = 4, 8: below 1 = mean-reverting), ATR percentile, short/long volatility ratio, last-3-hours direction versus your bet, distance to the day average, position in the 48-candle range and range-bound quality (edge tests). Section 5b of the lab page (the regime matrix) splits all trades by ADX, choppiness, efficiency ratio, variance ratio, squeeze/expansion, inside/outside the prior range, volatility state, higher-timeframe direction, news recency and session, and shows the win rate of the Direct entry and of three wait-policies in every class. Re-run the scanner once (`&reset=1`) because the column set changed.

## Assumptions to confirm
* Signals outside 12:50–21:00 IST are skipped (not inserted).
* Trade candles (Direct Win / MTG1) must open by 21:30 IST on the same day, otherwise `setup_not_formed`.
* Impact 1 news blocks only its own candle; impact 2 = 5 candles; impact 3 = 8 candles.
* Sat/Sun IST files are skipped.

## Security note
`health.php`, `insights.php`, `simulator.php`, `stable.php`, `context.php`, `grader.php`, `mtg_lab.php`, `db_preview.php` and `test.php` have no login (like the other pages in this project)
and show trading statistics. Protect the folder (password/IP rule in cPanel or `.htaccess`) before leaving it on a
public server.
