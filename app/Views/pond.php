<!doctype html>
<html lang="en" data-theme="retro">
<head>
    <?= view('_head', [
        'title'       => 'ErgoFishing — pixel fishing on Ergo, learn ErgoScript',
        'description' => 'A pixel fishing game run by ErgoScript smart contracts on Ergo: commit-reveal, eUTXO, open source. A project to learn ErgoScript, not a casino.',
        'path'        => '',
        'jsonld'      => ['@type' => 'VideoGame', 'name' => 'ErgoFishing', 'url' => site_url('/'), 'inLanguage' => 'en',
            'genre' => 'Casual', 'gamePlatform' => 'Web browser', 'applicationCategory' => 'Game', 'operatingSystem' => 'Any',
            'description' => 'A pixel fishing game on the Ergo blockchain, made to learn ErgoScript: 3 public smart contracts, commit-reveal results.'],
    ]) ?>
    <script type="importmap" {csp-script-nonce}>
    {
        "imports": {
            "alpinejs": "<?= asset('js/vendor/alpine.js') ?>",
            "@fleet-sdk/core": "<?= asset('js/vendor/fleet-core.js') ?>",
            "@fleet-sdk/serializer": "<?= asset('js/vendor/fleet-serializer.js') ?>",
            "@fleet-sdk/crypto": "<?= asset('js/vendor/fleet-crypto.js') ?>"
        }
    }
    </script>
