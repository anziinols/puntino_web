# Our own indicators for the first three (2026-12-31)

Question: many finishers fall outside our three. Which small variable tells who finishes in the first three, so that we do not depend on the odds alone?

"First 3" means that all three of our picks finish in the first three, in any order. **z** says how sure a result is: under 2 can be luck, 3 or more is solid.

## 1. Short answer

- **The odds are right about the winner, but not about who runs 2nd and 3rd.** That is where our own indicators have room.
- **The small variable is how a runner runs its race.** A dog that finishes faster than it starts comes 2nd or 3rd more often than its odds say. A fast
  starter that fades comes in less often.
- With five more facts it makes a score of **six indicators**. On 46,311 UK dog races, always predicted forward, it lifts First 3 from **19.2% to 19.7%**
  (z +4.3). It changes a pick in 23% of the races, and in those races First 3 goes from **13.7% to 16.0%**.
- It is the first indicator in any of our studies that adds **hits** with the same number of bets, not only truer chances.
- **The picks and tickets of UK greyhounds go by it since the night of 31 December 2026:** the odds for the winner, the odds and the six for second and third
  place (section 9).
- **It is proven for UK dogs only** (18% of the races in the app). For horses, harness and Australian dogs the feeds of the app do not hold the variable.

## 2. Where the missing finishers are

11,033 races of the app in December: all three picks came in 15% of the time, two of them 53%, one 29%, none 3%.

- Our three hold 73% of the winners, 60% of the seconds and only 47% of the thirds.
- Our third pick has a 50% chance to finish in the first three, the fourth runner 41%. In a quarter of the races they are less than 3 points apart.
  So a small, correct push is enough to change the right pick. A large one is never justified.

## 3. The small variable

22,294 UK dog races with six runners. In brackets what the odds said.

| Type of dog | Wins | 2nd | 3rd | 4th to 6th |
|---|---|---|---|---|
| Fast start, fades (a fifth of all dogs) | 18.1% (17.8) | 16.2% (17.1) | 14.5% (16.7) | 51.3% (48.5) |
| Strong finisher (a fifth of all dogs) | 14.9% (15.5) | **18.1% (16.2)** | **19.4% (16.6)** | 47.6% (51.7) |

The reason is simple: a front runner wins or is swallowed. A strong finisher passes tired dogs, but often too late to win.

## 4. The six indicators

Dogs at the same odds: how many finished in the first three, in brackets what the odds said.

| Indicator | The fifth with most of it | The fifth with least | z for 2nd and 3rd | Weight |
|---|---|---|---|---|
| Finishes better than it starts | 56% (52) | 52% (55) | +24 | +0.0692 |
| Share of 2nds and 3rds on its record | 59% (56) | 47% (51) | +27 | +0.0613 |
| Number of runs on record | 52% (50) | 54% (57) | +21 | +0.0655 |
| Steady times | 56% (53) | 50% (53) | +19 | +0.0360 |
| The trap beats its odds at this track | 57% (55) | 51% (53) | +15 | +0.0333 |
| Days since the last run (counts against) | 3 weeks or more: 45% (49) | up to 7 days: 54% (54) | -12 | -0.0358 |

- **A seventh**, the average time, was dropped: beside the others its weight was close to nothing, and First 3 is the same without it.
- **Also for a dog, but already covered by the six:** "ran on" in the comments, beat its odds before, did well from this trap, trap 1, older, trainer.
- **Also against it:** quick away, traps 3 and 4, runs wide, led in its last runs.
- **No help:** won last time, dropped in class, getting better, sex, crowded last time.
- **For the winner** almost nothing helps. Only a steady body weight does (z +7).

## 5. What they bring

UK dogs, December 2025 to December 2026, on top of the ticket formula of the app. The weights always come from earlier weeks only.

| 46,311 races | Odds | Odds and the six | |
|---|---|---|---|
| First 3 | 19.15% | **19.69%** | z +4.3 |
| First 3 where the two differ (10,858 races) | 13.7% | **16.0%** | |
| First 3 among our best four | 50.3% | **51.2%** | z +6.5 |
| Picks in the first three (of 3) | 1.976 | 1.986 | z +5.8 |
| Finishing orders: how much likelier they were called | | +2.1% | z +23 |

- **The dog brought in** finished in the first three in 55% of the cases, the dog dropped in 51%.
- **The printed chances are honest:** where it said 25.6% for all 3 of ours, 25.4% came in; where it said 11.0%, 10.9%.
- **How few are enough** (first version of the test, 39,206 races): one indicator (strong finisher) +0.27 points, three +0.37, seven +0.54, all 112 tried +0.50.
  Without the measured times only +0.15 (z +1.4). A tree model that looks for combinations added nothing.
- **Months not used when the indicators were thought up** (December to June, 24,998 races): 18.9% to 19.3% (z +2.2), the orders z +16.
- **Control:** the same indicators handed to the wrong dogs of the same race: the gain is gone.
- **The app's own races**, by the code of the app and with Ladbrokes odds (2,244 UK dog races, 11 to 30 December): 436 hits by the odds, 457 by our own 3.
  A few days say nothing: on 29 and 30 December alone it was 48 against 43, the wrong way round.
