<?php

namespace App\Commands;

use App\Libraries\Fishing as F;
use App\Libraries\Notifier;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use RuntimeException;

/**
 * Everything the house does, in order, one run at a time (every tx spends house money: no two processes race):
 *   reveal   each Cast box from castEnd + REVEAL_DELAY, its own secret on chain, many lines per tx;
 *   settle   claim for players who sent their salt, take lost lines and expired ones, record what others did;
 *   match    confirmed Bait boxes into Cast boxes, each line with its own secret and castEnd: no pond, no round,
 *            no cap on lines but the house funds (confirmed game boxes, topped up from the treasury).
 * The chain is the source of truth: a box whose spend is pending is not listed (nothing is sent twice), and a box
 * whose tx dropped out of the mempool shows up again and is handled on the next run. Meant for cron, every minute.
 */
class Run extends BaseCommand
{
    protected $group       = 'ErgoFishing';
    protected $name        = 'fishing:run';
    protected $description = 'Match, reveal and settle (for cron, every minute).';
    protected $usage       = 'fishing:run';

    private int $failed = 0;
    private string $lastError = '';

    public const FAILS_TO_MAIL = 5;  // consecutive failed runs (~5 minutes) before the operator hears of it
    public const LATE = 20;          // blocks after castEnd: a line still unrevealed by then gets a mail (deadline: REVEAL_WINDOW)

    public function run(array $params)
    {
        $lock = fopen(WRITEPATH . 'fishing.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            CLI::write('fishing.lock is busy (fishing:run, fishing:split or fishing:send): skipping this minute.');
            return EXIT_SUCCESS;
        }
        $h = null;
        try {
            $h = F::height();
            // reveal first: it has a deadline and needs a house box for its fee, which a match would otherwise spend
            foreach (['reveal', 'settle', 'match', 'reconcile'] as $step) {
                try {
                    $this->$step($h);
                } catch (\Throwable $e) {
                    // one failing step (node error, not enough funds) must not stop the others
                    $this->failed++;
                    $this->lastError = "$step: {$e->getMessage()}";
                    CLI::error($this->lastError);
                }
            }
        } catch (\Throwable $e) { // the node unreachable: still counted, so the watch below can mail
            $this->failed++;
            $this->lastError = $e->getMessage();
            CLI::error($this->lastError);
        }
        $this->watch($h);
        return $this->failed ? EXIT_ERROR : EXIT_SUCCESS;
    }

