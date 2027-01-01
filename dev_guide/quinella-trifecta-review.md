# Quinella and trifecta review (2026-12-27)

Question: are the six suggestions from the review analysis right, and how does the system get more quinella and
trifecta hits?

**Data.** 1,107 settled races analysed with odds (16-27 Dec), plus 48 analysed without odds. Each race was joined with
the Ladbrokes feed (dividends, place odds, price history, form flags). Everything was then tested again on 435 races of
22 Dec that the system never analysed ("fresh races"). No saved data was changed.

**Built since (27 Dec):** the Tickets page (section 8) and the fix of the bug in section 6. The AI tips, prompts, reviews and
guidelines are as they were.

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

Done, on a page of their own instead of inside the dashboard and form guide (section 8):

1. **Exotic chance per race**: the chance of the best pair and best three, worked out from the odds. No AI call.
2. **System-built tickets**: best pairs, and a trifecta ticket for a chosen number of bets. The AI's `bets` text is still shown
   with the tips.
3. **Refresh at 2 minutes**: the ticket is worked out again from current odds and scratchings.

Not built:

4. **Save the dividends** with the result (`RaceOutcomeService::snapshot()`; `RacingFeeds::ladbrokesRace()` already reads them),
   so the return on each ticket type is known.
5. **Measure the aim**: the hit rule (`HitRule::TOP`) and the reviews look at the winner only. Add quinella and trifecta
   against the odds to `ReviewInsightsService::stats()`.
6. **Stop the AI reordering the picks** (`Config\Ai::$raceAnalysisMaxAdjust` = 0) and keep it for explanations. Small gain,
   no cost.

This is arithmetic on the odds, not the Benter model that was removed: no form, no training on runners.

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

## 8. The tickets in the app: the dashboard and the form guide

Since the end of 29 Dec the **dashboard** (`/dashboard`) is a table again: the next race of every meeting within 12 hours, soonest first. Each row opens
the **form guide** (`/form-guide?date=&category=&meeting=&race=`) of that race, with its tickets on top. Before that, on 28 and 29 Dec, the dashboard showed the tickets of every race of the next hour
one under the other ("the Tickets page"), and there was no form guide.

- **Dashboard:** Refresh, a filter by course or country, the race types, and in the column *Status* the marks *Ready*, *Strong*, *First 3*, *Banker* and *No odds*. The tabs
  *Strong*, *First 3* and *Bankers* show only the races with that mark, *Results* the saved races (section 9). Back from a form guide the same tab, filter
  and marks are there.
- **Form guide:** the other races of the meeting, the race with its conditions, the tickets, the expert's comment, and every runner with its barrier (box for greyhounds), form, odds, chance to win and to finish in the
  first three, and our picks marked (*First 3*, *Banker*, *Roughie*). Once the race has run: the result, the dividends, and the tickets that were saved for it, set against the
  result. A race that was not saved shows the tickets of its last odds, called *Not saved*.
- **Ticket choices** (which quinella and trifecta, strong from, first 3 from) are folded in under the toolbar of both pages and shared by them.

Files: `app/Libraries/ExoticChances.php` (chances and tickets), `app/Controllers/Tickets.php`, `app/Views/tickets_race_index.php` with `public/js/tickets.js` (dashboard),
`app/Views/formguide_viewer_index.php` with `public/js/form_guide.js` (form guide), and for both `app/Views/tickets_choices.php` and `public/js/race_tickets.js` (the choices, what is strong, how
tickets are drawn, when odds are read again). They call no AI. Either page saves the tickets of the races it reads (section 9). While the dashboard is open it clears old feed replies from
`writable/cache` (each is good for one minute, about 47 KB a race, and nothing else removed them).

- **Strong** (since 28 Dec) = the ticket's own chance, as printed under it, reaches the bar chosen on the page: 60, 70 or 80%, with 70%
  to begin with. For the quinella that is all its pairs together. Since 29 Dec both tickets grow with the race until they get there, and
  the first 3 have a bar of their own (section 15)
  (`ExoticChances::BARS`, `TicketStats::strong()`, and the same rule in `race_tickets.js`). Until then: best pair 30%+ for the quinella, best
  three 20%+ in any order for the trifecta. Why, and how often each bar hits: `tickets-and-analysis-review.md`, section 5. The form
  guide has the figures at its end, under *How often the tickets, the first 3 and the roughies hit in past races*.
- **No ticket** while a runner has no price, or with fewer than 5 runners. With 3 or 4 runners a ticket can hold every order: it
  always hits and still loses the tote's cut.
- **Trifecta ticket:** one bet with the best few runners for 1st, more for 2nd and more for 3rd, up to 6, 12, 24 or 60 bets. It hits
  nearly as often as the same number of separate orders (24 bets: 73% against 77%, fresh races 65% against 67%) and needs three
  lines to enter instead of 24.
