# ErgoFishing: design

Fishing on Ergo. The pond is open **24/7**, with no limit on time or number of lines. The player picks one of 4 baits and casts it into
**their own box**; the house matches the bait by adding ERG to a shared line, each line with its own secret. A few blocks
later the house publishes the secret and the contract computes the result: on a catch the player receives the fish's fixed prize, on a miss the bait is lost.
There is no Pond box: the house locks ERG only when someone fishes.

Goal: **no party can cheat, the house included**. The front-running hole of ErgoFlip (the house cancels games about to
lose while the tx is still in the mempool) is closed by the contract, not by "trust the code".

Status: live on mainnet at https://ergofishing.com since 2026-12-06.

---

## 1. Rules

1. Open the page: you see the pond scene, the current block, how much ERG the house can still add to lines, and the number of lines being fished.
2. Connect Nautilus, pick a bait: **Earthworm 0.01, Silver Shrimp 0.02, Cricket 0.03 or Magic Bait 0.05 ERG** (the names exist only on the page; the contract knows only the ERG amount).
3. Press **CAST**: Nautilus signs a tx sending the bait to the player's own **Bait box**. No contention for a box with anyone.
   **One line at a time:** while a bait is waiting or a line has no result yet, the button is locked ("FISHING… WAIT FOR THE RESULT").
4. Within 1–2 blocks, the house **matches** the bait: the bait + the house's share are locked together in one **Cast box** (the line)
   holding exactly the price of the biggest fish that bait can catch. While it is not matched, the player can press **CANCEL** to get the bait back at any time.
