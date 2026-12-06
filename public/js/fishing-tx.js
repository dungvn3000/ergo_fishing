// Player-side txs of ErgoFishing, built in the browser and signed by Nautilus. Pure functions: also run by the e2e test.
import { TransactionBuilder, OutputBuilder, ErgoAddress, RECOMMENDED_MIN_FEE_VALUE } from "@fleet-sdk/core";
import { SColl, SByte, SSigmaProp, SGroupElement, parse } from "@fleet-sdk/serializer";
import { blake2b256, hex } from "@fleet-sdk/crypto";

export const FEE = RECOMMENDED_MIN_FEE_VALUE;
export const UNIT = 100_000_000; // 0.1 ERG: baits are 1, 2, 3 or 5 units
/** The four fish, smallest first, each with a fixed prize (nanoERG) whatever the bait. A bait bites only fish up to its size. */
export const FISH = [{ kind: "ro", prize: 150_000_000 }, { kind: "chep", prize: 340_000_000 }, { kind: "hoi", prize: 600_000_000 }, { kind: "rong", prize: 5_000_000_000 }];
// Same table as contracts/revealed.es: per bait (units), cumulative cuts out of 65536 for rong, hoi, chep, ro
const CUTS = { 1: [0, 0, 0, 42160], 2: [0, 0, 34337, 40829], 3: [0, 26443, 32784, 39125], 5: [4047, 14494, 24941, 35388] };
/** Bait names (nanoERG -> name), smallest first: the contract only knows the amounts. */
export const BAIT_NAMES = { [UNIT]: "Earthworm", [2 * UNIT]: "Silver Shrimp", [3 * UNIT]: "Cricket", [5 * UNIT]: "Magic Bait" };
/** Baits (nanoERG) -> how many fish they bite (1..4). */
export const BAITS = { [UNIT]: 1, [2 * UNIT]: 2, [3 * UNIT]: 3, [5 * UNIT]: 4 };
/** Odds of each fish (smallest first) for a bait, out of 1. */
export const oddsOf = (bait) => { const c = CUTS[Math.round(bait / UNIT)]; return [3, 2, 1, 0].map((i) => (c[i] - (c[i - 1] ?? 0)) / 65536); };
/** What a bait's Cast box holds: its biggest fish. */
export const topOf = (bait) => FISH[BAITS[bait] - 1].prize;
/** Which catch a prize is: a fish kind, or "ung" (the old boot, a miss). */
export const fishOf = (bait, prize) => (prize === null || prize === undefined ? null : prize > 0 ? (FISH.find((f) => f.prize === Number(prize))?.kind ?? "ro") : "ung");

// node box -> Fleet box: registers as plain hex, amounts as strings
export const toBox = (b) => ({
  boxId: b.boxId, transactionId: b.transactionId, index: b.index, value: String(b.value), ergoTree: b.ergoTree,
  creationHeight: b.creationHeight, assets: (b.assets ?? []).map((t) => ({ tokenId: t.tokenId, amount: String(t.amount) })),
  additionalRegisters: Object.fromEntries(Object.entries(b.additionalRegisters ?? {}).map(([k, r]) => [k, r.serializedValue ?? r])),
});

/** 32 random bytes, hex: the player's half of the result. Kept in the browser until the line is in a block. */
export const newSalt = () => hex.encode(crypto.getRandomValues(new Uint8Array(32)));
export const saltHashOf = (salt) => hex.encode(blake2b256(hex.decode(salt)));
export const pkOf = (address) => hex.encode(ErgoAddress.fromBase58(address).getPublicKeys()[0]);

/** Same table as contracts/revealed.es: the prize (nanoERG, before the claim fee) of a secret and salt (hex) for a bait. */
export function prizeOf(secret, salt, bait) {
  const h = blake2b256(hex.decode(secret + salt));
  const roll = h[0] * 256 + h[1], f = CUTS[Math.round(Number(bait) / UNIT)].findIndex((c) => roll < c);
  return f < 0 ? 0 : FISH[3 - f].prize;
}

/** Bait box: `bait` nanoERG to the Bait contract, R4 = the player's key, R5 = blake2b256(salt). Paid from `utxos`. */
export function baitTx({ height, utxos, changeAddress, baitAddress, bait, salt }) {
  const regs = {
    R4: SSigmaProp(SGroupElement(pkOf(changeAddress))).toHex(),
    R5: SColl(SByte, hex.decode(saltHashOf(salt))).toHex(),
  };
  return new TransactionBuilder(height)
    .from(utxos.map(toBox))
    .to(new OutputBuilder(BigInt(bait), baitAddress).setAdditionalRegisters(regs))
    .sendChangeTo(changeAddress)
    .payFee(FEE)
    .build()
    .toEIP12Object();
}

/** The whole box (minus the fee) to `to`: cancel a Bait box, or take a Cast box after revealEnd. The player signs. */
export function spendTx({ height, box, to }) {
  return new TransactionBuilder(height)
    .from([toBox(box)], { ensureInclusion: true })
    .sendChangeTo(to)
    .payFee(FEE)
    .build()
    .toEIP12Object();
}

/** A Revealed box's secret (R4, hex) and bait (R8, nanoERG) read from the box itself, not from the server's word. */
export function revealedOf(box) {
  const reg = (r) => parse(box.additionalRegisters[r]?.serializedValue ?? box.additionalRegisters[r]);
  return { secret: hex.encode(reg("R4")), bait: Number(reg("R8")) };
}

/**
 * Claim a winning line without the server (contracts/revealed.es, claim path): the Revealed box with the salt as context
 * var 0; OUTPUTS(0) = the player's prize - claimFee, OUTPUTS(1) = the rest to the house (none when the prize is the
 * whole box), the claim fee is the miner fee. The script needs no signature, so the tx goes out with empty proofs:
 * no wallet signs it, any node accepts it. Returns the signed tx (EIP-12 shape) to submit.
 */
export function claimTx({ height, box, salt, prize, claimFee, player, house }) {
  // the house's share as an explicit OUTPUTS(1): Fleet puts change after the fee box, where the contract would not find it
  const outs = [new OutputBuilder(BigInt(prize) - BigInt(claimFee), player)];
  if (BigInt(box.value) > BigInt(prize)) outs.push(new OutputBuilder(BigInt(box.value) - BigInt(prize), house));
  const tx = new TransactionBuilder(height)
    .from([{ ...toBox(box), extension: { 0: SColl(SByte, hex.decode(salt)).toHex() } }], { ensureInclusion: true })
    .to(outs)
    .sendChangeTo(house) // nothing left over: the outputs and the fee spend the box exactly
    .payFee(BigInt(claimFee))
    .build();
  const u = tx.toEIP12Object();
  return { id: tx.id, inputs: u.inputs.map((i) => ({ boxId: i.boxId, spendingProof: { proofBytes: "", extension: i.extension ?? {} } })), dataInputs: [], outputs: u.outputs };
}
