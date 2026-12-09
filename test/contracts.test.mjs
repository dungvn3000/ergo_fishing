// Every path of the three contracts, honest and cheating, run by sigmastate on Fleet's mock chain.
// In the mock chain, HEIGHT seen by a script = chain.height + 1 (the block the tx goes into).
import { test } from "node:test";
import assert from "node:assert/strict";
import { MockChain } from "@fleet-sdk/mock-chain";
import { FEE_CONTRACT } from "@fleet-sdk/core";
import { SColl, SByte, SInt, SLong, SSigmaProp, SGroupElement } from "@fleet-sdk/serializer";
import { blake2b256, hex } from "@fleet-sdk/crypto";
import { compileContracts, prizeOf, topOf, TIERS, PARAMS, P10 } from "../contracts.mjs";
import { claimTx } from "../public/js/fishing-tx.js";

const ERG = 1_000_000_000n;
const UNIT = PARAMS.unit;
const RO = () => (UNIT * 15n) / 10n; // a perch: 0.015 ERG on any bait
const START = 1_000_000;
const chain = new MockChain({ height: START });
const house = chain.newParty("house").addBalance({ nanoergs: 10_000n * ERG });
const alice = chain.newParty("alice").addBalance({ nanoergs: 100n * ERG });
const bob = chain.newParty("bob").addBalance({ nanoergs: 100n * ERG });
const pkHex = (party) => hex.encode(party.key.publicKey);
const C = compileContracts(pkHex(house));
const baitC = chain.addParty(C.bait.toHex(), "bait");
const castC = chain.addParty(C.cast.toHex(), "cast");
const revealedC = chain.addParty(C.revealed.toHex(), "revealed");

const R = {
  pk: (party) => SSigmaProp(SGroupElement(pkHex(party))).toHex(),
  int: (n) => SInt(n).toHex(),
  long: (n) => SLong(n).toHex(),
  bytes: (b) => SColl(SByte, b).toHex(),
};
const rand = () => crypto.getRandomValues(new Uint8Array(32));
const secret = rand();
const commitment = blake2b256(secret);

// a tx from boxes ({ box, ext }) to outputs ({ value, tree, regs }); whatever is left over is the miner fee
function run(inputs, outputs, signers = []) {
  const ins = inputs.map(({ box, ext = {} }) => ({ ...box, value: String(box.value), assets: [], extension: ext }));
  const outs = outputs.map((o) => ({ value: String(o.value), ergoTree: o.tree, creationHeight: chain.height, assets: [], additionalRegisters: o.regs ?? {} }));
  const fee = inputs.reduce((s, i) => s + BigInt(i.box.value), 0n) - outputs.reduce((s, o) => s + BigInt(o.value), 0n);
  assert.ok(fee >= 0n, "outputs exceed inputs");
  if (fee > 0n) outs.push({ value: String(fee), ergoTree: FEE_CONTRACT, creationHeight: chain.height, assets: [], additionalRegisters: {} });
  return chain.execute({ inputs: ins, dataInputs: [], outputs: outs }, { signers, throw: false });
}
// the newest box of a party (execute appends outputs to the party whose ergoTree they pay)
const last = (party) => party.utxos.toArray().at(-1);
const wallet = (party, min) => party.utxos.toArray().find((b) => b.value >= min && !b.additionalRegisters.R4);

// a salt whose prize for `bait` passes `want`
function saltFor(want, bait = UNIT) {
  for (;;) { const s = rand(); if (want(prizeOf(secret, s, bait))) return s; }
}

// player creates a Bait box
function placeBait(player, bait, salt) {
  const w = wallet(player, bait + ERG);
  assert.ok(run([{ box: w }], [
    { value: bait, tree: C.bait.toHex(), regs: { R4: R.pk(player), R5: R.bytes(blake2b256(salt)) } },
    { value: w.value - bait - 1_100_000n, tree: player.ergoTree },
  ], [player]), "place bait");
  return last(baitC);
}

const castOut = (player, bait, salt, castEnd, over = {}) => ({
  value: over.value ?? topOf(bait),
  tree: over.tree ?? C.cast.toHex(),
  regs: { R4: R.bytes(over.commitment ?? commitment), R5: R.int(castEnd), R6: R.pk(over.player ?? player), R7: R.bytes(blake2b256(over.salt ?? salt)), R8: R.long(over.bait ?? bait) },
});