</head>
<body class="game">
<noscript><div class="win m-4">ErgoFishing needs JavaScript and the Nautilus wallet.</div></noscript>
<main x-data="pond" x-cloak class="max-w-5xl mx-auto px-3 sm:px-4 py-4 space-y-5">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="logo"><img src="<?= base_url('img/logo.png') ?>" alt="ErgoFishing" width="900" height="292" class="logo-img"></h1>
        <div class="flex items-center gap-2">
            <a href="<?= site_url('about') ?>" class="px-btn px-btn-sm">ABOUT</a>
            <a href="<?= site_url('rules') ?>" class="px-btn px-btn-sm">RULES</a>
            <a href="<?= site_url('stats') ?>" class="px-btn px-btn-sm">STATS</a>
            <button class="px-btn px-btn-sm" @click="toggleMute()" :aria-label="muted ? 'Sound on' : 'Sound off'"><span x-show="!muted"><?= icon('volume', 'w-4 h-4') ?></span><span x-show="muted"><?= icon('volume-off', 'w-4 h-4') ?></span></button>
            <span class="chip" x-text="(s.network || '…').toUpperCase()"></span>
        </div>
    </header>

    <!-- the scene, with the HUD on top -->
    <section class="stage" aria-label="The pond">
        <canvas x-ref="scene" class="scene" role="img" aria-label="A fishing scene at sunset: the angler sits on a wooden pier, fish swim in the pond"></canvas>
        <div class="hud hud-l">
            <div class="hud-k">OPEN 24/7</div>
            <div class="hud-v">BLOCK <span x-text="s.height ?? '…'"></span></div>
            <div class="hud-s">result ~5–7 min after casting</div>
        </div>
        <div class="hud hud-r">
            <div class="hud-k">POND ROOM</div>
            <div class="hud-v"><span x-text="ergShort(s.pond?.room)"></span> ERG</div>
            <div class="hud-s"><span x-text="s.pond?.lines ?? 0"></span> lines fishing</div>
        </div>
        <!-- opens the rod dialog; while a line is out it just says so -->
        <button type="button" class="px-btn px-btn-go stage-cta" :class="address && stage() !== 'rest' && 'stage-cta-top'" @click="$refs.rod.showModal()" :disabled="!!address && stage() !== 'rest'"
            ><span class="bob" x-show="address && stage() !== 'rest'" aria-hidden="true"></span><span x-text="!address ? 'CONNECT WALLET' : stage() === 'rest' ? 'CAST A LINE' : 'FISHING…' + waitText()"></span></button>
        <!-- after a reload the browser keeps sound off until a click on the page: say so while a line is out -->
        <button type="button" class="px-btn px-btn-sm stage-cta" x-show="soundBlocked" x-cloak @click="unlock()"><?= icon('volume', 'w-4 h-4 inline') ?> TAP FOR SOUND</button>
    </section>

    <!-- the catch: congratulations on a fish, comfort on a boot; one at a time, the next waits until this one closes -->
    <dialog x-ref="catch" class="catch" :class="banner?.win ? 'catch-win' : 'catch-lose'" aria-labelledby="catch-t"
        @close="stopThrash(); banner?.done?.()" @click.self="$refs.catch.close()">
        <button type="button" class="px-btn px-btn-sm catch-x" @click="$refs.catch.close()" aria-label="Close" autofocus><?= icon('x', 'w-4 h-4') ?></button>
        <img :src="banner?.img" alt="" class="banner-img" @load="$el.style.width = $el.naturalWidth * 3 + 'px'">
        <h2 id="catch-t" class="banner-t" x-text="banner?.title"></h2>
        <p class="catch-fish" x-text="banner?.fish"></p>
        <p class="catch-msg" x-text="banner?.msg"></p>
        <p class="banner-s" x-text="banner?.sub"></p>
        <p role="alert" class="rod-err mt-3" x-show="banner && error" x-text="error"></p>
        <!-- the server claims by itself; this sends the claim now through the wallet's node (no signature needed) -->
        <button type="button" class="px-btn px-btn-go mt-4" x-show="banner?.win && canClaim(lineOf(banner.castBox))" :disabled="busy"
            @click="await claim(lineOf(banner.castBox)); if (!error) $refs.catch.close()">CLAIM NOW</button>
    </dialog>

    <div role="alert" class="win win-red flex items-center justify-between gap-3" x-show="error">
        <span class="flex items-center gap-2"><?= icon('alert-triangle', 'w-6 h-6') ?><span x-text="error"></span></span>
        <button class="px-btn px-btn-sm" @click="error = ''" aria-label="Close"><?= icon('x', 'w-4 h-4') ?></button>
    </div>

    <!-- rod: wallet + bait, in a dialog opened from the scene; closes itself once the bait is sent -->
    <dialog x-ref="rod" class="catch rod" aria-labelledby="rod-t" @click.self="$refs.rod.close()">
            <div class="flex items-center justify-between mb-3">
                <h2 id="rod-t" class="rod-t">YOUR ROD</h2>
                <button type="button" class="px-btn px-btn-sm" @click="$refs.rod.close()" aria-label="Close"><?= icon('x', 'w-4 h-4') ?></button>
            </div>
            <p role="alert" class="rod-err" x-show="error" x-text="error"></p>
            <template x-if="!address">
                <div class="space-y-4">
                    <p>Connect your Nautilus wallet to fish. Your bait stays in a box of your own until the house matches it; cancel any time.</p>
                    <button class="px-btn px-btn-go" @click="connect()" :disabled="busy"><?= icon('wallet', 'w-5 h-5') ?> CONNECT WALLET</button>
                </div>
            </template>
            <template x-if="address">
                <form class="space-y-4" @submit.prevent="cast()">
                    <div class="flex items-center justify-between gap-2 text-base opacity-80">
                        <span class="truncate" x-text="address"></span>
                        <button type="button" class="link shrink-0" @click="disconnect()">disconnect</button>
                    </div>
                    <fieldset>
                        <legend class="mb-2">PICK A BAIT: the bigger the bait, the bigger the fish</legend>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                            <template x-for="b in baitList()" :key="b.bait">
                                <button type="button" class="lure" :class="bait === b.bait && 'lure-on'" :disabled="!b.open" @click="bait = b.bait" :aria-pressed="bait === b.bait">
                                    <span class="lure-name" x-text="b.title"></span>
                                    <span class="lure-bait" x-text="fmt(b.bait / 1e9) + ' ERG'"></span>
                                    <img :src="img(b.sprite, 2)" alt="" class="pixel mx-auto my-1 max-h-9 max-w-full">
                                    <span class="lure-v" x-text="'up to ' + fmt(b.top / 1e9) + ' ERG'"></span>
                                    <span class="lure-s" x-show="!b.open">not open</span>
                                </button>
                            </template>
                        </div>
                    </fieldset>
                    <p class="text-base">A big bait still hooks small fish; a small bait cannot catch big ones. Only the Magic Bait (0.5 ERG) can hook the <b class="text-[#ffec27]">Dragon Fish, 5 ERG</b>.</p>
                    <button class="px-btn px-btn-go w-full" :disabled="busy || !s.pond || !bait || stage() !== 'rest'" x-text="stage() === 'rest' ? 'CAST' : 'FISHING… WAIT FOR THE RESULT'"></button>
                    <p class="text-sm opacity-70">Each cast's salt is kept in this browser and only sent to the server once the line is in a block. Do not clear the browser's data while a fish is unclaimed.</p>
                </form>
            </template>
    </dialog>

        <!-- fish guide -->
        <section class="win">
            <h2 class="win-title">FISH TABLE</h2>
            <div class="overflow-x-auto"><table class="w-full guide">
                <thead><tr><th></th><th class="text-left">Fish</th><th class="text-right pl-2">Prize</th>
                    <template x-for="b in guideBaits"><th class="text-right pl-2 leading-tight align-bottom" :title="b.name"><img :src="b.img" :alt="b.name" class="pixel ml-auto mb-1 max-w-none"><span x-text="b.price"></span></th></template></tr></thead>
                <tbody>
                    <template x-for="g in guide">
                        <tr>
                            <td class="w-12 min-w-12"><img :src="g.img" alt="" class="pixel mx-auto max-w-none"></td>
                            <td x-text="g.name"></td>
                            <td class="text-right font-pixel text-xs text-[#ffec27]" x-text="fmt(g.prize / 1e9)"></td>
                            <template x-for="p in g.odds"><td class="text-right pl-2 opacity-80" x-text="p"></td></template>
                        </tr>
                    </template>
                </tbody>
            </table></div>
            <p class="text-sm opacity-70 mt-3">One column per bait: the odds of each fish (—: that bait cannot catch it). Each fish's prize (ERG) is fixed, whatever the bait; no fish means an old boot. RTP 96.5% for every bait. Result = hash(house secret ++ your salt), computed and paid by the contract. If the house does not reveal in time, you take the whole line (the prize of the biggest fish that bait can catch). <a class="link" href="<?= site_url('rules') ?>">Full rules</a></p>
        </section>

    <!-- catch basket -->
    <section class="win" x-show="address">
        <h2 class="win-title">BASKET</h2>
        <p class="opacity-70" x-show="!mine.waiting?.length && !mine.lines?.length">The basket is empty. Cast a line!</p>
        <p class="text-base text-[#ffec27] mb-2" x-show="unsent()">Keep this page open until the result (~5–7 min), or come back within 24 hours: the salt only lives in this
            browser and is only sent while the page is open. If the server never gets it in time, even a winning fish is lost.</p>
        <ul class="basket">
            <template x-for="w in mine.waiting || []" :key="w.boxId">
                <li class="row">
                    <span class="row-ic"><span class="bob"></span></span>
                    <span class="flex-1"><b x-text="baitName(w.bait)"></b> · <span x-text="w.confirmed ? 'bait in a block, waiting for the house to match (2/4)' : 'bait waiting for a block (1/4)'"></span> <span class="blink">▮</span>
                        <a class="link ml-1" :href="tx(w.box.transactionId)" target="_blank" rel="noopener">bait</a></span>
                    <button class="px-btn px-btn-sm" @click="spend(w.box)" :disabled="busy">CANCEL</button>
                </li>
            </template>
            <template x-for="l in mine.lines || []" :key="l.castBox">
                <li class="row">
                    <span class="row-ic"><template x-if="fish(l)"><img :src="img(fish(l), 1)" alt="" class="pixel"></template><template x-if="!fish(l)"><span class="bob"></span></template></span>
                    <span class="flex-1">
                        <b x-text="baitName(l.bait)"></b> · <span x-text="status(l)"></span>
                        <!-- every step's tx, so the player can follow the line on the explorer -->
                        <a class="link ml-1" :href="tx(l.matchTx)" target="_blank" rel="noopener">match</a>
                        <template x-if="l.revealTx"><a class="link ml-1" :href="tx(l.revealTx)" target="_blank" rel="noopener">reveal</a></template>
                        <template x-if="l.endTx"><a class="link ml-1" :href="tx(l.endTx)" target="_blank" rel="noopener" x-text="['lost', 'expired'].includes(l.ending) ? 'sweep' : 'claim'"></a></template>
                    </span>
                    <span class="font-pixel text-xs text-[#ffec27]" x-show="prize(l)" x-text="'+' + fmt(net(prize(l)) / 1e9)" title="after the claim fee"></span>
                    <button class="px-btn px-btn-sm" x-show="canTakeAll(l)" @click="spend({ boxId: l.castBox })" :disabled="busy">TAKE ALL</button>
                    <button class="px-btn px-btn-sm" x-show="canClaim(l)" @click="claim(l)" :disabled="busy" title="Send the claim tx through your wallet's node, no server needed">CLAIM MYSELF</button>
                </li>
            </template>
        </ul>
    </section>

    <?= view('_footer') ?>