5. **The block after castEnd**, the house **reveals the line** (publishes that line's secret on-chain). The page sends the
   player's salt to the server once the line is in a block. A game takes about 4 blocks: bait in a block, match, line in a block, reveal.
6. On a catch: the server claims the fish for the player, the money goes to the player's wallet (minus the 0.0011 fee). If the server is down the player presses **CLAIM MYSELF**: the page
   builds the claim tx itself (no signature needed) from the salt in the browser and the secret read straight from the Revealed box. On a miss: the house sweeps the line.

The page tracks the line for the player:
- The **basket** shows the current step (1/4 bait waiting for a block, 2/4 waiting for a match, 3/4 line waiting for a block, 4/4 about to reveal), explorer links for
  each tx (bait, match, reveal, claim / house sweep) and the money actually received (fee deducted).
- The **angler** on the pond scene follows the state: resting (rod propped, float hanging) when there is no line; float afloat when the bait awaits a match;
  float twitching when about to reveal; with a result, a congratulation / consolation dialog opens at once (a fish goes into the bucket on the pier).
- While a salt has not reached the server, the basket reminds the player to keep the page open and the browser asks again when leaving the page.
7. If the house does not reveal on time (30 blocks): the player presses **TAKE ALL** and receives the whole line, worth the biggest fish of that bait.

### Fish table

4 kinds of fish, each with a **fixed prize**, the same whichever bait catches it. A small bait cannot catch big fish, a big bait
still hooks small fish: the 0.01 bait can only catch Perch, each bait tier unlocks one more kind of fish. A big bait that hooks a small fish may receive less than
the bait cost (Magic Bait hooking a Perch: 0.015 ERG).

| Fish | Prize | Earthworm 0.01 | Silver Shrimp 0.02 | Cricket 0.03 | Magic Bait 0.05 |
|---|---|---|---|---|---|
| Perch | 0.015 ERG | 64.33% | 9.91% | 9.68% | 15.94% |
| Carp | 0.034 ERG | — | 52.39% | 9.68% | 15.94% |
| Salmon | 0.06 ERG | — | — | 40.35% | 15.94% |
| Dragon Fish | 0.5 ERG | — | — | — | 6.18% |
| Miss (old boot) | 0 | 35.67% | 37.70% | 40.30% | 46.00% |
| **Line (biggest fish)** | | 0.015 ERG | 0.034 ERG | 0.06 ERG | 0.5 ERG |

The result is drawn in 0..65535 (the first 2 bytes of `blake2b256(secret ++ salt)`) and compared with the bait's cumulative thresholds, in the
order Dragon Fish, Salmon, Carp, Perch (a range width of 0 = that bait cannot catch this kind of fish):

| Bait | Dragon Fish | Salmon | Carp | Perch |
|---|---|---|---|---|
| 0.01 | 0 | 0 | 0 | 42160 |
| 0.02 | 0 | 0 | 34337 | 40829 |
| 0.03 | 0 | 26443 | 32784 | 39125 |
| 0.05 | 4047 | 14494 | 24941 | 35388 |

How they were chosen: keep each bait's overall hit rate (64.3 / 62.3 / 59.7 / 54.0%), the fish smaller than the biggest share equally,
and the biggest fish takes the remainder so that RTP = **96.50% for every bait** (deviation < 0.004%), i.e. the house earns 3.5% of total bait
in the long run. The biggest fish of each bait is also the one that bait hooks most often (except Magic Bait, where the Dragon Fish at 0.5 ERG is 6.18%). The table is a constant in the contract
(`contracts/revealed.es`), readable by anyone on-chain.

The claim fee (0.0011 ERG) is deducted from what the player receives: bait 0.01 hooking a Perch receives 0.015 − 0.0011 = 0.0139 ERG. The fee does not shrink with the bait: on an Earthworm it is 7% of the prize
(11% of the bait for the cast fee), see section 7.

### How the contract picks the fish

The fish is decided by one number, `roll`, that **neither side can choose alone**, and a fixed table in `contracts/revealed.es`.

**1. Two secrets, each locked before the other is known**

| | Who | Locked on chain as | When |
|---|---|---|---|
| `salt` | player | `saltHash = blake2b256(salt)` in the Bait box (R5) | at the cast |
| `secret` | house | `commitment = blake2b256(secret)` in the Cast box (R4) | at the match |

The house picks its secret while it sees only `saltHash`, and the player picked the salt before the secret existed (the house
derives it from the mnemonic and the Bait box id, which only exists after the cast). The Cast box lets the house reveal only a
secret whose hash is the commitment, and the Revealed box accepts only a salt whose hash is `saltHash`: neither can be swapped later.

**2. The roll: 0..65535**

```scala
val h = blake2b256(secret ++ salt)
val roll = h(0) * 256 + h(1)   // first 2 bytes, unsigned (Byte is signed in ErgoScript: +256 when negative)
```

Two bytes give 65536 equally likely values, enough resolution for the odds (1/65536 ≈ 0.0015%) and cheap to compute on chain.

**From bait to fish: the contract knows amounts, not names**

The names (Earthworm, Perch, …) exist only on the page and in `Fishing::BAIT_NAMES`. The contracts know a bait only by its ERG amount,
and carry that amount from box to box so nobody can change it on the way:

```
ERG sent to the Bait box (SELF.value)
  → Bait:     only 0.01 / 0.02 / 0.03 / 0.05 ERG can be matched; the Cast must hold that bait's biggest prize, R8 = bait
  → Cast:     the Revealed must copy R8 unchanged
  → Revealed: R8 → tier t → its row of 4 cuts → the roll's range → the fish → its fixed prize
```

- **Bait** (`bait.es`): `top10` maps the amount to the line's value, in tenths of the bait. Any other amount gives `top10 = 0`: the house
  cannot match it, only the player can spend the box (cancel and get the ERG back).

  ```scala
  val top10 = if (bait == unit) 15L else if (bait == 2L * unit) 17L else if (bait == 3L * unit) 20L else if (bait == 5L * unit) 100L else 0L
  cast.value == bait * top10 / 10L && cast.R8[Long].getOrElse(0L) == bait
  ```

- **Cast** (`cast.es`): `r.R8[Long].getOrElse(-1L) == SELF.R8[Long].get`. The house cannot write a smaller bait into the Revealed box
  to get a row with smaller odds.
- **Revealed** (`revealed.es`): `t = 0, 1, 2, 3` for 1, 2, 3, 5 units of R8, then `cuts(4 * t)` to `cuts(4 * t + 3)`.

No `if` forbids a small bait from catching a big fish: the big fish just get a range of width 0 in that bait's row (`roll < 0` is never
true). Each bigger bait opens one more kind of fish and keeps the smaller ones. The prize is fixed per fish, not per bait: a Perch pays
0.015 ERG whether a worm or Magic Bait caught it; the bait only decides which ranges exist and how wide they are. The Cast box holds exactly
the biggest prize that bait can catch, so the house locks no more than the line can ever pay.

**3. The table: where does the roll land**

Each bait has 4 cumulative cuts out of 65536, in the order Dragon Fish, Salmon, Carp, Perch (one row of the thresholds table above).
The contract walks them and the first cut above the roll wins:

```scala
val cuts = Coll(0, 0, 0, 42160,  0, 0, 34337, 40829,  0, 26443, 32784, 39125,  4047, 14494, 24941, 35388)
val p10 = if (roll < cuts(4 * t)) 500L          // Dragon Fish 0.5 ERG
     else if (roll < cuts(4 * t + 1)) 60L        // Salmon 0.06
     else if (roll < cuts(4 * t + 2)) 34L        // Carp 0.034
     else if (roll < cuts(4 * t + 3)) 15L        // Perch 0.015
     else 0L                                     // old boot
val prize = unit * p10 / 10L
```

