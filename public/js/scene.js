// The fishing scene: a 320x180 pixel canvas (scaled up by CSS, image-rendering: pixelated), drawn at 12 fps for a
// chunky retro feel. Sunset sky, a pier with the angler, fish swimming, a crab and a bubbling clam on the bottom, the bobber. cast() throws the line, reel(kind)
// makes the bobber bite and pulls up the catch (a boot on a miss). mode(m) follows the player between those: "rest" (no
// line out: rod up, bobber hanging), "wait" (bobber afloat), "nibble" (the line is about to be opened: it twitches).
// Every sprite (fish, baits, angler, pier, bobber, crab, clam, weeds, rocks, boot, clouds) comes from sprites.js (AI sheets,
// see bin/sprites.py); the sky, the sun, the pines and the water are drawn here. PICO-8 palette.
import { PAL as P, SPR } from "./sprites.js"; // P: 32-colour PICO-8 palette (base keys k n p g o d l w r y Y G b v i s)
const W = 320, H = 180, SEA = 96; // water line

// the crab scuttles sideways on the sand (two leg frames); the clam opens and lets out oxygen bubbles
const CRAB = [SPR.crab.rows, SPR.crab2.rows], CLAM_SHUT = SPR.clam.rows, CLAM_OPEN = SPR.clamOpen.rows, BOB = SPR.bobber.rows;
// rows2: the second swim frame
export const KINDS = {
  ro: { rows: SPR.ro.rows, rows2: SPR.ro2.rows, name: "Perch" },
  chep: { rows: SPR.chep.rows, rows2: SPR.chep2.rows, name: "Carp" },
  hoi: { rows: SPR.hoi.rows, rows2: SPR.hoi2.rows, name: "Salmon" },
  rong: { rows: SPR.rong.rows, rows2: SPR.rong2.rows, name: "Dragon Fish" },
  ung: { rows: SPR.ung.rows, name: "Old boot" },
  giun: { rows: SPR.giun.rows, name: "Earthworm" },
  tep: { rows: SPR.tep.rows, name: "Silver Shrimp" },
  de: { rows: SPR.de.rows, name: "Cricket" },
  than: { rows: SPR.than.rows, name: "Magic Bait" },
};
const size = (rows) => [Math.max(...rows.map((r) => r.length)), rows.length];

// sway(j): extra x offset of row j (weeds bending)
function sprite(ctx, rows, x, y, map = {}, flip = false, sway = null) {
  const w = Math.max(...rows.map((r) => r.length));
  rows.forEach((row, j) => {
    const dx = sway ? sway(j) : 0;
    for (let i = 0; i < row.length; i++) {
      const c = row[i];
      if (c === ".") continue;
      ctx.fillStyle = P[map[c] ?? c];
      ctx.fillRect(Math.round(x + dx + (flip ? w - 1 - i : i)), Math.round(y + j), 1, 1);
    }
  });
}

/** A sprite as a PNG data URL, `scale` px per pixel: for the fish guide and the catch list. */
export function spriteURL(kind, scale = 4) {
  const k = KINDS[kind], [w, h] = size(k.rows);
  const c = document.createElement("canvas");
  c.width = w * scale; c.height = h * scale;
  const ctx = c.getContext("2d");
  ctx.scale(scale, scale);
  sprite(ctx, k.rows, 0, 0);
  return c.toDataURL();
}

// seeded random, so the scenery is the same on every load
let seed = 7;
const rnd = () => (seed = (seed * 16807) % 2147483647) / 2147483647;

