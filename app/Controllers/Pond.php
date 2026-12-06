<?php

namespace App\Controllers;

use App\Libraries\BadRequest;
use App\Libraries\Fishing as F;
use App\Libraries\PublicError;
use CodeIgniter\HTTP\ResponseInterface;
use Ergo\Wallet;
use RuntimeException;

/** The page and its JSON API. The server never builds a player tx: the page does, the player's wallet signs. */
class Pond extends BaseController
{
    public function index(): string
    {
        return view('pond');
    }

    public function rules(): string
    {
        return view('rules', ['baits' => F::baits(), 'fee' => F::CLAIM_FEE, 'contracts' => F::contracts(),
            'explorer' => F::network() === 'testnet' ? 'https://testnet.ergoplatform.com/en/addresses/' : 'https://ergexplorer.com/addresses/']);
    }

    public function about(): string
    {
        return view('about');
    }

    /** Pond history from the casts table: totals, catches per fish and per bait, the latest lines. */
    public function stats(): string
    {
        // whole-table queries, open to anyone without a rate limit: a minute old is fine for stats
        return view('stats', cache()->remember('fishing_stats', 60, fn () => $this->freshStats()));
    }

    private function freshStats(): array
    {
        $ended = "ending IS NOT NULL";
        // what left the house per line: a claimed prize, or the whole Cast box when the house never revealed
        $paid = 0;
        foreach (F::query("SELECT bait, prize, ending FROM casts WHERE ending IN ('won', 'timeout')") as $r) {
            $paid += $r['ending'] === 'timeout' ? F::top((int) $r['bait']) : (int) $r['prize'];
        }
        $t = F::query("SELECT COUNT(*) lines, COUNT(DISTINCT player) players, COALESCE(SUM(bait), 0) baits FROM casts WHERE $ended")[0];
        $kinds = array_column(F::query("SELECT prize, COUNT(*) n FROM casts WHERE ending IN ('won', 'lost', 'expired') GROUP BY prize"), 'n', 'prize');
        $baits = array_column(F::query("SELECT bait, COUNT(*) n FROM casts WHERE $ended GROUP BY bait"), 'n', 'bait');
        return [
            'lines' => (int) $t['lines'], 'players' => (int) $t['players'], 'baits' => (int) $t['baits'], 'paid' => $paid,
            'open' => (int) F::query('SELECT COUNT(*) n FROM casts WHERE ending IS NULL')[0]['n'],
            'kinds' => $kinds, 'perBait' => $baits,
            'recent' => F::query("SELECT player, bait, prize, ending, endTx, updatedAt FROM casts WHERE $ended ORDER BY updatedAt DESC LIMIT 20"),
            'tx' => F::network() === 'testnet' ? 'https://testnet.ergoplatform.com/en/transactions/' : 'https://ergexplorer.com/transactions/',
        ];
    }

    public function robots(): ResponseInterface
    {
        return $this->response->setContentType('text/plain')->setBody("User-agent: *\nDisallow: /api/\nSitemap: " . site_url('sitemap.xml') . "\n");
    }

