<?php
/**
 * @var int[] $baits    nanoERG, the baits open now
 * @var int   $fee      nanoERG
 * @var array $contracts name => [address, ergoTree, script, constants]
 */
$erg = static fn (int $n) => rtrim(rtrim(number_format($n / 1e9, 4, '.', ''), '0'), '.');
?>
<!doctype html>
<html lang="en" data-theme="retro">
<head>
    <?= view('_head', [
        'title'       => 'Rules — ErgoFishing',
        'description' => 'How fishing works on ErgoFishing: cast a bait, the house matches it, a few minutes later the result, claim your fish. Fish table, fees, deadlines and why nobody can cheat.',
        'path'        => 'rules',
        'jsonld'      => ['@type' => 'WebPage', 'name' => 'ErgoFishing rules', 'url' => site_url('rules'), 'inLanguage' => 'en'],
    ]) ?>
</head>
<body class="game">
<main class="max-w-3xl mx-auto px-3 sm:px-4 py-4 space-y-8 rules">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <a href="<?= site_url('/') ?>" class="logo"><img src="<?= base_url('img/logo.png') ?>" alt="ErgoFishing" width="720" height="104" class="logo-img"></a>
        <a href="<?= site_url('/') ?>" class="px-btn px-btn-sm">◀ BACK TO THE POND</a>
    </header>

    <section class="win">
        <h1 class="win-title">RULES</h1>
        <p>The pond is open <b>24/7</b>, with no time limit and no cap on lines. You cast a bait in ERG; what bites is decided by a
            <b>smart contract</b> from two secret halves, one from the house and one from you. Nobody knows the result in advance,
            and nobody holds anyone's money but the contract.</p>
    </section>

    <section class="win">
        <h2 class="win-title">FISH TABLE</h2>
        <p>There are 4 baits: <b>Earthworm</b> 0.1, <b>Silver Shrimp</b> 0.2, <b>Cricket</b> 0.3 and <b>Magic Bait</b> 0.5 ERG, and 4 fish.
            Every fish has a <b>fixed prize</b>, whatever the bait: the bigger the fish, the bigger the prize.
            A small bait cannot catch a big fish; a big bait still hooks small ones (and may then pay less than the bait).</p>
        <table class="w-full mt-2">
            <thead><tr><th></th><th class="text-left">Fish</th><th class="text-right">Prize</th><th class="text-right">Earthworm</th><th class="text-right">Silver Shrimp</th><th class="text-right">Cricket</th><th class="text-right">Magic Bait</th></tr></thead>
            <tbody>
                <tr><td class="w-12"><img data-sprite="ro" alt="" class="pixel max-w-none"></td><td>Perch</td><td class="text-right">0.15 ERG</td><td class="text-right">64.3%</td><td class="text-right">9.9%</td><td class="text-right">9.7%</td><td class="text-right">15.9%</td></tr>
                <tr><td class="w-12"><img data-sprite="chep" alt="" class="pixel max-w-none"></td><td>Carp</td><td class="text-right">0.34 ERG</td><td class="text-right">—</td><td class="text-right">52.4%</td><td class="text-right">9.7%</td><td class="text-right">15.9%</td></tr>
                <tr><td class="w-12"><img data-sprite="hoi" alt="" class="pixel max-w-none"></td><td>Salmon</td><td class="text-right">0.6 ERG</td><td class="text-right">—</td><td class="text-right">—</td><td class="text-right">40.3%</td><td class="text-right">15.9%</td></tr>
                <tr><td class="w-12"><img data-sprite="rong" alt="" class="pixel max-w-none"></td><td>Dragon Fish</td><td class="text-right">5 ERG</td><td class="text-right">—</td><td class="text-right">—</td><td class="text-right">—</td><td class="text-right">6.2%</td></tr>
                <tr><td class="w-12"><img data-sprite="ung" alt="" class="pixel max-w-none"></td><td>Old boot (miss)</td><td class="text-right">0</td><td class="text-right">35.7%</td><td class="text-right">37.7%</td><td class="text-right">40.3%</td><td class="text-right">46.0%</td></tr>
            </tbody>
        </table>
        <p class="mt-3">Example: a Magic Bait (0.5 ERG) that hooks the Dragon Fish pays 5 ERG; one that hooks a Perch pays only 0.15 ERG.
            Each bait most often hooks exactly the biggest fish it can catch; on average every bait returns <b>96.5%</b> of the bait (RTP),
            the house keeps 3.5%. Counting the network fees (when you cast and when you claim), what you get back for what you put in is about
            <b>94.7%</b> for the Earthworm, 95.6% Silver Shrimp, 95.9% Cricket and 96.2% Magic Bait: the smaller the bait, the heavier the fees.
            This is a game of chance: only cast ERG you are fine to lose.</p>
    </section>

    <section class="win">
        <h2 class="win-title">ONE CAST</h2>
        <ol class="steps">
            <li><b>Cast.</b> Connect your Nautilus wallet and pick a bait: <?= esc(implode(', ', array_map(fn ($b) => \App\Libraries\Fishing::BAIT_NAMES[intdiv($b, \App\Libraries\Fishing::UNIT)] . ' ' . $erg($b) . ' ERG', $baits))) ?>.
                The bait goes into a box <b>of your own</b> (Bait box), locked by your wallet key. Until it is matched you can CANCEL and take it back at any time.
                One line at a time: the next cast opens once this one has its result.</li>
            <li><b>The house matches it.</b> The house adds the rest, making a line (Cast box) that holds exactly the <b>prize of the biggest fish</b>
                that bait can catch (Earthworm: 0.15, Silver Shrimp: 0.34, Cricket: 0.6, Magic Bait: 5 ERG). Every line has its <b>own house secret</b>,
                locked as <code>hash(secret)</code> in the line itself. From here neither you nor the house can pull out.</li>
            <li><b>The line is revealed</b> about 2 blocks (~4 minutes) after the match: the house publishes the line's secret on chain.
                Counted from your cast, the result usually comes in 5–7 minutes. The house has at most 30 blocks (~1 hour) to do it.</li>
            <li><b>Claim.</b> The page sends your salt (your half of the secret) to the server and the house pays the fish's prize to your wallet,
                minus a <?= $erg($fee) ?> ERG fee. On a miss the line goes to the house. The salt can only be sent while the page is open:
                keep it open until the result, or come back within 24 hours. If the server is down, CLAIM MYSELF sends the claim from your browser.</li>
        </ol>
    </section>

    <section class="win">
        <h2 class="win-title">DEADLINES AND FEES</h2>
        <ul class="steps">
            <li><b>The pond never closes:</b> no fishing hours, no cap on lines. The only limit is the ERG the house has to put into lines
                (top right of the pond); when the house runs out, baits wait and you can cancel them.</li>
            <li><b>The house does not reveal in time</b> (30 blocks after the match): press TAKE ALL and get the whole line, the prize of the bait's biggest fish.</li>
            <li>Fish must be claimed within <b>720 blocks (~24 hours)</b> after that. Past the deadline, if the house never got the salt, it sweeps the line.</li>
            <li>Every Ergo transaction costs a <?= $erg($fee) ?> ERG network fee: when you cast, cancel or take all; when you claim, the fee comes out of the prize.</li>
        </ul>
    </section>

    <section class="win">
        <h2 class="win-title">WHY NOBODY CAN CHEAT</h2>
        <ul class="steps">
            <li>The result is the first 2 bytes of <code>blake2b256(secret ++ salt)</code> (0–65535), compared with the thresholds of your bait (Dragon Fish, Salmon, Carp, Perch, from low to high). The contract computes it again when it pays.</li>
            <li>The house locks <code>hash(secret)</code> into the line at the match, when it only sees your <code>hash(salt)</code>: whatever secret it picks, it cannot know the result, and it cannot change it afterwards.</li>
            <li>You lock <code>hash(salt)</code> into the bait; the salt only leaves your browser once the line is in a block,
                so the house cannot know the result and match only losing baits.</li>
            <li>The house keeps the secret to avoid paying? Past the reveal deadline you take the whole line (the biggest fish's prize), so hiding the secret only costs the house.</li>
            <li><b>Keep your salt:</b> it lives in the browser you cast from. Do not clear the browser's data while a fish is unclaimed.</li>
        </ul>
    </section>

    <section class="win" id="contract">
        <h2 class="win-title">CONTRACTS</h2>
        <p>The full ErgoScript source of the 3 contracts, exactly as the server uses them. To check them yourself: compile the source with the
            constants below (for example with <code>@fleet-sdk/compiler</code>); the address you get must match the address below.
            Then look the address up on an explorer: your bait sits at the Bait address, lines at Cast, results at Revealed.</p>
        <?php foreach ($contracts as $name => $c): ?>
        <details class="contract">
            <summary><b><?= esc(ucfirst($name)) ?></b> · view source</summary>
            <p class="mt-2">Address: <code class="break-all text-sm"><?= esc($c['address']) ?></code></p>
            <p class="mt-3">Constants (substitute them for the names in the source when compiling):</p>
            <table class="w-full">
                <?php foreach ($c['constants'] as $k => $v): ?>
                <tr><td class="w-40 align-top"><code><?= esc($k) ?></code></td><td><code class="break-all text-sm"><?= esc($v) ?></code></td></tr>
                <?php endforeach ?>
            </table>
            <pre class="src"><code><?= esc($c['script']) ?></code></pre>
            <p class="mt-1"><a class="link" href="<?= esc($explorer . $c['address'], 'attr') ?>" target="_blank" rel="noopener">View the address on an explorer</a></p>
        </details>
        <?php endforeach ?>
        <p class="mt-3 text-base opacity-80"><code>pk:</code> is the public key (33 bytes hex) of the house's game address, <code>long:</code>
            is in nanoERG, <code>int:</code> in blocks, <code>bytes:</code> is the blake2b256 of the next contract's ErgoTree.</p>
    </section>

    <?= view('_footer') ?>
    <script type="module" {csp-script-nonce}>
    import { spriteURL } from "<?= asset('js/scene.js') ?>";
    for (const el of document.querySelectorAll('img[data-sprite]')) el.src = spriteURL(el.dataset.sprite, 1);
    </script>
</main>
</body>
</html>