export function createScene(canvas) {
  const ctx = canvas.getContext("2d");
  canvas.width = W; canvas.height = H;
  const still = matchMedia("(prefers-reduced-motion: reduce)").matches;
  const stars = Array.from({ length: 24 }, () => [Math.floor(rnd() * W), Math.floor(rnd() * 30)]);
  const clouds = [[30, 10], [150, 24], [250, 6]];
  const weeds = [12, 64, 122, 196, 258, 300], rocks = [40, 168, 236];
  // fewer, bigger fish than before; each swims within the water above the bottom
  const kinds = ["ro", "ro", "chep", "chep", "hoi", "hoi", "rong"];
  const fish = kinds.map((k, n) => {
    const h = KINDS[k].rows.length;
    return { k, x: rnd() * W, y: SEA + 16 + rnd() * (H - SEA - 30 - h), v: (0.4 + rnd() * 0.6) * (n % 2 ? 1 : -1), ph: rnd() * 6 };
  });
  // the angler's pose: rest (line in, bobber hanging), wait (rod raised, line out), pull (bite and reel)
  const ANG = { x: 54, y: SEA - 11 }; // the stool on the pier deck (top at SEA - 12)
  const crab = { x: 160, v: 0.6 }, clamX = 26, bubbles = [];
  const rod = { x: 0, y: 0 };        // rod tip of the current pose, set every frame
  const spot = { x: 214, y: SEA + 2 }; // where the bobber rests
  let t = 0, act = { kind: "idle", t: 0 }, catchKind = null, onDone = null, mode = "rest", filled = false;
  const splashing = [];

  // the sun and the pines, fixed: the sun sits half below the horizon like on the banner
  const SUN = { x: 236, y: SEA - 4, r: 24 };
  const pines = [];
  for (let x = -4; x < W + 8; x += 5 + Math.floor(rnd() * 5)) if (x < SUN.x - SUN.r - 6 || x > SUN.x + SUN.r + 8) pines.push([x, 7 + Math.floor(rnd() * 12)]);

  function sky() {
    // sunset bands, top to bottom, each dithered into the next
    const bands = [["n", 20], ["2", 16], ["p", 16], ["8", 14], ["i", 12], ["E", 10], ["F", SEA]];
    let y0 = 0;
    bands.forEach(([c, h], n) => {
      ctx.fillStyle = P[c]; ctx.fillRect(0, y0, W, h);
      const next = bands[n + 1];
      if (next) {
        ctx.fillStyle = P[next[0]];
        for (let y = y0 + h - 4; y < y0 + h; y++) for (let x = (y % 2); x < W; x += 2) if (y >= y0 + h - 2 || x % 4 < 2) ctx.fillRect(x, y, 1, 1);
      }
      y0 += h;
    });
    ctx.fillStyle = P.w; for (const [x, y] of stars) if ((x + Math.floor(t / 6)) % 5) ctx.fillRect(x, y, 1, 1);
    // striped sun: yellow on top to orange at the bottom, the sky showing through gaps that widen downwards
    for (let dy = -SUN.r; dy < SEA - SUN.y; dy++) {
      const y = SUN.y + dy, hw = Math.floor(Math.sqrt(SUN.r * SUN.r - dy * dy));
      if (dy > -17 && (dy + 17) % 5 < Math.min(3, 1 + Math.floor((dy + 17) / 6))) continue; // a gap, wider lower down
      ctx.fillStyle = P[dy < -14 ? "Y" : dy < -4 ? "y" : "9"];
      ctx.fillRect(SUN.x - hw, y, hw * 2, 1);
    }
    // clouds drifting
    for (const [cx, cy] of clouds) sprite(ctx, SPR.cloud.rows, ((cx + t * 0.15) % (W + 60)) - 40, cy);
    // pine treeline on the horizon
    ctx.fillStyle = P["1"];
    ctx.fillRect(0, SEA - 3, W, 3);
    // each pine: tiers of needles, every tier a little wider than the one above
    for (const [px, h] of pines) for (let j = 0; j < h; j++) { const hw = Math.max(0, Math.floor(j / 4) + (j % 4) - 1); ctx.fillRect(px - hw, SEA - h + j, hw * 2 + 1, 1); }
  }

  function water() {
    const LAKE = 12; // the lake's surface band: the sky mirrored, then the bright waterline
    ctx.fillStyle = P.p; ctx.fillRect(0, SEA, W, LAKE);
    ctx.fillStyle = P["2"]; for (let y = SEA + 1; y < SEA + LAKE; y += 3) for (let x = (y % 2) * 3; x < W; x += 6) ctx.fillRect(x, y, 3, 1);
    // sun glitter: striped, shrinking and shimmering with depth
    for (let y = SEA; y < SEA + LAKE; y += 2) {
      const w = SUN.r * 2 - (y - SEA) * 3, off = Math.round(Math.sin(t / 3 + y) * 2);
      ctx.fillStyle = P[(y - SEA) % 4 ? "y" : "Y"]; ctx.fillRect(SUN.x - w / 2 + off, y, w, 1);
    }
    // wave crests
    ctx.fillStyle = P.F;
    for (let x = 0; x < W; x += 14) { const y = SEA + 2 + ((Math.floor(x / 14) + Math.floor(t / 4)) % 3) * 3; ctx.fillRect((x + Math.floor(t / 2)) % W, y, 4, 1); }
    ctx.fillStyle = P.b; ctx.fillRect(0, SEA + LAKE, W, 1);
    ctx.fillStyle = P.C; ctx.fillRect(0, SEA + LAKE + 1, W, 1);
    // under water: deep blue, light rays slanting down from the sun
    ctx.fillStyle = P.n; ctx.fillRect(0, SEA + LAKE + 2, W, H - SEA - LAKE - 2);
    ctx.fillStyle = P.C;
    for (let k = 0; k < 6; k++) {
      const x0 = SUN.x - 70 + k * 26 + Math.round(Math.sin(t / 20 + k) * 3);
      for (let y = SEA + LAKE + 2; y < H - 20; y++) if ((y + k) % 3 === 0) { const x = x0 + Math.round((y - SEA) * (k - 2.5) / 6); if ((x + y) % 2) ctx.fillRect(x, y, 2, 1); }
    }
    // a sandy bottom with pebbles
    ctx.fillStyle = P.y; ctx.fillRect(0, H - 4, W, 4);
    ctx.fillStyle = P.o; for (let x = 0; x < W; x += 3) ctx.fillRect(x + (x % 7 === 0 ? 1 : 0), H - 4 + (x % 2) * 2, 1, 1);
    ctx.fillStyle = P.d; for (let x = 5; x < W; x += 11) ctx.fillRect(x, H - 3, 2, 1);
    // weeds swaying (more at the tips), rocks on the sand
    const [, wh] = size(SPR.weed.rows), [, rh] = size(SPR.rock.rows);
    for (const x of weeds) sprite(ctx, SPR.weed.rows, x, H - 2 - wh, {}, false, (j) => Math.round(Math.sin(t / 5 + x) * 1.5 * (1 - j / wh)));
    for (const x of rocks) sprite(ctx, SPR.rock.rows, x, H - 2 - rh);
    // an old boot someone reeled in once, half sunk in the sand between the weeds
    sprite(ctx, SPR.ungSmall.rows, 94, H - 1 - SPR.ungSmall.rows.length);
  }

  function pier() {
    // the AI pier is 142 px long: shifted left so about 120 px show; its deck top sits at SEA - 12
    sprite(ctx, SPR.pier.rows, -20, SEA - 12);
  }
  // on the deck beside the angler: the tackle box on the left, the bucket on the right (a fish tail in it once something is caught)
  function gear() {
    const deck = ANG.y, box = SPR.tackle.rows, bucket = (filled ? SPR.bucketFish : SPR.bucket).rows;
    sprite(ctx, box, ANG.x - box[0].length - 2, deck - box.length);
    sprite(ctx, bucket, ANG.x + 30, deck - bucket.length); // past the hanging bobber
  }
  // water splashes: 4 frames, 3 ticks each, bottom on the water line, centred on x
  const SPLASH = [SPR.splash1.rows, SPR.splash2.rows, SPR.splash3.rows, SPR.splash4.rows];
  function splashes() {
    for (let n = splashing.length - 1; n >= 0; n--) {
      const f = Math.floor((t - splashing[n].t0) / 3);
      if (f >= SPLASH.length) { splashing.splice(n, 1); continue; }
      const rows = SPLASH[f], [w, h] = size(rows);
      sprite(ctx, rows, splashing[n].x - w / 2, SEA + 3 - h);
    }
  }
  const splash = (x) => splashing.push({ x, t0: t });
  function angler(pose) {
    const s = SPR[pose], [, h] = size(s.rows), x = ANG.x, y = ANG.y - h;
    sprite(ctx, s.rows, x, y);
    rod.x = x + s.tip[0]; rod.y = y + s.tip[1];
  }

  function line(bx, by, sag) {
    ctx.fillStyle = P.w;
    for (let i = 0; i <= 60; i++) {
      const u = i / 60, x = rod.x + (bx - rod.x) * u, y = rod.y + (by - rod.y) * u + Math.sin(u * Math.PI) * sag;
      ctx.fillRect(Math.round(x), Math.round(y), 1, 1);
    }
  }
  function bobber(x, y) { sprite(ctx, BOB, x - 2, y - BOB.length + 2); }
  function ripple(x, y, r) {
    ctx.fillStyle = P.w;
    for (let a = 0; a < 16; a++) ctx.fillRect(Math.round(x + Math.cos(a / 16 * 6.283) * r), Math.round(y + Math.sin(a / 16 * 6.283) * r / 3), 1, 1);
  }

  function bottom() {
    // crab: walks a while, stops a while, turns at the ends; legs move only while walking
    const walking = t % 90 < 60;
    if (walking) { crab.x += crab.v; if (crab.x < 110 || crab.x > W - 18) crab.v = -crab.v; }
    sprite(ctx, CRAB[walking ? Math.floor(t / 2) % 2 : 0], crab.x, H - 2 - CRAB[0].length);
    // clam: open for a moment every 6 s, a bubble every few frames while open
    const open = t % 72 < 30, rows = open ? CLAM_OPEN : CLAM_SHUT;
    sprite(ctx, rows, clamX + (CLAM_SHUT[0].length - rows[0].length) / 2, H - 2 - rows.length);
    if (open && t % 5 === 0) bubbles.push({ x: clamX + 7, y: H - 12, r: rnd() < 0.4 ? 2 : 1, ph: rnd() * 6 });
    for (let n = bubbles.length - 1; n >= 0; n--) {
      const b = bubbles[n];
      b.y -= 0.8;
      if (b.y < SEA + 4) { bubbles.splice(n, 1); continue; } // pops at the surface
      const x = Math.round(b.x + Math.sin(b.y / 6 + b.ph) * 2), y = Math.round(b.y);
      ctx.fillStyle = P.w;
      if (b.r === 1) ctx.fillRect(x, y, 1, 1);
      else { ctx.fillRect(x, y - 1, 1, 1); ctx.fillRect(x, y + 1, 1, 1); ctx.fillRect(x - 1, y, 1, 1); ctx.fillRect(x + 1, y, 1, 1); }
    }
  }

  function swimmers() {
    for (const f of fish) {
      f.x += f.v; if (f.x > W + 20) f.x = -20; if (f.x < -20) f.x = W + 20;
      // two swim frames, centred on each other (they differ by a pixel or two)
      const k = KINDS[f.k], rows = Math.floor(t / 4 + f.ph) % 2 ? k.rows2 : k.rows, [w, h] = size(rows), [w0, h0] = size(k.rows);
      sprite(ctx, rows, f.x - (w - w0) / 2, f.y - (h - h0) / 2 + Math.sin(t / 4 + f.ph) * 1.5, {}, f.v < 0);
    }
  }

  function frame() {
    t++;
    const a = act; a.t++;
    const resting = a.kind === "idle" && mode === "rest";
    sky(); water(); bottom(); swimmers(); pier(); gear();
    angler(resting ? "rest" : a.kind === "bite" || a.kind === "reel" ? "pull" : "wait");
    if (resting) { // line reeled in: the bobber swings under the raised rod tip
      const sw = Math.round(Math.sin(t / 5) * 2);
      line(rod.x + sw, rod.y + 8, 0); bobber(rod.x + sw, rod.y + 10);
    } else if (a.kind === "idle") {
      // afloat; while nibbling, a short twitch every second and a half
      const nib = mode === "nibble" && t % 18 < 4, by = spot.y + (nib ? (t % 2 ? 2 : 1) : Math.round(Math.sin(t / 3)));
      line(spot.x, by, nib ? 7 : 10); bobber(spot.x, by);
      if (t % 24 < 8 || nib) ripple(spot.x, spot.y + 1, 3 + (t % 24) / 2);
    } else if (a.kind === "cast") { // the bobber flies from the rod tip to its spot
      const u = Math.min(1, a.t / 14), x = rod.x + (spot.x - rod.x) * u, y = rod.y + (spot.y - rod.y) * u - Math.sin(u * Math.PI) * 40;
      line(x, y, 4 * u); bobber(Math.round(x), Math.round(y));
      if (a.t === 14) splash(spot.x); // the bobber lands
      if (u === 1) { ripple(spot.x, spot.y, 6); if (a.t > 20) done(); }
    } else if (a.kind === "bite") { // bobber dips hard
      const dip = a.t % 4 < 2 ? 4 : 0;
      line(spot.x, spot.y + dip, 6); bobber(spot.x, spot.y + dip); ripple(spot.x, spot.y + 1, 5 + (a.t % 6));
      if (a.t === 1) splash(spot.x); // it goes under
      if (a.t > 16) { act = { kind: "reel", t: 0 }; splash(spot.x); } // the catch leaves the water
    } else if (a.kind === "reel") { // the catch arcs from the water up to the angler
      const u = Math.min(1, a.t / 16), k = KINDS[catchKind];
      const x = spot.x + (rod.x - spot.x) * u, y = spot.y + (rod.y + 4 - spot.y) * u - Math.sin(u * Math.PI) * 30;
      line(x, y, 0);
      sprite(ctx, k.rows, x - 4, y, {}, true); // hangs from the line, out to the right of the angler
      if (u === 1 && a.t > 34) { if (catchKind !== "ung") filled = true; done(); }
      if (u === 1 && catchKind === "rong") sparkle(x, y); // the dragon shines
    }
    splashes();
  }
  function sparkle(x, y) {
    ctx.fillStyle = t % 2 ? P.Y : P.w;
    for (let i = 0; i < 6; i++) { const a = t / 2 + i; ctx.fillRect(Math.round(x + Math.cos(a) * 14), Math.round(y + 4 + Math.sin(a) * 10), 1, 1); }
  }
  function done() { act = { kind: "idle", t: 0 }; const f = onDone; onDone = null; f?.(); }

  let last = 0;
  (function loop(now) {
    if (now - last > 83) { last = now; frame(); } // 12 fps
    if (!still) requestAnimationFrame(loop);
  })(0);
  if (still) frame();

  return {
    /** what the scene shows between cast and reel: "rest", "wait" or "nibble" */
    mode: (m) => { mode = m; if (still) frame(); },
    /** throw the line; resolves when the bobber lands */
    cast: () => new Promise((ok) => { act = { kind: "cast", t: 0 }; onDone = ok; if (still) { frame(); done(); } }),
    /** a bite, then the catch (a KINDS key) pulled up; resolves when the scene is back to idle */
    reel: (kind) => new Promise((ok) => { catchKind = KINDS[kind] ? kind : "ung"; act = { kind: "bite", t: 0 }; onDone = ok; if (still) { frame(); done(); } }),
  };
}
