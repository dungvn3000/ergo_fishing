// Compiles the three ErgoFishing contracts. Revealed first: Cast pins its hash, Bait pins Cast's.
import { readFileSync } from "node:fs";
import { compile } from "@fleet-sdk/compiler";
import { SColl, SByte, SInt, SLong, SSigmaProp, SGroupElement } from "@fleet-sdk/serializer";
import { blake2b256, hex } from "@fleet-sdk/crypto";

export const PARAMS = {
  unit: 10_000_000n, // 0.01 ERG: baits are 1, 2, 3 or 5 units
  maxWait: 3, // blocks: castEnd at most this far ahead when matching (the house cannot hold a line back)
  revealWindow: 30, // blocks after castEnd for the house to reveal
  claimWindow: 720, // blocks (~24h) after the reveal window to claim
  claimFee: 1_100_000n, // 0.0011 ERG, taken from the prize
};

const src = (name) => readFileSync(new URL(`contracts/${name}.es`, import.meta.url), "utf8");
const hashOf = (tree) => SColl(SByte, blake2b256(hex.decode(tree.toHex())));

/** housePk: 33-byte compressed public key hex. Returns { bait, cast, revealed } ErgoTrees (Fleet ErgoTree objects). */
export function compileContracts(housePk, p = PARAMS, network = "mainnet") {
  const house = SSigmaProp(SGroupElement(housePk));
  const opts = (map) => ({ map, network });
  const revealed = compile(src("revealed"), opts({ housePk: house, revealWindow: SInt(p.revealWindow), claimWindow: SInt(p.claimWindow), claimFee: SLong(p.claimFee), unit: SLong(p.unit) }));
  const cast = compile(src("cast"), opts({ revealWindow: SInt(p.revealWindow), revealedHash: hashOf(revealed) }));
  const bait = compile(src("bait"), opts({ housePk: house, unit: SLong(p.unit), maxWait: SInt(p.maxWait), castHash: hashOf(cast) }));
  return { bait, cast, revealed };
}

// Same tables as the contracts. Per bait (in units): top prize and cuts out of 65536 for rong, hoi, chep, ro.
export const TIERS = {
  1: { top10: 15n, cuts: [0, 0, 0, 42160] },
  2: { top10: 17n, cuts: [0, 0, 34337, 40829] },
  3: { top10: 20n, cuts: [0, 26443, 32784, 39125] },
  5: { top10: 100n, cuts: [4047, 14494, 24941, 35388] },
};
// fixed prize of each fish (rong, hoi, chep, ro) in tenths of a unit: 0.5, 0.06, 0.034, 0.015 ERG, whatever the bait
export const P10 = [500n, 60n, 34n, 15n];

/** What the Cast box of a bait holds: its biggest fish. */
export const topOf = (bait, p = PARAMS) => (bait * TIERS[Number(bait / p.unit)].top10) / 10n;

/** Same table as revealed.es: the prize (nanoERG, before the claim fee) of a line for a secret and salt (Uint8Array). */
export function prizeOf(secret, salt, bait, p = PARAMS) {
  const h = blake2b256(new Uint8Array([...secret, ...salt]));
  const roll = h[0] * 256 + h[1], cuts = TIERS[Number(bait / p.unit)].cuts;
  const f = cuts.findIndex((c) => roll < c);
  return f < 0 ? 0n : (p.unit * P10[f]) / 10n;
}
