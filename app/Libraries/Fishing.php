<?php

namespace App\Libraries;

use Ergo\Register;
use Ergo\Wallet;
use PDO;
use RuntimeException;

/**
 * Settings, the house wallet, the three contracts and the database, shared by the API and `php spark fishing:run`.
 * The house uses two addresses of one mnemonic: index 0 = treasury (fund it; spent when the game account runs short),
 * index 1 = game account (its key is housePk in the contracts; pays line shares and reveal fees first, receives every
 * change, the house share of claims and sweeps: the profit builds up here).
 */
final class Fishing
{
    public const FEE = 1_100_000;          // miner fee of every house tx
    public const MIN_BOX = 1_000_000;      // smallest value a box may hold
    public const TREASURY = 0;
    public const GAME = 1;

    // contract constants (contracts/*.es): changing one changes the contract addresses
    public const UNIT = 10_000_000;         // 0.01 ERG: baits are 1, 2, 3 or 5 units
    public const BAITS = [1 * self::UNIT, 2 * self::UNIT, 3 * self::UNIT, 5 * self::UNIT];
    // per bait (units): its top prize in tenths of the bait (what its Cast box holds) and cumulative cuts out of 65536
    // for rong, hoi, chep, ro. A bait bites only fish up to its own size.
    public const TIERS = [
        1 => [15, [0, 0, 0, 42160]],
        2 => [17, [0, 0, 34337, 40829]],
        3 => [20, [0, 26443, 32784, 39125]],
        5 => [100, [4047, 14494, 24941, 35388]],
    ];
    public const PRIZES = [500_000_000, 60_000_000, 34_000_000, 15_000_000]; // fixed, per fish: rong, hoi, chep, ro
    public const BAIT_NAMES = [1 => 'Earthworm', 2 => 'Silver Shrimp', 3 => 'Cricket', 5 => 'Magic Bait']; // per unit, same as fishing-tx.js
    public const MAX_WAIT = 3;             // castEnd at most this many blocks ahead when matching: results come fast, by contract
    public const REVEAL_WINDOW = 30;       // blocks after castEnd to reveal
    public const CLAIM_WINDOW = 720;       // blocks (~24h) after the reveal window to claim
    public const CLAIM_FEE = 1_100_000;    // taken from the prize

    // server rules (not in the contracts)
    public const CAST_BLOCKS = 1;          // castEnd = next block + this: the match tx has 2 blocks to land (one block was too tight:
                                           // a tx that misses it stays in the mempool, invalid, and keeps the bait locked until evicted)
    public const MATCH_PER_TX = 50;
    public const FUND_INPUTS = 100;        // a match tx spends at most this many small house boxes (merging dust) before big ones
    public const DUST = 1_000_000_000;     // house boxes under 1 ERG are merged into the next match's change
    public const REVEAL_PER_TX = 100;
    public const REVEAL_DELAY = 0;         // extra blocks after castEnd before revealing: 0 = the block right after castEnd

    public static function wallet(): Wallet
    {
        static $wallet;
        return $wallet ??= new Wallet(
            env('ERGO_CLI') ?: ROOTPATH . 'vendor/dungvn3000/ergo_php/ergo-wallet.mjs',
            trim((string) env('HOUSE_MNEMONIC'), " \"'") ?: throw new RuntimeException('HOUSE_MNEMONIC is not set'),
            self::network(),
            env('NODE_BIN', 'node'),
            env('ERGO_NODE_URL') ?: null,
        );
    }

    public static function network(): string
    {
        return env('ERGO_NETWORK', 'mainnet');
    }

    /** Baits the house matches now: the contract's, up to FISHING_MAX_BAIT (start small on mainnet). */
    public static function baits(): array
    {
        $max = (int) env('FISHING_MAX_BAIT', max(self::BAITS));
        return array_values(array_filter(self::BAITS, fn ($b) => $b <= $max));
    }

    /** Address of the house's index $i, cached (deriving it spawns the CLI). */
    public static function address(int $i): string
    {
        static $memo = [];
        $key = 'fishing_addr_' . $i . '_' . hash('sha256', env('HOUSE_MNEMONIC') . self::network());
        return $memo[$i] ??= cache()->remember($key, 30 * 86400, fn () => self::wallet()->addresses($i)[0]['address']);
    }

