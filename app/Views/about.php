<?php
/** About: why the game exists (a hands-on way to learn ErgoScript), what each contract teaches, how to play safely. */
?>
<!doctype html>
<html lang="en" data-theme="retro">
<head>
    <?= view('_head', [
        'title'       => 'About — ErgoFishing, learning ErgoScript through a fishing game',
        'description' => 'ErgoFishing is a project to learn ErgoScript: 3 small smart contracts on Ergo showing eUTXO, commit-reveal, registers, context extensions and block deadlines. By the author of ErgoDrop, ErgoFlip and Learn Me An Ergo.',
        'path'        => 'about',
        'jsonld'      => ['@type' => 'AboutPage', 'name' => 'About ErgoFishing', 'url' => site_url('about'), 'inLanguage' => 'en',
            'about' => ['@type' => 'Thing', 'name' => 'ErgoScript', 'sameAs' => 'https://docs.ergoplatform.com/dev/scs/ergoscript/']],
    ]) ?>
</head>
<body class="game">
<main class="max-w-3xl mx-auto px-3 sm:px-4 py-4 space-y-8 rules">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <a href="<?= site_url('/') ?>" class="logo"><img src="<?= base_url('img/logo.png') ?>" alt="ErgoFishing" width="900" height="292" class="logo-img"></a>
        <a href="<?= site_url('/') ?>" class="px-btn px-btn-sm">◀ BACK TO THE POND</a>
    </header>

    <section class="win">
        <h1 class="win-title">ABOUT</h1>
        <p>ErgoFishing was made <b>to learn ErgoScript</b>, Ergo's smart contract language, not to run a casino.
            Reading docs is dry; writing a small game yourself, running it on chain, with real players pressing the buttons, is
            where you meet every corner: where the money sits, who may spend which box, when, and what happens when one side walks away halfway.</p>
        <p class="mt-3">Fishing was picked because it needs exactly the hardest parts of a fair contract: both sides put money in,
            the result is random and <b>nobody knows it in advance</b>, and the money always has a way back when one side stops.</p>
    </section>

    <section class="win">
        <h2 class="win-title">WHAT YOU LEARN</h2>
        <ul class="steps">
            <li><b>The eUTXO model.</b> There is no "contract account": every cast is a chain of boxes, Bait → Cast → Revealed,
                each locked by a script. To move on you spend the old box and create a new one exactly as the script demands.</li>
            <li><b>Registers.</b> Boxes carry data in R4–R9: the player's key, <code>hash(salt)</code>, <code>hash(secret)</code>,
                the deadline, the bait. Scripts read them with <code>SELF.R4[...]</code> and check that output boxes carry the right registers.</li>
            <li><b>Commit-reveal.</b> The player locks <code>hash(salt)</code>, the house locks <code>hash(secret)</code>, and only then are the
                secrets revealed. The script recomputes <code>blake2b256(secret ++ salt)</code> to pay out: nobody can pick the result.</li>
            <li><b>Contracts chaining contracts.</b> Bait may only be spent into the right Cast (comparing <code>blake2b256(propositionBytes)</code>
                with the constant <code>castHash</code>), Cast only into the right Revealed. So they compile in the order Revealed → Cast → Bait.</li>
            <li><b>Block deadlines.</b> <code>HEIGHT</code> decides who may do what: the house must reveal before the deadline, after it the
                player takes the whole box. This is how eUTXO handles "one side walks away".</li>
            <li><b>Context extensions.</b> To claim, the salt travels in the transaction's <code>getVar[Coll[Byte]](0)</code> instead of a
                signature: anyone may send it, and the script only pays the player's wallet.</li>
            <li><b>Sigma propositions.</b> <code>housePk</code> and the player's key are <code>SigmaProp</code>s, combined with plain conditions
                through <code>&amp;&amp;</code>, <code>||</code> and <code>sigmaProp(...)</code>.</li>
        </ul>
        <p class="mt-3">The source of all 3 contracts, their constants and how to compile them to check the addresses are at the bottom of the
            <a class="link" href="<?= site_url('rules') ?>#contract">Rules</a> page. A box-flow diagram is in the project's <code>docs/</code> folder.</p>
    </section>

    <section class="win">
        <h2 class="win-title">PLAY IN THE RIGHT SPIRIT</h2>
        <ul class="steps">
            <li>The game uses real ERG and the result is random: on average a cast returns 96.5% of the bait (about 80–93% after network fees: the 0.0011 ERG fee is large next to a 0.01 ERG bait),
                so playing long means <b>slowly losing</b>. Treat the ERG you cast as tuition, not as a way to earn.</li>
            <li>Use small amounts: the smallest bait, 0.01 ERG, is enough to watch the whole box flow on an explorer.</li>
            <li>To learn without spending anything: read the source, run the tests (Fleet SDK's mock chain) or deploy it yourself on testnet.</li>
            <li>Do not play if you are under age where you live, or if games of chance are banned there.</li>
        </ul>
    </section>

    <section class="win">
        <h2 class="win-title">BY THE SAME AUTHOR</h2>
        <p>ErgoFishing is made by <a class="link" href="https://x.com/dungvn3000" target="_blank" rel="noopener author">@dungvn3000</a>, who also built:</p>
        <ul class="steps">
            <li><a class="link" href="https://ergodrop.org" target="_blank" rel="noopener"><b>ErgoDrop</b></a>: a free ERG faucet, one drop per wallet a day.
                New to Ergo? Grab a few drops there to pay your transaction fees.</li>
            <li><a class="link" href="https://ergoflip.app" target="_blank" rel="noopener"><b>ErgoFlip</b></a>: a provably fair coin flip on Ergo. Both stakes
                go into one smart-contract box and the winner takes all.</li>
            <li><a class="link" href="https://learnmeanergo.com" target="_blank" rel="noopener"><b>Learn Me An Ergo</b></a>: Ergo explained for everyone,
                from boxes and eUTXO to ErgoScript and Autolykos, illustrated with live mainnet data. In English and Vietnamese.</li>
            <li><a class="link" href="https://github.com/dungvn3000/ergo_php" target="_blank" rel="noopener"><b>ergo_php</b></a>: an Ergo wallet library for PHP
                apps, built on Fleet SDK. ErgoFishing signs and sends the house's transactions with it.</li>
        </ul>
        <p class="mt-3 opacity-80">Want the background before reading the contracts? Start with Learn Me An Ergo.</p>
    </section>

    <section class="win">
        <h2 class="win-title">TECH</h2>
        <p>ErgoScript (3 contracts), Fleet SDK building transactions right in the browser, the Nautilus wallet signing (the server never
            holds your keys), CodeIgniter 4 + SQLite on the server, Alpine.js, Tailwind and daisyUI for the interface, pixel art drawn
            on a canvas, sound synthesized with Web Audio.</p>
    </section>

    <?= view('_footer') ?>
</main>
</body>
</html>
