<?php
/**
 * @var int    $lines    ended lines
 * @var int    $players  distinct wallets among them
 * @var int    $baits    nanoERG cast on them
 * @var int    $paid     nanoERG of prizes (claims, plus whole Cast boxes taken after a missed reveal)
 * @var int    $open     lines still fishing
 * @var array  $kinds    prize (nanoERG, 0 = boot) => count
 * @var array  $perBait  bait (nanoERG) => count
 * @var array  $recent   latest ended lines
 * @var string $tx       explorer link prefix for a tx
 */
use App\Libraries\Fishing as F;

$erg = static fn (int $n) => rtrim(rtrim(number_format($n / 1e9, 4, '.', ''), '0'), '.');
$fish = [5_000_000_000 => ['rong', 'Dragon Fish'], 600_000_000 => ['hoi', 'Salmon'], 340_000_000 => ['chep', 'Carp'], 150_000_000 => ['ro', 'Perch'], 0 => ['ung', 'Old boot']];
$caught = array_sum($kinds);
$name = static fn ($prize) => $prize === null ? '?' : ($fish[(int) $prize][1] ?? $erg((int) $prize) . ' ERG');
$catch = static fn (array $r) => match ($r['ending']) {
    'timeout' => 'whole line (no reveal)',
    'expired' => $name($r['prize']) . ', unclaimed',
    default   => $name($r['prize']),
};
$other = $caught - array_sum(array_intersect_key($kinds, $fish)); // lines from an earlier prize table
?>
<!doctype html>
<html lang="en" data-theme="retro">
<head>
    <?= view('_head', [
        'title'       => 'Stats — ErgoFishing',
        'description' => 'ErgoFishing pond stats: lines cast, players, ERG baited and paid out, the real RTP, fish caught per kind and per bait, the latest catches.',
        'path'        => 'stats',
        'jsonld'      => ['@type' => 'WebPage', 'name' => 'ErgoFishing stats', 'url' => site_url('stats'), 'inLanguage' => 'en'],
    ]) ?>
</head>
<body class="game">
<main class="max-w-3xl mx-auto px-3 sm:px-4 py-4 space-y-8 rules">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <a href="<?= site_url('/') ?>" class="logo"><img src="<?= base_url('img/logo.png') ?>" alt="ErgoFishing" width="720" height="104" class="logo-img"></a>
        <a href="<?= site_url('/') ?>" class="px-btn px-btn-sm">◀ BACK TO THE POND</a>
    </header>

    <section class="win">
        <h1 class="win-title">STATS</h1>
        <div class="grid grid-cols-2 sm:grid-cols-3 gap-4 text-center">
            <div><div class="hud-k">LINES</div><div class="hud-v"><?= $lines ?></div></div>
            <div><div class="hud-k">PLAYERS</div><div class="hud-v"><?= $players ?></div></div>
            <div><div class="hud-k">FISHING NOW</div><div class="hud-v"><?= $open ?></div></div>
            <div><div class="hud-k">ERG BAITED</div><div class="hud-v"><?= $erg($baits) ?></div></div>
            <div><div class="hud-k">ERG PAID</div><div class="hud-v"><?= $erg($paid) ?></div></div>
            <div><div class="hud-k">REAL RTP</div><div class="hud-v"><?= $baits ? number_format($paid / $baits * 100, 1) . '%' : '—' ?></div></div>
        </div>
        <p class="text-base opacity-70 mt-4">Finished lines only. The contract's RTP is 96.5% for every bait; with few lines the real one swings a lot.
            Prizes are before the <?= $erg(F::CLAIM_FEE) ?> ERG claim fee.</p>
    </section>

    <section class="win">
        <h2 class="win-title">CATCHES</h2>
        <table class="w-full">
            <thead><tr><th></th><th class="text-left">Catch</th><th class="text-right">Prize</th><th class="text-right">Times</th><th class="text-right">Share</th></tr></thead>
            <tbody>
            <?php foreach ($fish as $prize => [$sprite, $name]): $n = (int) ($kinds[$prize] ?? 0); ?>
                <tr><td class="w-12"><img data-sprite="<?= $sprite ?>" alt="" class="pixel max-w-none"></td><td><?= $name ?></td>
                    <td class="text-right"><?= $prize ? $erg($prize) : '—' ?></td><td class="text-right"><?= $n ?></td>
                    <td class="text-right"><?= $caught ? number_format($n / $caught * 100, 1) . '%' : '—' ?></td></tr>
            <?php endforeach ?>
            <?php if ($other): ?>
                <tr><td></td><td>Other prizes (earlier table)</td><td class="text-right">—</td><td class="text-right"><?= $other ?></td>
                    <td class="text-right"><?= number_format($other / $caught * 100, 1) ?>%</td></tr>
            <?php endif ?>
            </tbody>
        </table>
    </section>

    <section class="win">
        <h2 class="win-title">BAITS</h2>
        <table class="w-full">
            <thead><tr><th class="text-left">Bait</th><th class="text-right">ERG</th><th class="text-right">Lines</th></tr></thead>
            <tbody>
            <?php foreach (F::BAITS as $b): ?>
                <tr><td><?= F::BAIT_NAMES[intdiv($b, F::UNIT)] ?></td><td class="text-right"><?= $erg($b) ?></td><td class="text-right"><?= (int) ($perBait[$b] ?? 0) ?></td></tr>
            <?php endforeach ?>
            </tbody>
        </table>
    </section>

    <section class="win">
        <h2 class="win-title">LATEST LINES</h2>
        <?php if (! $recent): ?><p class="opacity-70">No finished lines yet.</p><?php else: ?>
        <div class="overflow-x-auto"><table class="w-full">
            <thead><tr><th class="text-left">Player</th><th class="text-left">Bait</th><th class="text-left">Catch</th><th class="text-right">Time (UTC)</th></tr></thead>
            <tbody>
            <?php foreach ($recent as $r): ?>
                <tr><td><?= esc(substr($r['player'], 0, 6) . '…' . substr($r['player'], -4)) ?></td>
                    <td><?= F::BAIT_NAMES[intdiv((int) $r['bait'], F::UNIT)] ?? '?' ?></td>
                    <td><?php if ($r['endTx']): ?><a class="link" href="<?= esc($tx . $r['endTx']) ?>" target="_blank" rel="noopener"><?= esc($catch($r)) ?></a><?php else: ?><?= esc($catch($r)) ?><?php endif ?></td>
                    <td class="text-right whitespace-nowrap"><?= esc(gmdate('Y-m-d H:i', strtotime($r['updatedAt']))) ?></td></tr>
            <?php endforeach ?>
            </tbody>
        </table></div>
        <?php endif ?>
    </section>

    <?= view('_footer') ?>
    <script type="module" {csp-script-nonce}>
    import { spriteURL } from "<?= asset('js/scene.js') ?>";
    for (const el of document.querySelectorAll('img[data-sprite]')) el.src = spriteURL(el.dataset.sprite, 1);
    </script>
</main>
</body>
</html>