- **Timing:** each race is read every 10 minutes, in its last hour every 5, then every 2, then at two minutes before the listed start, then every 20
  seconds until the feed closes it. An open form guide then asks once a minute for the result and its dividends, for an hour at most. *Ready* = strong or with a banker (section 10), on odds from the last two minutes. Races start
  0.3 to 1.6 minutes late as a rule (95% within 1.3 minutes for greyhounds, 3.8 harness, 5.8 thoroughbreds). Up to 1 greyhound
  race in 5 starts a few seconds early.

These exact tickets on past races with 5 or more runners, at the final odds, with *Strong* as it was until 28 Dec. In brackets: what
the chances said.

| Ticket | Strong races | All 1,514 races | Strong, fresh day only | Paid back per $1, strong / all |
|---|---|---|---|---|
| Quinella, best pair | 120 of 293 = 41% (38) | 20% (22) | 33 of 79 = 42% | $1.01 / $0.92 |
| Quinella, best 3 pairs | 195 of 293 = 67% (67) | 46% (47) | 49 of 79 = 62% | $0.82 / $0.93 |
| Trifecta, up to 6 bets | 143 of 390 = 37% (33) | 19% (19) | 43 of 133 = 32% | $1.11 / $0.91 |
| Trifecta, up to 12 bets | 201 of 390 = 52% (48) | 30% (29) | 59 of 133 = 44% | $0.96 / $0.91 |
| Trifecta, up to 24 bets | 265 of 390 = 68% (65) | 44% (42) | 83 of 133 = 62% | $0.95 / $0.95 |

Dividends were known for 1,186 of the 1,514 races. The strong races are too few to call any of these a profit.

The powers in section 4 were fitted on the analysed races, so the fresh day is the fairer test. The saved tickets are fairer still:
they are fixed before the race.

## 9. Saved tickets and their results (the Results tab and Analysis)

Since 28 Dec the results have two places. The **Results** tab of the dashboard (`tickets/saved`) lists the saved races one by one, by the
tickets, bars and race types chosen on the page. **Analysis** (`/analysis`) has the totals: hit rates, verdicts and the split by day,
and since 29 Dec the patterns (section 14), which hold the splits by type, field size and chance. "The results page" below is the analysis page, except in *Race by race*.

Files: `app/Libraries/TicketService.php` (saves tickets, looks up results), `app/Libraries/TicketStats.php` (counts them),
`app/Models/RaceTicketModel.php`, `app/Views/tickets_analysis_index.php`, `app/Views/tickets_results_list.php`, and the table `race_tickets` (migration
`2026-12-27-000025_CreateRaceTickets.php`). Nothing else reads or writes that table.

- **What is saved:** every race of the ticked types, strong or not, as soon as its odds are from the last two minutes: the win
  odds, six quinella pairs, the trifecta tickets of up to 6, 12, 24 and 60 bets, the bankers, and the chance each one gave. The
  first record stays. Only a better kind can replace it: a strong ticket one without, a banker one with neither. Strong here means at
  the bar and with the tickets chosen on the page that saves it (columns `quinella_strong` and `trifecta_strong`, used for nothing
  else). Nothing changes once the race has a result.
- **When:** by the background check, every minute, also with no page open; and by an open dashboard or form guide. While the computer is
  asleep, races are missed.
- **Results:** first looked up 10 minutes after the start, then at about 20, 40, 80 minutes and so on, until the result is
  official and the dividends are in (12 hours at most for dividends, 14 days for a result). The background check does this, the
  dashboard while it is open, the results page when it opens, and the form guide of the race when it is opened or open.
- **The bar on the results page** is a choice of its own: every saved ticket keeps its chance, so all of them, the older ones too, are
  judged by the bar chosen there. The best pair goes by its three pairs together. Since 29 Dec the analysis page counts all races until a
  bar is chosen there, and the link on the dashboard carries over the chosen tickets only.
- **All in the ticket choices** (29 Dec): *Strong from* has *All races*: no bar, so none is called strong, the tabs Strong and First 3 are
  hidden and the Results tab has all races. *Trifecta* has *All sizes*: 6, 12, 24 and 60 bets side by side, each strong by its own chance. The
  page starts with 70% and tickets that grow (section 15). This changes only what is shown: every size is saved with each race.
- **Hits:** a ticket hits when the winning quinella or trifecta was on it. Hits are set against the chances the tickets gave
  ("said"), so a week of easy races does not look like progress.
- **Verdict:** needs 30 races, and calls a difference real only when it is more than three standard deviations. With two, someone
  who looks every day would be told "better" or "worse" by luck alone at least once in half of all fortnights; with three, in 4%
  of them (simulated on the past races). A real gap of 10 points shows after about 200 races, one of 5 points after about 800.
  *Are they getting better?* compares the later half of the races with the earlier half in the same way, with 30 needed in each.
