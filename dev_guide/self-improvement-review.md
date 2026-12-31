# Can the app improve its own predictions as races build up? (2026-12-31)

**Question.** How can the app become self-improving: make its own predictions more accurate, by itself, as more races are saved in it?

This was tested by replaying past races day by day: 10,954 races of 11 to 28 December to learn from, and 1,394 later races (28 to 31 December)
that were used only for the last test. Nothing in the app was changed for this review.

## 1. Short answer

- **Yes, it can be built, in plain PHP and without AI costs.** Every night the app learns from the races that have run, tries the new version
  in the background, and switches to it only when it has proven to be better.
- **It makes the chances more accurate. That is proven** (z +11). **The hits hardly move:** first 3 no change, trifectas perhaps 3 more in 1,000 races.
  The odds already hold nearly everything the race card says.
- **More races alone will not change that.** With the facts of the feed, most of what can be learned is learned after 5,000 to 10,000 races.
  Larger gains need information the odds do not have. The app has to collect that itself (section 5).
- **Start with saving every race.** The app now saves about 1 race in 4, without the facts of the runners, and the feed deletes a race after 14 days.

## 2. What the app learns from its races today: nothing

- The numbers in `ExoticChances`, `FirstThreeFit` and `Roughies` were set by hand after studies. They never change by themselves.
- `race_tickets` holds the odds, the tickets and the result of a race. It does not hold what a model learns from: form, draw, running style, prize money,
  jockey, trainer, gear.
- Most races are missed, mainly because the PC sleeps:

  | Day (UTC) | Usable races in the feed | Saved |
  |---|---|---|
  | 27 December | 720 | 184 |
  | 28 December | 568 | 135 |
  | 29 December | 566 | 302 |
  | 30 December | 659 | 58 |

  Usable = 5 or more runners, all with a price, and a clear first three.
- The feed gives a finished race, with all its facts, for exactly 14 days. So a race can be saved afterwards, but not later than that.

## 3. The replay

Each day was predicted with what had been learned on the days before it. The score is the chance that was given to what really happened (ln score, per 1,000
races, against the formula of today). *z* = distance from luck: under 2 is luck, 3 or more is solid.

| Version | Score | z |
|---|---|---|
| Starts from nothing, sets only the 9 powers of the formula again each night | +0.3 | +0.4 |
| The same, but learns only from the day before | **-8.5** | -6.4 |
| Learns the shape of the odds and 175 facts of the runners | **+24.3** | +10.6 |
| The same on 1,394 races it never saw | **+19.5** | +3.5 |

- **It teaches itself what we did by hand.** Starting from nothing it reaches the formula of today after about 2,000 races.
- **Chasing the last results makes it worse.** It has to learn from all races, not from yesterday's.
- A little over half of the gain (+13.6) comes from a better shape of the odds (second and third place are more open than the formula says, and more so after a surprise
  winner), the rest (+10.7, z +7.3) from the facts. On the 1,394 new races the facts alone gave +4.9 (z +1.4): the right way, not proven there.
- **How often:** once a week is nearly as good as every night (0.8 less, z 1.4). Learned once and then left alone: 2.5 less (z 3.4).
- **How many facts:** 20 facts give +21, 40 give +23, all 175 give +26 (days 10 to 18). The strongest: number of starts, prize money, share of 2nds and
  3rds, first starter, expected leader, trap 1, second run after a break.
- **How many races** (first version of the learner):

  | Learned from | 640 | 1,200 | 2,400 | 4,900 | 9,100 |
  |---|---|---|---|---|---|
  | Score | +7.7 | +12.8 | +18.1 | +20.7 | +23.2 |

## 4. What that means for the hits

Both tests together, 9,853 races, same number of bets:

| Ticket | Now | Learner | More hits in 1,000 races (95% range) |
|---|---|---|---|
| First 3 | 15.6% | 15.6% | 0 (-3 to +3) |
| Quinella, 3 pairs | 45.6% | 45.4% | -1 (-5 to +2) |
| Quinella, 6 pairs | 64.6% | 64.7% | +1 (-3 to +4) |
| Trifecta, up to 24 bets | 41.9% | 42.3% | +3 (-1 to +8) |
| Trifecta, up to 60 bets | 61.0% | 61.1% | +2 (-3 to +6) |

- If the learner is right about its chances, it should bring 1 more first 3 and 2 to 3 more trifectas in 1,000 races. That fits what was seen.
- If the facts told twice as much as they do now: about 5 more first 3 and 5 to 8 more trifectas in 1,000.
- Choosing races stays the strong lever: the surest 7.5% of the races hit the first 3 in 40% (now) and 42% (learner, within luck).

## 5. Where larger gains can come from

| New information | What was found | State |
|---|---|---|
| **The app's own record of every runner** | After 18 days with every race saved, 57% of the runners had an earlier run on record. What a runner and a box did against their odds before: no gain on days 5 to 9, +0.8 on days 10 to 13, +2.2 on days 14 to 18 (z +1.7) | grows with every month saved, not proven |
| **Tote prices** (New Zealand TAB feed) | The same format and race ids as the feed of the app, plus win and place prices of the tote and a permanent id for each horse. Thoroughbreds and harness: +13 (z +3.6), outside Australia +24 (z +3.4), greyhounds and Australia nothing. It is the only thing found that says something about the winner | see below |
| **Measured split times** (how a runner runs its race) | UK dogs, 46,311 races: with five more facts First 3 19.2% to 19.7% (z +4.3). The only information so far that adds hits. See `own-indicators-review.md` | on trial in the app since 31 December 2026 |
| Exchange prices | Betfair refuses this PC | not tested |

