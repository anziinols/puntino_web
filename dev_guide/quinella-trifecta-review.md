# Quinella and trifecta review (2026-12-27)

Question: are the six suggestions from the review analysis right, and how does the system get more quinella and
trifecta hits?

**Data.** 1,107 settled races analysed with odds (16-26 Dec), plus 48 analysed without odds. Each race was joined with
the Ladbrokes feed (dividends, place odds, price history, form flags). Everything was then tested again on 435 races of
22 Dec that the system never analysed ("fresh races"). No app code or saved data was changed.

## 1. Bottom line

- The AI's picks land no more quinellas or trifectas than simply following the odds.
- The odds already hold everything the system knows. More data, profiles, case notes and guidelines added nothing.
- Three things do raise hits: choosing the right races, letting the system build the tickets, and using the odds of the
  last 2 minutes.

| Same 1,107 races, same moment | AI picks | Odds only |
|---|---|---|
| Hit (winner in top 2) | 670 | 672 |
| Quinella | 218 (19.7%) | 221 (20.0%) |
| Trifecta, any order | 197 (17.8%) | 199 (18.0%) |
| Trifecta, exact order | 45 | 50 |

The quinella difference is -0.3 points (95% range -1.5 to +0.9). None of the 17 models tried shows a clear edge.

## 2. The six suggestions, checked

The counts in the report are correct. Most of the conclusions drawn from them are not.

| # | Suggestion | Verdict | What the data shows |
|---|---|---|---|
| 1 | Check the AI's facts in code (high) | True, but adds no hits | 167 of 3,407 checkable statements were wrong (5%). Two small models cause the worst of it: gpt-oss-20b 15%, granite-4.2-8b 16%. Analyses with a wrong statement still landed 20 quinellas against 16 for the odds. |
| 2 | More data: best times, sectionals, harness (high) | No | The feed has best times for greyhounds only (already ranked for the AI) and no sectionals. Barrier and start type are already sent. Best-time rank and run style predict nothing beyond the odds. |
| 3 | Scratch filter and bet check (medium) | Bet check: yes, the best of the six. Scratch filter: no | The AI's written 3-runner trifectas hit 115 of 791; its own picks 1-2-3 hit 139. Where the two differ (306 races): 27 against 51 (p = 0.009). No pick was scratched when the analysis was made; 8 were scratched later. |
| 4 | A/B test profiles and case notes (medium) | Not needed, already answered | "Helped 516, hurt 406" is the reviewing AI's opinion. In results, runners moved up on a profile won 231 times, the odds expected 234. Case notes: 55 against 51. |
| 5 | Specialist fields, mainly thoroughbreds (medium) | No | Box, track and distance specialist, jockey/trainer combinations, first-up, trial winner, gear and weight against the field are already sent. Flagged thoroughbreds won 136, the odds expected 133. Thoroughbreds hit less because fields are bigger (10.1 runners against 6.8): the odds alone also hit 55%. |
| 6 | Review value tips, 3 of 44 won (low) | Misread | At those prices the odds expected 2.4 wins, so 3 is normal. Value tips do not affect quinellas or trifectas. |

**About "false firming or drift" (suggestion 1).** Parts 12, 14 and 19 of the report are reviews written before the fix of
23 Dec (e6623b9), when the reviewer was shown final prices. In all 22 cases that can be checked from before the fix, the
AI's price statement was right and the reviewer was wrong.

**Adding facts makes predictions worse.** Tested on races left out of the fitting: the odds alone predict first, second
and third best. Adding place odds, settling position, form flags, price moves or the AI's adjustments did not improve it;
adding everything made it clearly worse (z = 4.5).

## 3. What does raise hits

### A. Choose the races

From the odds alone the system can work out the chance that its best pair or best three comes in. The predicted chance
matches what happened.

| Races played | Analysed races | Fresh races |
|---|---|---|
| **Quinella, best pair**: all | 20% of 1,107 | 20% of 435 |
| predicted 30%+ | 38% of 180 | 42% of 86 |
| **Quinella, best 3 pairs**: all | 46% | 47% |
| predicted 30%+ | 69% | 64% |
| **Trifecta, best three boxed**: all | 18% of 1,105 | 15% of 435 |
| predicted 20%+ | 37% of 233 | 26% of 140 |
| **Trifecta, 24 likeliest orders**: all | 45% | 48% |
| predicted 20%+ | 75% | 67% |

**Rule that works today, without new code:** play only when the win chances of picks 1, 2 and 3 on the form guide add up to
80% or more (about 1 race in 4).