- **Improving them:** the tickets follow fixed rules, so their figures only change when the rules do. Each race's odds are saved
  with it, so a new rule can be tried on the races already saved before it goes live.
- **Race by race** (the Results tab, `app/Views/tickets_results_card.php`): the tickets as in the form guide, which the race's name opens, with the result on top. Each pick is ticked
  or crossed: a runner number is green when it finished where the bet needed it. In a strong race a bet that was not strong is shown
  and marked too, but not counted. A banker keeps the chance it was saved with. The other chances to win and to finish in the first
  three are worked out again from the saved odds, so they follow the formulas if those change.
- **Not counted:** abandoned races, races without a result, and races that lost a runner after the ticket was saved.
- **Paid back:** what each $1 bet returned at the average tote dividend, only for races whose dividends are known. Overseas
  dividends often come 2.5 to 3 hours after the race, and those of some countries never do.

Check: the same counting, run over the 1,514 past races, gives the same hits and the same paid-back figures as the table in
section 8, for the strong races and for all.

## 10. Bankers (same page, added 2026-12-27)

A *banker* is a runner with a chance of 80% or more of finishing in the first three, on the latest odds. Why these runners:
`pre-jump-indicators-review.md`, section 6. The chance uses the win odds only.

**Own formula.** The ticket formula (section 4) is too sure about places: its runners at 80% or more finished in the first three in
2,746 of 3,302 cases = 83.2%, it said 87.4%. So bankers have one of their own (`ExoticChances::firstThree()`): v = win chance from
the odds, to the power 1.14 (thoroughbreds), 1.07 (greyhounds) or 1.05 (harness), and chance = v / (v + k), with k set so that the
chances in the race add up to 3. The powers come from the 8,157 races of 11 to 27 December with five or more runners. Learned on
two of three periods and judged on the third: 1,762 of 2,032 = 86.7%, it said 85.3%.

The app's own code on all 8,157 races, at the final odds:

| | Races with a banker | Bankers in the first three | Said | In the first two |
|---|---|---|---|---|
| All | 22% | 1,761 of 2,033 = 86.6% | 85.3% | 77.4% |
| Thoroughbreds | 20% | 755 of 847 = 89.1% | 85.4% | 80.0% |
| Greyhounds | 26% | 775 of 912 = 85.0% | 85.3% | 74.7% |
| Harness | 19% | 231 of 274 = 84.3% | 85.1% | 78.5% |
| 5 to 7 runners | 31% | 1,078 of 1,248 = 86.4% | 85.4% | 75.5% |
| 8 or more runners | 16% | 683 of 785 = 87.0% | 85.0% | 80.5% |

- **How often:** 22.2% of races have one or more, 2.7% have two. 35.2% have a strong bet or a banker.
- **Races without a third place in the feed** (9 of 8,166, seven of them small harness fields in Norway and Denmark) are left out
  here, and the app does not count them either.
- **On odds really saved before a race** (powers learned without those races): 216 of 248 = 87.1%. Read less than 4 minutes before
  the start 86 of 93, 4 to 15 minutes 102 of 117, earlier 28 of 38. So only the last two minutes count here too.
- **Money:** $0.88 back per $1 to win. A place bet pays the first two only with 5 to 7 runners; the page says so on those races.
- **Trap 1 is left out.** It would give a banker in about 2 more of every 100 British and Irish greyhound races, but it needs the
  country, and bankers would no longer come from the odds alone.
- **Page:** the *First 3* column (gold = banker), the *Bankers* tab, and *First 3* for every runner under *Runners and chances*.
- **Saved** in `race_tickets`: how many in the column `bankers` (migration `2026-12-27-000026_AddBankersToRaceTickets.php`), who and
  with what chance in the `tickets` field.
- **Counted (changed 2026-12-28):** no longer each banker on its own, but the *first 3* as a whole: section 11.

Check: 69 real races of 26 December, saved and settled by the app and compared with the raw feed: every place, hit and dividend the
same, 29 of 32 bankers in the first three. (Races with a clear favourite were picked on purpose, so this is no hit rate.)

The ticket formula was checked on the same 8,157 races and stays as it is: best pair 40.4% of 1,378 strong races (it said 38.3%), best 3
pairs 69.4% (67.2%), trifectas of up to 6, 12 and 24 bets 34.3%, 50.7% and 68.5% of 2,089 (32.9%, 48.2%, 65.8%).

## 11. The first 3 as one hit (2026-12-28)