</main>

<script type="module" {csp-script-nonce}>
import Alpine from "alpinejs";
import { baitTx, spendTx, claimTx, revealedOf, newSalt, saltHashOf, prizeOf, fishOf, topOf, oddsOf, BAITS, BAIT_NAMES, FISH, UNIT } from "<?= asset('js/fishing-tx.js') ?>";
import { createScene, spriteURL, KINDS } from "<?= asset('js/scene.js') ?>";
import { play, unlock, state, ambience, stopThrash } from "<?= asset('js/sfx.js') ?>";

const store = { get: (k, d) => { try { return JSON.parse(localStorage.getItem(`fishing.${k}`) ?? 'null') ?? d; } catch { return d; } }, set: (k, v) => { try { localStorage.setItem(`fishing.${k}`, JSON.stringify(v)); } catch {} } };
const plain = (o) => JSON.parse(JSON.stringify(o)); // Alpine proxies cannot cross Nautilus' postMessage
// what the catch dialog says: a few lines each, picked at random
const CHEERS = {
    ro: ['A chunky little perch! You know your way around a rod.', 'The perch flaps all over the pier: nice first catch!', 'Small but feisty: a perch for the basket!'],
    chep: ['A golden carp: luck is on your side today!', 'This carp leapt the Dragon Gate and landed in your basket!', 'The rod bends hard: here comes the carp!'],
    hoi: ['A fat salmon! The pond likes you today.', 'A rosy salmon: spoken like a seasoned angler!', 'This salmon swam upstream just to meet you!'],
    rong: ['THE LEGENDARY DRAGON FISH! The whole pond looks up to you.', 'Once in a hundred years: the Dragon Fish took the bait!', 'You just wrote the legend of this pond!'],
};
const COMFORTS = [
    'A fish nibbled the bait and swam off. Cast again!',
    'Every angler reels in a boot sometimes. Next time will be different!',
    'The pond is still full of fish: a little more patience.',
    'This boot must belong to the old fisherman from long ago...',
    'The fish are just taking a nap. Try another cast!',
];
// the catch dialog's big portraits (bin/sprites.py, from resources/sprites/catch.png)
const portrait = (kind) => `<?= base_url('img/catch') ?>/${kind}.png`;
const BAIT_SPRITES = ['giun', 'tep', 'de', 'than']; // scene.js sprites, smallest bait first
const imgs = {};
const img = (m, s = 3) => (imgs[`${m}:${s}`] ??= spriteURL(m, s));

