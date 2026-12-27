# Which pre-jump indicators point to the top finishers? (2026-12-27)

**Question.** Which data known before the jump point to the runners that finish first, second and third, and can they be used to
predict them more accurately?

## 1. Short answer

- **Yes, several indicators clearly point to the top finishers.** The strongest by far is the odds, above all the last ones. Then
  come the market-mover mark, the first runner named in the expert's race comment, winning streaks and recent placings.
- **The last odds already hold almost all of it.** Adding every other variable to them does not raise hits: 58.9% against 59.6% with
  the odds alone (8,295 races). Where the indicators and the odds disagree, the odds are right.
- **Without the odds**, everything else together finds the winner in two picks in 47-49% of races. The opening odds alone: 56.9%.
- **A few small extras are real** (section 4). The best one: trap 1 in UK and Irish greyhound races finishes in the first three 6
  points more often than its odds say. The extras do not give more hits, quinellas or trifectas.
- **What gives accurate predictions** is late odds and picking the clear cases. In 23% of races one runner has a chance of 80% or
  more to finish in the first three, and in 86.6% of those races it did.

## 2. Data and method

| Set | Races | Used for |
|---|---|---|
| Saved races, 16-27 Dec | 1,152 | finding the indicators ("saved") |
| All other races of 22 Dec, never analysed | 435 | "new" |
| 11-15 Dec, before the system was used | 2,928 | "new" |
| 16-21 Dec, never analysed | 3,780 | "new", and the last test of the signals in section 4 |