- **The tote is not proven either.** A second test on 330 races kept apart gave -5.5 (z -0.6). And the prices were those after the race: in the two races that
  could be watched in time, the pools grew to 2 and 10 times their size in the last two minutes. It has to be saved before the start for some weeks and then
  judged. The terms of that feed were not checked.
- **Why this matters.** Benter's team in Hong Kong won with full past runs of every horse: their model added 0.0090 to the fit of the odds for the
  winner, the tips of experts 0.0002. The facts in our feed add 0.0006. They also set their model again regularly as races came in.

## 6. How to build it

| Step | What | Size |
|---|---|---|
| 1 | **Save every race.** A job collects all finished races that are not saved yet, with facts, final odds, margins and result, up to 14 days back. It may run at any hour, so a sleeping PC loses nothing. 2,243 races took 82 seconds; a race needs 1.4 KB packed, a year about 0.35 to 0.65 GB. The raw files of the races of 11 to 29 December can be loaded into it | medium |
| 2 | **Learn.** After the job: add the new races to running sums and work out the weights. 40 facts and one day of races take 3 seconds in PHP and 2 MB of memory | medium |
| 3 | **Try in the background.** The new version gives its chances for every race, unseen by the user. Each version is stored with its weights, and each ticket with the version that made it | medium |
| 4 | **The gate.** It decides by itself, by the rule below | small |
| 5 | **A page *Learning*:** the version in use, its score against the formula of today, what changed, and a switch: off, background only, on | small |
| 6 | **New information** (section 5) goes in as one more fact. The gate decides whether it stays | small each |

**The rule of the gate.** A new version replaces the old one only when, on races it has not learned from,

1. the lower limit of its lead in score is above zero, with a limit that stays honest however often one looks (1% risk);
2. there are at least 500 such races;
3. the % on its own tickets are honest: said and hit do not differ by more than luck. The first try of the learner failed here (first 3: said 14.5%, hit 15.4%)
   until it knew about surprise winners (said 15.1%, hit 15.5%).

If the old version leads later by the same rule, the app goes back to it. Tested on races drawn at random:

| Version offered | Let in within 6,000 races |
|---|---|
| the learner (truly better) | always, after about 1,450 races |
| just as good as the old one | 0.3% |
| slightly worse | never |
| learns only from yesterday | never |

1,450 races are 2 to 3 days with every race saved, and about 10 days as it is now.

**Judge by the score, not by the hits.** A true gain of 1 first 3 in 1,000 races would need about 150,000 races to show in the hits, but only about 700 in the
score. By the trifecta hits of one week with 150 races, the worse version is ahead in more than 1 week in 3.

## 7. What not to do

- Change the formula after a good or bad day, or by the hit rate of a week.
- Let the chat AI learn from the results: in 1,170 races it equalled the odds (`ai-accuracy-review.md`).
- Learn from the tips, the price history or the gear text of a finished race: the feed changes them afterwards. Form, prize money, speed map, flags and
  comment stay as they were (57 runners compared before and after; checked on 3,266 first starters as well).
- Learn only from the saved tickets. They are the races of the hours when the PC was awake.

## 8. The learner, for when it is built

With p = market chance (adds up to 1), l = ln p, E = -sum(p x l), surprise of a placed runner s = -l - E. The strength of a runner for first, second and third
place, turned into chances among the runners still left:

- today's power x l, plus a weight x l, plus a weight x l² / 10
- second: plus a weight x s(first) x l / 3; third: plus a weight x (s(first) + s(second)) x l / 3
- plus a weight x every fact, the fact taken minus the average of the race and divided by its usual spread

Weights: one set for first place, one for second and third together; a common part and a part for each race type. They are held back (ridge) with 20,000 for the
facts, three times that for the part of a race type, and 20 for the terms with l. One step from today's formula is enough, so only sums have to be kept: for each
place and type the slope of every weight and the table of how they go together.

## 9. How it was tested, and limits

- Final odds of one bookmaker, one month, all in December. The app bets on the odds of the last two minutes, which did as well before.
- The facts were defined in earlier studies on the same races of 11 to 28 December; that is why the 1,394 later races were kept for the end.
- The facts from the app's own record were left out of that last test, as they need an unbroken record.
- Scripts and data were kept outside the project (temporary folder), so this file is the record.

## 10. Sources

- W. Benter, *Computer Based Horse Race Handicapping and Wagering Systems: A Report* (1994): <https://www.gwern.net/doc/statistics/decision/1994-benter.pdf>,
  with notes: <https://actamachina.com/posts/annotated-benter-paper>
- Y. J. Choe, A. Ramdas, *Comparing Sequential Forecasters* (the idea behind the gate): <https://arxiv.org/abs/2110.00115>
- C. Walsh, A. Joshi, *Machine learning for sports betting: should model selection be based on accuracy or calibration?*: <https://arxiv.org/abs/2303.06021>
  (honest chances beat hit rates for choosing a model; its figures were corrected later, the direction stayed)
- Google Cloud, *MLOps: Continuous delivery and automation pipelines in machine learning* (check the data, test against the version in use, then switch):
  <https://docs.cloud.google.com/architecture/mlops-continuous-delivery-and-automation-pipelines-in-machine-learning>