| | All races | 80%+ analysed | 80%+ fresh |
|---|---|---|---|
| Quinella, picks 1-2 | 20% | 33% | 37% |
| Quinella, picks 1-2-3 boxed (3 bets) | 43% | 68% | 63% |
| Trifecta, picks 1-2-3 boxed (6 bets) | 17% | 33% | 25% |

The fresh races have no AI picks, so there the three shortest prices and their market chances were used instead.

### B. Let the system build the tickets

- For the same 24 bets, the likeliest orders beat boxing four runners: 45% against 38% (fresh races 48% against 38%).
- Never use the AI's free-text `bets` as the ticket (suggestion 3).

### C. Use the odds of the last 2 minutes

Odds taken 0-2 minutes before the jump are as good as the final odds. From 3 minutes out they are measurably worse
(z about 4), and 780 of the 1,107 analyses were made that early.

### D. Do not tip exotics without odds

48 races without odds: 1 quinella. The final odds would have landed 8 in the same races (p = 0.016).

### E. Scan every race

This needs only the odds, so it costs no AI call. The feed listed 561 races on 22 Dec; about 100 a day are analysed.
Among the 435 not analysed, 86 qualified for the quinella at 30%+. Three pairs each would have landed 55 quinellas that day.

## 4. Changes to the app, in order

1. **Exotic chance per race** (new small library): the chance of the best pair and best three, worked out from the odds.
   Show it on the dashboard and form guide, and sort by it. No AI call.
2. **System-built tickets**: best pairs, and likeliest trifecta orders for a chosen number of bets. Replaces the AI's `bets` text.
3. **Refresh at 2 minutes**: work out the ticket again from current odds and scratchings.
4. **Save the dividends** with the result (`RaceOutcomeService::snapshot()`; `RacingFeeds::ladbrokesRace()` already reads them),
   so the return on each ticket type is known.
5. **Measure the aim**: the hit rule (`HitRule::TOP`) and the reviews look at the winner only. Add quinella and trifecta
   against the odds to `ReviewInsightsService::stats()`.
6. **Stop the AI reordering the picks** (`Config\Ai::$raceAnalysisMaxAdjust` = 0) and keep it for explanations. Small gain,
   no cost.

This is arithmetic on the odds, not the Benter model that was removed: no form, no training on runners. Like earlier trials
it can live on its own page, away from the current tips.

### The formula

Win chance = (market chance)^g, scaled to add up to 100%. Second place is drawn from the rest by win chance^a, third by
win chance^b. Values fitted on the 1,107 races (final odds):

| | g | a | b |
|---|---|---|---|
| Greyhound | 1.27 | 0.60 | 0.46 |
| Thoroughbred | 1.10 | 0.85 | 0.68 |
| Harness | 1.10 | 0.70 | 0.57 |

Chance of a quinella = both orders of the pair added up. Chance of a boxed trifecta = all six orders added up.

## 5. Money: more hits is not more profit

Average tote dividend, $1 per bet. Ranges are 95%.

| Ticket | Hits | Return |
|---|---|---|
| Quinella picks 1-2, all races | 19% | -18% (-30 to -4) |
| Quinella 1-2-3 boxed, 80%+ rule | 67% | -2% (-15 to +12) |
| Quinella best 3 pairs, 30%+ | 66% | -14% (-28 to +3); fresh day -27% |
| Trifecta 1-2-3 boxed, 80%+ rule | 33% | +3% (-20 to +29) |
| Trifecta best three boxed, 20%+ | 38% | +11% (-15 to +36); fresh day -6% |

Easy races pay small dividends. No ticket type here has a proven profit.

## 6. Bug found and fixed

`AnalysisStats::marketPicks()` did not skip runners already scratched when the analysis was made. In 78 races a scratched
runner sat in the market's top 3, which made the AI look ahead of the market on the Analysis page. The favourite figures in the
review report were not affected. Same 1,107 races:

| Odds only | Before | After | AI (unchanged) |
|---|---|---|---|
| Hits | 667 | 672 | 670 |
| Quinella | 214 | 221 | 218 |
| Trifecta, exact order | 48 | 50 | 45 |
| Trifecta, any order | 191 | 199 | 197 |

The page went from "the AI had 3 more hits" to "the market alone had 2 more hits". Both are small enough to be chance.

## 7. Limits

- 11 days of races; the fresh test is one day. Boxed trifectas did less well there (26% against 37%).
- "Final odds" are the last prices in the feed. The returns use odds from the time of the analysis.
- The statement check reads the AI's text with patterns, so a few of the 167 may be misread.
- Swapped runner details could not be counted. Data the feed does not have (sectionals, past runs in full) could not be tested.