The first 3 are the three likeliest runners of a race. They are a **hit when all 3 of them finish in the first three, in any
order** (until later on 28 December: at least 2 of them). Dead heats count, and a race that lost a runner after saving is not counted.

- **Which races count:** under *Strong or banker* those with a banker, once each; under *All races* every race. Since 29 December they are
  strong by their own chance, and a banker makes no difference to that: section 15.
- **Chance given:** from the ticket formula (section 4), adding up the six orders with these three as first, second and third
  (`ExoticChances`, `top3`). It is printed under the first 3 ("24% for all 3").

| | Hits | Said |
|---|---|---|
| Past races with a banker | 583 of 2,281 = 25.6% | 24.9% |
| All past races | 1,577 of 10,483 = 15.0% | 15.3% |
| Saved races with a banker (to 28 December) | 10 of 58 = 17% | 26% |
| All saved races | 27 of 228 = 12% | 16% |

With at least 2 of the 3, the past races had 1,940 of 2,281 = 85.1% (said 84.9%) and 7,130 of 10,483 = 68.0% (said 70.3%).

Past races: 11 to 28 December 2026, five or more runners, final odds.

**Removed from the app the same day:** Guidelines, Winner profiles, Checklist, post-race reviews, notes from past races and the review
trigger. They had added no hits (`ai-accuracy-review.md`). Their five tables, and their columns in
`race_analyses`, were dropped later that day (migrations `2026-12-28-000027` and `000028`).

## 12. The fit of the first 3 (on trial since 2026-12-29)

The question was which facts help on top of the odds. One thing did: how well the race card backs our first 3. It says when to trust
the three, not which to pick, so it is shown as a mark (*Good fit*, *Normal fit*, *Poor fit*) and changes no pick, chance or ticket.

- **For the three:** drawn side by side, raced four times or more, many seconds and thirds, more prize money than the others.
  **Against:** first or second run after a break, expected leader, drawn six places or more apart. The odds price each runner on its
  own, so they cannot show what the draw does to two runners together. All eight facts pointed the same way in both halves of the races.
- **Formula** (`FirstThreeFit`): each fact has a weight, counted from the average of the race. Every three of the seven likeliest
  runners keep their chance from the odds (section 4) times e to the sum of their weights, and all threes together are brought back
  to 100%. Fit = the corrected chance of our three against the one from the odds. Good from 1.062, poor under 0.954. A fact the feed
  does not give counts as average.
- **Learned** on 10,483 races of 11 to 27 December 2026. In the table each race is judged by weights learned on other days:

| | Races | All 3 right | The odds said |
|---|---|---|---|
| Good fit | 3,145 | 15.3% | 13.0% |
| Normal fit | 4,193 | 17.6% | 16.7% |
| Poor fit | 3,145 | 11.4% | 13.2% |

- It shows most in clear races: at a chance of 20 to 30% the three hit 22% with a poor fit and 31% with a good one, at 30% or more 27%
  and 41% (fresh races included).
- **Fresh races** (550 of 28 December, `FirstThreeFit` itself): good 18.3% (said 14.1%), poor 13.2% (said 14.2%). Promising, not
  proven: the poor side hardly showed.
- **Saved** in `race_tickets`, field `tickets`: `fit` with its `score` and `mark`. No migration. Tickets saved before have none.
- **Judged** on the analysis page, *First 3 by fit*, by the same verdict as the tickets.
- **Tested, and no help:** changing the picks or the quinella pairs by these facts, 11,514 patterns of two facts, today's track bias,
  jockeys and trainers doing well that day, the inside runner when the third and fourth choice have nearly the same odds.

Check: `FirstThreeFit`, fed the raw feed replies of 11,033 races, gives the same mark as the study in 97% of them, and never good
for poor or the other way round.

## 13. The roughies (on trial since 2026-12-29)

The question was which runners outside our first 3 still finish in the first three, and what gives them away. At least one of them
does in 85% of the races, two or more in 32%. The app now lists two of them for each race, the *roughies*.

| Place in the odds | 4th | 5th | 6th | 7th | 8th |
|---|---|---|---|---|---|
| Finished in the first three | 40% | 32% | 23% | 17% | 13% |

- **The odds are fair to outsiders on the whole**, so the two best are nearly always the next two in the odds (the 4th and 5th choice
  in 84% of the races). The signs on the race card hardly change who they are, they say which one to trust.
- **For:** many seconds and thirds, in the first four in 4 of its last 5, fourth to sixth last start, fourth to sixth run after a
  break, trap 1 in the UK and Ireland, drawn inside (on turf in the middle), younger, more prize money. **Against:** three runs or
  fewer, first or second run after a break, last win 2 or 3 starts ago, front row from gate 6 out in harness races, the widest quarter
  on dirt, the rail on turf, near the lead and above all one of several leaders, least prize money, the runner the expert's comment
  names first, blinkers off.
