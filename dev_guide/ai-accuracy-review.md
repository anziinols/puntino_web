# Can AI make the top 3, the quinella and the trifecta more accurate? (2026-12-28)

**Question.** Can AI improve the accuracy? If so, which kind (the chat model, a decision model or another), and how should the AI be
redesigned?

*Top 3* here means all three right, in any order. The ticket rule of that day, "2 of the top 3 is a hit", is for the Tickets page only and is not used
here. Nothing in the app was changed for this review.

**Since (28 Dec):** the AI race analysis was removed from the app with its saved analyses, as this review showed that it added no hits
over the odds. Tips now come from the Tickets page only; sections 3A and 4 describe the app before that.

## 1. Short answer

- **The chat AI: no.** In 1,170 races it landed 239 quinellas and 216 top 3s. The odds of the same moment landed 242 and 216.
  Large and small models do equally well.
- **A decision model: not proven.** It was in the app for a short time and did no better than the tips (59 reviewed races). It reads the
  same race data as the chat AI and is not trained on race results. A proper test would be cheap.
- **A prediction model trained on your own results: the only kind that finds something the odds do not say.** Today that is worth at most
  4 more hits in 1,000 races, but it keeps growing with the number of races it learns from.
- **The large gains need no AI:** clear races (the bar on the Tickets page, about +10 points) and the odds of the last two minutes
  (+1.5 to +3 points against the opening odds).

## 2. The three kinds of AI

| Kind | What it does | Learns from your results? | Good for |
|---|---|---|---|
| **Chat model** (GPT, Claude, Gemini, Kimi ...) | reads the race and writes text | no | explaining, summarising, answering questions |
| **Decision model** (OpenRouter: Jev and others) | picks one of the answers you give it, with a probability | no | sorting and labelling. In the app: *Review trigger* |
| **Prediction model** (trained on past races) | turns numbers into chances | **yes, that is all it does** | chances of the top 3, quinella and trifecta |

The first two were trained on general text. They know what a good form line looks like, but so does everyone who bets, and that is
already in the odds.

## 3. What was measured

### A. The chat AI

Same races, same number of picks:

| | Races | Quinella: AI / odds | Top 3: AI / odds | Winner in 2 picks: AI / odds |
|---|---|---|---|---|
| All 17 models | 1,170 | 239 / 242 | 216 / 216 | 711 / 714 |
| Large models (Claude, Kimi, Gemini Flash, GPT-6.3) | 356 | 66 / 71 | 73 / 76 | 211 / 214 |
| Small models | 814 | 173 / 171 | 143 / 140 | 500 / 500 |

- In 192 races (16%) it chose another top 3 than the odds. There it was right 18 times, and so were the odds.
- **Blending does not help either.** Its adjustments, picks, value, roughie, avoid list and confidence were added to the odds with the best
  possible weights. On races left out of the fitting the chances became slightly worse (z -0.9).

### B. The decision model

- The tip decision model (green dot, 14 December) picked the winner in 27% of 59 reviewed races, pick 1 of the tips in 31%. The two
  differed in 3 races, and the green dot won none of them. It was also too sure: it said 65% on average and won 33%.
- 59 races are too few for a verdict. A test on 1,000 past races, with the race data in and "who finishes first, second and third?" out,
  would use about 8 million tokens: around $0.35 at Jev's price of October 2026 ($0.042 per million).
- Do not expect much: it gets the same facts as the chat AI, and those facts added nothing.

### C. A prediction model trained on past races

Boosted trees on 62 facts per runner (prices and price moves, form, draw, pace, weight, prize money, jockey, form flags, comments), on top
of the odds. 10,409 races; each one judged by a model that never saw its period.

| | Odds only | Odds + trained model | Trained model without odds |
|---|---|---|---|
| Quinella, best pair | 20.5% | 20.5% | 14.3% |
| Quinella, 3 pairs | 44.8% | 45.0% | 32.8% |
| Top 3 | 15.0% | 15.1% | 9.7% |
| Trifecta, up to 12 bets | 28.4% | 28.8% | 18.4% |
| Trifecta, up to 24 bets | 41.6% | 41.5% | 29.1% |