    public static function housePk(): string
    {
        return Wallet::publicKey(self::address(self::GAME), self::network()) ?? throw new RuntimeException('game address is not P2PK');
    }

    /**
     * ['bait' | 'cast' | 'revealed' => ['ergoTree', 'address', 'script', 'constants']]: Revealed first, Cast pins its hash,
     * Bait pins Cast's. 'constants' are what the source was compiled with, shown on the rules page so anyone can recompile.
     */
    public static function contracts(): array
    {
        static $memo;
        if ($memo) return $memo;
        $src = fn ($n) => (string) file_get_contents(ROOTPATH . "contracts/$n.es");
        // the compile constants are in the key too: changing one (e.g. UNIT) without touching the .es files must recompile
        $key = 'fishing_contracts_' . md5($src('bait') . $src('cast') . $src('revealed') . self::housePk() . self::network()
            . implode(',', [self::UNIT, self::MAX_WAIT, self::REVEAL_WINDOW, self::CLAIM_WINDOW, self::CLAIM_FEE]));
        return $memo = cache()->remember($key . '_v2', 30 * 86400, function () use ($src) {
            $w = self::wallet();
            $hash = fn ($c) => 'bytes:' . Wallet::blake2b256(hex2bin($c['ergoTree']));
            // [name, constants]: compiled in this order, each later script pins the hash of the one before
            $out = [];
            $build = function (string $name, array $consts) use ($w, $src, &$out) {
                $out[$name] = $w->compile($src($name), $consts) + ['script' => $src($name), 'constants' => $consts];
                return $out[$name];
            };
            $revealed = $build('revealed', ['housePk' => 'pk:' . self::housePk(), 'revealWindow' => 'int:' . self::REVEAL_WINDOW,
                'claimWindow' => 'int:' . self::CLAIM_WINDOW, 'claimFee' => 'long:' . self::CLAIM_FEE, 'unit' => 'long:' . self::UNIT]);
            $cast = $build('cast', ['revealWindow' => 'int:' . self::REVEAL_WINDOW, 'revealedHash' => $hash($revealed)]);
            $build('bait', ['housePk' => 'pk:' . self::housePk(), 'unit' => 'long:' . self::UNIT, 'maxWait' => 'int:' . self::MAX_WAIT, 'castHash' => $hash($cast)]);
            return ['bait' => $out['bait'], 'cast' => $out['cast'], 'revealed' => $out['revealed']];
        });
    }

    /** Prize (nanoERG, before the claim fee) of a line for a secret and salt (hex): same table as revealed.es. */
    public static function prize(string $secretHex, string $saltHex, int $bait): int
    {
        $h = hex2bin(Wallet::blake2b256(hex2bin($secretHex) . hex2bin($saltHex)));
        $roll = ord($h[0]) * 256 + ord($h[1]);
        foreach (self::TIERS[intdiv($bait, self::UNIT)][1] as $i => $cut) {
            if ($roll < $cut) return self::PRIZES[$i];
        }
        return 0;
    }

    /** What a bait's Cast box holds: the prize of the biggest fish it can bite. */
    public static function top(int $bait): int
    {
        return intdiv($bait * self::TIERS[intdiv($bait, self::UNIT)][0], 10);
    }

    public static function node(string $path): mixed
    {
        return self::wallet()->node()->get($path);
    }

    public static function height(): int
    {
        return self::wallet()->node()->height();
    }

    /** True when the box is in a block (the extra index knows only confirmed boxes). */
    public static function confirmed(string $boxId): bool
    {
        return self::node('/blockchain/box/byId/' . $boxId) !== null;
    }

    /** The Revealed box a node tx made for the line with this saltHash, or null: tells our reveal from a player's take-all. */
    public static function revealedOut(?array $tx, string $revealedAddress, string $saltHash): ?string
    {
        foreach ($tx['outputs'] ?? [] as $o) {
            if (($o['address'] ?? '') === $revealedAddress && self::reg($o, 'R7', 'Coll[Byte]') === $saltHash) return $o['boxId'];
        }
        return null;
    }

    /** Register value of a node box, or null when it is missing or not of $type. */
    public static function reg(array $box, string $r, string $type): mixed
    {
        try {
            $d = Register::decode($box['additionalRegisters'][$r] ?? '');
        } catch (\InvalidArgumentException) {
            return null;
        }
        return $d['type'] === $type ? $d['value'] : null;
    }