- Outsiders given 25 to 50% by the odds came in 25% of the time with three or more signs against than for them (the odds said 34%),
  and 43% with three or more for than against them (the odds said 37%).
- **Formula** (`Roughies`): the chance of a first-three finish from the odds (section 10), its log-odds moved by the weights of the
  signs, each counted from the average of the race. A fact the feed does not give counts as average. The two highest chances outside
  the first 3 are the roughies. Good signs = at least 1.05 times the chance from the odds, poor signs = under 0.95 times.
- **Learned** on 11,033 races of 11 to 28 December 2026. The weights were fixed on 29 December at 00:58 UTC and have not been touched
  since. In the table the roughies of each race are picked by weights learned on other days (the 10,483 races of section 11):

| | Roughies | Came in | The odds said |
|---|---|---|---|
| Good signs | 8,179 | 36.0% | 33.2% |
| Normal signs | 8,823 | 37.4% | 37.4% |
| Poor signs | 3,964 | 33.6% | 37.1% |

- One or both came in in 63.1% of these races (the 4th and 5th choice: 62.6%). The first 3 and the roughies together held the whole
  first three in 59.0%, the first 3 alone in 15.0%.
- **Fresh races** (550 of 28 December): good signs 39.2% (said 33.3%), poor signs 35.3% (said 38.0%), one or both in 63.6%. In the
  first 36 races of 29 December the signs did not help. Promising, not proven.
- **Saved** in `race_tickets`, field `tickets`: `roughies`, each with its `number`, `chance`, what the odds alone `said`, its `mark`
  and its signs in words (`for`, `against`). No migration. Tickets saved before have none.
- **Judged** on the analysis page, *Roughies by their signs*: every roughie counts once, against what its odds said. On the Results tab
  each is ticked or crossed, but they are not counted as hits.
- **Kind of race:** 202 settings (going, surface, distance, turn, field, class, pace, country) say no more than the odds, but for a few
  more roughies on wet dirt in Japan. In plain numbers most come in with a favourite at $4 or more (97% of the races, two or more in
  64%) and in fields of 13 or more (94%), fewest with a favourite under $1.60 (77%).
- **Tested, and no help on top of the signs:** price moves, place prices, how each track, draw or running style did there on other days,
  trainers, sires, jockeys, the signs of our own first 3, and a computer search with boosted trees (worse than this list).

Check: `Roughies`, fed the raw feed replies of the 11,033 races, gives the same two as the study in all but five. The study read
"Tongue Tie OFF [Blinkers]" as blinkers off, and Devonport Synthetic as turf; the app reads both right. The past figures above are with
the gear read right, which changed no weight.

## 14. Patterns on the analysis page (2026-12-29)

The request: see all races and not only those above the bar, and see patterns instead of plain figures.

**All races.** On the analysis page *Strong from* begins with *All races*, and that is what the page opens with. *Quinella* and *Trifecta*
have *All sizes*, which shows every ticket side by side. The separate choice *Races* is gone from this page (the Results tab keeps it).
Old links with `races=all` still work.

**Past races in the app.** 330 saved races cannot tell a pattern from luck, so the 10,483 races of section 11 are now part of the app:
`app/Data/past-races.csv`, one line each, with what the race was, the prices of the 1st and 4th choice, where our choices finished, the
chance of every size of ticket and which hit. It was made with the app's own ticket code from the raw feed replies, which were only in a temporary
folder. A test checks that it gives the past-test figures of the page at every bar. It has no names of runners and no race ids.

Files: `app/Libraries/TicketPatterns.php`, `app/Views/tickets_analysis_patterns.php`. New tickets are saved with their country (field
`tickets`, no migration); older ones get it from their track.

### What decides whether a ticket hits

| | 3 pairs | 24 bets | First 3 |
|---|---|---|---|
| All past races | 45% | 41% | 15% |
| Chance on the ticket, lowest to highest | 14 to 78% | 10 to 87% | 6 to 43% |
| Favourite under $1.60, at $4 or more | 68%, 16% | 63%, 12% | 23%, 3% |
| Two bankers, none | 77%, 39% | 84%, 35% | 41%, 12% |
| 4th choice at $16 or more, $6 to $7.99 | 74%, 38% | 71%, 35% | 33%, 12% |
| 5 or 6 runners, 12 or more | 54%, 29% | 59%, 18% | 22%, 6% |
| UK, France | 50%, 23% | 54%, 17% | 19%, 4% |
| Greyhounds, thoroughbreds | 51%, 41% | 53%, 34% | 19%, 13% |
| Time of day, 4 hours each | 41 to 49% | 38 to 44% | 13 to 16% |
| Race number | 44 to 47% | 40 to 43% | 14 to 16% |

