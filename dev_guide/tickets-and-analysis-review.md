# Saved tickets and AI analyses: patterns, and what raises the hits (2026-12-28)

**Question.** What patterns do the saved tickets and the saved AI analyses show, and how can they be made more accurate?

Money is left out of this review: the aim is the accuracy of the top 3, the quinella and the trifecta.

**Built since (28 Dec):** recommendation 2. On the Tickets page and its results a ticket is *Strong* when its own chance reaches a bar of
60, 70 or 80%, chosen on the page (70% to begin with). "*Strong* then" below means the mark before that.

## 1. Short answer

- **The tickets do what they promise.** In strong races 3 quinella pairs hit 22 of 34 (65%, promised 66%), the trifecta of up to 24
  bets 28 of 47 (60%, promised 62%), and 38 of 41 bankers finished in the first three.
- **The AI's picks still equal the odds.** Quinellas went from 20% to 33% since the Tickets page exists because clearer races were
  analysed, not because the AI got better.
- **The strongest pattern is the choice of races.** The % printed on each ticket is right, so a higher % means more hits. At 70% or
  more, 3 pairs hit 78% and 24 bets 80%, against 68% and 69% for races marked *Strong* then.
- **Two smaller gains:** mark races by the chance of the ticket itself (+1.5 to +2 points, except the 6-bet trifecta), and take the
  bets from the ticket, not from the AI's *Suggested bets*.

## 2. Data

| Set | Races | Used for |
|---|---|---|
| Saved tickets, 27 Dec 00:46 to 28 Dec 00:05 UTC | 187, of which 175 counted | how the tickets did. Not counted: 3 waiting, 3 abandoned, 6 that lost a runner |
| Settled AI analyses | 1,218: 1,170 with odds, 48 without | how the AI did. 63 are new since the last review, all with odds, all by gpt-oss-20b |
| Past races of 11 to 26 Dec, 5+ runners, final odds | 8,215 ("old") | finding patterns |
| Other races of 22 to 28 Dec | 2,268 ("unseen") | testing them. Not looked at until the tests were written down. They include the 175 ticket races |

One day of tickets is far too little to prove a pattern, so every idea was tested on the 10,483 past races with the page's own
formulas (they rebuild the saved chances exactly). *Promised* = the average chance given before the race. *z* = distance from luck:
under 2 is luck, 3 or more is solid.

## 3. The saved tickets

| Ticket | *Strong* then | Promised | All 175 | Promised | At 70%+ on the ticket |
|---|---|---|---|---|---|
| Quinella, best pair | 10 of 34 = 29% | 37% | 21% | 21% | |
| Quinella, 3 pairs | 22 of 34 = 65% | 66% | 45% | 45% | 10 of 12 = 83% |
| Trifecta, up to 6 bets | 14 of 47 = 30% | 32% | 17% | 18% | none |
| Trifecta, up to 12 bets | 17 of 47 = 36% | 46% | 22% | 27% | 1 of 1 |
| Trifecta, up to 24 bets | 28 of 47 = 60% | 62% | 36% | 39% | 11 of 15 = 73% |
| Bankers | 38 of 41 = 93% | 85% | | | |

- Every gap is within luck. The largest is the 12-bet trifecta (z -1.7 over all races).
- **How they miss.** In 9 of the 12 missed strong quinellas one of the first two was right and an outsider took the other place. That
  is normal: 72% of such misses in the past races look the same. In missed trifectas, first, second and third place fail as often
  as the formula expects (49%, 36% and 23% of misses; expected 47%, 37% and 23%). No place needs fixing.
- **Two minutes before the start is late enough.** With the final odds the same tickets would have hit 79 instead of 78 (3 pairs) and
  65 instead of 63 (24 bets).
- **Few races are caught.** The page was open for about four hours, in 29 short sittings. It saved 106 of the 114 races inside those
  sittings, so it works. But 126 strong quinella and 179 strong trifecta races ran on 27 Dec; 35 and 47 were saved.

## 4. The AI analyses

| Races with odds | Winner in 2 picks | Quinella | Trifecta, boxed |
|---|---|---|---|
| AI, before the Tickets page (1,107) | 670 = 61% | 218 = 20% | 197 = 18% |
| AI, since (63) | 41 = 65% | 21 = 33% | 19 = 30% |
| **All 1,170:** AI | 711 | 239 | 216 |
| Odds at the same moment | 714 | 242 | 216 |
| Last odds | 728 | 253 | 209 |

