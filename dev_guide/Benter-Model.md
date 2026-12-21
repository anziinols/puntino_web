Bill Benter’s framework—often called a **two-stage conditional logistic regression (or conditional logit) model**—was detailed in his 1994 paper, *"Computer Based Horse Race Handicapping and Wagering Systems: A Report"* (later reprinted in the 2008 book *Efficiency of Racetrack Betting Markets*), building on foundational work by **Bolton and Chapman (1986)**.

Rather than trying to pick the winner directly, the method estimates a **calibrated probability of winning for every horse in the race**, compares that probability against the public betting pool, and sizes wagers mathematically.

---

### 1. Stage One: The Fundamental Model

First, Benter builds a purely statistical handicapping model using historical race data. Because a horse race is a zero-sum competition among a specific field of runners (only one horse can win), standard logistic regression isn't used; instead, it uses **conditional logistic regression** (multinomial logit) grouped by race.

* **Current Performance Potential ($W_{ij}$):** For each horse $i$ in race $j$, the model computes a single summary score based on predictive features $x_{ij}$ (such as past finishing speed, weight carried, jockey/trainer contribution, post position/draw, and compensation for bad luck in prior runs):

$$W_{ij} = \sum_{k} \beta_k x_{ij}(k)$$


* **Softmax / Conditional Logit Probability:** Those scores are converted into win probabilities that sum to 100% across all horses in that race:

$$P_{ij}^{f} = \frac{e^{W_{ij}}}{\sum_{m} e^{W_{mj}}}$$


* **Strict Out-of-Sample Testing:** Benter emphasized splitting historical races into training and "holdout" (unseen) sets to avoid overfitting the coefficients $\beta_k$ to past noise.

### 2. Stage Two: Blending with the Public Market

A purely fundamental model has a major flaw: it cannot see "inside" or late-breaking information—such as secret morning workouts, a horse's physical demeanor in the paddock, or trainer intent—which knowledgeable bettors *do* bake into the live tote odds.

Benter’s breakthrough was recognizing that the public's odds contain valuable signal, even if they are systematically biased. To capture both, he runs a **second conditional logistic regression** on a separate sample of races using only two inputs—the **natural log** of his fundamental model's probability ($P^{f}$) and the **natural log** of the public's implied probability from the tote odds ($P^{p}$):

$$V_{ij} = \alpha \ln(P_{ij}^{f}) + \beta \ln(P_{ij}^{p})$$

Fitting the weights $\alpha$ and $\beta$ via maximum likelihood estimation produces an unbiased, **combined probability estimate** ($P_{ij}^{c}$). Whenever the fundamental model genuinely captures something the public missed or mispriced, $\alpha$ is meaningfully greater than zero, creating a measurable statistical edge.

### 3. Wagering & Bankroll Sizing

Once you have an unbiased win probability $P^{c}$, turning it into profit requires two final pieces:

* **Positive Expected Value (+EV):** Because parimutuel tracks take a fixed commission (takeout) from the pool, you only bet when your model’s probability multiplied by the payout odds yields a positive expectation after takeout.
* **Fractional Kelly Sizing:** Betting too much risks ruin during inevitable losing streaks; betting too little leaves compounding on the table. Syndicates typically use a **fractional Kelly criterion** to size each bet proportionally to the estimated edge while dampening variance.


Let's trace a 4-horse race through both stages of Bill Benter's model using clean, concrete numbers (assuming a **17% parimutuel takeout**, which is typical for Hong Kong win pools).

---

### 1. Stage One: The Fundamental Model

Suppose your Stage One regression evaluates each horse's historical form, speed figures, draw, weight, jockey, and trainer, producing a raw performance score ($W_i$):

* **Horse A:** $W_A = 1.20$
* **Horse B:** $W_B = 0.80$
* **Horse C:** $W_C = 0.40$
* **Horse D:** $W_D = 0.10$

To convert these raw scores into win probabilities that sum to 100%, we apply the softmax (conditional logit) function:

$$P_i^{f} = \frac{e^{W_i}}{\sum e^{W_m}}$$