// house matches baits: [house wallet, ...baits] -> [house change, ...casts]
function match(baits, castEnd, overs = [], signers = [house]) {
  const w = wallet(house, 100n * ERG);
  const casts = baits.map((b, i) => castOut(b.player, b.bait, b.salt, castEnd, overs[i]));
  const need = casts.reduce((s, c) => s + c.value, 0n) - baits.reduce((s, b) => s + b.box.value, 0n);
  return run([{ box: w }, ...baits.map((b) => ({ box: b.box }))], [{ value: w.value - need - 1_100_000n, tree: house.ergoTree }, ...casts], signers);
}

function newLine(player, bait, salt) {
  const box = placeBait(player, bait, salt);
  const castEnd = chain.height + 1 + 2;
  assert.ok(match([{ box, player, bait, salt }], castEnd), "match");
  return { cast: last(castC), castEnd, bait, salt, player };
}

// reveal: [cast, funder wallet] -> [revealed, funder change]; anyone holding the secret, no house key
function reveal(line, over = {}, funder = bob) {
  const w = wallet(funder, ERG);
  return run([{ box: line.cast }, { box: w }], [
    { value: over.value ?? line.cast.value, tree: C.revealed.toHex(), regs: { R4: R.bytes(over.secret ?? secret), R5: R.int(line.castEnd), R6: R.pk(over.player ?? line.player), R7: R.bytes(blake2b256(line.salt)), R8: R.long(over.bait ?? line.bait) } },
    { value: w.value - 1_100_000n, tree: funder.ergoTree },
  ], [funder]);
}

// claim: [revealed] -> [player prize - fee, house rest], no signature, salt as context var 0
function claim(revealed, line, { salt = line.salt, playerGets, houseGets, extraInputs = [] } = {}) {
  const prize = prizeOf(secret, salt, line.bait);
  playerGets ??= prize - PARAMS.claimFee;
  houseGets ??= revealed.value - prize;
  const outs = [{ value: playerGets, tree: line.player.ergoTree }];
  if (houseGets > 0n) outs.push({ value: houseGets, tree: house.ergoTree });
  return run([{ box: revealed, ext: { 0: R.bytes(salt) } }, ...extraInputs], outs);
}

const sweep = (revealed, salt, signers = [house]) =>
  run([{ box: revealed, ext: salt ? { 0: R.bytes(salt) } : {} }], [{ value: revealed.value - 1_100_000n, tree: house.ergoTree }], signers);

const toHeight = (scriptHeight) => chain.jumpTo(scriptHeight - 1);
const revealEnd = (line) => line.castEnd + PARAMS.revealWindow;
const claimEnd = (line) => revealEnd(line) + PARAMS.claimWindow;

test("table: every bait returns 96.5%, small baits never bite big fish", () => {
  for (const [k, { cuts }] of Object.entries(TIERS)) {
    const widths = cuts.map((c, i) => c - (cuts[i - 1] ?? 0));
    const ev = widths.reduce((s, w, i) => s + w * Number(P10[i]) / 10, 0) / 65536 / Number(k); // prize in units / bait in units
    assert.equal(ev.toFixed(3), "0.965", `bait ${k}`);
    assert.ok(cuts.every((c, i) => i === 0 || c >= cuts[i - 1]));
  }
  assert.deepEqual(Object.values(TIERS).map((t) => t.cuts.filter((c, i) => c > (t.cuts[i - 1] ?? 0)).length), [1, 2, 3, 4]);
});

test("win: match, reveal by a third party, claim pays player and house", () => {
  const bait = UNIT;
  const line = newLine(alice, bait, saltFor((p) => p === RO(bait)));
  assert.equal(line.cast.value, RO(bait));
  toHeight(line.castEnd);
  assert.ok(!reveal(line), "reveal at castEnd (too early)");
  toHeight(line.castEnd + 1);
  assert.ok(reveal(line), "reveal after castEnd");
  const revealed = last(revealedC);
  const before = alice.balance.nanoergs;
  assert.ok(claim(revealed, line), "claim the fish");
  assert.equal(alice.balance.nanoergs - before, RO(bait) - PARAMS.claimFee);
});

