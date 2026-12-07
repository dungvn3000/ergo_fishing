// Sounds synthesized with Web Audio: no audio files to load.
// Browsers start an AudioContext suspended until a user gesture: call unlock() from a click handler.
let ctx;
const ac = () => (ctx ??= new AudioContext());
export const unlock = () => ac().resume();
export const state = () => ctx?.state ?? 'none';
// any click/key on the page unlocks audio, so a result that arrives later (e.g. after a reload while waiting) can play
for (const ev of ['pointerdown', 'keydown']) addEventListener(ev, unlock, { capture: true });

/** Play sfx[name] once the context runs; skipped (not queued) if the browser still blocks audio, so it never plays late. */
export async function play(name) {
    const c = ac();
    if (c.state !== 'running') await Promise.race([c.resume(), new Promise((r) => setTimeout(r, 300))]);
    if (c.state === 'running') sfx[name]();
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

export const sfx = {
    // the line goes out: the rod whips, the reel ratchets while the bobber flies, then it plops in (the scene lands it at ~1.15 s)
    cast() {
        whoosh(0, 0.35, 300, 2400, 0.6);
        for (let i = 0; i < 14; i++) click(0.12 + i * 0.065, 3500, 0.012, 0.25 * (1 - i / 20));
        tone(700, 1.15, 0.18, { gain: 0.3, to: 160 });
        whoosh(1.15, 0.25, 1200, 400, 0.35);
    },
    // waiting for a bite: the bobber dips, a quiet water plip, a little different each time
    wait() {
        const f = 480 + Math.random() * 160;
        tone(f, 0, 0.09, { gain: 0.07, to: f * 1.6 });
        whoosh(0.02, 0.3, 700, 250, 0.08);
    },
    // the bobber twitches, a bite is coming: two quick jerks on the water over a low heartbeat
    nibble() {
        tone(70, 0, 0.14, { gain: 0.35, to: 50 });
        tone(65, 0.2, 0.12, { gain: 0.25, to: 45 });
        tone(620, 0.02, 0.05, { gain: 0.06, to: 900 });
        tone(680, 0.17, 0.05, { gain: 0.06, to: 1000 });
        whoosh(0.03, 0.18, 900, 400, 0.07);
    },
    win() {
        [523, 659, 784, 1047].forEach((f, i) => tone(f, 0.35 + i * 0.1, 0.35, { type: 'triangle', gain: 0.15 }));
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