- The saved races show the same: 24 bets hit 66, 45, 24 and 17% of them with 5 or 6, 7 or 8, 9 to 11 and 12 or more runners.
- **This is in the odds already.** Each group hits about as often as its tickets said, so the chance on the ticket stays the best guide.
  The patterns say in plain words, from the race card alone, which races to look for and which to leave.

### How the lists are made

- **Kinds of race** = two facts together, with 100 races or more. Both must say something: *favourite $4 or more* and *no banker* are the
  same races. A kind is left out when half its races are in the ones listed before it, and a fact comes at most twice in a list.
- **Ranked by what to expect next**, not by the hits alone: (hits + 400 × said) / (races + 400), over the past and the saved races
  together. With 400, one half of the past races told best how the other half would go (errors for 0, 100, 400 and no limit: 3 pairs by
  kind of race 3.6, 3.2, 3.0, 3.1 points, by track 11.7, 8.8, 8.6, 8.6).
- **Listed only** when that is more than three standard deviations from the average of all races.
- **Test:** the lists were made from one half of the past races and counted in the other half (first and second half in time, and two random
  halvings, both ways round):

| | Found | In the races not seen | All races |
|---|---|---|---|
| 3 pairs, hit most | 70% | 69% | 45% |
| 3 pairs, hit least | 25% | 25% | |
| 24 bets, hit most | 74% | 74% | 41% |
| 24 bets, hit least | 17% | 17% | |
| First 3, hit most | 31% | 30% | 15% |
| First 3, hit least | 5% | 6% | |
| Tracks, 24 bets, best and weakest | 62%, 23% | 60%, 23% | 41% |

- **Tracks by their hits alone do not hold:** the best ones for 3 pairs had 66% and then 43%, no more than all races. That is why the odds
  count for so much in the ranking.
- **In the saved races** (to 29 Dec, 333): the kinds that hit most hit 24 of 32 = 75% with 3 pairs and 27 of 36 = 75% with 24 bets, against 46
  and 40% of all; those that hit least 10 of 32 and 4 of 30.
  For the first 3 this was not confirmed: the best kinds hit 4 of 32 where the odds said 34%, and all saved races 12% where they said 16%. That
  was luck: all 1,416 races of 27 to 29 December, saved or not, hit 15.5%, as said (the saved ones 13.1%, the 1,004 others 16.5%).
- **Colours:** gold = more hits than usual, red = fewer, by the odds of a hit, so that they mean the same for every ticket. Nothing to see in
  a row means no pattern there.

### How the races finish

| Choice | Won | 2nd | 3rd | First three |
|---|---|---|---|---|
| 1st | 37% | 21% | 13% | 70% |
| 2nd | 22% | 21% | 16% | 59% |
| 3rd | 14% | 18% | 18% | 50% |
| 4th | 10% | 14% | 16% | 40% |
| 5th | 7% | 10% | 14% | 32% |

- Of our first 3 all came in in 15% of the races, two in 53%, one in 29%, none in 3%.
- When one was missing it was the 3rd choice 47% of the time, and the 4th (41%) or 5th choice (28%) came in instead.
- Winning quinella: 1 + 2 20%, 1 + 3 13%, 1 + 4 10%, 2 + 3 8%, 1 + 5 6%, 2 + 4 6%. Trifecta in any order: 1 + 2 + 3 15%, 1 + 2 + 4 10%,
  1 + 3 + 4 7%, 1 + 2 + 5 7%.

### Limits

- The past races are of December and at their final odds.
- Not shown because they showed nothing: weekday, going, distance (but for long harness races), scratchings.
- The page scores every saved race on each visit: about half a second with 350 races, 1.1 seconds with 5,000. With some 200 a day it
  will want a limit or a cache in a few months.

## 15. Tickets that grow with the race, and the first 3 by its own chance (2026-12-29)

The question was how to get more hits. Neither other picks nor other facts bring any (below). What does is a ticket as big as the race needs:
with 24 bets only 9% of the races reach 70%, with 60 bets 37% do, and they hit just as often.

**The rule** (`TicketStats::ticket()`, and `grown()` in `public/js/race_tickets.js`): the smallest size that reaches the bar, or else the biggest.
Sizes: 3 or 6 pairs for the quinella, up to 6, 12, 24 or 60 bets for the trifecta (`ExoticChances::PAIRS`, `TRIFECTA_BETS`). No ticket holds more
than half of all the pairs or orders of its race, as it would hit by itself: in a race of 5 that is 5 pairs and 30 bets. The page starts with
both growing (`qgrow`, `tgrow`); each size can still be chosen. Without a bar they grow up to 70%.

The 10,483 past races, hits where the ticket was strong:

| | From 60% | From 70% | From 80% |
|---|---|---|---|
| Quinella, 3 pairs | 1,337 of 1,928 = 69% | 547 of 705 = 78% | 114 of 147 = 78% |
| Quinella that grows | 4,624 of 6,586 = 70% | 3,363 of 4,308 = 78% | 1,698 of 1,975 = 86% |
| Trifecta, up to 24 bets | 1,441 of 1,970 = 73% | 767 of 954 = 80% | 301 of 338 = 89% |
| Trifecta that grows | 4,095 of 5,748 = 71% | 3,035 of 3,831 = 79% | 1,592 of 1,814 = 88% |

- At 70% the quinella has 5.3 pairs on average and the trifecta 49 bets.
- **Races nothing was tuned on** (696 of 28 and 29 December), from 70%: the quinella that grows 241 of 317 = 76% (3 pairs: 43 of 56), the trifecta
  that grows 230 of 296 = 78% (24 bets: 50 of 63). By day the trifecta hit 75 to 87%.
- **Saved races** (420 with a result): quinella 148 of 194 = 76%, trifecta 133 of 164 = 81%.
- **Older saved races** have three pairs and no ticket of 60 bets. `TicketStats::complete()` works the bigger ones out from the same saved odds when
  they are read; the table keeps what was saved, and there is no migration.

**The first 3** are strong when the chance that all three come in reaches 20, 30 or 40%, with 30% to begin with (`ExoticChances::TOP3_BARS`). A
banker was a poor sign of that: it says one of them is safe, not all three. They have a tab of their own on the dashboard.

| The first 3 count | Hits |
|---|---|
| with a banker (until now) | 583 of 2,281 = 26% |
| from 20% | 781 of 2,627 = 30% |
| from 30% | 302 of 807 = 37% |
| from 40% | 111 of 231 = 48% |
| in all races | 1,577 of 10,483 = 15% |

**Tested, and no help** (11,175 races of 11 to 29 December):
- A model with 39 facts, learned on other days, to choose the races for the first 3: 327 hits in its best 861 races, the chance on the ticket 321.
- The last odds before the start instead of those the ticket was saved on, in 412 saved races: 54 hits of the first 3 instead of 52. At 245
  races it had looked like five more and none lost.
- A second source of prices could not be tried: Betfair refuses its price files to this PC. The feed's own fields for the money bet are always empty.

**Search** (`ExoticChances::trifectas()`): one pass finds the best ticket of every size, and adds up third place without going through its runners.
Four times as fast as one search for each size, with the same tickets in all 10,483 races.

**Check:** the new code, fed the past races again, gives every line of the old `past-races.csv` and all the old figures of the page. The file has two
new columns, `q6` and `t60`.

## 16. Third place from outside our five (study of 2026-12-29)

The question: third place often goes to a runner that is neither in our first 3 nor a roughie. How can it be told before the start?

It is true, and third place is where it happens most. Winner from outside our five (here: the five shortest prices) 9% of the races, second 16%, third
**23%** (2,616 of 11,175; in the saved races 98 of 412). It was our 6th choice in 40% of the cases, the 7th in 25%, the 8th in 15%, and later in
20%. Two in three cost between $13 and $41.

**Which race: this can be told, from the odds alone.** The ticket formula gives the chance that third place goes to anyone but the five:

| The odds said | Races | It did | Said | In the saved races |
|---|---|---|---|---|
| under 10% | 1,803 | 2% | 2% | 2 of 58 |
| 10 to 20% | 2,836 | 14% | 15% | 11 of 112 |
| 20 to 30% | 2,946 | 26% | 25% | 22 of 108 |
| 30 to 40% | 2,305 | 36% | 34% | 41 of 100 |
| 40% or more | 1,285 | 46% | 45% | 22 of 34 |

It is most common with 13 or more runners (45%), 11 or 12 (36%), a favourite at $4 or more (41%), in harness races (32%); least in greyhound races (13%) and with
6 runners (13%). Type, field, prices and 184 facts of the outsiders against those of our five said no more than the formula.

**Which runner: hardly.** 184 facts were tested on the 38,511 runners outside our five, on top of their odds. Eight stand out (luck: about one in two
such tests gives one), all small. Came in the first three against what the odds said:

| For | | Against | |
|---|---|---|---|
| ran often in the last weeks | 16.5% (14.7) | at most three runs | 11.4% (12.7) |
| many seconds and thirds | 18.7% (17.6) | first starter | 11.1% (13.4) |
| box or trap 1, greyhounds | 25.6% (21.3) | front row, wide, harness | 9.7% (12.9) |
| empty box beside it, greyhounds | 19.9% (15.8) | blinkers taken off | 10.1% (12.8) |
| front row, inside three, harness | 16.0% (13.8) | first tip of the expert | 18.1% (22.2) |

