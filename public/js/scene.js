// The fishing scene: a 320x180 pixel canvas (scaled up by CSS, image-rendering: pixelated), drawn at 12 fps for a
// chunky retro feel. Sunset sky, a pier with the angler, fish swimming, a crab and a bubbling clam on the bottom, the bobber. cast() throws the line, reel(kind)
// makes the bobber bite and pulls up the catch (a boot on a miss). mode(m) follows the player between those: "rest" (no
// line out: rod up, bobber hanging), "wait" (bobber afloat), "nibble" (the line is about to be opened: it twitches). PICO-8 palette.
const P = {
  k: "#000000", n: "#1d2b53", p: "#7e2553", g: "#008751", o: "#ab5236", d: "#5f574f", l: "#c2c3c7", w: "#fff1e8",
  r: "#ff004d", y: "#ffa300", Y: "#ffec27", G: "#00e436", b: "#29adff", v: "#83769c", i: "#ff77a8", s: "#ffccaa",
};
const W = 320, H = 180, SEA = 96; // water line

// sprites: one string per row, '.' = transparent; a/b/f/e are recoloured per fish kind
const FISH = [
  "....aaaa....",
  "f..aaaaaaa..",
  "ff.aaaaaaea.",
  ".faaaaaaaaaa",
  "ff.bbbbbbba.",
  "f..bbbbbbb..",
  "....aaaa....",
];
const DRAGON = [
  "......Y.Y.Y.....",
  ".....aaaaaaa....",
  "f...aaaaaaaaa...",
  "ff.aaaaaaaaaea..",
  "fffaaaaaaaaaaaaY",
  "ff.bbbbbbbbbbaY.",
  "f...bbbbbbbbb...",
  ".....aaaaaaa....",
  "......Y.Y.......",
];
const BOOT = [
  "..dddd..",
  "..dlld..",
  "..dddd..",
  "..oooo..",
  "..oooo..",
  "..ooooooo.",
  ".ooooooooo",
  ".kkkkkkkkk",
];
// the crab scuttles sideways on the bottom (two leg frames); the clam opens and lets out oxygen bubbles
const CRAB = [[
  "rr.....rr",
  "r.k...k.r",
  ".rrrrrrr.",
  "rrrrrrrrr",
  ".o.o.o.o.",
], [
  "rr.....rr",
  "r.k...k.r",
  ".rrrrrrr.",
  "rrrrrrrrr",
  "o.o.o.o.o",
]];
const CLAM_SHUT = [
  "..vvvvv..",
  ".vlvlvlv.",
  "vvvvvvvvv",
  ".ddddddd.",
];
const CLAM_OPEN = [
  "..vvvvv..",
  ".vlvlvlv.",
  "vvvvvvvvv",
  ".i.....i.",
  ".iiiwiii.",
  "vvvvvvvvv",
  ".ddddddd.",
];
const ANGLER = [
  "....yyyyyy....",
  "...yyyyyyyy...",
  "..YYYYYYYYYY..",
  ".....ssss.....",
  ".....skss.....",
  "......ss......",
  "....rrrrrr....",
  "...rrrrrrrrss.",
  "...rr.rrrr....",
  "...rr.rrrr....",
  "....nnnnnnnnn.",
  "....nnnnnnnnn.",
  "...........nn.",
  "...........kk.",
];
// the four baits, smallest first: earthworm, silver shrimp, cricket, the magic bait
const WORM = [
  "...iii..........",
  "..ippppi........",
  ".ip....pi....ii.",
  ".i......pi..ipki",
  "..........ppp...",
];
const SHRIMP = [
  "..........ll",
  "...sssss.l..",
  "..sswwwssl..",
  ".sswsssswsk.",
  "ss.sssssss..",
  "s...s.s.s...",
  ".ss.........",
];
const CRICKET = [
  "kk..........",
  "..k.......k.",
  "...k....kk..",
  "..ddddddoe..",
  ".doooooooodk",
  ".dooooooood.",
  "..k.k..k.k..",
  ".k..k...k.k.",
];
const MAGIC = [
  "....Y....",
  "..y.Y.y..",
  "...yYy...",
  "YYYYwYYYY",
  "...yYy...",
  "..y.Y.y..",
  "....Y....",
];
export const KINDS = {
  ro: { rows: FISH, map: { a: "g", b: "G", f: "n", e: "k" }, name: "Perch" },
  chep: { rows: FISH, map: { a: "y", b: "Y", f: "o", e: "k" }, name: "Carp" },
  hoi: { rows: FISH, map: { a: "i", b: "s", f: "p", e: "k" }, name: "Salmon" },
  rong: { rows: DRAGON, map: { a: "r", b: "Y", f: "y", e: "k" }, name: "Dragon Fish" },
  ung: { rows: BOOT, map: {}, name: "Old boot" },
  giun: { rows: WORM, map: {}, name: "Earthworm" },
  tep: { rows: SHRIMP, map: {}, name: "Silver Shrimp" },
  de: { rows: CRICKET, map: { k: "l", d: "o", o: "y", e: "k" }, name: "Cricket" },
  than: { rows: MAGIC, map: {}, name: "Magic Bait" },
};