1. **Exponentiate each score ($e^{W_i}$):**
* $e^{1.20} = 3.320$
* $e^{0.80} = 2.226$
* $e^{0.40} = 1.492$
* $e^{0.10} = 1.105$
* **Sum:** $3.320 + 2.226 + 1.492 + 1.105 = 8.143$


2. **Divide each by the sum to get fundamental win probabilities ($P_i^f$):**
* **Horse A:** $3.320 / 8.143 = \mathbf{40.8\%}$ (0.408)
* **Horse B:** $2.226 / 8.143 = \mathbf{27.3\%}$ (0.273)
* **Horse C:** $1.492 / 8.143 = \mathbf{18.3\%}$ (0.183)
* **Horse D:** $1.105 / 8.143 = \mathbf{13.6\%}$ (0.136)



---

### 2. The Public Market Odds

Now compare that with the live tote board right before the race jumps. Assume the public loves Horse A (heavy favorite) and has cooled on Horse C. After stripping out the track's 17% takeout, the **public's implied win probabilities** ($P_i^p$) are:

* **Horse A:** **50.0%** (0.500) — decimal odds $\approx \mathbf{1.66}$ *(since $0.83 / 0.500 = 1.66$)*
* **Horse B:** **25.0%** (0.250) — decimal odds $\approx \mathbf{3.32}$
* **Horse C:** **15.0%** (0.150) — decimal odds $\approx \mathbf{5.53}$
* **Horse D:** **10.0%** (0.100) — decimal odds $\approx \mathbf{8.30}$

---

### 3. Stage Two: Combining Both Models

Instead of blindly trusting Stage One (which misses late track-work or paddock news), we run Stage Two using weights $\alpha$ and $\beta$ previously fitted via maximum likelihood on historical races. Let's use realistic illustrative weights where the market is slightly more informative than the fundamental model on its own:

$$\alpha = 0.40 \quad (\text{fundamental weight}), \qquad \beta = 0.70 \quad (\text{market weight})$$

We calculate the combined score $V_i = \alpha \ln(P_i^f) + \beta \ln(P_i^p)$ for each horse:

* **Horse A:** $0.40 \cdot \ln(0.408) + 0.70 \cdot \ln(0.500) = 0.40(-0.896) + 0.70(-0.693) = \mathbf{-0.844}$
* **Horse B:** $0.40 \cdot \ln(0.273) + 0.70 \cdot \ln(0.250) = 0.40(-1.298) + 0.70(-1.386) = \mathbf{-1.489}$
* **Horse C:** $0.40 \cdot \ln(0.183) + 0.70 \cdot \ln(0.150) = 0.40(-1.698) + 0.70(-1.897) = \mathbf{-2.007}$
* **Horse D:** $0.40 \cdot \ln(0.136) + 0.70 \cdot \ln(0.100) = 0.40(-1.995) + 0.70(-2.303) = \mathbf{-2.410}$

Now apply the softmax function one more time to get the **combined probability ($P_i^c$)**:

1. **Exponentiate ($e^{V_i}$):**
* $e^{-0.844} = 0.430$
* $e^{-1.489} = 0.226$
* $e^{-2.007} = 0.134$
* $e^{-2.410} = 0.090$
* **Sum:** $0.430 + 0.226 + 0.134 + 0.090 = 0.880$


2. **Normalize to 100%:**
* **Horse A:** $0.430 / 0.880 = \mathbf{48.9\%}$
* **Horse B:** $0.226 / 0.880 = \mathbf{25.7\%}$
* **Horse C:** $0.134 / 0.880 = \mathbf{15.2\%}$
* **Horse D:** $0.090 / 0.880 = \mathbf{10.2\%}$



---

### 4. Finding Value (+EV)

With the combined probability $P^c$ and the live decimal odds ($O$), the expected value of a $1 bet is simply $(P^c \times O) - 1$:

| Horse | Fundamental ($P^f$) | Market ($P^p$) | Combined ($P^c$) | Tote Odds ($O$) | Expected Value ($P^c \times O - 1$) | Decision |
| --- | --- | --- | --- | --- | --- | --- |
| **A** | 40.8% | 50.0% | **48.9%** | 1.66 | $0.489 \times 1.66 - 1 = \mathbf{-18.8\%}$ | Pass |
| **B** | 27.3% | 25.0% | **25.7%** | 3.32 | $0.257 \times 3.32 - 1 = \mathbf{-14.7\%}$ | Pass |
| **C** | 18.3% | 15.0% | **15.2%** | 5.53 | $0.152 \times 5.53 - 1 = \mathbf{-15.9\%}$ | Pass |
| **D** | 13.6% | 10.0% | **10.2%** | 8.30 | $0.102 \times 8.30 - 1 = \mathbf{-15.3\%}$ | Pass |

Notice what happens here—and **this is the exact reality of parimutuel betting**: even though the model thinks Horses B, C, and D are slightly underbet relative to the public pool, the **17% track takeout** eats up the small disagreements. Every single horse is still negative EV!

Now suppose **Horse D's** odds drifted higher—say to **11.50** (implied probability ~7.2%) due to a late public surge onto Horse A—while your combined probability stayed around **10.2%**:


$$\text{EV}_D = (0.102 \times 11.50) - 1 = \mathbf{+17.3\%}$$


Now you have a genuine **+EV bet**, and you'd pass it to the **Kelly Criterion** formula ($f^* = \frac{p \cdot b - q}{b}$, where $b = 10.50$, $p = 0.102$, $q = 0.898$) to size the stake—typically at a fraction (e.g., 1/4 or 1/2 Kelly) to guard against estimation error and drawdowns.


To calculate the optimal stake size for **Horse D**, we use the **Kelly Criterion** formula:

$$f^* = \frac{p \cdot b - q}{b}$$

Where:

* **$f^*$** = fraction of your current bankroll to wager
* **$p$** = probability of winning (**0.102**, or 10.2%)
* **$q$** = probability of losing, which is $1 - p$ (**0.898**, or 89.8%)
* **$b$** = **net odds** received on the wager (your profit per $1 staked). With decimal odds of 11.50, you subtract your $1 original stake: $b = 11.50 - 1 = \mathbf{10.50}$

---

### 1. Full Kelly Calculation

Plug those numbers into the formula:

1. **Calculate the numerator ($p \cdot b - q$):**

$$(0.102 \times 10.50) - 0.898 = 1.071 - 0.898 = \mathbf{0.173}$$



*(Notice that **0.173** is the exact same **+17.3% expected value** we calculated in the previous step—the numerator is always your EV.)*
2. **Divide by the net odds ($b$):**

$$f^* = \frac{0.173}{10.50} = \mathbf{0.01648} \quad (\approx \mathbf{1.65\%} \text{ of bankroll})$$



So **Full Kelly** recommends staking **1.65%** of your bankroll on Horse D.

---

### 2. Fractional Kelly Sizing