- **In daily life:** about 117 UK dog races a day, so about 4 more First 3 hits a week. A real gain, not a large one.

## 6. Form, and the prompt for the AI

**Form.** The observation is right: in 43% of the races where we missed a finisher, a missed one was among the three best by recent form. But most runners with
such form did not come in, and the odds knew about it already.

| | Your 716 saved races | All 12,348 races |
|---|---|---|
| First 3 by the three best in the odds | 14.0% | 15.2% |
| First 3 by the three best in form | 6.7% | 6.5% |
| Good form, outside our three: came in (odds said) | 31.6% (29.4) | 30.2% (29.9) |

**The prompt.** Every line was turned into something that can be counted. Points more or less in the first three than the odds said:

| Line of the prompt | Gallops | Harness | Dogs AUS | Dogs UK | Verdict |
|---|---|---|---|---|---|
| Expected leader | **-2.0** | +0.5 | -0.3 | **-2.4** | against, not for |
| Sole leader | **-3.0** | - | +0.2 | -1.5 | against, not for |
| Inside draw | -0.2 | **+1.8** | +1.0 | **+2.5** | keep, not for gallops |
| Good recent form | -0.5 | +0.3 | +0.5 | **+1.6** | small, dogs UK |
| Good form and comes from behind, outside our three | +1.5 | -0.5 | +2.2 | **+4.1** | keep |
| Light weight | +0.1 | +1.1 | - | - | nothing |
| Class drop | -1.9 | -0.8 | +1.7 | +2.9 | not proven |
| Sprint breeding, short race | +0.8 | -1.0 | +0.6 | -0.9 | nothing |

Bold: z of 2 or more. With this many cells a few of those are luck.

All points of the prompt together, on top of the odds: First 3 15.3% to 15.0% (z -1.7) in all races. In the 716 saved races it went from 14.1% to 14.5%,
three hits more: that fits the good impression, and is within luck.

**A better prompt**, from what was measured. It has not been tried with an AI:

> The odds already show who is likely to win. Judge who finishes 2nd and 3rd.
> 1. Race shape: who is fast early and fades, who finishes strongest? Do not count a sole leader as an advantage for the first three.
> 2. Place-getters: which runners have many 2nds and 3rds for their number of starts, many starts and steady placings?
> 3. Draw: count the inside for dogs and harness, ignore it for gallops.
> 4. Fitness: mark down first starters, the first run after a break and, for dogs, three weeks or more without a run.
> 5. Ignore light weight and sprint breeding.
> 6. Start from the three shortest odds. Replace the third only with a runner close to it in the odds that has at least two of these points when the third has none.

## 7. Horses, harness and Australian dogs

The same kind of runner is underrated for 2nd and 3rd everywhere: many starts (z +11), many places without winning (+7), an inside draw (+4), regular runs.
Overrated are first starters (-7), the first run after a break (-5) and the expected leader (-4). But with the facts of our feeds this gives truer chances and
**no more hits**:

| Eight facts of the feed | Races | Chances per 1,000 races | First 3 |
|---|---|---|---|
| Dogs AUS | 2,065 | +4.6 (z +1.7) | 20.1% to 20.4% (z +0.8) |
| Gallops | 5,586 | +4.3 (z +2.8) | 12.8% to 12.6% (z -1.1) |
| Harness | 2,175 | +12.1 (z +3.4) | 12.6% to 12.1% (z -1.7) |
| Trotting in Europe, own history of each horse | 3,308 | +11.6 (z +3.5) | 9.6% to 9.8% (z +0.5) |

The style label of the feed (leader, off pace) is a guess before the race. "Expected far back, finished well" built from it says nothing (z +0.4), even for UK
dogs. The variable has to be **measured**: split times, or places during the race.

## 8. Where the measured times are

| Source | What it holds | Conditions |
|---|---|---|
| **UK greyhound board** (GBGB), results service | every race with split time, run time, comment, weight, starting price; used for this study | "personal, non-commercial use only", one copy, no passing on |
| **Topaz** (Greyhound Racing Victoria) | Australian and New Zealand dogs since 2020 with split times and positions | needs a key: for active Betfair Australia customers who bet; others ask GRV |
| ATG (Sweden) | trotting with past runs, no split times | terms not found |
| Sites of the Australian dogs, harness and gallops boards | - | refuse programs |

**Important.** The terms of the board were read after 18 months of results (69,476 races) had been fetched for this study. They must never go into the public
repository. If other people use the site, or money is earned with it, ask GBGB for permission first.

## 9. How it is built

Since 31 December 2026: first as a trial beside the picks, and from that night on, by the user's choice, as the picks themselves. First 3, bankers, quinella
and trifecta of UK greyhounds all go by the odds and our own formula together. All other races, and UK ones while the history is missing, go by the odds alone.