- Runners of the same price with these for them came in 15.4% of the time, with them against 11.5%.
- To pick one it is of no use: the best outsider by the facts came in in 23.4% of the races, by the price alone 23.0%. Signs chosen on one half of the days
  did nothing on the other half. For exactly third the facts add nothing at all.
- No help: price moves, place prices, running style with many front runners, form of the last start.

**What does help: more runners for third.** The ticket of up to 60 bets has 6.5 runners for third place on average, the one of 24 bets 5.7, and more for
second (5.3 against 4.1). When third came from outside our five, that runner was on the ticket for third in 60% of the races against 37%, and the ticket still hit
in 37% of them against 17% (saved races: 38% against 16%).

**With the tickets of every race since 29 December.** Under the roughies stands, for example, *34% that 3rd place goes outside our five, most likely to 7 13% or 11 9%*.

- **Formula** (`ExoticChances::third()`): the chances of all orders of the ticket formula (section 8) with a runner in third place that is neither in the first 3 nor
  a roughie, added up. The two named have the highest chance of finishing exactly third, the percentages beside them. In a race of five there is no
  other runner, so there is no line.
- **Check** on the 10,483 past races, now with the roughies the app picks (by their signs, with weights learned on other days) in place of the 4th and 5th price:

| The card says | Races | It happened | The odds said |
|---|---|---|---|
| under 10% | 1,691 | 2% | 2% |
| 10 to 19% | 2,625 | 14% | 15% |
| 20 to 29% | 2,745 | 26% | 25% |
| 30 to 39% | 2,178 | 34% | 35% |
| 40% or more | 1,244 | 46% | 45% |
| all | 10,483 | 23.3% | 23.2% |

- **The two named** took it in 64% of the races where it happened: they are third in 15.0% of all races, said 14.4%. They are nearly always the next two in the
  odds, so they are no tip, only the likeliest of the rest.
- **Saved** in `race_tickets`, field `tickets`, as `third` until 2 January 2027; since then as part of `outside` (section 17).
- It is no bet, so it counts for no hit. The first 112 saved races: 26 = 23%, said 24%.
- It changes no pick and no ticket.

## 17. First, second and third place outside our five (2 January 2027)

The user asked for the line of section 16 for the whole top 3, to measure how our picks are made and to find signs that could improve them.

**On every race card** stands *Outside our five*: for 1st, 2nd and 3rd place the chance that a runner takes it that is neither in our first 3 nor a roughie, and the two
most likely, each with its chance of finishing exactly there; the chance that at least one of the three places goes that way; and under it those runners with what the race card
says for and against them, as for the roughies. After the race each place says *Went to 9* or *Stayed with our five*.

- **Formula** (`ExoticChances::places()`): the chances of all orders of the ticket formula (section 8), added up by who is first, second and third. Third place comes out
  as in section 16 (the same in all 701 races saved with it). It changes no pick and no ticket.
- **Check** on the 826 races saved from 29 December 2026 to 1 January 2027 that have roughies and a result:

| | It happened | The card says | To one of the two named | Past races, five shortest prices |
|---|---|---|---|---|
| 1st | 10.9% | 9.8% | 61 of 90 | 9.4% |
| 2nd | 15.7% | 16.5% | 87 of 130 | 16.2% |
| 3rd | 23.5% | 23.1% | 115 of 194 | 23.5% |
| at least one | 40.8% | 41.7% | | 41.3% |

  The chance of at least one place tells the races apart: said under 30%, 35 of 261; 60% or more, 155 of 211. In the past races: greyhounds 23%, thoroughbreds 51%, harness 54%.
- **Saved** in `race_tickets`, field `tickets`, as `outside`: `any`, the three `places` (`chance` and the `runners` named) and `runners`, every runner outside our five with its
  chance, what the odds alone said, and its signs. No migration. For races saved before, `TicketStats::complete()` works out `any` and `places` from the saved odds
  and roughies; what the race card said of the others was not saved, so there the signs are those of the roughies only.
- **Judged** on the analysis page, *Outside our five*: each place against the chance given, who took it (one we named, a roughie, one of our first 3), and *Which signs bring a
  runner in*: every runner outside our first 3 by each sign of `Roughies`, how often it came in against what its odds said. Better or worse only beyond three standard
  deviations and from 30 runners on.
- **So far no sign stands out** (1,652 roughies). Furthest from what was said: trap 1, which should speak for a greyhound, 21 of 72 = 29%, said 44%; runners that settle behind the
  leaders 41%, said 35%; runners near the lead 31%, said 39%. With 27 signs, gaps like these come by luck too. Look again after a few thousand races, and test a sign
  on races after the ones it was found in before it changes a pick: section 16 found that signs chosen on half of the days did nothing on the other half.