In practice, quantitative bettors almost never use Full Kelly—even a tiny overestimate in your probability $p$ (say Horse D's true win chance is actually 9.2% instead of 10.2%) will cause Full Kelly to overbet, sharply increasing drawdowns without improving long-term growth.

Using a **fractional multiplier** (multiplying $f^*$ by a safety factor) smooths out variance while preserving most of the compounding growth rate:

| Strategy | Multiplier | % of Bankroll ($f$) | Stake on a $10,000 Bankroll | Practical Trade-off |
| --- | --- | --- | --- | --- |
| **Full Kelly** | $1.00 \times f^*$ | **1.65%** | **$165** | Maximum theoretical growth, very volatile drawdowns |
| **Half Kelly** | $0.50 \times f^*$ | **0.82%** | **$82** | ~75% of the growth rate with roughly half the volatility |
| **Quarter Kelly** | $0.25 \times f^*$ | **0.41%** | **$41** | Conservative; strong protection against model estimation error |

### Why Fractional Kelly Matters Here

Because Horse D is a longshot at **11.50** odds, it is going to lose roughly **9 out of 10 times**. At 1.65% per bet, a completely normal string of 20–30 losses across similar longshots can easily dent a bankroll. Dropping to **Half Kelly (0.82%)** or **Quarter Kelly (0.41%)** keeps your risk of ruin near zero while your edge plays out over hundreds or thousands of races.


```python
import numpy as np
import pandas as pd

odds = 11.50
b = odds - 1.0  # net odds = 10.50
bankroll = 10000

probs = [0.082, 0.087, 0.092, 0.097, 0.102, 0.107, 0.112, 0.117, 0.122]

rows = []
for p in probs:
    q = 1 - p
    ev = p * odds - 1
    full_kelly = (p * b - q) / b
    full_kelly_capped = max(0, full_kelly)
    half_kelly_capped = full_kelly_capped * 0.5
    rows.append({
        'p': f'{p*100:.1f}%',
        'EV': f'{ev*100:+.1f}%',
        'full_k_raw': f'{full_kelly*100:.2f}%',
        'full_k_pct': round(full_kelly_capped*100, 2),
        'full_k_amt': round(full_kelly_capped*bankroll),
        'half_k_pct': round(half_kelly_capped*100, 2),
        'half_k_amt': round(half_kelly_capped*bankroll),
    })

df = pd.DataFrame(rows)
print(df.to_string(index=False))
print("\nBreak-even probability:", f"{1/odds * 100:.2f}%")


```

```text
    p     EV full_k_raw  full_k_pct  full_k_amt  half_k_pct  half_k_amt
 8.2%  -5.7%     -0.54%        0.00           0        0.00           0
 8.7%  +0.0%      0.00%        0.00           0        0.00           0
 9.2%  +5.8%      0.55%        0.55          55        0.28          28
 9.7% +11.5%      1.10%        1.10         110        0.55          55
10.2% +17.3%      1.65%        1.65         165        0.82          82
10.7% +23.0%      2.20%        2.20         220        1.10         110
11.2% +28.8%      2.74%        2.74         274        1.37         137
11.7% +34.6%      3.29%        3.29         329        1.65         165
12.2% +40.3%      3.84%        3.84         384        1.92         192

Break-even probability: 8.70%


```

With decimal odds of **11.50** (net odds $b = 10.50$), the **break-even win probability** is $1 / 11.50 = \mathbf{8.70\%}$. Anywhere below that threshold, the bet has negative expected value (-EV) and the Kelly stake is **0%** (pass).

Here is how Full and Half Kelly stake sizes shift in 0.5% increments from **8.2%** to **12.2%**, assuming a **$10,000 bankroll**:

| True Win Prob ($p$) | Expected Value (EV) | Full Kelly ($f^*$) | Full Kelly Stake | Half Kelly ($0.5 \times f^*$) | Half Kelly Stake |
| --- | --- | --- | --- | --- | --- |
| **8.2%** | -5.7% | **0.00%** *(raw: -0.54%)* | $0 | **0.00%** | $0 |
| **8.7%** | +0.0% | **0.00%** | $0 | **0.00%** | $0 |
| **9.2%** | +5.8% | **0.55%** | $55 | **0.28%** | $28 |
| **9.7%** | +11.5% | **1.10%** | $110 | **0.55%** | $55 |
| **10.2%** *(base)* | +17.3% | **1.65%** | $165 | **0.82%** | $82 |
| **10.7%** | +23.0% | **2.20%** | $220 | **1.10%** | $110 |
| **11.2%** | +28.8% | **2.74%** | $274 | **1.37%** | $137 |
| **11.7%** | +34.6% | **3.29%** | $329 | **1.65%** | $165 |
| **12.2%** | +40.3% | **3.84%** | $384 | **1.92%** | $192 |

### Key Takeaways from the Sensitivity

* **Every 1% shift changes Full Kelly dramatically:** Dropping just 1% from your **10.2%** estimate to **9.2%** cuts the optimal Full Kelly stake by two-thirds (from **1.65%** down to **0.55%**). A 2% error puts you into negative-EV territory where you shouldn't bet at all.
* **Why Half Kelly buffers estimation error:** If your model thinks Horse D has a **10.2%** chance—so you bet **Half Kelly (0.82%)**—and the true probability turns out to be **9.2%**, you are only slightly above optimal Full Kelly (0.55%) instead of massively overbetting at 3× the safe size.