- Its chances are truly better than those of the odds (z +2.6 on the older races, +3.6 on the unseen ones), but only for second and third
  place. For the winner it finds nothing.
- The gain is still too small to show in the hits: 3 pairs were better in 154 races and worse in 133.
- **It needs the odds.** Without them it misses about a third of the quinellas and top 3s.
- **More races make it better.** Gain on the same 2,254 unseen races, by the number of races it learned from:

  | Learned from | 1,000 | 2,000 | 4,000 | 6,000 | 8,155 |
  |---|---|---|---|---|---|
  | Gain per race (log chance of 2nd and 3rd) | -0.003 | +0.005 | +0.007 | +0.008 | +0.012 |

  The curve has not levelled off. An estimate, not a measurement: with 50,000 races still under one point of extra hits.

### D. Early tips

Can AI help before the odds have settled? The same model on top of the opening odds:

| | Opening odds | + trained model | Last odds |
|---|---|---|---|
| Quinella, best pair | 19.4% | 19.1% | **20.5%** |
| Quinella, 3 pairs | 42.3% | 42.4% | **44.8%** |
| Top 3 | 13.8% | 13.5% | **15.0%** |
| Trifecta, up to 24 bets | 38.6% | 38.5% | **41.6%** |

No. Waiting for the last odds does what no model could.

## 4. How to redesign the AI

The idea: **numbers from the odds and a trained model, words from the chat AI.**

| Step | What | Gain | Work |
|---|---|---|---|
| 1 | **Form guide: the app makes the picks and bets, the chat AI explains them.** Picks in the order of the odds, quinella pairs and trifecta from the ticket formula. The AI no longer moves runners (`Config\Ai::$raceAnalysisMaxAdjust` = 0) and no longer writes *Suggested bets*; it gives the reasons, the risks and what is missing | same 1,142 races: 3 pairs 43.7% to 47.2% with step 2. Written trifecta boxes 18% to 22% | small |
| 2 | **Rank again at two minutes** from the last odds, without a new AI call | part of step 1 | small |
| 3 | **Show how clear the race is** on the analysis, with the same bar as the Tickets page | playing only at 70%+: about +10 points | small |
| 4 | **Save the odds, facts and result of every race from now on.** The feed forgets a race after about two weeks. About 670 a day have 5 or more runners: 20,000 a month | none by itself; step 5 needs it | medium |
| 5 | **Train the prediction model every month** on a page of its own. It goes live only when it beats the odds on races it has not seen | small, growing with step 4 | medium |
| 6 | **Decision model:** keep it for sorting reviews. Before using it for tips, run the test of section 3B | unknown | small, about $0.35 |

Step 5 is of the same family as the Benter trial that was removed on 21 December. The differences: it starts from the odds instead of from
form, it learns second and third place, and it stays off until it is proven.

**Not worth the money or time:** larger chat models, more prompts and guidelines, more facts in the prompt.

## 5. How it was tested

- Chat AI: the saved analyses of 16 to 27 December with odds, against the runners in order of the odds the AI was given.
- Prediction model: three models per race, for first, second and third place. Each starts from the refitted formula
  (`tickets-and-analysis-review.md`, section 8) and adds boosted trees (LightGBM: 7 leaves, learning rate 0.03, at least 200 runners per
  leaf, L2 20, half the facts per tree). Facts are given as the value, the gap to the best in the race and the rank in it. The number of
  trees is chosen inside the training races.
- Older races (11 to 26 December, 8,155) are judged by a model trained on the other periods; the unseen ones (2,254, 22 to 28 December) by
  one trained on all older races.
- *z* = distance from luck: under 2 is luck, 3 or more is solid.

## 6. Limits

- One month of races, one feed. Facts the feed does not have (sectional times, full past runs, betting exchange prices) could not be tested.
  New facts are the only way a model could gain much.
- The chat models saw the same prompt. A chat AI that searches the web for late news was not tested.
- Decision models change quickly; the test in December used one of them.