`t` is the bait tier (0..3 for 0.01 / 0.02 / 0.03 / 0.05 ERG, read from R8). Magic Bait (t = 3) splits the wheel like this:

| roll | Fish | Chance |
|---|---|---|
| 0 – 4046 | Dragon Fish 0.5 ERG | 4047 / 65536 = 6.18% |
| 4047 – 14493 | Salmon 0.06 | 10447 / 65536 = 15.94% |
| 14494 – 24940 | Carp 0.034 | 15.94% |
| 24941 – 35387 | Perch 0.015 | 15.94% |
| 35388 – 65535 | old boot | 46.00% |

A cut equal to the one before it is a range of width 0: that fish cannot bite this bait. That is why Earthworm (`0, 0, 0, 42160`)
only ever hooks a Perch (roll < 42160, 64.33%) or the boot.

**4. Where the cuts come from**

For each bait: RTP = Σ (width of the fish's range / 65536) × prize / bait = 96.5%. With the overall hit rate kept and the smaller fish
sharing equally, the biggest fish's range is whatever makes the sum 0.965. Earthworm: 42160 / 65536 × 0.015 / 0.01 = 0.9650.
`tests/unit/FishingTest.php` (`testEveryBaitPaysBack965Percent`) recomputes this for every bait, so a typo in the table fails the build.

**5. The contract pays by itself**

With the prize computed in the script, the Revealed box only lets it go three ways: a claim paying the player at least
`prize − claimFee` (anyone holding the salt, no signature), the house sweeping a line the salt proves lost (`prize == 0`), or the house
taking a winning line nobody claimed after `claimEnd`. The house cannot keep a catch, and the player cannot claim a boot.

**Worked example, a real mainnet line** (from before 2026-12-09, when the unit was 0.1: Earthworm 0.1 ERG, Perch 0.15; the secret is R4 of Revealed box `873d12fa…`, the salt is context var 0 of
claim tx `9e83bccf…`, both public once claimed):

```
secret = 9fd31aacf66d003bbee5382eeea70fbc5a9bba646cf2e365620d8b724491018b
salt   = 9ec92618f962a14b52d98e4e528e78adcc039b001ab3c1032ab2813a97b1feca
blake2b256(secret ++ salt) = 1cc2 97bb…
roll   = 0x1cc2 = 7362   < 42160 (Earthworm's Perch cut)  →  Perch, 0.15 ERG (0.1489 after the claim fee)
```

Check it yourself:

```bash
python3 -c "import hashlib; h=hashlib.blake2b(bytes.fromhex('9fd31aacf66d003bbee5382eeea70fbc5a9bba646cf2e365620d8b724491018b9ec92618f962a14b52d98e4e528e78adcc039b001ab3c1032ab2813a97b1feca'), digest_size=32).digest(); print(h[0]*256+h[1])"
```

The page (`prizeOf` in `public/js/fishing-tx.js`) and the server (`Fishing::prize`) run the same formula, only to show the fish before
the claim: what is paid is always what the contract computes.

---

## 2. Life of a line

All milestones are counted in **block height** (blocks arrive every 2 minutes on average, unevenly), not clock time. There is no pond,
no round: each line has its own secret and castEnd.

```
 cast bait   match (cron at h, castEnd = h + 2)   reveal (castEnd + 1 … castEnd + 30)   claim fish (… castEnd + 750)   house sweep
    |-- 1+ block --|---------- ~2 blocks ----------|------------------ ~24 hours ------------------|
```

- **Match:** the cron reads the height `h` right before building the tx and sets `castEnd = h + 2` (CAST_BLOCKS = 1): the match tx has 2 blocks
  to get on chain. Only 1 block is too tight: a tx that misses the block stays in the mempool in an invalid state and holds the bait box (the house
  cannot match again, the player cannot cancel) until the node drops it. Missing both blocks does the same, but much more rarely. Max 50 baits per tx, max
  10 txs per run; **no limit on the number of lines**, only on the ERG the house has.
- **Line secret:** `HMAC-SHA256(HOUSE_MNEMONIC, "ergofishing-line:" ++ baitBoxId)`. It need not be stored before sending the tx,
  is not lost when the database is lost, nobody can guess it without the mnemonic, and it never repeats (box id is unique). It does not
  depend on saltHash because a player can reuse a salt: two lines sharing a secret would let the first line's result reveal the second's.
- **Reveal:** each cron run reveals first and matches after (reveal has a deadline and needs a house box to pay the fee: take the smallest box that covers the fee, keep big boxes for matching). Reveal as soon as the Cast box is in a block (`h ≥ castEnd`); the reveal tx goes in the next block (`HEIGHT > castEnd`, the contract does not allow
  earlier). Batch up to 100 lines per tx, each Revealed carrying its own secret. The page has a result ~2 blocks after the match, ~5–7 minutes after the cast.
- **Claim / sweep:** the run after the reveal, if the server has the salt. Without a salt, wait until claimEnd.

### Box flow diagram

`H` = the block height the tx goes into. In parentheses is the condition under which the contract allows spending the box along that path.

```
 ONE LINE
 player wallet ──(cast, player signs)──► [Bait = bait 0.01 / 0.02 / 0.03 / 0.05]  R4 playerPk, R5 hash(salt)
                                           │
                ┌──────────────────────────┴──────────────────────────┐
     (cancel: player signs, any time)              (match: house signs, H ≤ castEnd ≤ H + 3, 
                │                                 house adds line − bait from its wallet)
                ▼                                                      ▼
          player wallet                  [Cast = biggest fish]  R4 commitment, R5 castEnd, R6 playerPk, R7 hash(salt), R8 bait
                                                                       │
                ┌──────────────────────────────────────────────────────┴───────────┐
     (reveal: castEnd < H ≤ castEnd + 30,                        (house gives up: H > castEnd + 30,
      anyone with the secret, no signature)                        player signs)
                │                                                                  ▼
                ▼                                                     player wallet: the whole line
 [Revealed = biggest fish]  R4 secret, R5 castEnd, R6 playerPk, R7 hash(salt), R8 bait
                │
                │  contract computes the prize = fish table( hash(secret ++ salt), bait )
   ┌────────────┼───────────────────────────────┬───────────────────────────────┐
 (claim: has salt, prize > 0,       (sweep a losing line: house signs,  (expired: H > castEnd + 750,
  H ≤ castEnd + 750,                 has salt, prize = 0)                house signs, even a winning line)
  no signature needed,
  1 Revealed per tx)
   │                                          ▼                                ▼
   ▼                                       house wallet                     house wallet
 OUTPUTS(0) → player: prize − 0.0011
 OUTPUTS(1) → house:  line − prize   (absent for the biggest fish of the bait)
```

Layout of a tx that batches many boxes: **input i always goes with output i**.

```
 match tx:   INPUTS = [Bait_1, Bait_2, ..., house box]  OUTPUTS = [Cast_1, Cast_2, ..., change, fee]
 reveal tx:  INPUTS = [Cast_1, Cast_2, ..., house box]  OUTPUTS = [Revealed_1, Revealed_2, ..., change, fee]
 claim tx:   INPUTS = [Revealed]                        OUTPUTS = [player, house, fee]
```

Graphic version: [docs/box-flow.html](docs/box-flow.html).

---

## 3. Contracts

Three contracts in `contracts/`: Bait, Cast, Revealed. There is no Pond box: the commitment lives in each Cast box. The guarantee
for the player sits in the Bait box. Dropping the Pond box and switching to a per-line secret **changes no contract**.

| Constant | Value | Used in |
|---|---|---|
| `housePk` | key of the game address (index 1) | Bait, Revealed |
| `unit` | 0.01 ERG | Bait, Revealed |
| `maxWait` | 3 blocks (the contract forces the result out fast; the server uses 0) | Bait |
| `revealWindow` | 30 blocks | Cast, Revealed |
| `claimWindow` | 720 blocks (~24 hours) | Revealed |
| `claimFee` | 0.0011 ERG | Revealed |
| `castHash`, `revealedHash` | blake2b256 of the Cast / Revealed ergoTree | Bait, Cast |

Changing one constant changes the contract address. Because `housePk` is hard-coded, a player cannot be tricked into a fake "house".

Index convention: each box checks the output at its own index (`INPUTS.indexOf(SELF, 0)`), so two boxes cannot both
point at the same output.

### 3.1 Bait box (the player's bait)

R4 = `playerPk`, R5 = `saltHash`. `bait = SELF.value`.

- **Match** (housePk):
  - `bait` is exactly 0.01, 0.02, 0.03 or 0.05 ERG;
  - the output at the same index uses the Cast script, `value ==` the prize of the bait's biggest fish (0.015 / 0.034 / 0.06 / 0.5 ERG);
  - R4 is a 32-byte commitment (chosen by the house), R5 `castEnd` with `HEIGHT ≤ castEnd ≤ HEIGHT + maxWait`;
  - R6 = `playerPk`, R7 = `saltHash` copied exactly from the Bait, **R8 = bait**.
- **Cancel** (playerPk): every other case.

The script is written `if (matched) housePk else playerPk`, not `playerPk || (housePk && matched)`: the match tx needs only one
signature (the single-key prover of Fleet/ergo_php cannot sign an OR), and the player cannot take the match path themselves.

The house picks the commitment itself and it is still safe: at match time the salt is not revealed (only its hash), so the house cannot know the
result for any commitment. Limiting `castEnd` keeps the bait from being locked too long and from being matched into a line whose secret is already revealed.

### 3.2 Cast box (the line)

R4 commitment, R5 castEnd, R6 playerPk, R7 saltHash, R8 bait. Value = price of the bait's biggest fish.

- **Reveal** (castEnd < HEIGHT ≤ castEnd + revealWindow, **no signature needed**): the output at the same index is a Revealed box, same
  value, R4 = `secret` with `blake2b256(secret) == commitment`, R5–R8 copied unchanged. Anyone holding the secret can reveal, so a
  backup machine can hold the secret.
- **House gives up** (HEIGHT > castEnd + revealWindow && playerPk): the player takes the whole line.

### 3.3 Revealed box

R4 secret, R5 castEnd, R6 playerPk, R7 saltHash, R8 bait. Context var 0 = salt.

- **Claim** (HEIGHT ≤ claimEnd, no signature needed): `blake2b256(salt) == saltHash`, prize > 0,
  `OUTPUTS(0)` pays `playerPk` ≥ prize − claimFee, `OUTPUTS(1)` pays `housePk` ≥ value − prize (not needed when the bait's biggest fish is hooked).
  **Exactly one Revealed per tx** (`INPUTS(0).id == SELF.id`): batching two boxes makes both point at the same house output, and the house
  would receive only one share.
- **Sweep a losing line** (housePk, valid salt, prize = 0): no need to wait for claimEnd. It cannot take a winning line because the prize is computed by
  the contract.
- **Sweep on expiry** (HEIGHT > claimEnd && housePk): a winning line that nobody claimed.

`claimEnd = castEnd + revealWindow + claimWindow`, so the box only needs to store castEnd.

### 3.4 Tests

`npm test` (`test/contracts.test.mjs`): 12 tests on Fleet's MockChain, with sigmastate really running. They cover every honest path (match, cancel, reveal, claim of every kind of fish each bait can catch on all 4 baits, sweep, expiry, giving up) and the cheating paths: wrong bait
amount, Cast short by 1 nanoERG, editing R8 to raise the bait, changing player or salt, reordering outputs, paying the player 1 nanoERG short,
batching two Revealed into one tx, the house sweeping a winning line, revealing too early or too late.

---

## 4. Why nobody can cheat

Result = `hash(secret ++ salt)`:
- the **salt** is the player's, fixed (only its hash) when the bait is cast;
- the **secret** is the house's, fixed (commitment in the Cast) at match time, while the salt is not yet revealed; one secret per line;
- the secret is revealed only after castEnd, when that line is already locked.

| Who | Wants to cheat by | Stopped by |
|---|---|---|
| House | choosing a favorable secret at match time | at match time it sees only `saltHash`; the secret is also fixed by the box id |
| House | changing the secret after seeing the salt | the commitment is already in the Cast box before the salt is revealed |
| House | matching only baits about to win | at match time only `saltHash` exists; the server accepts the salt only **after** the Cast is in a block |
| House | cancelling a line about to win while the tx is in the mempool (ErgoFlip's bug) | the Bait has no path for the house to take the money; the Cast has no path for the house to spend it other than reveal |
| House | not revealing the pond, or revealing only losing lines | not revealing ⇒ the player takes the whole line (biggest fish) |
| House | writing a lower bait into R8 to pay less | the Bait enforces `R8 == bait`, the Cast enforces that Revealed copies R8 |
| House | not claiming for a winning line, waiting for expiry to sweep | the **CLAIM MYSELF** button on the page: builds the claim tx from the salt in the browser, no signature needed, sent through the wallet's node (`claimTx` in `fishing-tx.js`) |
| House | locking the bait for a long time | `castEnd ≤ HEIGHT + 3`, the later windows are constants |
| Player | choosing a winning salt | when choosing the salt the secret does not exist yet (it is derived from the bait's box id, after the cast) |
| Player | reusing a salt to guess a later line from an earlier one | each line has a different secret |
| Player | knowing the result then cancelling the bait (reorg) | only a Bait that is already in a block is matched; see the reorg risk in section 8 |
| Player | a bait other than 0.01 / 0.02 / 0.03 / 0.05, or a small bait with a Dragon Fish-sized line | the contract forbids the match; the player can only cancel |
| Third party | matching or cancelling someone else's bait | match needs the house signature, cancel needs the player signature |
| Third party | changing who receives the money | winnings go only to the `playerPk` in the register |

**Salt:** the browser generates the salt, saves it in localStorage **before signing**, and sends it to the server only once the Cast box is in a block (the server
checks on chain itself, returns 409 if not). Sending earlier lets the house know the result in advance and match only losing baits. If the salt is lost
before being sent, the fish cannot be claimed; the page says this clearly.

**The secret is never reused** and can be recomputed from the mnemonic at any time: losing the database does not lose secrets. If the
mnemonic leaks, both the house wallet and every secret leak.

---

## 5. The house does not match or does not reveal on time

**Not matching** (slow server, house out of ERG, deliberate): the bait stays in the Bait box, the player cancels to get it back, losing only the tx fee. The house
cannot take the bait and does not know which bait wins, so refusing to match gains nothing.

**Not revealing:** the Cast box has only two paths: **reveal** (castEnd < H ≤ revealEnd) and **the player takes the whole box** (H > revealEnd).
The two ranges do not overlap, so there is no race.

- Past revealEnd: the player takes the whole line, worth the bait's biggest fish, i.e. the best result for the player (0.015 to 0.5 ERG),
  so revealing late always loses money for the house.
- Revealing only losing lines: for a winning line the player takes the whole box, which beats the prize. This cheat only costs the house more.
- Revealing too early or too late: locked by the contract.
- Server down (not deliberate): the consequence is the same as deliberate. Mitigations:
  - reveal in the block right after castEnd, leaving ~29 blocks to resend;
  - a backup machine holds the secrets and reveals by itself (the reveal path needs no house signature);
  - an alert mail when < 10 blocks remain and the line is not yet revealed (**not done**).
- A player sabotaging so the house cannot reveal in time: each match run does at most 500 lines (10 txs), reveals 100 lines per tx; every line has
  its own 30 blocks to be revealed.

---

## 6. Server (CodeIgniter 4 + ergo_php)

### House wallet

One mnemonic (`HOUSE_MNEMONIC`), two addresses:
- **index 0, treasury:** deposit ERG here; the match tx uses it when the game box is not enough.
- **index 1, game:** holds `housePk` in the contract, contributes to the line first, receives change, and the house share on claims and sweeps.

### `php spark fishing:run` (cron every minute)

One process (lock file `writable/fishing.lock`), doing the steps in order; if a step fails it is logged and the later steps still run.

| Step | What it does |
|---|---|
| reveal | house Casts already in a block, `castEnd ≤ h ≤ castEnd + 28`: turn into Revealed with the line's secret. Fee from the smallest house box that covers it (big boxes kept for matching). Runs before match because it has a deadline |
| settle | only Revealed boxes created by the reveal step (present in the DB; fake boxes that anyone can pay into are ignored). Has salt and wins: claim on the player's behalf; loses or expired: sweep to the game address |
| match | Bait boxes already in a block, of an allowed bait amount (`FISHING_MAX_BAIT`), oldest first, until the house runs out of ERG: Cast `castEnd = h + 2` (h read right before building the tx), own secret. Spends game boxes then treasury boxes that are already in a block, also gathering every small box < 1 ERG (max 100), signed by [treasury, game] |
| reconcile | match tx dropped (bait cancelled): delete the row; player took the whole box themselves: `timeout`; player claimed themselves: `won` |

The chain is the source of truth: a box being spent in the mempool is not seen (so nothing is sent twice), a dropped tx makes the box reappear and
it is handled in the next run. Only house boxes already in a block are spent; pending txs are not chained. The box list is fetched once per
run, 500 boxes per request (the node is not asked per box).

Signed txs are sent to the node through `Fishing::submit`, where extension and registers are always forced into JSON objects: PHP decodes `{}`
as `[]` and `{"0": …}` as an array, and a real node rejects both (the e2e fake node accepts them).

### `php spark fishing:send` (withdraw ERG from the house wallet)

`fishing:send <address> <ERG>` or `--keep <ERG>` (send everything except that amount; `--keep 0` withdraws all), `--dry-run`, `--yes`.
Spends boxes of both game and treasury, change goes back to game, shares the lock with `fishing:run`, asks before sending, and warns when
lines are still open and the house is not keeping enough for the reveal fee.

### SQLite (`FISHING_DB`, default `writable/fishing.sqlite`, chmod 600)

- `casts(castBox, baitBox, player, bait, saltHash, secret, commitment, castEnd, matchTx, salt, revealTx, revealedBox, prize, endTx, ending, ...)`.
  Losing the file loses the salts players have sent and the history; secrets can be recomputed.

### Pages and API

| Path | What it does |
|---|---|
| `/` | game page: pixel canvas fishing scene, bait choice (a pixel image per bait), cast (one line at a time), basket, cancel, take all, claim myself |
| `/rules` | rules, fish table, deadlines, fees, ErgoScript source and constants of the 3 contracts so you can compile and compare yourself |
| `/about` | the project for learning ErgoScript (made to learn ErgoScript, not a casino): concepts you learn, how to play in the right spirit, projects by the same author |
| `/sitemap.xml`, `/robots.txt` | SEO; each page has JSON-LD |
| `GET /api/state` | height, pond (room: house balance minus fees, 2 balance requests; lines: number of lines being fished), rules, contract addresses, game address (for claim myself) |
| `GET /api/casts?address=` | pending baits (with whether in a block yet) and lines with results, `castConfirmed` for step 2/3 → 3/3 (the secret is public only after the reveal) |
| `POST /api/salt` | the player's salt, accepted only once the Cast is in a block |
| `GET /api/box/:id` | one unspent box (so the page can build the cancel / take-all tx) |

The API is throttled per IP; it has no CSRF token (no login or session to protect). The server never builds a tx for the player: the page builds it with Fleet (`public/js/fishing-tx.js`),
Nautilus signs.

### Configuration (`.env`)

| Variable | Meaning | Default |
|---|---|---|
| `CI_ENVIRONMENT` | `production` enforces HTTPS | production |
| `HOUSE_MNEMONIC` | house wallet | — |
| `ERGO_NETWORK` / `ERGO_NODE_URL` | the node must have `extraIndex` enabled (sv1.erg.vn does) | — |
| `FISHING_MAX_BAIT` | largest bait allowed (0.01 ERG: Perch only) | 0.05 ERG |
| `FISHING_DB` | SQLite path | `writable/fishing.sqlite` |

---

## 7. House capital and profit

There is no pond holding capital up front: the house locks only its share (**line − bait**: 0.005 / 0.014 / 0.03 / 0.45 ERG for baits
0.01 / 0.02 / 0.03 / 0.05) when someone fishes, until the fish is claimed or swept:
- with a salt: ~3–4 blocks after the match (match in a block, castEnd, reveal, claim);
- without a salt: up to ~25 hours (30 + 720 blocks).

Capital needed ≈ **share × the number of lines in the last ~10 minutes** (+ lines missing a salt) + a reserve for a run of Dragon Fish. The house wallet balance
is in `GET /api/state` (`pond.room`); when it runs out, baits wait.

| Traffic | Bait per hour | Estimated locked capital | Expected profit per day, before fees | House fees per day | Net per day |
|---|---|---|---|---|---|
| 10 lines of bait 0.01 / hour | 0.1 ERG | < 0.1 ERG | ~0.08 ERG | ~0.62 ERG (1 line per tx) | ~−0.5 ERG |
| 50 lines of bait 0.01 / hour | 0.5 ERG | ~0.1 ERG | ~0.4 ERG | ~3 ERG (~1 line per tx) | ~−2.7 ERG |
| 100 lines of bait 0.05 / hour | 5 ERG | ~7.5 ERG | ~4.2 ERG | ~4.3 ERG (~2 lines per tx) | ~0 |
| 500 lines of bait 0.05 / hour | 25 ERG | ~37.5 ERG | ~21 ERG | ~8.4 ERG (8–16 lines per tx) | ~+12 ERG |

Expected profit = 3.5% of total bait, before house fees. Since the unit is 0.01 ERG the house fees (section Fees) are as big as the edge:
small baits at low traffic cost the house money, and only busy Magic Bait traffic pays. This is a teaching pond, not a business. The standard deviation per line ≈ 0.72 / 0.80 / 0.91 / 2.36 times the bait; with about
420 / 520 / 680 / 4,500 lines the expected profit exceeds one standard deviation (4 times that to exceed two). The biggest risk
is the Dragon Fish on bait 0.05: each one costs the house 0.45 ERG, on average 1 per ~16 lines (6.18%, = 0.8 ERG of bait, the house's expected profit
0.028 ERG). 100 lines of Magic Bait swing by ±1.2 ERG: open Magic Bait only when the treasury is ≥ ~5 ERG.

Prizes are fixed, so a big bait hooking a small fish can lose: Silver Shrimp and Cricket hooking a Perch (~10%), Magic Bait hooking a Perch or Carp
(31.9%) receive less than the bait cost. Chance of a profit: 64.3 / 52.4 / 50.0 / 22.1%.

Treasury exhausted: match skips baits the house cannot cover, baits wait (the player can cancel); casting a bait the house cannot cover says so on the page.

### Fees

Each line goes through 4 txs: cast bait, match, reveal, claim/sweep.
- Player: cast fee 0.0011 ERG (plus the cancel or take-all fee if any); the claim fee is deducted from the winnings. With both fees the player gets
  back ~80.6 / 88.2 / 91.0 / 93.3% of what they put in (bait + cast fee), against 96.5% before fees: the smaller the bait, the heavier the fees.
- House: match fee (split across up to 50 lines), reveal fee (split across up to 100 lines), sweep fee for a losing line 0.0011 ERG per line
  (36–46% of lines). The edge is 3.5% of the bait: +0.00035 / +0.0007 / +0.00105 / +0.00175 ERG per line. With no traffic (1 line per match /
  reveal tx): fees ~0.0026 ERG per line, net −0.0023 / −0.0019 / −0.0016 / −0.0009 ERG per line: every line costs the house. Batching 10 lines
  per tx: fees ~0.0006, net −0.0003 / +0.0001 / +0.0005 / +0.0012. (With the old 0.1 unit every bait was profitable: +0.0009 to +0.0168.)

---

## 8. Risks and limits

- **Reorg:** only Baits already in a block are matched; reveal in the block right after castEnd, so the Cast has only 1 confirmation. If the match block is
  lost to a reorg, the secret is already revealed while the bait is not matched: the player knows the result and can cancel a losing bait before the match tx gets back in.
  A 1-block reorg on Ergo is rare and this window is only a few seconds; for tighter safety raise `REVEAL_DELAY` (at the cost of being slower).
- **Cancel and match at the same time:** whichever tx enters a block first wins, the other is dropped. Nobody loses money.
- **Lost salt:** for a winning line whose salt was not sent, clearing the browser loses it. The page saves the salt before signing and sends it automatically when it can.
- **Capital:** see section 7. There is no low-treasury alert mail yet.
- **Legal:** the game wagers real money. The page says "only cast the ERG you are willing to lose"; consider blocking regions
  that ban online gambling.

---

## 9. Testing

| Command | Covers |
|---|---|
| `npm test` | 12 contract tests on MockChain (section 3.4), including the page's real `claimTx` (with and without the house share) |
| `npm run test:e2e` | the real PHP app + `fishing:run` + the page's JS, on the fake node of `../ergo_php` (sigmastate verifies every tx): matching 16 lines (each with its own secret), salt rules, cancel, reveal at exactly castEnd, claiming a Perch, claim myself, fake boxes, sweeping a losing line, gathering small boxes, take all, expiry |
| `vendor/bin/phpunit` | `Fishing::prize` matches the contract's `prizeOf` (miss and every kind of fish for all 4 baits) |

The fake node in `vendor/dungvn3000/ergo_php` rejects valid signatures; e2e uses the `../ergo_php` checkout (`ERGO_PHP_DIR`).

---

## 10. Launch (mainnet, no testnet)

1. `git init`, deploy like ErgoDrop; production `.env` with the real house wallet; cron `fishing:run` every minute.
2. Start small: `FISHING_MAX_BAIT = 0.01 ERG` (Perch only), fund ~10 ERG into the treasury (index 0).
3. After a few days without errors, gradually open baits 0.02 / 0.03 / 0.05 and add treasury according to traffic (section 7). Bait 0.05 needs a treasury
   that can survive several Dragon Fish in a row (0.45 ERG each).

Tried on mainnet with the old 0.1 unit (house wallet ~6 ERG, real Nautilus): cast 4 baits 0.1 / 0.1 / 0.2 / 0.3, match, reveal, server claim,
claim myself (with the house share), cancel a bait. The trial exposed 4 bugs the fake node could not catch, now fixed: `{}` and `{"0": …}` were sent as
JSON arrays, the match step spent every box so the reveal step ran out of fee (reveal now runs before match), `claimTx` put the house share after the fee box.
Not yet tried on mainnet: losing line (house sweep with the salt), Magic Bait, take all, the new fixed prize table.

Not done: alert mail for low treasury / late reveal, a backup machine that reveals by itself (needs the mnemonic or a list of secrets), a fake node as strict
as the real node about JSON objects (repo `ergo_php`).