    public function sitemap(): ResponseInterface
    {
        $urls = implode('', array_map(fn ($p) => '<url><loc>' . esc(site_url($p)) . '</loc></url>', ['', 'about', 'rules', 'stats']));
        return $this->response->setContentType('application/xml')
            ->setBody('<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . $urls . '</urlset>');
    }

    /** The pond (open around the clock), the rules and the contracts (for the page to build baits and for anyone to check). */
    public function state(): ResponseInterface
    {
        return $this->api(function () {
            // the same for everyone and polled by every open page: a few seconds old is fine, and spares the node
            $ttl = (int) env('FISHING_STATE_CACHE', 10);
            return $ttl > 0 ? cache()->remember('fishing_state', $ttl, fn () => $this->freshState()) : $this->freshState();
        });
    }

    private function freshState(): array
    {
        $c = F::contracts();
        return [
            'network'  => F::network(),
            'height'   => F::height(),
            'pond'     => [
                // the house share still free for new lines (each takes its top prize - bait); 0 = baits wait for funds
                'room'  => max(0, F::houseBalance() - F::FEE - F::MIN_BOX),
                'lines' => (int) F::query('SELECT COUNT(*) n FROM casts WHERE ending IS NULL')[0]['n'],
            ],
            'rules'    => [
                'baits' => F::baits(), 'unit' => F::UNIT, 'claimFee' => F::CLAIM_FEE, 'castBlocks' => F::CAST_BLOCKS,
                'revealWindow' => F::REVEAL_WINDOW, 'claimWindow' => F::CLAIM_WINDOW,
            ],
            'contracts' => array_map(fn ($x) => ['address' => $x['address'], 'ergoTree' => $x['ergoTree']], $c),
            'house'     => F::address(F::GAME), // housePk's address: where a self-claim sends the house's share
        ];
    }

    /**
     * The player's salt, accepted only once their line (Cast box) is in a block: earlier, the house would know the
     * result while the bait still waits for a match, and could match only losing baits.
     */
    public function salt(): ResponseInterface
    {
        return $this->api(function () {
            $salt = $this->request->getJsonVar('salt');
            if (! is_string($salt) || ! preg_match('/^[0-9a-f]{64}$/', $salt)) throw new BadRequest('Invalid salt');
            $hash = Wallet::blake2b256(hex2bin($salt));
            $rows = F::query('SELECT castBox, salt FROM casts WHERE saltHash = ?', [$hash]);
            if (! $rows) throw new PublicError('This bait has not been matched yet');
            foreach ($rows as $r) {
                if ($r['salt'] !== null) return ['ok' => true];
                if (! F::confirmed($r['castBox'])) throw new PublicError('The line is not in a block yet');
                F::exec('UPDATE casts SET salt = ?, updatedAt = ? WHERE castBox = ?', [$salt, date('c'), $r['castBox']]);
            }
            return ['ok' => true];
        });
    }

    /** An address's baits waiting for a match, and its lines with their results. */
    public function casts(): ResponseInterface
    {
        return $this->api(function () {
            $address = $this->request->getGet('address');
            if (! is_string($address) || strlen($address) > 64 || ($pk = Wallet::publicKey($address, F::network())) === null) {
                throw new BadRequest('Invalid wallet address');
            }
            $waiting = [];
            foreach (F::wallet()->boxes(F::contracts()['bait']['address']) as $b) {
                if (F::reg($b, 'R4', 'SigmaProp') !== $pk) continue;
                $waiting[] = ['boxId' => $b['boxId'], 'bait' => (int) $b['value'], 'saltHash' => F::reg($b, 'R5', 'Coll[Byte]'), 'box' => $b,
                    'confirmed' => F::confirmed($b['boxId'])];
            }
            $rows = F::query('SELECT * FROM casts WHERE player = ? ORDER BY createdAt DESC LIMIT 50', [$address]);
            $lines = array_map(function ($r) {
                // revealTx is written before the reveal is sent, so for an open line ask the node about its Revealed box
                // (only this player's, a box or two): unspent, mempool included = revealed; in a block but spent = a claim
                // is pending; nowhere = that reveal never landed (TAKE ALL must stay possible, CLAIM must not show)
                $revealed = $r['revealTx'] !== null;
                $claimPending = false;
                if ($revealed && $r['ending'] === null) {
                    $free = F::node('/utxo/withPool/byId/' . $r['revealedBox']) !== null;
                    $claimPending = ! $free && F::confirmed($r['revealedBox']);
                    $revealed = $free || $claimPending;
                }
                // the result is public once the secret is on chain; before that the secret stays here
                $prize = $r['prize'] !== null ? (int) $r['prize'] : ($revealed && $r['salt'] ? F::prize($r['secret'], $r['salt'], (int) $r['bait']) : null);
                return [
                    'castBox' => $r['castBox'], 'bait' => (int) $r['bait'], 'saltHash' => $r['saltHash'], 'castEnd' => (int) $r['castEnd'],
                    'matchTx' => $r['matchTx'], 'saltKnown' => $r['salt'] !== null,
                    'revealTx' => $revealed ? $r['revealTx'] : null, 'revealedBox' => $revealed ? $r['revealedBox'] : null,
                    'secret' => $revealed ? $r['secret'] : null, 'prize' => $prize, 'ending' => $r['ending'], 'endTx' => $r['endTx'],
                    // which step the page shows: the match tx still pending, or the line in a block waiting to be opened
                    'castConfirmed' => $revealed || $r['ending'] !== null || F::confirmed($r['castBox']),
                    'claimPending' => $claimPending,
                ];
            }, $rows);
            return ['height' => F::height(), 'waiting' => $waiting, 'lines' => $lines];
        });
    }

    /** One unspent box (for the page to build a cancel or take-all tx), mempool-aware. */
    public function box(string $id): ResponseInterface
    {
        return $this->api(function () use ($id) {
            if (! preg_match('/^[0-9a-f]{64}$/', $id)) throw new BadRequest('Invalid box id');
            return ['box' => F::node('/utxo/withPool/byId/' . $id) ?? throw new PublicError('This box has already been spent')];
        });
    }

    private function api(callable $fn): ResponseInterface
    {
        try {
            return $this->response->setJSON($fn());
        } catch (BadRequest $e) {
            return $this->response->setStatusCode(400)->setJSON(['error' => $e->getMessage()]);
        } catch (PublicError $e) {
            return $this->response->setStatusCode(409)->setJSON(['error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            // may carry node output or config: logged, never shown (CI's error page would dump $_SERVER with the mnemonic)
            log_message('error', 'fishing {class}: {msg} at {file}:{line}', ['class' => $e::class, 'msg' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            return $this->response->setStatusCode($e instanceof RuntimeException ? 503 : 500)->setJSON(['error' => 'Service temporarily unavailable, please try again']);
        }
    }
}
