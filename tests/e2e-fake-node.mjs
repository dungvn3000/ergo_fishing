// End-to-end self-check: real app (php -S) + `php spark fishing:run` (ergo_php `build --sign` for the house) +
// public/js/fishing-tx.js (player, signed by Fleet's Prover in place of Nautilus) against ergo_php's fake node, which
// verifies every submitted tx with sigmastate. No network, no real ERG.
// Run: node tests/e2e-fake-node.mjs
import { spawn, execFile, execFileSync } from "node:child_process";
import { register } from "node:module";
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";
import assert from "node:assert/strict";
import { mkdtempSync, readFileSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { createServer } from "node:net";
import { DatabaseSync } from "node:sqlite";

const app = resolve(import.meta.dirname, "..");
const ergoPhp = `${app}/vendor/dungvn3000/ergo_php`; // the CLI the server runs
// the fake node of an ergo_php checkout (ERGO_PHP_DIR, default ../ergo_php): the vendored copy's verifier rejects valid proofs
const fakeNodeDir = resolve(process.env.ERGO_PHP_DIR ?? `${app}/../ergo_php`);
// fishing-tx.js imports bare "@fleet-sdk/*" (import map in the browser): resolve them from this repo's node_modules
register("data:text/javascript," + encodeURIComponent(`
  export function resolve(spec, ctx, next) {
    // only for the page's JS: the fake node keeps its own node_modules (another sigmastate-js would break its verifier)
    const page = ctx.parentURL?.startsWith(${JSON.stringify(pathToFileURL(`${app}/public/`).href)});
    return next(spec, page && spec.startsWith("@fleet-sdk/") ? { ...ctx, parentURL: ${JSON.stringify(pathToFileURL(`${app}/package.json`).href)} } : ctx);
  }`));
const { ErgoAddress, TransactionBuilder, OutputBuilder } = await import(`${app}/node_modules/@fleet-sdk/core/dist/index.mjs`);
const { SColl, SByte, SInt, SLong, SSigmaProp, SGroupElement } = await import(`${app}/node_modules/@fleet-sdk/serializer/dist/index.mjs`);
const { ErgoHDKey, Prover } = await import(`${app}/node_modules/@fleet-sdk/wallet/dist/index.mjs`);
const { baitTx, spendTx, claimTx, newSalt, saltHashOf, prizeOf, topOf, pkOf } = await import(`${app}/public/js/fishing-tx.js`);
const { startFakeNode } = await import(`${fakeNodeDir}/fake-node.mjs`);

const ERG = 1_000_000_000;
const cli = `${ergoPhp}/ergo-wallet.mjs`;
const house = JSON.parse(execFileSync("node", [cli, "new"]));
const houseAddr = (i) => JSON.parse(execFileSync("node", [cli, "address", "--index", String(i)], { env: { ...process.env, ERGO_MNEMONIC: house.mnemonic } })).addresses[0].address;
const [treasury, game] = [houseAddr(0), houseAddr(1)];
const node = await startFakeNode();
node.fund(ErgoAddress.fromBase58(treasury).ergoTree, 500 * ERG);

const playerKey = ErgoHDKey.fromMnemonicSync(JSON.parse(execFileSync("node", [cli, "new"])).mnemonic).deriveChild(0);
const player = playerKey.address.encode();
node.fund(playerKey.address.ergoTree, 20 * ERG);

const nodeApi = async (path, body) => (await fetch(node.url + path, body === undefined ? {} : { method: "POST", body })).json();
const unspent = (address) => nodeApi("/blockchain/box/unspent/byAddress?includeUnconfirmed=true&excludeMempoolSpent=true&limit=500", JSON.stringify(address));
const balance = async (a) => Number((await nodeApi("/blockchain/balance", JSON.stringify(a))).confirmed.nanoErgs);
async function submit(unsigned) {
  const signed = new Prover().signTransaction(unsigned, [playerKey]);
  const r = await fetch(`${node.url}/transactions`, { method: "POST", body: JSON.stringify(signed) });
  return { ok: r.status === 200, body: await r.json() };
}

const tmp = mkdtempSync(`${tmpdir()}/fishing-e2e-`);
process.on("exit", () => rmSync(tmp, { recursive: true, force: true }));
const dbFile = `${tmp}/fishing.sqlite`;
const appEnv = { ...process.env, CI_ENVIRONMENT: "development", ERGO_CLI: cli, ERGO_NETWORK: "mainnet", ERGO_NODE_URL: node.url,
  HOUSE_MNEMONIC: house.mnemonic, FISHING_MAX_BAIT: String(ERG / 2), FISHING_DB: dbFile, THROTTLE_API_PER_MIN: "0", FISHING_STATE_CACHE: "0",
  NOTIFY_EMAIL: "ops@example.test", NOTIFY_OUTBOX: `${tmp}/outbox.txt` };
const spark = (...args) => new Promise((ok) => execFile("php", ["-d", "variables_order=EGPCS", "spark", ...args], { cwd: app, env: appEnv }, (e, out, err) => ok({ code: e?.code ?? 0, out: out + err })));
const run = async () => { const r = await spark("fishing:run"); process.stdout.write(r.out.replace(/^/gm, "  | ")); return r; };
const db = () => new DatabaseSync(dbFile, { readOnly: true });

const port = await new Promise((ok) => { const s = createServer().listen(0, "127.0.0.1", () => { const p = s.address().port; s.close(() => ok(p)); }); });
const php = spawn("php", ["-d", "variables_order=EGPCS", "-S", `127.0.0.1:${port}`, "-t", "public", "public/index.php"], { cwd: app, env: appEnv, stdio: "ignore" });
process.on("exit", () => php.kill());
const base = `http://127.0.0.1:${port}`;
for (let i = 0; ; i++) { try { await fetch(`${base}/robots.txt`); break; } catch { if (i > 50) throw new Error("php did not start"); await new Promise((r) => setTimeout(r, 200)); } }

// a browser session: cookie + CSRF token from the page
const page = await fetch(base + "/");
const cookie = page.headers.getSetCookie().map((c) => c.split(";")[0]).join("; ");
const csrf = (await page.text()).match(/const CSRF = "([0-9a-f]+)"/)[1];
const api = async (path, body) => {
  const r = await fetch(`${base}/api/${path}`, { method: body ? "POST" : "GET", body: body && JSON.stringify(body),
    headers: { cookie, "X-CSRF-TOKEN": csrf, "Content-Type": "application/json", "X-Requested-With": "XMLHttpRequest" } });
  return { status: r.status, ...(await r.json()) };
};

// ---- the pond is open from the start: no pond tx, the house pays each line from its wallet
let r;
const state = await api("state");
assert.ok(state.pond.room > 490 * ERG, "the whole treasury can pay lines");

// ---- the player baits 0.1 ERG sixteen times (+ one 0.4 ERG, not a bait). Each line has its own secret, derived from
// its bait box id, so salts cannot be picked ahead: the lines are sorted into wins and misses once matched.
const bait = ERG / 10;
const place = async (salt, value = bait) => {
  const unsigned = baitTx({ height: node.height, utxos: await unspent(player), changeAddress: player, baitAddress: state.contracts.bait.address, bait: value, salt });
  const s = await submit(unsigned);
  assert.ok(s.ok, JSON.stringify(s.body));
  node.mine();
};
const salts = Array.from({ length: 16 }, () => newSalt());
for (const s of salts) await place(s);
const odd = newSalt();
await place(odd, 4 * bait); // 0.4 ERG is not a bait: never matched

// ---- match: one tx, sixteen Cast boxes of 0.15 ERG (a perch on a 0.1 bait), castEnd = 2 blocks ahead
r = await run();
assert.equal(r.code, 0, r.out);
assert.match(r.out, /match: 16 baits/);
assert.doesNotMatch(r.out, /reveal:/, "a Cast still in the mempool is not revealed");
node.mine();
const casts = await unspent(state.contracts.cast.address);
assert.equal(casts.length, 16);
assert.ok(casts.every((b) => Number(b.value) === topOf(bait)));
let mine = await api("casts?address=" + player);
assert.equal(mine.lines.length, 16);
assert.equal(mine.waiting.length, 1);
assert.ok(mine.lines.every((l) => l.secret === null), "secrets stay on the server until revealed");
assert.equal(new Set(db().prepare("SELECT commitment FROM casts").all().map((x) => x.commitment)).size, 16, "one secret per line");

// salt of an unmatched bait: refused (the house must not know results of unmatched baits); then the player cancels it
assert.equal((await api("salt", { salt: odd })).status, 409);
const before = await balance(player);
const c = await submit(spendTx({ height: node.height, box: mine.waiting[0].box, to: player }));
assert.ok(c.ok, JSON.stringify(c.body));
assert.equal((await api("salt", { salt: "zz" })).status, 400);

// sort the lines with the secrets the test can read; every salt but one win's goes to the server
const secretOf = Object.fromEntries(db().prepare("SELECT saltHash, secret FROM casts").all().map((x) => [x.saltHash, x.secret]));
const prize = (s) => prizeOf(secretOf[saltHashOf(s)], s, bait);
const wins = salts.filter((s) => prize(s) > 0), misses = salts.filter((s) => prize(s) === 0);
assert.ok(wins.length >= 3 && misses.length >= 1, "16 lines: at least 3 wins and a miss (fails ~0.1% of runs)");
// silent: the salt never reaches anyone (expires); self: the player claims it without the server
const [silent, self] = wins;
for (const s of salts) if (s !== silent && s !== self) assert.equal((await api("salt", { salt: s })).ok, true);

// ---- reveal: once castEnd is reached (the block after the match's), not before
assert.ok(mine.lines.every((l) => l.castConfirmed), "the page can tell the line is in a block");
r = await run();
assert.doesNotMatch(r.out, /reveal:/, "not before castEnd");
node.mine();
r = await run();
assert.match(r.out, /reveal: 16 lines/);
node.mine();
assert.equal((await unspent(state.contracts.revealed.address)).length, 16);
assert.equal(await balance(player) - before, 4 * bait - 1_100_000, "the cancel");

// ---- settle: the wins paid to the player, the misses swept, the silent win waits
const beforeClaim = await balance(player);
r = await run();
assert.equal((r.out.match(/settle: won/g) ?? []).length, wins.length - 2);
assert.equal((r.out.match(/settle: lost/g) ?? []).length, misses.length);
node.mine();
assert.equal(await balance(player) - beforeClaim, (wins.length - 2) * (topOf(bait) - 1_100_000));
assert.equal((await unspent(state.contracts.revealed.address)).length, 2, "the silent and the self wins wait");

// ---- self-claim: the page builds the claim from the salt in the browser; no signature, straight to a node
mine = await api("casts?address=" + player);
const selfLine = mine.lines.find((l) => l.saltHash === saltHashOf(self));
const selfBox = (await api("box/" + selfLine.revealedBox)).box;
const claimArgs = { height: node.height, box: selfBox, salt: self, prize: prizeOf(selfLine.secret, self, bait), claimFee: state.rules.claimFee, player, house: state.house };
const cheat = claimTx({ ...claimArgs, salt: misses[0] });
assert.notEqual((await fetch(`${node.url}/transactions`, { method: "POST", body: JSON.stringify(cheat) })).status, 200, "claim with someone else's salt");
const beforeSelf = await balance(player);
const sc = await fetch(`${node.url}/transactions`, { method: "POST", body: JSON.stringify(claimTx(claimArgs)) });
assert.equal(sc.status, 200, JSON.stringify(await sc.json()));
node.mine();
assert.equal(await balance(player) - beforeSelf, claimArgs.prize - state.rules.claimFee);

// ---- a fake Revealed box (anyone can pay into the address) is left alone, not retried every run
const fakeRegs = { R4: SColl(SByte, new Uint8Array(32)).toHex(), R5: SInt(node.height).toHex(), R6: SSigmaProp(SGroupElement(pkOf(player))).toHex(),
  R7: SColl(SByte, Buffer.from(saltHashOf(misses[0]), "hex")).toHex(), R8: SLong(bait).toHex() };
const fake = new TransactionBuilder(node.height).from(await unspent(player)).to(new OutputBuilder(1_000_000n, state.contracts.revealed.address).setAdditionalRegisters(fakeRegs))
  .sendChangeTo(player).payFee(1_100_000n).build().toEIP12Object();
assert.ok((await submit(fake)).ok);
node.mine();
r = await run();
assert.equal(r.code, 0, r.out);
await run(); // reconcile: the self-claimed line becomes 'won'
mine = await api("casts?address=" + player);
const byHash = Object.fromEntries(mine.lines.map((l) => [l.saltHash, l]));
assert.equal(byHash[saltHashOf(wins[2])].ending, "won");
assert.equal(byHash[saltHashOf(self)].ending, "won", "self-claim recorded");
assert.equal(byHash[saltHashOf(misses[0])].ending, "lost");
assert.equal(byHash[saltHashOf(silent)].ending, null);
assert.ok(byHash[saltHashOf(silent)].secret, "secret public once revealed");
const castEnd1 = byHash[saltHashOf(silent)].castEnd;

// ---- server down past revealEnd: the player takes the whole line (its top prize)
const salt2 = newSalt();
await place(salt2);
const dust = (await unspent(game)).length;
assert.ok(dust > 1, "sweeps left small boxes in the game account");
r = await run();
assert.match(r.out, /match: 1 baits/);
node.mine();
const left = await unspent(game);
assert.ok(left.length < dust && left.filter((b) => Number(b.value) < 1e9).length <= 1, `the match merged the ${dust} game boxes' dust into its change`);
mine = await api("casts?address=" + player);
const line2 = mine.lines.find((l) => l.saltHash === saltHashOf(salt2));
const castBox2 = (await api("box/" + line2.castBox)).box;
assert.ok(!(await submit(spendTx({ height: node.height, box: castBox2, to: player }))).ok, "take-all before revealEnd");
node.height = line2.castEnd + 30 + 1; // nobody revealed (cron down); HEIGHT of the next block > revealEnd
await run(); // the house is back too late to reveal: the operator gets a mail
assert.match(readFileSync(`${tmp}/outbox.txt`, "utf8"), /Subject: ErgoFishing: 1 lines not revealed/);
// a reveal recorded but never landed (rows go in before the submit): the page must not see it, or TAKE ALL would hide
{ const w = new DatabaseSync(dbFile);
  w.prepare("UPDATE casts SET revealTx = ?, revealedBox = ? WHERE castBox = ?").run("ef".repeat(32), "fe".repeat(32), line2.castBox); w.close(); }
const seen2 = (await api("casts?address=" + player)).lines.find((l) => l.castBox === line2.castBox);
assert.ok(seen2.revealTx === null && seen2.revealedBox === null && seen2.secret === null && !seen2.claimPending, JSON.stringify(seen2));
const beforeTake = await balance(player);
const t = await submit(spendTx({ height: node.height, box: castBox2, to: player }));
assert.ok(t.ok, JSON.stringify(t.body));
node.mine();
assert.equal(await balance(player) - beforeTake, topOf(bait) - 1_100_000);

// ---- the silent win: past claimEnd the house takes it
node.height = Math.max(node.height, castEnd1 + 30 + 720 + 1);
r = await run();
assert.match(r.out, /settle: expired/);
node.mine();
await run(); // reconcile: the taken line becomes 'timeout'
mine = await api("casts?address=" + player);
const ends = Object.fromEntries(mine.lines.map((l) => [l.saltHash, l.ending]));
assert.equal(ends[saltHashOf(silent)], "expired");
assert.equal(ends[saltHashOf(salt2)], "timeout");
assert.equal((await api("state")).pond.lines, 0, "no line left in the water");

// ---- a match recorded but never sent (rows go in before the submit): reconcile drops the rows, the bait is matched again
const salt3 = newSalt();
await place(salt3);
const bait3 = (await api("casts?address=" + player)).waiting.find((w) => w.saltHash === saltHashOf(salt3)).boxId;
const ghost = "ab".repeat(32), w = new DatabaseSync(dbFile);
w.prepare(`INSERT INTO casts (castBox, baitBox, player, bait, saltHash, secret, commitment, castEnd, matchTx, createdAt, updatedAt)
  VALUES (?, ?, ?, ?, ?, '00', '00', ?, ?, 'now', 'now')`).run(ghost, bait3, player, bait, saltHashOf(salt3), node.height, "cd".repeat(32));
w.close();
r = await run();
assert.match(r.out, /match: 1 baits/);
assert.equal(db().prepare("SELECT COUNT(*) n FROM casts WHERE castBox = ?").get(ghost).n, 0, "the unsent match's row is gone");
assert.equal(db().prepare("SELECT COUNT(*) n FROM casts WHERE baitBox = ?").get(bait3).n, 1, "the bait got its real line");

// ---- fishing:split: the house funds as equal boxes in the game account, so one match does not lock them all
assert.notEqual((await spark("fishing:split", "--size", "0.5")).code, 0, "boxes under DUST would be merged by the next match");
const houseBoxes = [...(await unspent(game)), ...(await unspent(treasury))].filter((b) => Number(b.value) >= 2_100_000);
const kept = houseBoxes.sort((a, b) => Number(a.value) - Number(b.value))[0].boxId; // pays a reveal fee while the split is pending
r = await spark("fishing:split", "--size", "2", "--max-boxes", "5");
assert.match(r.out, /Split into 5 boxes of 2 ERG/, r.out);
node.mine();
assert.equal((await unspent(game)).filter((b) => Number(b.value) === 2 * ERG).length, 5);
const after = [...(await unspent(game)), ...(await unspent(treasury))].map((b) => b.boxId);
assert.ok(after.includes(kept), "the smallest box that pays a reveal fee stays out of the split");
assert.ok(houseBoxes.every((b) => b.boxId === kept || !after.includes(b.boxId)), "every other house box went in");
assert.match((await spark("fishing:split", "--size", "2", "--if-below", "5")).out, /\d+ boxes hold 2 ERG \(>= 5\): nothing to do/);

node.close();
console.log("e2e ok: match, salt rules, cancel, reveal at castEnd, claim, self-claim, fake box, sweep, take-all, late-reveal mail, expiry, unsent match, unlanded reveal, split");
process.exit(0);