- 62 variables per runner from the Ladbrokes feed, plus about 40 built from them (home track, stable mates, empty box alongside,
  contested lead, breeding, trainer and jockey on earlier days, the runner's own previous race, words in the comment).
- *Hit* = the winner is one of two picks (`HitRule`).
- *z* says how far a result is from luck. Between -2 and +2 is luck, 3 or more is solid. Two made-up variables (a random number, the
  length of the name) were tested along as a control: always luck.
- The data of old races are as they were before the jump. Form string and prize money of a runner's next race continue from them
  (about 10,060 cases followed). 30 races saved before and after the start differ only in odds, status, start times, weather text,
  market-mover and favourite marks, late scratchings with their barrier and jockey changes, expert tips, and in one race a sentence
  added to the comment (section 7). No greyhound race was among the 30.

## 3. The indicators, each on its own

Saved races / new races. "Better-rated of two" takes any two runners of a race: how often the one that is better on the indicator
finished ahead. 50% is a coin toss.

| Indicator | Better-rated of two finishes ahead | Its best runner won | in the first 3 | average runner in the first 3 | races |
|---|---|---|---|---|---|
| Last win odds (the favourite) | 70% / 68% | 40% / 37% | 71% / 71% | 37% / 39% | 1,135 / 7,023 |
| Opening odds | 69% / 67% | 37% / 36% | 68% / 69% | 37% / 39% | 1,134 / 7,021 |
| Feed marks it as the market mover | 73% / 69% | 32% / 30% | 66% / 64% | 39% / 41% | 775 / 4,957 |
| Named first in the expert's race comment | 66% / 67% | 26% / 28% | 57% / 61% | 37% / 40% | 1,133 / 6,948 |
| Won its last two starts | 66% / 62% | 24% / 23% | 61% / 53% | 38% / 39% | 190 / 1,152 |
| Flag: dominant win last start | 62% / 61% | 23% / 25% | 54% / 54% | 39% / 40% | 147 / 867 |
| Flag: track or distance specialist | 63% / 61% | 26% / 24% | 54% / 54% | 38% / 40% | 321 / 1,525 |
| Best recent placings (newest count most) | 61% / 59% | 22% / 22% | 55% / 54% | 38% / 40% | 1,074 / 6,630 |
| Most positive words in the race comment | 64% / 63% | 25% / 23% | 55% / 56% | 38% / 40% | 609 / 3,761 |
| Fastest best time (greyhounds) | 58% / 56% | 22% / 24% | 57% / 58% | 46% / 50% | 400 / 2,309 |
| Nearest its shortest odds of the day | 59% / 58% | 24% / 23% | 56% / 55% | 38% / 40% | 1,050 / 6,311 |
| Odds shortened most since opening | 61% / 59% | 20% / 21% | 53% / 51% | 37% / 39% | 1,122 / 6,931 |
| Best placing last start | 60% / 59% | 18% / 20% | 50% / 51% | 37% / 39% | 1,005 / 6,184 |
| Most first-three finishes in the last 5 | 60% / 59% | 20% / 20% | 51% / 52% | 37% / 39% | 925 / 5,659 |
| Flag: jockey and horse win together | 63% / 62% | 24% / 21% | 49% / 49% | 32% / 33% | 154 / 1,044 |
| Best jockey rate, last 50 rides | 57% / 55% | 19% / 19% | 43% / 44% | 31% / 32% | 163 / 569 |
| Expected leader | 54% / 52% | 17% / 16% | 43% / 44% | 37% / 42% | 557 / 3,061 |
| Youngest | 57% / 55% | 18% / 18% | 46% / 46% | 37% / 41% | 564 / 3,552 |
| Most prize money won | 53% / 54% | 14% / 15% | 38% / 44% | 37% / 40% | 1,100 / 6,419 |
| Carries the most weight | 53% / 55% | 16% / 16% | 38% / 41% | 32% / 33% | 306 / 1,898 |
| Inside draw | 51% / 52% | 14% / 15% | 40% / 43% | 37% / 40% | 1,105 / 6,760 |
| First run after a break | 47% / 45% | 12% / 10% | 30% / 29% | 33% / 34% | 389 / 2,548 |
| First starter | 38% / 41% | 8% / 12% | 26% / 28% | 35% / 36% | 107 / 703 |
| A random number (control) | 50% / 50% | 13% / 13% | 38% / 40% | 37% / 39% | 1,135 / 7,031 |

Odds and market-mover mark are as they stood at the start. The order is much the same for thoroughbreds, greyhounds and harness.

**When they agree.** Four indicators that do not use the current level of the odds: best or second-best recent placings, named first
or second by the expert, in the first three last start, odds shortened 5% or more since opening.

| How many of the four agree | Runners | Won | In the first 3 | The odds said |
|---|---|---|---|---|
| 4 | 301 / 1,863 | 31% / 34% | 64% / 67% | 68% / 66% |
| 3 | 1,036 / 6,687 | 24% / 24% | 57% / 58% | 57% / 57% |
| 2 | 1,796 / 11,042 | 17% / 16% | 48% / 46% | 46% / 46% |
| 1 | 3,113 / 18,507 | 10% / 11% | 34% / 35% | 34% / 35% |
| 0 | 3,690 / 21,146 | 5% / 5% | 19% / 21% | 19% / 21% |

So agreement does point to the top finishers, and the odds say the same thing just as well.

**When they disagree with the odds, the odds are right.** Runners with three or four of these indicators that were only fifth or
longer in the odds (1,022): 5.1% won, the odds said 6.5%; 27.9% finished in the first three, the odds said 28.0%. Favourites with
neither the form, nor the expert, nor the last start behind them (1,177): 31.9% won, the odds said 31.8%.

## 4. Do they add anything to the last odds?

A signal had to be found on the earlier 4,515 races and then hold in one single test on the 3,780 fresh ones. These held (figures
from all 8,295 races):

| Extra | Runners | In the first 3 | The odds said | z |
|---|---|---|---|---|
| Greyhounds, UK and Ireland: trap 1 | 1,592 | 62.7% | 56.3% | +5.4 |
| Thoroughbreds: the last change of the odds was a shortening of 10% or more | 10,361 | 32.0% | 30.3% | +4.2 |
| Thoroughbreds: the last change was a drift of 10% or more | 14,339 | 21.6% | 22.5% | -2.8 |
| First starter against runners with experience | 2,187 | 27.8% | 31.6% | -4.5 |
| One of several expected leaders | 5,543 | 40.5% | 42.3% | -3.0 |

- **Trap 1.** The signal tested was "inside draw, greyhounds". That it comes from trap 1 in the UK and Ireland was seen afterwards.
  It shows in each of the three periods (z +2.9, +2.4, +4.1), in both countries, and for favourites as well as outsiders. In
  Australia and New Zealand box 1 does what its odds say (52.0% against 51.2%).
- **Late shortening.** Measured on the price history the feed keeps after the race, which leaves out small changes (section 7). Also
  seen with the odds really saved before the race (z +3.9).
- **Experience counts for second and third place, not for winning.** First starters win as often as the odds say (10.0% against
  10.1%), but come second or third less often. Runners with many starts, and greyhounds with more prize money, come second or third a
  little more often.
- Not confirmed in the last test: harness inside draw, the expert's first pick being overrated, prize money of greyhounds, odds near
  the shortest of the day. Refuted: second run after a break (harness).

**What the extras are worth for the picks.** Weights learned on two of the three periods, picks made for the third, 8,295 races:

| | Odds alone | Odds + extras |
|---|---|---|
| Winner in two picks | 59.6% | 59.6% |
| First three found by three picks | 60.1% | 60.2% |
| Quinella, two picks | 20.5% | 20.6% |
| Trifecta, three picks boxed | 15.6% | 15.6% |

They change a pick in 9% of races, for the worse as often as for the better. Separate weights for winning and for coming second or
third did not help either: quinella 20.3% to 20.2%, trifecta 15.0% to 14.6% (8,138 races with five or more runners).

**The one practical use is trap 1 for bankers** (section 6). With it, 19.6% of the UK and Irish greyhound races have a runner with
80% or more for the first three, without it 14.8%. Of those runners 324 of 381 made it (85.0%).

## 5. Predicting without the odds

Winner in two picks:

| Picks from | Thoroughbreds | Greyhounds | Harness | All 8,295 | First three found |
|---|---|---|---|---|---|
| Luck | 22.6% | 33.4% | 21.6% | 26.5% | 39.7% |
| Form figures only | 38.0% | 44.3% | 35.6% | 39.9% | 49.6% |
| Order of the runners in the expert's comment | 43.0% | 50.3% | 49.1% | 46.8% | 53.0% |
| Three best variables | 43.2% | 50.5% | 46.9% | 46.5% | 53.1% |
| All variables | 43.8% | 50.8% | 46.9% | 46.9% | 53.4% |
| Opening odds | 52.6% | 61.2% | 59.2% | 56.9% | 59.0% |
| Last odds | 55.1% | 64.2% | 62.0% | 59.6% | 60.1% |
| Last odds + all variables | 55.1% | 63.2% | 60.0% | 58.9% | 60.1% |

The order in which the expert names the runners does half to three quarters of the work (48-79%). Recent placings, age (younger is
better), best time (greyhounds) and prize money per start add most of the rest.

The AI, on the 48 saved races without odds: 43.8%. The three best variables on those races: 45.8%. The last odds: 64.6%.

## 6. What gives accurate predictions

**One runner: bankers.** Chance to finish in the first three, worked out from the last odds, with the curve learned on other days:

| Chance at least | Share of races with such a runner | It finished in the first 3 | Races with two | Both in the first 3 |
|---|---|---|---|---|
| 70% | 54% | 79.8% | 17.9% | 60.2% |
| 75% | 37% | 82.6% | 8.8% | 67.6% |
| 80% | 23% | 86.6% | 3.4% | 75.5% |
| 85% | 13% | 90.0% | 1.3% | 80.6% |

The chances are honest: runners given 80-90% made it in 83.8% of cases (said 84.2%), runners given 90% or more in 93.8% (said 93.4%).

The same with the odds really saved before the race, 1,088 races. 80% or more: 241 of 278 finished in the first three (86.7%), 56%
won. The closer to the real start the odds were read, the better (few runners, so a rough picture):

| Odds read | Runners at 80%+ | In the first 3 |
|---|---|---|
| 0-4 minutes before | 104 | 91.3% |
| 4-15 minutes before | 131 | 86.3% |
| over 15 minutes before | 43 | 76.7% |

Win odds that mean about 80% for the first three (few harness cases):

| Runners | Thoroughbreds | Greyhounds | Harness |
|---|---|---|---|
| 5-6 | 2.35 | 2.05 | 2.10 |
| 7-8 | 2.05 | 1.80 | 1.75 |
| 9-10 | 1.90 | - | 1.65 |
| 11 or more | 1.85 | - | 1.65 |

**One race: the chances of the two shortest odds together.**

| Together | Share of races | Winner is one of them | Quinella | Trifecta, three shortest boxed |
|---|---|---|---|---|
| under 40% | 9% | 34.9% | 7.3% | 3.1% |
| 40-50% | 23% | 47.0% | 12.1% | 8.3% |
| 50-60% | 29% | 57.5% | 17.2% | 13.7% |
| 60-70% | 23% | 68.5% | 23.8% | 20.9% |
| 70% or more | 16% | 82.7% | 41.6% | 29.2% |

**The time the odds are read.** Real odds of the saved analyses, against the last odds of the same races:

| Read before the real start | Races | Hit then | Hit, last odds |
|---|---|---|---|
| 0-4 minutes | 376 | 65.7% | 65.4% |
| 4-15 minutes | 538 | 59.9% | 61.3% |
| over 15 minutes | 189 | 52.9% | 55.6% |

Races start later than listed: greyhounds about 0.6 minutes, harness 1.3, thoroughbreds 1.5, in the USA 2.4 (middle values).

**Late money.** Runners whose odds shortened 20% or more after the analysis finished in the first three in 35% of cases; the odds at
the time of the analysis said 27%. Runners that drifted 20% or more: 20% against 25% (1,104 saved races). The last odds hold nearly
all of this already, so the way to use it is to rank again on the latest odds.

## 7. Traps in the feed

- **`race.tips` changes after the race.** About 1 in 7 ids then point to the runner's entry in another market (`derivatives`) and are
  not found among `runners`, a little more often for the winner (17%) than for runners that finished fifth or later (13%). Read from
  old races without looking there, the expert's tips are incomplete. The order of the runners named in the race comment gives the
  same information. The app maps `race.tips` in `RacingFeeds`, but nothing uses it.
- **The race comment can get a last sentence later** ("Something for the Multiples: ..."). It does not know the result: the 570
  runners named there finished in the first three in 43.2% of cases, the odds said 42.0%.
- **The price history of a finished race is thinned out.** Before the start it holds the last six changes, afterwards only the main
  turns. The price "two minutes before the start" read from it can be older than that. Use odds saved before the race (as the app
  does) to judge timing.
- Fields for the money and the number of bets per runner (`money_tracker`, `big_bets`, `live_bets`, `biggest_bet`) exist but were
  empty in every race looked at, also before the start. If they are ever filled, test them first: they are the one new kind of
  information.

## 8. Tested, and no help

Nothing solid that repeats, on top of the odds: track, distance and going flags, jockey and trainer (win rates, together, on earlier
days, earlier the same day), weight, claims, best time, gear, blinkers, home track, stable mates, breeding, colour, owners, empty box
alongside, backmarkers, a lone leader, first run after a break, days since the last race, the runner's own previous race, words in
the comment (854 phrases), and what wins at the track that day. Kinds of races where the odds do better than they say: none of 70
repeats.

A computer search for combinations (boosted trees) found none that matter: with the odds 59.8% hits against 59.6%, quinella 20.8%
against 20.5%, trifecta 15.5% against 15.6%. Without the odds 48.8%.

## 9. What follows for Puntino (only item 1 is built)

1. **Built 2026-12-27:** bankers on the Tickets page, runners with an 80%+ chance of a first-three finish on the latest odds, saved so
   that they can be judged. Formula and figures: `quinella-trifecta-review.md`, section 10. Trap 1 is not counted there: with that
   formula it would add a banker in only about 2 of every 100 British and Irish greyhound races (the curve of this study gained
   more, section 4), and bankers would no longer come from the odds alone.
2. Rank the picks again on the latest odds until the real start.
3. Mark clear races: the two shortest odds at 60% or more together.
4. Keep the pre-jump figures as an explanation of a pick, not as a reason to change it.

**Limits.** 17 days of races. Prices are the fixed odds of one bookmaker. A signal worth less than half a point of hits would not
show. High hit rates are not profit: per $1 the favourite returned $0.83, bankers at 80% or more $0.87 to win and $0.91 for a place
(8 or more runners).

Scripts and data were kept outside the project (temporary folder), so this file is the record.
