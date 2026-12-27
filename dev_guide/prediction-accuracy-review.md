# Prediction accuracy review (2026-12-14)

## Update 2026-12-27: what limits accuracy, and do the pre-jump figures help?

**Data.** 1,107 settled races of 16-27 Dec analysed with odds, 48 analysed without, and 435 races of 22 Dec that were never
analysed. A hit = the winner is pick 1 or pick 2 (`HitRule`). Log loss measures the win chances: lower is better.

### The analysis follows the odds and adds nothing to them

| Same 1,107 races | Hit | Quinella | Log loss |
|---|---|---|---|
| AI picks and final chances | 60.5% | 19.7% | 1.6468 |
| Two shortest prices when analysed | 60.7% | 20.1% | 1.6423 |
| Two shortest final prices | 61.8% | 20.9% | 1.6112 |

- The AI changed the top two in 139 races. It hit in 71 of them, the odds in 73. Over all races its effect lies between -1.4 and +1.0 points.
- Best weight for its adjustments: 0 (90% range -0.5 to +0.5). They now count in full (1).
- No model clearly beats the odds. Models at about 5 cents or more an analysis: 59.3% against 59.9% for the odds (297 races). Cheaper ones: 61.0%
  against 61.0% (810 races). The dear ones took $32.03 of the $36.03 spent on analyses.
- No sign that it is learning. Over four equal parts of the period, with 61 guideline versions, its hit rate against the odds was -1.4,
  +0.3, -1.1 and +1.4 points. The last one is 4 races of 279, within luck (z of the win chances -1.0).
- The AI's confidence label says little: "high" 63.7%, "medium" 59.4%, "low" 69.0% (only 29 races).
- Value tips: 3 of 44 won, $0.58 back per $1.

### The pre-jump figures do not help

These are the advantages and risks of `MeasuredPoints`, counted by `PatternStats` (Analysis page, "Do the pre-jump figures point to
the winner?").

- The app's own count: 51 patterns over 1,107 races, none proven. Over all types the furthest from the odds has z 1.4; 3 is needed.

  | Known before the jump | Runners | Won | Odds said |
  |---|---|---|---|
  | Good recent placings | 3,076 | 17.2% | 16.5% |
  | Among the fastest best times | 797 | 20.7% | 20.6% |
  | Price firmed 10% or more | 2,028 | 16.0% | 15.8% |
  | Top third on prize money | 2,701 | 12.6% | 12.6% |

- The runner with the most advantages over risks won 21.4%; its odds said 21.1%. The two best runners on these figures hit 42.1%, the
  two shortest prices 60.7%.
- Added to the odds in a model tested on races it was not fitted on, the eight topics lower the hits from 60.7% to 60.2% and make the
  win chances worse (log loss +0.0124). Fifteen finer variables (actual times, placings, jockey rates, settling position, age,
  specialist flags and so on) do worse too: 60.0%, +0.0220. For second and third place they add nothing either.
- They do point to the top finishers. The odds just hold it already. Every variable of the feed, on its own and on top of the odds, on
  many more races: `pre-jump-indicators-review.md`.
- Control: the same test finds the final price at once (log loss -0.0319, z -4.1), so it does find a variable that carries
  information.
- The AI reacts to them all the same: on average +0.56 points for a firming price, +0.43 for good placings, +0.40 for a fast best time.

So the feature works as a filter: it rightly gives the AI nothing now. It is not a way to more hits.

### What does raise accuracy, by size of the gain

1. **Choose the races.** Win chances of the two shortest prices together, when analysed; in brackets the races never analysed.

   | Together | Share of races | Hit | Quinella |
   |---|---|---|---|
   | all | 100% | 60.5% (61.8%) | 19.7% (20.2%) |
   | 60% or more | 38% | 75.3% (73.2%) | 30.1% (28.4%) |
   | 65% or more | 26% | 79.6% (80.8%) | 33.3% (37.5%) |

   With the win chances shown on the form guide (picks 1 and 2 added up): 60%+ hit 74.7%, 65%+ hit 77.8%.
2. **Wait for the odds.** The test switched on on 2026-12-25 (analysing races without odds) has a first answer. The 48 races, all
   analysed before enough prices were up, hit 43.8%. The final odds hit 64.6% in the same races (only the AI right 3 times, only the
   odds 13 times; p = 0.02). So re-run these once the bell says that odds are in. Leaving the odds out by choice was never used in
   the settled races, so that option is not measured.
3. **Use the odds of the last two minutes.** Races analysed 6 or more minutes early: 57.0% hit, 58.8% at the final prices, and
   clearly better win chances (log loss -0.0468, z 5.7). In the last two minutes nothing is lost any more: 65.8% both ways (319
   races). Counted from the real start instead of the listed one: odds read 0-4 minutes before it hit 65.7%, the last odds 65.4%
   (376 races); odds read earlier 58.0% against 59.8% (727 races). Ranking the picks again from new odds needs no AI call.
4. **Correct the win chances for favourites.** The two shortest prices win 60.7% of races, their odds say 56.5%. Chance to the power
   1.09 (thoroughbreds), 1.28 (greyhounds) and 1.13 (harness), scaled back to 100%, gives 60.7% on races it was not fitted on. The win
   chances get a little better (log loss -0.0058, z -1.5: likely, not proven). The order of the picks stays the same.
5. **Stop the adjustments** (`Config\Ai::$raceAnalysisMaxAdjust` = 0) and use a cheap model. Hits stay the same (+0.2 points); it
   removes noise and cost. The AI still explains the race.

Not worth doing: more guidelines or prompt changes, more figures of the same kind, dearer models.

Beyond about 62% over all races only information the odds do not have can help, such as run-by-run history with sectional times, or a
sharper market such as exchange prices. The feed has neither, so this is untested. Try it on saved races first.

**Limits.** Twelve days of races. An effect of about a point either way cannot be ruled out.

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