- **Race choice explains the rise.** Of the races analysed since, 57% were strong for the quinella (21% before) and 65% for the
  trifecta (25%). The last odds alone would have landed 35% quinellas in them, and expected 33%.
- **The 80% rule held.** Win chances of picks 1, 2 and 3 on the form guide added up:

  | | Quinella before | Quinella since | Boxed trifecta before | Boxed trifecta since |
  |---|---|---|---|---|
  | 80% or more | 93 of 275 = 34% | 20 of 48 = 42% | 88 of 274 = 32% | 18 of 48 = 38% |
  | under 80% | 125 of 832 = 15% | 1 of 15 | 109 of 831 = 13% | 1 of 15 |

- **The AI's *Suggested bets* are worse than its own picks.** Its written trifecta boxes hit 161 of 882 (18%). Boxing its own picks
  with as many runners would have hit 197 (22%). Where the two differ: 31 against 67 (p = 0.0004). Since 27 Dec: 8 against 12 of
  28. It swaps a pick for the roughie or some other runner. First seen in the review of 27 Dec, now clear.
- **Same races, same number of bets, page against AI** (1,142 races):

  | | AI picks | Page's formula, last odds | |
  |---|---|---|---|
  | 1 bet: quinella | 229 = 20.1% | 242 = 21.2% | could be luck |
  | 3 bets: quinella, 3 pairs | 499 = 43.7% | 539 = 47.2% | p = 0.001 |
  | 6 bets: trifecta | 204 = 17.9% | 228 = 20.0% | p = 0.06 |

- **The AI's other signals add nothing to the odds.** Runners it moved up 2 to 3 points won 19.4% (the odds said 20.8%), moved down
  15.6% (14.3%). Value, roughie, avoid and confidence: all as the odds said.
- **Without odds** (48 races, no new ones): 1 quinella, where the last odds would have landed 8.

## 5. Patterns that held on the unseen races

### A. A higher % on the ticket means more hits

| Ticket | Marked by | Hit (promised) | Unseen only | Races a day |
|---|---|---|---|---|
| Quinella, 3 pairs | *Strong* then | 68% (67) | 66% | 111 |
| | 60%+ on the ticket | 69% (69) | 68% | 124 |
| | **70%+** | **78% (76)** | 74% | 46 |
| | 75%+ | 80% (80) | 78% | 24 |
| Trifecta, up to 12 bets | *Strong* then | 50% (48) | 48% | 167 |
| | 50%+ | 61% (60) | 62% | 67 |
| Trifecta, up to 24 bets | *Strong* then | 69% (66) | 69% | 167 |
| | 55%+ | 70% (68) | 70% | 163 |
| | **70%+** | **80% (78)** | 83% | 61 |
| | 80%+ | 89% (86) | 92% | 22 |
| Bankers | 80%+ | 87% (85) | 88% | 164 |
| | 90%+ | 95% (92) | 90% | 24 |

- For 3 pairs 75% is the top: above it the hits do not rise further.
- The saved tickets point the same way (section 3, last column).

### B. *Strong* was a rougher mark than the ticket's own %

*Strong* looked at the best pair (30%) or the best three boxed (20%), not at the ticket that is played. Same number of races, out of
all 10,483; the refitted formula was only judged on races it had not seen:

| Ticket | *Strong* then | By the ticket's own chance | And the formula fitted again (section 8) |
|---|---|---|---|
| 3 pairs | 68.4% | 70.3% (+1.9; 95% +0.2 to +3.6) | 71.4% (+3.0; +1.4 to +4.9) |
| up to 6 bets | 34.3% | 35.1% (+0.8; -0.2 to +1.8) | 35.2% (+0.9; -0.4 to +2.2) |
| up to 12 bets | 50.1% | 51.8% (+1.7; +0.6 to +2.8) | 51.8% (+1.8; +0.2 to +2.8) |
| up to 24 bets | 68.5% | 70.0% (+1.5; +0.4 to +2.7) | 70.5% (+2.0; +0.8 to +3.4) |