    /**
     * Tells the operator when the house is in trouble (Notifier), and pings FISHING_PING_URL after a clean run so an
     * outside uptime monitor notices when the runs stop altogether (cron dead, server down), which no mail from here can.
     */
    private function watch(?int $h): void
    {
        try {
            $file = (env('FISHING_DB') ?: WRITEPATH . 'fishing.sqlite') . '.watch.json'; // beside the database it watches
            $state = json_decode((string) @file_get_contents($file), true) ?: [];
            $state['fails'] = $this->failed ? ($state['fails'] ?? 0) + 1 : 0;
            if (Notifier::enabled()) {
                // lines past LATE whose Cast box is in a block and still unspent: not revealed, whatever revealTx says (it is
                // written before sending); a match tx that never landed is not a line to reveal
                $late = $h === null ? [] : array_filter(
                    // bare column comparisons: PDO binds strings, which SQLite only turns into numbers against a column
                    F::query('SELECT castBox, castEnd FROM casts WHERE ending IS NULL AND castEnd < ? AND castEnd >= ?',
                        [$h - self::LATE, $h - F::REVEAL_WINDOW - 10]), // only around the deadline: one node request per line
                    fn ($r) => ($box = F::node('/blockchain/box/byId/' . $r['castBox'])) && empty($box['spentTransactionId']),
                );
                $now = time();
                if (Notifier::due($state, 'late', (bool) $late, $now)) {
                    $first = min(array_column($late, 'castEnd')) + F::REVEAL_WINDOW;
                    $ok = Notifier::send(sprintf('ErgoFishing: %d lines not revealed, deadline block %d', count($late), $first),
                        sprintf("%d lines are past castEnd + %d blocks and still not revealed (height %d).\nAt block %d the first of them "
                            . "can be taken whole by its player.\n\nLast error: %s\nLog: writable/logs/fishing-run.log\n",
                            count($late), self::LATE, $h, $first, $this->lastError ?: 'none'));
                    if (! $ok) unset($state['late']);
                }
                if (Notifier::due($state, 'failing', $state['fails'] >= self::FAILS_TO_MAIL, $now)) {
                    $ok = Notifier::send(sprintf('ErgoFishing: fishing:run failed %d times in a row', $state['fails']),
                        sprintf("The house job has failed %d runs in a row.\nLast error: %s\n\nOpen lines are revealed only while it runs: "
                            . "past castEnd + %d blocks players take the whole Cast box.\nLog: writable/logs/fishing-run.log\n",
                            $state['fails'], $this->lastError, F::REVEAL_WINDOW));
                    if (! $ok) unset($state['failing']);
                }
            }
            file_put_contents($file, json_encode($state), LOCK_EX);
            if (! $this->failed && ($url = env('FISHING_PING_URL'))) {
                @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 10]]));
            }
        } catch (\Throwable $e) {
            CLI::error("watch: {$e->getMessage()}"); // never let the watchdog break the run itself
        }
    }

    /**
     * Confirmed baits, oldest first, into Cast boxes, MATCH_PER_TX per tx, as many txs as the house funds pay for. The
     * house pays each line's share (top prize - bait). Each line gets its own secret (derived, see F::secretOf) and
     * castEnd: the match tx has CAST_BLOCKS + 1 blocks to land, then the line is revealed. Dust house boxes go in too.
     */
    private function match(int $h): void
    {
        $c = F::contracts();
        $used = [];
        // read once per run: confirmed house boxes (never chained on a pending tx) and confirmed baits (reorgs), oldest first
        $allFunds = F::funds();
        $baits = F::confirmedBoxes($c['bait']['address']);
        for ($round = 0; $round < 10; $round++) {
            $funds = array_values(array_filter($allFunds, fn ($b) => ! isset($used[$b['boxId']])));
            $total = array_sum(array_map(fn ($b) => (int) $b['value'], $funds));
            $room = $total - F::FEE - F::MIN_BOX;
            $picked = [];
            foreach ($baits as $b) {
                if (count($picked) >= F::MATCH_PER_TX) break;
                $bait = (int) $b['value'];
                $pk = F::reg($b, 'R4', 'SigmaProp');
                $saltHash = F::reg($b, 'R5', 'Coll[Byte]');
                // anything the contract would refuse, or a box with tokens (they would have nowhere to go): left alone
                if (isset($used[$b['boxId']]) || $pk === null || ! is_string($saltHash) || strlen($saltHash) !== 64 || ! empty($b['assets'])) continue;
                if (! in_array($bait, F::baits(), true) || F::top($bait) - $bait > $room) continue;
                $room -= F::top($bait) - $bait;
                $secret = F::secretOf($b['boxId']);
                $picked[] = ['box' => $b, 'bait' => $bait, 'pk' => $pk, 'saltHash' => $saltHash, 'secret' => $secret, 'commitment' => \Ergo\Wallet::blake2b256(hex2bin($secret))];
            }
            if (! $picked) return;

            // inputs: baits first (input i -> Cast output i), then house boxes: every dust box (under DUST, up to
            // FUND_INPUTS) so what claims and sweeps leave in the game account is merged into the change, then the
            // smallest that still pay the shares, then the biggest if the small ones are not enough
            $need = array_sum(array_map(fn ($p) => F::top($p['bait']) - $p['bait'], $picked)) + F::FEE + F::MIN_BOX;
            usort($funds, fn ($a, $b) => $a['value'] <=> $b['value']);
            $pay = [];
            $sum = 0;
            while ($funds && ($sum < $need || ((int) $funds[0]['value'] < F::DUST && count($pay) < F::FUND_INPUTS))) {
                $f = count($pay) < F::FUND_INPUTS ? array_shift($funds) : array_pop($funds);
                $pay[] = $f;
                $sum += (int) $f['value'];
            }
            // castEnd from the height right now: the tx must land by castEnd, and a block may have come since the run began
            $castEnd = F::height() + 1 + F::CAST_BLOCKS;
            $outputs = array_map(fn ($p) => ['address' => $c['cast']['address'], 'value' => (string) F::top($p['bait']), 'registers' => [
                'R4' => "bytes:{$p['commitment']}", 'R5' => "int:$castEnd",
                'R6' => "pk:{$p['pk']}", 'R7' => "bytes:{$p['saltHash']}", 'R8' => "long:{$p['bait']}",
            ]], $picked);
            $tx = F::wallet()->build([
                'inputs'        => [...array_map(fn ($p) => $p['box'] + ['sign' => true], $picked), ...$pay],
                'outputs'       => $outputs,
                'changeAddress' => F::address(F::GAME),
                'fee'           => (string) F::FEE,
            ], true, [F::TREASURY, F::GAME]);
            // recorded before sending: reveal only touches Cast boxes found here, so a line sent but not recorded (a submit that
            // times out and still lands, a write that fails after) would never be revealed and its player would take it whole.
            // A tx that really failed leaves its baits unspent: reconcile sees it dropped and deletes these rows.
            $now = date('c');
            foreach ($picked as $i => $p) {
                F::exec('INSERT OR IGNORE INTO casts (castBox, baitBox, player, bait, saltHash, secret, commitment, castEnd, matchTx, createdAt, updatedAt) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                    [$tx['outputBoxIds'][$i], $p['box']['boxId'], F::p2pk($p['pk']), $p['bait'], $p['saltHash'], $p['secret'], $p['commitment'], $castEnd, $tx['txId'], $now, $now]);
            }
            $id = F::submit($tx['signed']);
            foreach ($picked as $p) $used[$p['box']['boxId']] = true;
            foreach ($pay as $f) $used[$f['boxId']] = true;
            CLI::write(sprintf('match: %d baits, castEnd %d, tx %s', count($picked), $castEnd, $id));
        }
    }

    /** Cast boxes past castEnd become Revealed boxes, each with its own secret; the fee comes from a house box. */
    private function reveal(int $h): void
    {
        $c = F::contracts();
        $ready = [];
        foreach (F::confirmedBoxes($c['cast']['address']) as $b) {
            $castEnd = F::reg($b, 'R5', 'Int');
            // HEIGHT of the next block must be in castEnd < H <= castEnd + REVEAL_WINDOW; a block of margin at the end
            if (! is_int($castEnd) || $h < $castEnd + F::REVEAL_DELAY || $h + 2 > $castEnd + F::REVEAL_WINDOW) continue;
            $row = F::query('SELECT secret, commitment FROM casts WHERE castBox = ?', [$b['boxId']])[0] ?? null;
            if (! $row || F::reg($b, 'R4', 'Coll[Byte]') !== $row['commitment']) continue; // not one of our lines
            $ready[] = [$b, $row['secret']];
        }
        if (! $ready) return;
        // one house box per reveal tx pays its fee: the smallest that can, so the big ones stay for this run's match
        $fees = array_values(array_filter(F::funds(), fn ($b) => (int) $b['value'] >= F::FEE + F::MIN_BOX));
        usort($fees, fn ($a, $b) => $a['value'] <=> $b['value']);
        foreach (array_chunk($ready, F::REVEAL_PER_TX) as $chunk) {
            $fund = array_shift($fees) ?? throw new RuntimeException('house wallet is empty: no box can pay a reveal fee');
            $outputs = array_map(fn ($x) => ['address' => $c['revealed']['address'], 'value' => (string) $x[0]['value'], 'registers' => [
                'R4' => "bytes:{$x[1]}", 'R5' => 'hex:' . F::regHex($x[0], 'R5'),
                'R6' => 'hex:' . F::regHex($x[0], 'R6'), 'R7' => 'hex:' . F::regHex($x[0], 'R7'), 'R8' => 'hex:' . F::regHex($x[0], 'R8'),
            ]], $chunk);
            $tx = F::wallet()->build([
                'inputs'        => [...array_column($chunk, 0), $fund],
                'outputs'       => $outputs,
                'changeAddress' => F::address(F::GAME),
                'fee'           => (string) F::FEE,
            ], true, str_contains($fund['ergoTree'], F::housePk()) ? F::GAME : F::TREASURY); // one key: Fleet's multi-key prover refuses the keyless Cast inputs
            // recorded before sending: settle only touches Revealed boxes found here, and a submit that times out may still
            // land. A tx that really failed leaves its Cast box unspent: the next run reveals it again and overwrites these.
            foreach ($chunk as $i => [$b]) {
                F::exec('UPDATE casts SET revealTx = ?, revealedBox = ?, updatedAt = ? WHERE castBox = ?', [$tx['txId'], $tx['outputBoxIds'][$i], date('c'), $b['boxId']]);
            }
            $id = F::submit($tx['signed']);
            CLI::write(sprintf('reveal: %d lines, tx %s', count($chunk), $id));
        }
    }

    /** Revealed boxes: claim for players whose salt we have, take proven losses and lines past claimEnd. */
    private function settle(int $h): void
    {
        $c = F::contracts();
        $done = 0;
        foreach (F::confirmedBoxes($c['revealed']['address']) as $b) {
            try {
                $secret = F::reg($b, 'R4', 'Coll[Byte]');
                $castEnd = F::reg($b, 'R5', 'Int');
                $pk = F::reg($b, 'R6', 'SigmaProp');
                $saltHash = F::reg($b, 'R7', 'Coll[Byte]');
                $bait = F::reg($b, 'R8', 'Long');
                if (! is_string($secret) || ! is_int($castEnd) || $pk === null || ! is_string($saltHash) || ! is_int($bait)) continue;
                // only boxes our reveal made: anyone can pay into the Revealed address, and a fake box would fail every run
                if (! F::query('SELECT 1 FROM casts WHERE revealedBox = ?', [$b['boxId']])) continue;
                $claimEnd = $castEnd + F::REVEAL_WINDOW + F::CLAIM_WINDOW;
                $salt = F::query('SELECT salt FROM casts WHERE saltHash = ? AND salt IS NOT NULL LIMIT 1', [$saltHash])[0]['salt'] ?? null;
                $value = (int) $b['value'];
                $prize = $salt === null ? null : F::prize($secret, $salt, $bait);
                $ext = $salt === null ? [] : ['extension' => ['0' => "bytes:$salt"]];
                if ($prize > 0 && $h + 1 <= $claimEnd) {
                    $outputs = [['address' => F::p2pk($pk), 'value' => (string) ($prize - F::CLAIM_FEE)]];
                    if ($value > $prize) $outputs[] = ['address' => F::address(F::GAME), 'value' => (string) ($value - $prize)];
                    $ending = 'won';
                    $fee = F::CLAIM_FEE;
                } elseif ($prize === 0 || $h + 1 > $claimEnd) {
                    $outputs = [['address' => F::address(F::GAME), 'value' => (string) ($value - F::FEE)]];
                    $ending = $prize === 0 ? 'lost' : 'expired';
                    $fee = F::FEE;
                } else {
                    continue; // a win (or unknown result) waiting for its salt or its claimEnd
                }
                // claim needs no signature (TrueProp, any proof passes); sweeps need housePk: one key signs both
                $tx = F::wallet()->build(['inputs' => [$b + $ext + ['sign' => true]], 'outputs' => $outputs,
                    'changeAddress' => F::address(F::GAME), 'fee' => (string) $fee], true, F::GAME);
                $id = F::submit($tx['signed']);
                F::exec('UPDATE casts SET prize = COALESCE(?, prize), endTx = ?, ending = ?, updatedAt = ? WHERE revealedBox = ?', [$prize, $id, $ending, date('c'), $b['boxId']]);
                CLI::write(sprintf('settle: %s %s, tx %s', $ending, substr($b['boxId'], 0, 12), $id));
                $done++;
            } catch (\Throwable $e) {
                $this->failed++;
                CLI::error("settle {$b['boxId']}: {$e->getMessage()}");
            }
        }
        if ($done === 0) CLI::write('settle: nothing to do');
    }

    /**
     * Lines whose story ended without us: the match dropped (bait cancelled or tx evicted) -> row removed; the player
     * took the Cast after revealEnd -> 'timeout'; the player claimed the Revealed box himself -> 'won'.
     */
    private function reconcile(int $h): void
    {
        foreach (F::query('SELECT * FROM casts WHERE ending IS NULL') as $r) {
            try {
                $cast = F::node('/blockchain/box/byId/' . $r['castBox']);
                if ($cast === null) {
                    $st = F::wallet()->status($r['matchTx'], [$r['baitBox']]);
                    if (in_array($st['status'], ['dropped', 'conflict'], true)) F::exec('DELETE FROM casts WHERE castBox = ?', [$r['castBox']]);
                    continue;
                }
                $spent = $cast['spentTransactionId'] ?? null;
                if ($spent !== null && $spent !== $r['revealTx']) {
                    // our reveal can land under another id: a later run that still saw the Cast box (the node's index lags a
                    // block) rebuilt it with another fee box and overwrote revealTx before its submit failed. Read the chain.
                    $out = F::revealedOut(F::node('/blockchain/transaction/byId/' . $spent), F::contracts()['revealed']['address'], $r['saltHash']);
                    if ($out === null) {
                        F::exec('UPDATE casts SET ending = ?, endTx = ?, updatedAt = ? WHERE castBox = ?', ['timeout', $spent, date('c'), $r['castBox']]);
                        continue;
                    }
                    F::exec('UPDATE casts SET revealTx = ?, revealedBox = ?, updatedAt = ? WHERE castBox = ?', [$spent, $out, date('c'), $r['castBox']]);
                    $r['revealedBox'] = $out;
                }
                if ($r['revealedBox'] && ($rev = F::node('/blockchain/box/byId/' . $r['revealedBox'])) && ($by = $rev['spentTransactionId'] ?? null)) {
                    $prize = $r['salt'] ? F::prize($r['secret'], $r['salt'], (int) $r['bait']) : null;
                    F::exec('UPDATE casts SET ending = ?, endTx = ?, prize = COALESCE(?, prize), updatedAt = ? WHERE castBox = ?', ['won', $by, $prize, date('c'), $r['castBox']]);
                }
            } catch (\Throwable $e) {
                $this->failed++;
                CLI::error("reconcile {$r['castBox']}: {$e->getMessage()}");
            }
        }
    }
}