    /** Serialized register hex of a node box (node boxes hold hex or {serializedValue}). */
    public static function regHex(array $box, string $r): string
    {
        $v = $box['additionalRegisters'][$r] ?? '';
        return is_array($v) ? (string) ($v['serializedValue'] ?? '') : (string) $v;
    }

    public static function p2pk(string $pubKey): string
    {
        return Wallet::addressFromTree('0008cd' . $pubKey, self::network())['address'];
    }

    /** Submits a signed tx (from build --sign); returns its id. */
    public static function submit(array $signed): string
    {
        // PHP decodes {} as [] and {"0": ...} as a list, and would send both back as JSON arrays: the node wants objects there
        $obj = fn ($v) => (object) $v;
        foreach ($signed['inputs'] as &$in) $in['spendingProof']['extension'] = $obj($in['spendingProof']['extension'] ?? []);
        foreach ($signed['outputs'] as &$out) $out['additionalRegisters'] = $obj($out['additionalRegisters'] ?? []);
        unset($in, $out);
        $r = self::wallet()->node()->post('/transactions', $signed);
        return is_string($r) ? $r : $signed['id'];
    }

    public static function db(): PDO
    {
        static $db;
        if ($db) return $db;
        $file = env('FISHING_DB') ?: WRITEPATH . 'fishing.sqlite';
        $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        @chmod($file, 0600); // line secrets and player salts: owner only
        $db->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000;');
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS casts (
              castBox TEXT PRIMARY KEY, baitBox TEXT NOT NULL, player TEXT NOT NULL, bait INTEGER NOT NULL, saltHash TEXT NOT NULL,
              secret TEXT NOT NULL, commitment TEXT NOT NULL, castEnd INTEGER NOT NULL, matchTx TEXT NOT NULL, salt TEXT, revealTx TEXT, revealedBox TEXT,
              prize INTEGER, endTx TEXT, ending TEXT, createdAt TEXT NOT NULL, updatedAt TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS casts_player ON casts(player);
            CREATE INDEX IF NOT EXISTS casts_salt ON casts(saltHash);
            CREATE INDEX IF NOT EXISTS casts_open ON casts(ending);
            SQL);
        return $db;
    }

    public static function query(string $sql, array $args = []): array
    {
        $st = self::db()->prepare($sql);
        $st->execute($args);
        return $st->fetchAll();
    }

    public static function exec(string $sql, array $args = []): void
    {
        self::db()->prepare($sql)->execute($args);
    }

    /**
     * A line's secret, derived from the house mnemonic and its bait box id: nothing to store before the match tx goes
     * out, nothing lost with the database, and unguessable without the mnemonic. Never reused: box ids are unique.
     */
    public static function secretOf(string $baitBoxId): string
    {
        return hash_hmac('sha256', 'ergofishing-line:' . $baitBoxId, trim((string) env('HOUSE_MNEMONIC'), " \"'"));
    }

    /**
     * Unspent boxes of an address that are in a block and not being spent by a pending tx: what the house may spend
     * without chaining on the mempool. One node request per 500 boxes (not one per box).
     */
    public static function confirmedBoxes(string $address): array
    {
        $boxes = [];
        for ($offset = 0; ; $offset += 500) {
            $got = self::wallet()->node()->post("/blockchain/box/unspent/byAddress?offset=$offset&limit=500&sortDirection=asc&includeUnconfirmed=false&excludeMempoolSpent=true", $address)
                ?? throw new RuntimeException('the node has no extra index');
            array_push($boxes, ...$got);
            if (count($got) < 500) return $boxes;
        }
    }

    /** House money a match or a reveal may spend: confirmed boxes without tokens of the game account and the treasury. */
    public static function funds(): array
    {
        $plain = fn (int $i) => array_filter(self::confirmedBoxes(self::address($i)), fn ($b) => empty($b['assets']));
        return array_values([...$plain(self::GAME), ...$plain(self::TREASURY)]);
    }

    /** House ERG in blocks (game + treasury): two balance requests, for the page's "room". */
    public static function houseBalance(): int
    {
        return array_sum(array_map(fn ($i) => (int) self::wallet()->balance(self::address($i))['nanoErgs'], [self::GAME, self::TREASURY]));
    }
}
