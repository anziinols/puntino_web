# Prediction accuracy review (2026-12-14)

## Update 2026-12-15: acting on the Learnings from reviews report

- Races with no odds were refused before the AI is called (no fallback to the AI's own chances). *Reversed 2026-12-25: they are
  analysed again on the AI's own chances and marked "No odds", to measure them against analyses with odds (Analysis page).*
- The post-race reviewer gets the odds saved at analysis time. It used to get post-race prices labelled
  "before the race", which made it call genuine "no odds yet" notes hallucinations.
- New stat: Brier error score of the final chances against the market's. Market-baseline reviews so far:
  0.8079 vs 0.8166 over 25 races, 1.1% better than the market alone (too few races to call it an edge).
- Value stats count only value tips the system picked (7 so far, 0 won), not the AI-named ones from before.
- Learnings from reviews can be limited to reviews written from a chosen date and time, and to analyses made on
  the market baseline (both on by default). Each report records the range it read.
- Not done, on purpose: capping favourites at 60% (only 2 runners in 25 priced races were at 50%+, and the market
  chance is the baseline), and forcing value/roughie into exotics (bet outcomes are not measured yet).

## Update after 59 reviews (later on 2026-12-14)

| Measure | Result |
|---|---|
| Pick 1 won (all 59) | 18 (31%); greyhounds 5/27 (19%), thoroughbreds 7/22, harness 4/7 |
| Decision model green dot won | 16/59 (27%), worse than pick 1; agreed with pick 1 in 56/59; won 0 of 3 disagreements; stated 53% on average |
| Analyses since the market baseline | 41; **16 (39%) had no odds** when analysed |
| With odds (25) | pick 1 = favourite 23/25; pick 1 won 7 (28%), favourite won 7 (28%) |
| Without odds (16) | pick 1 won 25%, hit rate 69% (vs 88% with odds) |
| Value tips | 0 of 24 won |

Done:
- **Tip decision model removed** (TipDecisionService, its config, the green dot, its stats and the [D] guidelines).
- **Missing odds explained**: Ladbrokes reports `fixed_win: 0` for UK/Irish greyhounds and Nantes/Orebro harness
  until roughly 5-10 minutes before the start. Analyses without odds now carry a warning banner telling the user
  to re-run once prices are up. Learnings from reviews measures them separately.
- **Unused Ladbrokes data now sent to the AI**: speed map (settling position), price moves (opening vs latest price,
  firmed/drifted, market mover) and greyhound best times.
- Learnings from reviews now measures pick 1 against the favourite (and when the AI moved pick 1 off it) instead
  of the green dot.
- The avoid list can no longer name a runner the system ranked as a pick.

Next:
- Analyse UK/Irish greyhounds and European harness only once odds are up, or skip them: they are the weakest group.
- With the market baseline, pick 1 is nearly always the favourite. Any edge has to come from better data
  (per-run history is still missing for Ladbrokes races) rather than from prompts.
- Value has never won (0/24). Judge it again after ~50 more races with odds; if it is still losing, raise
  `ai.valueMinEdge` or stop showing it.

Data: 32 saved analyses, 21 settled (16 T, 5 G, all Ladbrokes, one model: meta/muse-ember), 18 reviewed,
2 guideline versions (latest: 23 guidelines from 15 reviews). Small sample: treat every number as a direction, not a verdict.

## 1. Measured performance (21 settled races)

| Measure | Result |
|---|---|
| Pick 1 wins | 7/21 (33%) |
| Market favourite wins | 11/21 (52%) |
| Winner anywhere in picks / any tip | 15/21 (71%) / 17/21 (81%) |
| Pick 1 places (top 3) | 15/21 |
| Pick 1 = favourite | 14/21 |
| Value tip wins | 1/20 (flat-stake return 9.5 on 20 units, −52%) |
| Roughie wins | 2/20 |
| Pick 1 flat-stake return | 10.75 on 21 units (−49%) |
| Favourite flat-stake return (final odds) | 22.4 on 21 units (+7%) |
| Brier score, pick 1 win chance: analyst vs market | 0.221 vs 0.142 (market far better) |
| Decision model green dot | won 7/17 (41%), mean stated prob 65% |
| Decision dot = pick 1 | 16/17 |

### What this says
1. **The AI loses accuracy every time it disagrees with the market.** In the ~7 races where pick 1 was not the
   favourite, the favourite won almost every time (e.g. Buckley's Mdn: picked #6 at $6.50, $1.55 fav won; Fantastica:
   picked #8 at $6, $2.45 fav won; Winning Edge: picked #12 at $7, fav #10 won). Just backing the favourite beat the system.
2. **Win chances are anchored at ~25–40% regardless of price.** $1.12 → 25%, $1.03 → 38%, $1.35 → 35%. The numbers are
   not probabilities, they are a mood. Sum of pick win chances ranges 52%–88%.
3. **Value / roughie picks have no edge** (1/20 and 2/20). The "value" concept is being applied without a reliable
   probability to compare to the price.
4. **The decision model adds nothing**: it agrees with pick 1 in 16/17 races and is overconfident (65% stated vs 41% won).
   The calibration (50% market blend + caps) is a patch on a component that is not contributing information.

## 2. Gaps in the system

### Data the model doesn't get (biggest lever)
- **Ladbrokes `recent` is always empty** (`RacingFeeds::ladbrokesRace`, line 195). For AU/US races the model sees only a
  form string like `x1234` — no distance, track, condition, class, margin, weight, jockey, date per run. Reviews keep
  "recommending" things (compare last-start winners' times/grade/margin, distance-suitable form) the data cannot support.
  Fetch per-runner past performances (Ladbrokes form endpoint, or another form source) and send the last 4–6 runs.
- No days-since-last-run, first-up/second-up, track/distance/condition career records (except jockey stats).
- No market movement (opening vs current price, firming/drifting) — one of the strongest single signals.
- No speed/sectional data, no settling position (pace map is guessed from barriers — the model even says so).
- Some meetings (Mizusawa, Los Alamitos QH, Maronas) have very thin data; analysing them mostly produces noise.

### Measurement problems
- **Odds at analysis time are not stored.** The outcome snapshot stores post-race odds, which differ from what the model
  saw (e.g. Lacey's Ace quoted $17, stored $20). Value/ROI/calibration can't be judged honestly. Store the `raceContext`
  (or at least the odds) with the saved analysis.
- **Analysis time vs jump time is not stored.** An analysis 3 hours before the jump sees a weaker market than one at T-5.
- **Settlement only runs when someone opens the Analysis page** (`Analysis::settle` → `settlePending`). 11 analyses are
  unsettled. Use a cron (`php spark` command) so the dataset fills itself.
- `discipline`/`meeting` are only filled at settlement, so unsettled rows can't be grouped.
- No proper metrics: add Brier/log-loss vs market, favourite-baseline comparison and ROI by tip type to `AnalysisStats`,
  so every prompt/model change can be compared against "back the favourite".

### Feedback loop / guidelines
- 23 guidelines from 15 reviews is **overfitting**: many are one-race rules ("well-bred second-string runners sharing a
  trainer…"). Reviews are written with hindsight, so each loss produces a plausible "lesson". Several guidelines
  contradict each other in spirit (oppose favourites with thin form vs keep favourite on top).
- Guideline changes are not A/B tested — there's no record of which guideline version produced which analysis.
  Store the guideline id on each analysis and compare versions.
- Only one analysis model has ever been tested.

## 3. Recommendations, in priority order

1. **Make the market the baseline, not a factor.** Have the model start from the de-overrounded market probability for
   every runner and output adjustments (e.g. +/− percentage points with a reason), not free-form win chances. Compute the
   final probability in PHP (market × adjustment, renormalised). Pick 1 = highest final probability. This alone would
   have taken pick-1 hit rate from 33% toward ~50% on this sample.
2. **Only call "value" when the adjusted probability beats the price by a margin** (e.g. ≥ 20% relative edge), computed
   in code, not by the LLM. Allow "no value bet" as an answer.
3. **Feed richer form**: per-run history (date, track, distance, condition, class, position, margin, weight, jockey),
   days since last run, first/second-up, track/distance/condition records, market movers.
4. **Store the pre-race snapshot** (odds + time to jump) with each analysis; settle by cron.
5. **Replace or drop the decision model.** It mirrors pick 1. If kept, ask it a different question (e.g. probability for
   every runner, not only tipped ones) and score it with Brier vs market.
6. **Prune guidelines to ~8–10** that are backed by ≥ 3 reviews, require the insights prompt to cite the review count
   per guideline, and record guideline version per analysis.
7. **Restrict scope while learning**: analyse only races with good data (AU/NZ T and G, PMU with detailed performances),
   skip data-thin foreign meetings, and analyse close to the jump (e.g. T-10 min) when the market is mature.
8. **Test 2–3 analysis models** on the same races (cheap with the cache key including the model) and compare Brier
   scores, once ~100 settled races exist. Don't draw model conclusions before then.
9. **Lower temperature to 0–0.1** for repeatable probabilities; raise reasoning effort from `low` to `medium`.