The unseen races alone show the same direction for three of the four (3 pairs 65.3, 67.8, 69.2%; 6 bets no gain), but are too few
to prove it.

### C. More pairs, more hits

In races that were *Strong* then for the quinella, 1 to 6 pairs hit 40, 57, 68, 76, 82 and 86%.

### D. Trap 1 in UK and Irish greyhound races

It finishes in the first three more often than its odds say: 62% against 56% in the old races (z 5.5), 61% against 55% in the unseen
ones (z 2.6). Built into the tickets it gave no clear extra hits (3 pairs: 25 races better, 17 worse). Good only to choose between two
runners at about the same odds.

## 6. Looked like patterns, but are not

- **The same three favourites as at the opening odds:** better in the old races, no difference in the unseen ones.
- **Kinds of races** (type, country, field, distance, going, prize money, hour, weekday, favourite's price and more): 534
  combinations checked. Only 6 stood out in both sets; luck alone gives about 8.
- **Fields of 7 or 8 runners:** 24-bet trifectas at 55%+ hit 72% where 62% was promised (z 4.7), also in the unseen races (71%). The
  other tickets did not repeat it, and using it to choose races gained nothing. Worth watching, no more.
- **Two or three trifecta lines for the same 24 bets:** +0.7 to +1.3 points, within luck.
- **When the AI and the last odds name the same three,** tickets do better, but that seems to come from odds that had not moved
  since the analysis, not from the AI.

## 7. Recommendations, most useful first

| | What | Gain | Cost |
|---|---|---|---|
| 1 | **Go by the % under the ticket.** Play 3 pairs or 24 bets at 70% or more | about 10 points more hits | about 60% fewer races than *Strong* then |
| 2 | **Let the page mark *Strong* by the ticket's own chance,** with a bar to choose (60, 70, 80%) | +1.5 to +2 points in as many races; makes 1 easy | **built 28 Dec**. Saved tickets hold their chances, so the older ones are judged by the new mark too |
| 3 | **Take quinellas and trifectas from the ticket, not from the AI's *Suggested bets*.** In the form guide, have the app write the exotic bets from the picks | trifecta boxes 18% to 22%; 3 pairs 44% to 47% | none for the first half; small change in `RaceAnalysisService` for the second |
| 4 | **Fit the ticket formula again** for 2nd and 3rd place | about half a point to a point on top of 2, not proven at the 70% bar | small change; the saved figures before and after are not comparable |
| 5 | **For AI analyses, play exotics only when picks 1 to 3 add up to 80%,** and wait for prices | 34% quinellas against 15% | about 1 race in 4 qualifies |
| 6 | **Keep the Tickets page open in a tab of its own** | up to four times as many strong tickets saved, so a change can be judged in days | none |

Still not worth more work: more data for the AI, other models and guidelines (measured in the earlier reviews), value and roughie
tips (measured again here).

## 8. The refitted formula, for when it is wanted

With p = market chance (adds up to 1), l = ln p, c = l² / 10, and the *surprise* of a placed runner s = -l - E, where
E = -sum(p × l) over the race. Strengths, turned into chances among the runners still left:

- first: exp(a × l)
- second: exp(b × l + c1 × c + u1 × s(first) × l / 3)
- third: exp(d × l + c2 × c + u2 × (s(first) + s(second)) × l / 3)

| | a | b | c1 | u1 | d | c2 | u2 |
|---|---|---|---|---|---|---|---|
| Thoroughbred | 1.106 | 0.552 | -0.737 | -0.209 | 0.048 | -1.232 | -0.058 |
| Greyhound | 1.171 | 0.198 | -1.277 | -0.211 | 0.051 | -1.095 | -0.396 |
| Harness | 1.168 | 0.076 | -1.498 | -0.060 | -0.104 | -1.373 | -0.319 |

Fitted on the 8,215 old races. Its chances are better than today's out of sample (z -6.4) and on the unseen races (z -2.7). In as many races
as the page marks at 70%: 3 pairs 77.6% to 78.0%, 24 bets 80.4% to 81.5%, both within luck.

## 9. Limits

- One day of tickets, 18 days of past races, all in December.
- The past races use the final odds. The saved tickets show that two-minute odds do as well, on 175 races.
- About 90 checks were made on the AI's signals. Two reached z 2.5, as luck would have it, and are not reported as patterns.