test("every fish a bait can bite pays exactly; its top fish needs no house output", () => {
  for (const k of [1n, 2n, 3n, 5n]) {
    const bait = k * UNIT;
    const prizes = P10.map((p) => (UNIT * p) / 10n).filter((p) => p <= topOf(bait));
    assert.equal(prizes.length, { 1: 1, 2: 2, 3: 3, 5: 4 }[k]);
    for (const prize of prizes) {
      const line = newLine(alice, bait, saltFor((p) => p === prize, bait));
      toHeight(line.castEnd + 1);
      assert.ok(reveal(line));
      const revealed = last(revealedC);
      assert.ok(!claim(revealed, line, { playerGets: prize - PARAMS.claimFee - 1n }), `${k}/${prize}: player shorted by 1 nanoerg`);
      if (prize < revealed.value) assert.ok(!claim(revealed, line, { houseGets: revealed.value - prize - 1n }), `${k}/${prize}: house shorted`);
      assert.ok(claim(revealed, line), `${k}/${prize} claim`);
    }
  }
});

test("the page's claimTx passes the contract, with and without a house share", () => {
  for (const [bait, prize] of [[UNIT, RO()], [3n * UNIT, (UNIT * 34n) / 10n]]) {
    const line = newLine(alice, bait, saltFor((p) => p === prize, bait));
    toHeight(line.castEnd + 1);
    assert.ok(reveal(line));
    const revealed = last(revealedC);
    const t = claimTx({ height: chain.height, box: revealed, salt: hex.encode(line.salt), prize, claimFee: PARAMS.claimFee,
      player: alice.address.encode(), house: house.address.encode() });
    const ins = [{ ...revealed, value: String(revealed.value), assets: [], extension: t.inputs[0].spendingProof.extension }];
    assert.equal(t.outputs.length, prize < revealed.value ? 3 : 2, "player, [house], fee");
    assert.ok(chain.execute({ inputs: ins, dataInputs: [], outputs: t.outputs }, { signers: [], throw: false }), `claimTx ${bait}/${prize}`);
  }
});

test("lost: no claim; house sweeps with the salt at once, not without it", () => {
  const line = newLine(alice, UNIT, saltFor((p) => p === 0n));
  toHeight(line.castEnd + 1);
  assert.ok(reveal(line));
  const revealed = last(revealedC);
  assert.ok(!claim(revealed, line, { playerGets: 1_000_000n, houseGets: revealed.value - 3_000_000n }), "claim a lost line");
  assert.ok(!sweep(revealed, null), "house sweep without salt before claimEnd");
  assert.ok(!sweep(revealed, line.salt, [bob]), "bob sweeps");
  assert.ok(sweep(revealed, line.salt), "house sweeps a proven loss");
});

test("house cannot sweep a winning line before claimEnd, can after", () => {
  const line = newLine(alice, UNIT, saltFor((p) => p > 0n));
  toHeight(line.castEnd + 1);
  assert.ok(reveal(line));
  const revealed = last(revealedC);
  assert.ok(!sweep(revealed, line.salt), "sweep a win with its salt");
  assert.ok(!sweep(revealed, saltFor((p) => p === 0n)), "sweep with a wrong salt");
  toHeight(claimEnd(line));
  assert.ok(!sweep(revealed, null), "sweep at claimEnd");
  toHeight(claimEnd(line) + 1);
  assert.ok(!claim(revealed, line), "claim after claimEnd");
  assert.ok(sweep(revealed, null), "house takes it after claimEnd");
});

test("one Revealed per claim tx: a second one cannot ride along", () => {
  const bait = 2n * UNIT;
  const salt = saltFor((p) => p === RO(bait), bait);
  const a = newLine(alice, bait, salt);
  const b = newLine(alice, bait, salt);
  toHeight(Math.max(a.castEnd, b.castEnd) + 1);
  assert.ok(reveal(a)); const ra = last(revealedC);
  assert.ok(reveal(b)); const rb = last(revealedC);
  // both boxes would point at the same player and house outputs: the house would get one share instead of two
  assert.ok(!run([{ box: ra, ext: { 0: R.bytes(salt) } }, { box: rb, ext: { 0: R.bytes(salt) } }], [
    { value: 2n * RO(bait) - 2n * PARAMS.claimFee, tree: alice.ergoTree },
    { value: topOf(bait) - RO(bait), tree: house.ergoTree },
  ]), "two claims in one tx");
});