function sprite(ctx, rows, x, y, map = {}, flip = false) {
  const w = Math.max(...rows.map((r) => r.length));
  rows.forEach((row, j) => {
    for (let i = 0; i < row.length; i++) {
      const c = row[i];
      if (c === ".") continue;
      ctx.fillStyle = P[map[c] ?? c];
      ctx.fillRect(Math.round(x + (flip ? w - 1 - i : i)), Math.round(y + j), 1, 1);
    }
  });
}

/** A sprite as a PNG data URL, `scale` px per pixel: for the fish guide and the catch list. */
export function spriteURL(kind, scale = 4) {
  const k = KINDS[kind], w = Math.max(...k.rows.map((r) => r.length)), h = k.rows.length;
  const c = document.createElement("canvas");
  c.width = w * scale; c.height = h * scale;
  const ctx = c.getContext("2d");
  ctx.scale(scale, scale);
  sprite(ctx, k.rows, 0, 0, k.map);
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
  const clouds = [[30, 18, 34], [150, 30, 26], [250, 12, 40]];
  const kinds = ["ro", "ro", "ro", "chep", "chep", "chep", "hoi", "hoi", "rong"];
  const fish = kinds.map((k, n) => ({ k, x: rnd() * W, y: SEA + 22 + rnd() * 56, v: (0.4 + rnd() * 0.6) * (n % 2 ? 1 : -1), ph: rnd() * 6 }));
  const crab = { x: 160, v: 0.6 }, clamX = 26, bubbles = [];
  const rod = { x: 92, y: 52 };      // rod tip: lowered over the water while fishing, raised at rest
  const spot = { x: 214, y: SEA + 2 }; // where the bobber rests
  let t = 0, act = { kind: "idle", t: 0 }, catchKind = null, onDone = null, mode = "rest";

  function sky() {
    // dithered sunset bands
    const bands = ["n", "p", "r", "y", "Y"], bh = 18;
    bands.forEach((c, i) => {
      ctx.fillStyle = P[c]; ctx.fillRect(0, i * bh, W, bh);
      if (i < bands.length - 1) { // checker transition into the next band
        ctx.fillStyle = P[bands[i + 1]];
        for (let x = 0; x < W; x++) for (let y = i * bh + bh - 4; y < i * bh + bh; y++) if ((x + y) % 2 === 0 && y % 4 >= 2) ctx.fillRect(x, y, 1, 1);
      }
    });
    ctx.fillStyle = P.Y; ctx.fillRect(0, 90, W, SEA - 90);
    ctx.fillStyle = P.w; for (const [x, y] of stars) if ((x + Math.floor(t / 6)) % 5) ctx.fillRect(x, y, 1, 1);
    // sun sitting on the horizon
    ctx.fillStyle = P.w;
    for (let dy = -16; dy <= 0; dy++) { const hw = Math.floor(Math.sqrt(16 * 16 - dy * dy)); ctx.fillRect(250 - hw, SEA + dy - 1, hw * 2, 1); }
    // clouds drifting
    ctx.fillStyle = P.i;
    for (const [cx, cy, cw] of clouds) {
      const x = ((cx + t * 0.15) % (W + 60)) - 40;
      ctx.fillRect(x, cy, cw, 3); ctx.fillRect(x + 5, cy - 3, cw - 14, 3); ctx.fillRect(x + 10, cy - 5, cw / 3, 2);
    }
    // far hills
    ctx.fillStyle = P.p;
    for (let x = 0; x < W; x++) { const h = 8 + Math.round(5 * Math.sin(x / 23) + 3 * Math.sin(x / 9)); if (x < 200 || x > 290) ctx.fillRect(x, SEA - h, 1, h); }
  }

  function water() {
    ctx.fillStyle = P.b; ctx.fillRect(0, SEA, W, 14);
    ctx.fillStyle = P.n; ctx.fillRect(0, SEA + 14, W, H - SEA - 14);
    ctx.fillStyle = P.b; // dither from the light surface into the deep
    for (let y = SEA + 14; y < SEA + 26; y++) for (let x = (y % 2); x < W; x += 2) if ((y - SEA) % 3 !== 0 || x % 4 === 0) if (y < SEA + 20 || (x + y) % 4 === 0) ctx.fillRect(x, y, 1, 1);
    // sun glitter on the water
    ctx.fillStyle = P.Y;
    for (let y = SEA + 1; y < SEA + 30; y += 3) { const w = 20 - (y - SEA) / 2; const off = Math.round(Math.sin(t / 3 + y) * 3); ctx.fillRect(250 - w / 2 + off, y, w, 1); }
    // wave crests
    ctx.fillStyle = P.w;
    for (let x = 0; x < W; x += 12) { const y = SEA + 3 + ((Math.floor(x / 12) + Math.floor(t / 4)) % 3) * 3; ctx.fillRect((x + Math.floor(t / 2)) % W, y, 4, 1); }
    // weeds and pebbles on the bottom
    for (let x = 6; x < W; x += 17) {
      ctx.fillStyle = P.g;
      for (let j = 0; j < 10; j++) ctx.fillRect(x + Math.round(Math.sin(t / 5 + j / 2 + x) * 1.5), H - j, 1, 1);
      ctx.fillStyle = P.d; ctx.fillRect(x + 7, H - 2, 3, 2);
    }
  }

  function pier() {
    ctx.fillStyle = P.o; ctx.fillRect(0, SEA - 10, 104, 6);
    ctx.fillStyle = P.k; for (let x = 0; x < 104; x += 8) ctx.fillRect(x, SEA - 10, 1, 6);
    ctx.fillRect(0, SEA - 4, 104, 1);
    for (const x of [8, 48, 96]) { ctx.fillStyle = P.o; ctx.fillRect(x, SEA - 4, 4, 28); ctx.fillStyle = P.k; ctx.fillRect(x + 3, SEA - 4, 1, 28); }
    sprite(ctx, ANGLER, 62, SEA - 24);
    // rod: from the hands to the tip
    ctx.fillStyle = P.o;
    const hx = 73, hy = SEA - 17;
    for (let i = 0; i <= 24; i++) ctx.fillRect(Math.round(hx + (rod.x - hx) * i / 24), Math.round(hy + (rod.y - hy) * i / 24), 1, 1);
  }

  function line(bx, by, sag) {
    ctx.fillStyle = P.w;
    for (let i = 0; i <= 60; i++) {
      const u = i / 60, x = rod.x + (bx - rod.x) * u, y = rod.y + (by - rod.y) * u + Math.sin(u * Math.PI) * sag;
      ctx.fillRect(Math.round(x), Math.round(y), 1, 1);
    }
  }
  function bobber(x, y) {
    ctx.fillStyle = P.r; ctx.fillRect(x - 1, y - 3, 3, 2);
    ctx.fillStyle = P.w; ctx.fillRect(x - 1, y - 1, 3, 2);
    ctx.fillStyle = P.k; ctx.fillRect(x, y - 5, 1, 2);
  }
  function ripple(x, y, r) {
    ctx.fillStyle = P.w;
    for (let a = 0; a < 16; a++) ctx.fillRect(Math.round(x + Math.cos(a / 16 * 6.283) * r), Math.round(y + Math.sin(a / 16 * 6.283) * r / 3), 1, 1);
  }

  function bottom() {
    // crab: walks a while, stops a while, turns at the ends; legs move only while walking
    const walking = t % 90 < 60;
    if (walking) { crab.x += crab.v; if (crab.x < 110 || crab.x > W - 14) crab.v = -crab.v; }
    sprite(ctx, CRAB[walking ? Math.floor(t / 2) % 2 : 0], crab.x, H - 7);
    // clam: open for a moment every 6 s, a bubble every few frames while open
    const open = t % 72 < 30, rows = open ? CLAM_OPEN : CLAM_SHUT;
    sprite(ctx, rows, clamX, H - rows.length - 1);
    if (open && t % 5 === 0) bubbles.push({ x: clamX + 4, y: H - 8, r: rnd() < 0.4 ? 2 : 1, ph: rnd() * 6 });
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
      const k = KINDS[f.k];
      sprite(ctx, k.rows, f.x, f.y + Math.sin(t / 4 + f.ph) * 1.5, k.map, f.v < 0);
    }
  }

  function frame() {
    t++;
    const a = act; a.t++;
    const resting = a.kind === "idle" && mode === "rest";
    rod.x = resting ? 86 : 92; rod.y = resting ? 40 : 52;
    sky(); water(); bottom(); swimmers(); pier();
    if (resting) { // line reeled in: the bobber swings under the raised rod tip
      const sw = Math.round(Math.sin(t / 5) * 2);
      line(rod.x + sw, rod.y + 14, 0); bobber(rod.x + sw, rod.y + 16);
    } else if (a.kind === "idle") {
      // afloat; while nibbling, a short twitch every second and a half
      const nib = mode === "nibble" && t % 18 < 4, by = spot.y + (nib ? (t % 2 ? 2 : 1) : Math.round(Math.sin(t / 3)));
      line(spot.x, by, nib ? 7 : 10); bobber(spot.x, by);
      if (t % 24 < 8 || nib) ripple(spot.x, spot.y + 1, 3 + (t % 24) / 2);
    } else if (a.kind === "cast") { // the bobber flies from the rod tip to its spot
      const u = Math.min(1, a.t / 14), x = rod.x + (spot.x - rod.x) * u, y = rod.y + (spot.y - rod.y) * u - Math.sin(u * Math.PI) * 40;
      line(x, y, 4 * u); bobber(Math.round(x), Math.round(y));
      if (u === 1) { ripple(spot.x, spot.y, 6); if (a.t > 20) done(); }
    } else if (a.kind === "bite") { // bobber dips hard
      const dip = a.t % 4 < 2 ? 4 : 0;
      line(spot.x, spot.y + dip, 6); bobber(spot.x, spot.y + dip); ripple(spot.x, spot.y + 1, 5 + (a.t % 6));
      if (a.t > 16) act = { kind: "reel", t: 0 };
    } else if (a.kind === "reel") { // the catch arcs from the water up to the angler
      const u = Math.min(1, a.t / 16), k = KINDS[catchKind];
      const x = spot.x + (rod.x - spot.x) * u, y = spot.y + (rod.y + 4 - spot.y) * u - Math.sin(u * Math.PI) * 30;
      line(x, y, 0);
      sprite(ctx, k.rows, x - 6, y, k.map, true);
      if (u === 1 && a.t > 34) done();
      if (u === 1 && catchKind === "rong") sparkle(x, y); // the dragon shines
    }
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