| Part | What it does |
|---|---|
| Table `dog_runs` | one row per dog and race: place, price, times, and how it ran against what is usual on the course |
| `DogHistory` | adds the results of a day on the day after, in the background check (`php spark tickets:watch`), and looks up the dogs of a race |
| `DogScore` | the six indicators, their weights and our own 3 |
| `ExoticChances` | the ticket formula: a race can come with a push for its runners, and then every pick goes by it |
| `TicketService::tickets()` | gives UK greyhound races their push, and saves why with the ticket (`own`). `Config\Puntino::$ownPicks = false` goes back to the odds alone |
| Form guide and Results tab | the block *Why these 3*: what counted, **New** = a dog the odds alone do not have in the first 3, and what speaks against the one it replaced |
| `DogTrial`, table `dog_trial` | judges every UK race since 31 December 2026 once its day is in the history, also those that ran while the computer was off |
| Analysis page | *Our own 3 for UK greyhounds*: both threes in the same races, and a verdict; every race judged afterwards, and apart from them those saved before the start |

- **On another computer, or after a restore,** the history has to be loaded once: `php spark dogs:load 2025-07-01`. It takes one to two hours. Until then
  nothing shows.
- **Backups** hold the empty table only: its rows are many times larger than all the rest, and the board does not allow passing them on.
- **Names** of dogs match the feed in all but 3 of 12,936 cases, distances and traps in all. Handicaps and hurdles have no own 3 where the feed says so.
- **The computer does not have to stay on for the trial.** Races that ran while it was off are judged afterwards, from the starting prices and what was known
  before their day. For 11 to 30 December this gives 435 against 455 hits in 2,251 races, with the odds of the app it was 436 against 457 in 2,244.
- **When the computer was off,** the missing days are added one a minute, and judged after that. When more than the last three days are missing, there are no own 3.

**How to judge it.** Use *Every UK race, judged afterwards* on the analysis page. Its verdict goes by the finishing orders. If the score works, it says *Better than expected* after some 800 to
2,000 races, one to three weeks. The hits need far more: one more in 187 races. If it still says *No clear difference* after 5,000 races, or *Worse than
expected* before, go back to the odds alone. Leave the weights alone meanwhile, or the test starts again.

**The tickets.** Tested before the change on 46,311 races, always predicted forward, as the app builds them and with as many bets:

| All races | Odds alone | Odds and our formula | |
|---|---|---|---|
| First 3 | 19.14% | **19.68%** | z +4.4 |
| Quinella, 3 pairs | 49.52% | **49.78%** | z +2.3 |
| Quinella, 6 pairs | 71.31% | **71.54%** | z +2.3 |
| Trifecta, up to 6 bets | 22.22% | **22.80%** | z +4.5 |
| Trifecta, up to 24 bets | 54.97% | **55.39%** | z +3.3 |
| Trifecta, up to 60 bets | 73.19% | **73.47%** | z +2.9 |
| Trifecta that grows, 70% | 72.22% | **72.56%** | z +3.4 |

The chances on the tickets are as true as before: a strong growing trifecta said 77.6% and hit 76.5%, by the odds alone 77.5% and 76.4%.

**Next:** save every finished race of the other kinds (step 1 of `self-improvement-review.md`), and ask for a Topaz key for the Australian dogs.

**Definitions.** Only runs of earlier days count. Withdrawn dogs, void races, handicaps and hurdles do not.

- *What is usual on a course:* the median of the times on that track and distance in the six months before, from 40 times on.
- *Speed of a run:* percent the adjusted time was faster than usual. *Style:* percent the part after the split was faster than usual, less the same for the
  split itself. Figures of 12% (split 15%) and more are left out as slips of the clock.
- *Finishes better than it starts:* the average style of the last ten runs within 130 days; the newest counts 1, then 0.8, 0.64 and so on.
- *Steady times:* minus the spread of the speed of the last eight of these, from four on.
- *Share of 2nds and 3rds:* (number + 1.32) / (runs + 4), all runs. *Number of runs:* ln(1 + runs), at most 4.6. *Days since the last run:* at most 40.
- *Trap:* sum of (first three or not, less the chance by the odds) / (runs + 60), for that trap, track and distance.
- Each fact less the average of the race, divided by its usual spread, cut at 5, times its weight. The sum is added to the ln strength of the dog **for 2nd and
  3rd place only**; the winner keeps the odds. Unknown counts as 0. The weights and spreads are in `DogScore`, learned on 59,519 races up to 30 December 2026.

## 10. Limits

- The six were chosen with a look at the whole period. All 112 without any choosing gave +0.50 (z +3.7), so the choice explains little of the gain.
- The first version of the test counted withdrawn dogs as runs and left out their races. Without that mistake it holds on 7,105 more races.
- The study used starting prices. The odds of the app some minutes before the start are a little less exact.
- Nothing here helps to find the winner.

## 11. Sources

- UK greyhound board: results service `https://api.gbgb.org.uk/api/results`, [terms](https://www.gbgb.org.uk/terms-conditions/)
- [Topaz tutorial by Betfair](https://betfair-datascientists.github.io/modelling/topazTutorial): fields, years, who gets a key
- ATG: https://www.atg.se