Alpine.data('pond', () => ({
    s: {}, mine: {}, address: '', bait: UNIT, busy: false, error: '', muted: store.get('muted', false), soundBlocked: false, banner: null,
    scene: null, queue: Promise.resolve(), castAt: 0, shown: {}, claimSent: store.get('claimSent', {}), // kept: a reload must not offer the claim again
    // one row per fish, one column per bait: odds from contracts/revealed.es
    // header: the bait's sprite and price (its name in the tooltip), short enough for four columns
    guideBaits: Object.keys(BAITS).map((b, i) => ({ name: BAIT_NAMES[b], price: String(Number(b) / 1e9), img: img(BAIT_SPRITES[i], 1) })),
    guide: FISH.map((f, i) => ({ img: img(f.kind, 1), name: KINDS[f.kind].name, prize: f.prize,
        odds: Object.keys(BAITS).map((b) => { const p = oddsOf(Number(b))[i]; return p ? (p * 100).toFixed(1) + '%' : '—'; }) })),

    async init() {
        this.scene = createScene(this.$refs.scene, { onTwitch: () => state() === 'running' && this.sound('nibble') });
        await this.refresh();
        for (let i = 0; i < 30 && !window.ergoConnector?.nautilus; i++) await new Promise((r) => setTimeout(r, 100));
        if (store.get('connected')) await this.connect();
        setInterval(() => this.refresh(), 20000);
        // the lake plays quietly while a line is out (not muted, not in a background tab), so the player hears it is still fishing
        setInterval(() => {
            const out = !!this.address && this.stage() !== 'rest' && !this.muted && !document.hidden;
            if (out && state() === 'none') unlock().catch(() => {}); // the browser may allow it (sound used here before); if not, the button asks
            this.soundBlocked = out && state() !== 'running';
            ambience(out);
        }, 1000);
        // the browser asks before leaving while a salt has not reached the server yet
        addEventListener('beforeunload', (e) => { if (this.unsent()) e.preventDefault(); });
    },
    img, stopThrash, unlock,
    fmt(x) { return Number(x).toLocaleString('en', { maximumFractionDigits: 4 }); },
    erg(n) { return n == null ? '…' : (Number(n) / 1e9).toLocaleString('en', { maximumFractionDigits: 9 }); },
    ergShort(n) { return n == null ? '…' : (Math.floor(Number(n) / 1e7) / 100).toLocaleString('en', { maximumFractionDigits: 2 }); },
    baitList() {
        return Object.entries(BAITS).map(([b, n]) => ({ bait: Number(b), title: BAIT_NAMES[b], sprite: BAIT_SPRITES[n - 1], top: topOf(Number(b)), open: (this.s.rules?.baits ?? []).includes(Number(b)) }));
    },
    baitName(b) { return `${BAIT_NAMES[b] ?? 'Bait'} ${this.fmt(b / 1e9)} ERG`; },
    tx(id) { return this.s.network === 'testnet' ? `https://testnet.ergoplatform.com/en/transactions/${id}` : `https://ergexplorer.com/transactions/${id}`; },
    toggleMute() { this.muted = !this.muted; store.set('muted', this.muted); if (this.muted) stopThrash(); else unlock(); },
    sound(n) { if (!this.muted) play(n).catch(() => {}); },
    salts() { return store.get('salts', {}); },
    // computed here when this browser has the salt (the server's word only for lines whose salt is elsewhere)
    prize(l) {
        const salt = this.salts()[l.saltHash];
        if (l.secret && salt) return prizeOf(l.secret, salt, l.bait);
        return l.prize ?? null;
    },
    fish(l) { return fishOf(l.bait, this.prize(l)); },
    // what reaches the wallet: the claim fee comes out of the prize
    net(m) { return m > 0 ? m - (this.s.rules?.claimFee ?? 1100000) : 0; },
    // lines whose salt only this browser has: leaving now may cost a win (the server claims only with the salt)
    unsent() {
        const salts = this.salts();
        return (this.mine.waiting ?? []).some((w) => salts[w.saltHash]) || (this.mine.lines ?? []).some((l) => !l.saltKnown && !l.ending && salts[l.saltHash]);
    },
    status(l) {
        const h = this.mine.height ?? this.s.height ?? 0, m = this.prize(l), name = KINDS[this.fish(l)]?.name;
        if (l.ending === 'timeout') return 'the house did not reveal in time: you took the whole box';
        if (l.ending === 'won') return `${name}! paid to your wallet`;
        if (l.ending === 'lost') return 'a miss: you reeled in an old boot';
        if (l.ending === 'expired') return 'claim expired';
        if (l.revealTx && m !== null) return m ? `${name}! on its way to your wallet` : 'a miss: you reeled in an old boot';
        if (l.revealTx) return 'revealed, waiting for the salt';
        if (h > l.castEnd + (this.s.rules?.revealWindow ?? 30)) return 'the house did not reveal in time: you can take the whole box';
        return l.castConfirmed ? 'a fish is nibbling, revealing soon (4/4)' : 'matched, waiting for the line to reach a block (3/4)';
    },
    // a win the server has not paid yet: the player can claim it with the salt kept in this browser, no server needed
    canClaim(l) {
        const claimEnd = l.castEnd + (this.s.rules?.revealWindow ?? 30) + (this.s.rules?.claimWindow ?? 720);
        // not while a claim (ours or the server's) waits in the mempool: a second one would be refused
        return l.revealedBox && !l.ending && !l.claimPending && !this.claimSent[l.castBox] && this.salts()[l.saltHash] && this.prize(l) > 0 && (this.mine.height ?? 0) < claimEnd;
    },
    // one line at a time: a bait waiting, or a line whose result is still unknown (a line past its reveal window does not
    // count: TAKE ALL is the way out of it). castAt covers the moment between sending a bait and the node listing it.
    stage() {
        const h = this.mine.height ?? this.s.height ?? 0, win = this.s.rules?.revealWindow ?? 30;
        const open = (this.mine.lines ?? []).filter((l) => !l.ending && this.prize(l) === null && h <= l.castEnd + win);
        if (open.some((l) => l.castConfirmed && !l.revealTx)) return 'nibble';
        if (open.length || (this.mine.waiting ?? []).length || Date.now() - this.castAt < 120000) return 'wait';
        return 'rest';
    },
    // the step, as in the basket: 1/4 bait waiting for a block, 2/4 bait waiting for the match, 3/4 matched, 4/4 line in a block
    waitText() {
        const h = Math.max(this.mine.height ?? 0, this.s.height ?? 0), win = this.s.rules?.revealWindow ?? 30;
        const line = (this.mine.lines ?? []).find((l) => !l.ending && !l.revealTx && h <= l.castEnd + win);
        const w = (this.mine.waiting ?? [])[0];
        const step = line ? (line.castConfirmed ? 4 : 3) : w ? (w.confirmed ? 2 : 1) : 0;
        return step ? ` (${step}/4)` : '';
    },
    lineOf(castBox) { return (this.mine.lines ?? []).find((l) => l.castBox === castBox) ?? {}; }, // the latest copy: claimPending moves
    canTakeAll(l) { return !l.revealTx && !l.ending && (this.mine.height ?? 0) > l.castEnd + (this.s.rules?.revealWindow ?? 30); },

    // a result seen for the first time: the bobber bites and the catch comes up, one after another
    showCatch(l, m) {
        if (this.shown[l.castBox]) return; // once per line on this page, whatever calls come in
        this.shown[l.castBox] = true;
        const f = fishOf(l.bait, m);
        this.queue = this.queue.then(async () => {
            this.sound(m ? 'win' : 'lose');
            this.scene.caught(f);
            this.scene.mode('rest'); // the line is out of the water: the bobber stops twitching, and its reel tick with it
            const pick = (xs) => xs[Math.floor(Math.random() * xs.length)];
            await new Promise((done) => {
                this.banner = m ? {
                    win: true, castBox: l.castBox, img: portrait(f), title: 'CONGRATS!', fish: `${KINDS[f].name} on the hook!`, msg: pick(CHEERS[f]),
                    sub: `+${this.fmt(this.net(m) / 1e9)} ERG to your wallet (after a ${this.fmt((this.s.rules?.claimFee ?? 1100000) / 1e9)} fee)`, done,
                } : {
                    win: false, img: portrait(f), title: 'SO CLOSE...', fish: 'Just an old boot', msg: pick(COMFORTS),
                    sub: `Lost ${this.baitName(l.bait)}`, done,
                };
                this.$nextTick(() => this.$refs.catch.showModal());
            });
            this.banner = null;
        });
    },

    async api(path, body) {
        const r = await fetch('<?= site_url('api') ?>/' + path, {
            method: body ? 'POST' : 'GET',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: body && JSON.stringify(body),
        });
        const data = await r.json().catch(() => ({ error: `HTTP ${r.status}` }));
        if (!r.ok || data.error) throw Object.assign(new Error(data.error || `HTTP ${r.status}`), { status: r.status });
        return data;
    },
    async run(fn) {
        this.busy = true; this.error = '';
        try { return await fn(); } catch (e) { console.error('[fishing]', e); this.error = e?.message || e?.info || JSON.stringify(e); } finally { this.busy = false; }
    },
    async refresh() {
        try {
            this.s = await this.api('state');
            if (!this.address) return;
            this.mine = await this.api('casts?address=' + encodeURIComponent(this.address));
            // the node lists the new bait (or its line): no need for the grace period any more
            if ((this.mine.waiting ?? []).length || (this.mine.lines ?? []).some((l) => !l.ending && this.prize(l) === null)) this.castAt = 0;
            const salts = this.salts(), seen = store.get('seen', null), first = seen === null, mark = seen ?? {};
            for (const l of this.mine.lines) {
                // salts go to the server only for lines already in a block (it refuses earlier ones): then it claims for you
                if (!l.saltKnown && l.castConfirmed && salts[l.saltHash]) this.api('salt', { salt: salts[l.saltHash] }).catch(() => {});
                const m = this.prize(l);
                // first visit on this browser: old results are marked seen, not replayed
                if (m !== null && !mark[l.castBox]) { mark[l.castBox] = 1; if (!first) this.showCatch(l, m); }
            }
            store.set('seen', mark);
            // after any catch still being reeled in, so the angler does not raise his rod before the fish is up
            this.queue = this.queue.then(() => this.scene.mode(this.stage()));
        } catch (e) { console.warn('[fishing] refresh', e); }
    },
    connect() {
        return this.run(async () => {
            if (!window.ergoConnector?.nautilus) throw new Error('The Nautilus wallet is not installed (browser extension)');
            if (!await ergoConnector.nautilus.connect()) { store.set('connected', false); throw new Error('Nautilus refused to connect'); }
            this.address = await ergo.get_change_address();
            store.set('connected', true);
            await this.refresh();
        });
    },
    async disconnect() {
        try { await window.ergoConnector?.nautilus?.disconnect?.(); } catch {}
        store.set('connected', false); this.address = ''; this.mine = {}; this.scene.mode('rest');
    },
    cast() {
        return this.run(async () => {
            const bait = this.bait;
            if (this.stage() !== 'rest') throw new Error('One line at a time: wait for the current line\'s result first');
            if (!this.s.rules.baits.includes(bait)) throw new Error('This bait is not open yet, pick another one');
            if (topOf(bait) - bait > this.s.pond.room) throw new Error('The house is out of ERG to match this bait: try a smaller one or come back later');
            const salt = newSalt();
            // saved before signing: a bait on chain without its salt could never be claimed
            store.set('salts', { ...this.salts(), [saltHashOf(salt)]: salt });
            const unsigned = baitTx({ height: await ergo.get_current_height(), utxos: await ergo.get_utxos(), changeAddress: this.address, baitAddress: this.s.contracts.bait.address, bait, salt });
            await ergo.submit_tx(await ergo.sign_tx(plain(unsigned)));
            this.$refs.rod.close(); // watch the bobber fly
            this.castAt = Date.now();
            this.sound('cast');
            this.scene.mode('wait');
            this.scene.cast();
            await this.refresh();
        });
    },
    claim(l) {
        return this.run(async () => {
            // secret and bait from the box itself and the salt from this browser: a wrong word from the server cannot spoil the
            // claim (the node checks the box id against its content, the contract checks the rest)
            const box = (await this.api('box/' + l.revealedBox)).box, salt = this.salts()[l.saltHash], { secret, bait } = revealedOf(box);
            const prize = prizeOf(secret, salt, bait);
            if (!(prize > 0)) throw new Error('This line caught nothing: there is nothing to claim');
            const signed = claimTx({ height: await ergo.get_current_height(), box, salt, prize,
                claimFee: this.s.rules.claimFee, player: this.address, house: this.s.house });
            try {
                await ergo.submit_tx(signed); // no signature: the Revealed script checks the salt and the outputs
            } catch (e) {
                // the same claim is already on its way (sent from here before, or the server's: no signature, so the same tx)
                if (!/already in the mempool/i.test([e?.info, e?.message, JSON.stringify(e)].join(' '))) throw e;
            }
            this.sound('claim');
            this.claimSent = { ...this.claimSent, [l.castBox]: true };
            store.set('claimSent', this.claimSent);
            await this.refresh();
        });
    },
    spend(box) {
        return this.run(async () => {
            const fresh = (await this.api('box/' + box.boxId)).box;
            const unsigned = spendTx({ height: await ergo.get_current_height(), box: fresh, to: this.address });
            await ergo.submit_tx(await ergo.sign_tx(plain(unsigned)));
            this.castAt = 0; // cancelled or taken back: nothing is on its way any more
            await this.refresh();
        });
    },
}));
Alpine.start();
</script>
</body>
</html>
