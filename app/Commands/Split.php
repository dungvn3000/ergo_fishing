<?php

namespace App\Commands;

use App\Libraries\Fishing as F;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Ergo\Wallet;
use RuntimeException;

/**
 * Splits the house wallet (game + treasury, confirmed boxes) into equal boxes in the game account, in one transaction (one
 * fee). fishing:run only spends confirmed house boxes, so with a single big box one match locks all the funds until its
 * change is in a block: later baits wait, and a reveal (it has a deadline) may find no box for its fee. With --if-below it
 * only acts when few boxes can still pay a line: meant for cron, like ErgoDrop's ergodrop:split.
 */
class Split extends BaseCommand
{
    protected $group       = 'ErgoFishing';
    protected $name        = 'fishing:split';
    protected $description = 'Split the house wallet into equal boxes (one transaction, one fee).';
    protected $usage       = 'fishing:split [--size <ERG>] [--max-boxes <n>] [--if-below <n>] [--dry-run]';
    protected $options     = [
        '--size'      => 'Box size in ERG (default: the house share of one line of the biggest bait + fee, at least 1 ERG).',
        '--max-boxes' => 'At most this many boxes (default 20). The rest stays as one change box.',
        '--if-below'  => 'Only split when fewer than <n> boxes hold --size (for cron).',
        '--dry-run'   => 'Build and sign the transaction, do not send it.',
    ];

    public function run(array $params)
    {
        // the same lock as fishing:run: a match at the same moment would pick a box this spends. fishing:run starts every
        // minute, so from cron the two always start together: wait for it (a run takes seconds), up to 50 s
        $lock = fopen(WRITEPATH . 'fishing.lock', 'c');
        $got = false;
        for ($i = 0; $lock && ! ($got = flock($lock, LOCK_EX | LOCK_NB)) && $i < 50; $i++) sleep(1);
        if (! $got) {
            CLI::write('fishing:run is still in progress, try again in a minute.');
            return EXIT_SUCCESS;
        }
        try {
            $this->split();
        } catch (RuntimeException|\InvalidArgumentException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }
        return EXIT_SUCCESS;
    }

    private function split(): void
    {
        // a box under DUST is merged into the next match's change, so smaller boxes would not last
        $line = max(array_map(fn ($b) => F::top($b) - $b, F::baits())) + F::FEE + F::MIN_BOX;
        $default = max($line, F::DUST);
        $size = (int) Wallet::toNano((string) (CLI::getOption('size') ?? Wallet::fromNano((string) $default)));
        if ($size < F::DUST) throw new \InvalidArgumentException('--size must be at least ' . Wallet::fromNano((string) F::DUST) . ' ERG (smaller house boxes get merged by the next match)');
        $maxBoxes = (int) (CLI::getOption('max-boxes') ?? 20);

        $boxes = F::funds(); // confirmed, without tokens
        $ready = count(array_filter($boxes, fn ($b) => (int) $b['value'] >= $size));
        // until the split tx is in a block every house box it spends is pending: keep the smallest that pays a reveal fee
        // out of it, so a reveal (it has a deadline) does not have to wait for that block
        usort($boxes, fn ($a, $b) => $a['value'] <=> $b['value']);
        foreach ($boxes as $i => $b) {
            if (count($boxes) > 1 && (int) $b['value'] >= F::FEE + F::MIN_BOX) { array_splice($boxes, $i, 1); break; }
        }
        $ifBelow = CLI::getOption('if-below');
        if ($ifBelow !== null && $ready >= (int) $ifBelow) {
            CLI::write("$ready boxes hold " . Wallet::fromNano((string) $size) . " ERG (>= $ifBelow): nothing to do.");
            return;
        }

        $total = array_sum(array_map(fn ($b) => (int) $b['value'], $boxes));
        $count = min($maxBoxes, intdiv(max($total - F::FEE, 0), $size));
        // what is left becomes the change box: it must be 0 or a valid box
        while ($count > 0 && ($rest = $total - F::FEE - $count * $size) > 0 && $rest < F::MIN_BOX) $count--;
        if ($count < 2) {
            throw new RuntimeException(sprintf('Not enough funds to split: %s ERG in %d boxes, need 2 x %s ERG + fee.',
                Wallet::fromNano((string) $total), count($boxes), Wallet::fromNano((string) $size)));
        }

        $dryRun = (bool) CLI::getOption('dry-run');
        $game = F::address(F::GAME);
        $r = F::wallet()->send(null, null, fee: (string) F::FEE, index: [F::GAME, F::TREASURY], dryRun: $dryRun,
            inputs: array_column($boxes, 'boxId'), outs: array_fill(0, $count, [$game, (string) $size]));

        CLI::write(sprintf('%s %d boxes of %s ERG from %d boxes (%s ERG).', $dryRun ? 'Would split into' : 'Split into',
            $count, Wallet::fromNano((string) $size), count($boxes), Wallet::fromNano((string) $total)));
        CLI::write('tx: ' . $r['txId'] . ($dryRun ? ' (dry run, not sent)' : ''));
    }
}