test("house never reveals: player takes the whole line after revealEnd, house never can", () => {
  const line = newLine(alice, UNIT, saltFor(() => true));
  const takeAll = (who) => run([{ box: line.cast }], [{ value: line.cast.value - 1_100_000n, tree: who.ergoTree }], [who]);
  toHeight(revealEnd(line));
  assert.ok(!takeAll(alice), "player takes at revealEnd");
  toHeight(revealEnd(line) + 1);
  assert.ok(!reveal(line), "reveal after revealEnd");
  assert.ok(!takeAll(house), "house takes a Cast");
  assert.ok(!takeAll(bob), "bob takes a Cast");
  assert.ok(takeAll(alice), "player takes all");
});

test("reveal must carry the right secret, value and registers", () => {
  const line = newLine(alice, UNIT, saltFor(() => true));
  toHeight(line.castEnd + 1);
  assert.ok(!reveal(line, { secret: rand() }), "wrong secret");
  assert.ok(!reveal(line, { value: line.cast.value - 1n }), "value skimmed");
  assert.ok(!reveal(line, { player: bob }), "player swapped");
  assert.ok(!reveal(line, { bait: 5n * UNIT }), "bait raised");
  assert.ok(reveal(line), "honest reveal");
});

test("bait: player cancels any time; house and others cannot take it", () => {
  const bait = UNIT;
  const box = placeBait(alice, bait, rand());
  const take = (who) => run([{ box }], [{ value: bait - 1_100_000n, tree: who.ergoTree }], [who]);
  assert.ok(!take(house), "house takes a bait");
  assert.ok(!take(bob), "bob takes a bait");
  assert.ok(take(alice), "player cancels");
});

test("match rules: value, script, deadlines, player, salt, bait limits, house key", () => {
  const salt = rand();
  const end = () => chain.height + 1 + 2;
  const mk = (bait = UNIT) => ({ box: placeBait(alice, bait, salt), player: alice, bait, salt });
  const b = mk();
  assert.ok(!match([b], end(), [{ value: topOf(UNIT) - 1n }]), "cast short by 1 nanoerg");
  assert.ok(!match([b], end(), [{ bait: 5n * UNIT }]), "bait register raised");
  assert.ok(!match([b], end(), [{ tree: house.ergoTree }]), "not a Cast script");
  assert.ok(!match([b], chain.height + 1 + PARAMS.maxWait + 1), "castEnd too far");
  assert.ok(!match([b], chain.height), "castEnd already passed");
  assert.ok(!match([b], end(), [{ player: bob }]), "player swapped");
  assert.ok(!match([b], end(), [{ salt: rand() }]), "saltHash swapped");
  assert.ok(!match([b], end(), [{ commitment: rand().slice(0, 31) }]), "commitment not 32 bytes");
  assert.ok(!match([b], end(), [], [bob]), "matched without the house key");
  assert.ok(match([b], chain.height + 1 + PARAMS.maxWait), "castEnd at the limit");
  for (const bad of [UNIT - 1n, UNIT + 1n, 4n * UNIT, 10n * UNIT]) assert.ok(!match([mk(bad)], end(), [{ value: 2n * bad }]), `bait ${bad} is not a bait`);
  assert.ok(!match([mk(2n * UNIT)], end(), [{ value: topOf(5n * UNIT) }]), "small bait with a dragon-sized cast");
  assert.ok(match([mk(2n * UNIT)], end()), "bait 0.2");
  assert.ok(match([mk(3n * UNIT)], end()), "bait 0.3");
  assert.ok(match([mk(5n * UNIT)], end()), "bait 0.5");
});

test("batch match: input i -> output i; swapped casts are refused", () => {
  const s1 = rand(), s2 = rand();
  const b1 = { box: placeBait(alice, UNIT, s1), player: alice, bait: UNIT, salt: s1 };
  const b2 = { box: placeBait(bob, 3n * UNIT, s2), player: bob, bait: 3n * UNIT, salt: s2 };
  const castEnd = chain.height + 1 + 2;
  // outputs in the wrong order: each bait finds the other's cast at its index
  const w = wallet(house, 100n * ERG);
  const casts = [castOut(alice, b1.bait, s1, castEnd), castOut(bob, b2.bait, s2, castEnd)];
  const need = casts[0].value + casts[1].value - b1.bait - b2.bait;
  assert.ok(!run([{ box: w }, { box: b1.box }, { box: b2.box }], [{ value: w.value - need - 1_100_000n, tree: house.ergoTree }, casts[1], casts[0]], [house]), "swapped");
  assert.ok(match([b1, b2], castEnd), "batch of two");
});
