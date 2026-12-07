// Sounds: most synthesized with Web Audio, a few recorded (public/audio).
// Browsers start an AudioContext suspended until a user gesture: call unlock() from a click handler.
let ctx;
const ac = () => (ctx ??= new AudioContext());
// recorded sounds (Pixabay, free licence: see public/audio/README.md), decoded once on the first click so they play on time
const files = {};
const file = (name) => (files[name] ??= fetch(new URL(`../audio/${name}.mp3`, import.meta.url)).then((r) => r.arrayBuffer()).then((b) => ac().decodeAudioData(b)));
const preload = () => ['lake', 'reel', 'pull', 'whoosh', 'thrash'].forEach((n) => file(n).catch(() => delete files[n]));
export const unlock = () => { preload(); return ac().resume(); };
export const state = () => ctx?.state ?? 'none';
// any click/key on the page unlocks audio, so a result that arrives later (e.g. after a reload while waiting) can play
for (const ev of ['pointerdown', 'keydown']) addEventListener(ev, unlock, { capture: true });

// a decoded file starts at `at` seconds from now; returns the source (to stop a loop)
function sample(buf, { at = 0, gain = 1, loop = false } = {}) {
    const c = ac(), src = c.createBufferSource(), g = c.createGain();
    src.buffer = buf;
    g.gain.value = gain;
    if (loop) { src.loop = true; src.loopStart = 0.05; src.loopEnd = buf.duration - 0.05; } // skip the mp3 encoder padding at both ends
    src.connect(g).connect(c.destination);
    src.start(c.currentTime + at);
    return { src, g };
}

/** The lake in the background while a line is out: ambience(true) starts it once the context runs, ambience(false) fades it out. */
let lake = null, lakeOn = false;
export async function ambience(on) {
    lakeOn = on;
    if (on && !lake && ctx?.state === 'running') {
        lake = 'loading';
        const buf = await file('lake').catch(() => null);
        lake = buf && lakeOn ? sample(buf, { loop: true }) : null; // not if turned off while it loaded
    } else if (!on && lake && lake !== 'loading') {
        const { src, g } = lake, t = ac().currentTime;
        g.gain.setValueAtTime(g.gain.value, t);
        g.gain.linearRampToValueAtTime(0, t + 1);
        src.stop(t + 1);
        lake = null;
    }
}

/** Play sfx[name] once the context runs; skipped (not queued) if the browser still blocks audio, so it never plays late. */
export async function play(name) {
    // no click on the page yet (e.g. a result arriving after a reload): creating the context would only get a Chrome warning
    if (!ctx && navigator.userActivation && !navigator.userActivation.hasBeenActive) return console.warn('[fishing] audio blocked until you click the page');
    const c = ac();
    if (c.state !== 'running') await Promise.race([c.resume(), new Promise((r) => setTimeout(r, 300))]);
    if (c.state === 'running') await sfx[name]();
    else console.warn('[fishing] audio blocked until you click the page');
}

function tone(freq, at, dur, { type = 'sine', gain = 0.2, to } = {}) {
    const c = ac(), o = c.createOscillator(), g = c.createGain(), t = c.currentTime + at;
    o.type = type;
    o.frequency.setValueAtTime(freq, t);
    if (to) o.frequency.exponentialRampToValueAtTime(to, t + dur);
    g.gain.setValueAtTime(gain, t);
    g.gain.exponentialRampToValueAtTime(0.0001, t + dur);
    o.connect(g).connect(c.destination);
    o.start(t);
    o.stop(t + dur);
}

// filtered noise whose band slides from one frequency to another: the swish of the rod, the splash of the bobber
function whoosh(at, dur, from, to, gain) {
    const c = ac(), t = c.currentTime + at, n = Math.ceil(c.sampleRate * dur);
    const buf = c.createBuffer(1, n, c.sampleRate), data = buf.getChannelData(0);
    for (let i = 0; i < n; i++) data[i] = (Math.random() * 2 - 1) * Math.sin(Math.PI * i / n);
    const src = c.createBufferSource(), f = c.createBiquadFilter(), g = c.createGain();
    src.buffer = buf;
    f.type = 'bandpass';
    f.Q.value = 1.2;
    f.frequency.setValueAtTime(from, t);
    f.frequency.exponentialRampToValueAtTime(to, t + dur);
    g.gain.value = gain;
    src.connect(f).connect(g).connect(c.destination);
    src.start(t);
}

// a very short burst of filtered noise: the metal "click" of a strike
function click(at, freq, dur, gain) {
    const c = ac(), t = c.currentTime + at, n = Math.ceil(c.sampleRate * dur);
    const buf = c.createBuffer(1, n, c.sampleRate), data = buf.getChannelData(0);
    for (let i = 0; i < n; i++) data[i] = (Math.random() * 2 - 1) * (1 - i / n) ** 3;
    const src = c.createBufferSource(), f = c.createBiquadFilter(), g = c.createGain();
    src.buffer = buf;
    f.type = 'bandpass';
    f.frequency.value = freq;
    f.Q.value = 0.8;
    g.gain.value = gain;
    src.connect(f).connect(g).connect(c.destination);
    src.start(t);
}

// the fish thrashing on the line: loops from the catch until the catch dialog closes (claim or close)
let thrashing = null;
export function stopThrash() {
    if (!thrashing) return;
    const { src, g } = thrashing, t = ac().currentTime;
    g.gain.setValueAtTime(g.gain.value, t);
    g.gain.linearRampToValueAtTime(0, t + 0.3);
    src.stop(t + 0.3);
    thrashing = null;
}

export const sfx = {
    // the line goes out: the rod whooshes, then the bobber plops in (the scene lands it at ~1.15 s)
    async cast() {
        sample(await file('whoosh'));
        tone(700, 1.15, 0.18, { gain: 0.3, to: 160 });
        whoosh(1.15, 0.25, 1200, 400, 0.35);
    },
    // the bobber twitches, a bite is coming: the reel ticks out a little line
    async nibble() { sample(await file('reel')); },
    // a fish: the reel pulls it in, it breaks the surface and thrashes (the reel stops, the thrash loops), then the jingle
    async win() {
        const [pull, thrash] = await Promise.all([file('pull'), file('thrash')]);
        const { src, g } = sample(pull), t = ac().currentTime;
        g.gain.setValueAtTime(1, t + 0.9);
        g.gain.linearRampToValueAtTime(0, t + 1.05);
        src.stop(t + 1.05);
        stopThrash();
        thrashing = sample(thrash, { at: 0.9, loop: true, gain: 0.5 });
        [523, 659, 784, 1047].forEach((f, i) => tone(f, 2.0 + i * 0.1, 0.35, { type: 'triangle', gain: 0.15 }));
    },
    // prize collected: one gold coin drops, a single long shimmering "keng"
    claim() {
        click(0, 6000, 0.01, 0.2);
        [1, 2.01, 3.03, 5.1].forEach((m, i) => tone(2200 * m, 0, 1.2 / (1 + i * 0.7), { gain: 0.16 / (1 + i) }));
    },
    lose() {
        tone(392, 0.35, 0.3, { type: 'sawtooth', gain: 0.05 });
        tone(330, 0.62, 0.55, { type: 'sawtooth', gain: 0.05, to: 247 });
    },
};
