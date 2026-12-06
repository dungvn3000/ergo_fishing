<?php

use App\Libraries\Fishing as F;
use CodeIgniter\Test\CIUnitTestCase;
use Ergo\Wallet;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/** The parts of Fishing that need no node: the prize table, the env settings, line secrets, registers, the database. */
final class FishingTest extends CIUnitTestCase
{
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $k => $v) $this->env($k, $v);
        $this->saved = [];
        parent::tearDown();
    }

    // env() reads $_ENV, then $_SERVER, then getenv(): set all three, restore after the test
    private function env(string $k, ?string $v): void
    {
        if (! array_key_exists($k, $this->saved)) $this->saved[$k] = $_ENV[$k] ?? null;
        foreach ([&$_ENV, &$_SERVER] as &$a) {
            if ($v === null) unset($a[$k]); else $a[$k] = $v;
        }
        putenv($v === null ? $k : "$k=$v");
    }

    /** Each bait's Cast box holds the prize of its biggest fish, and only fish up to that one can bite. */
    public function testTopIsTheBiggestFishTheBaitBites(): void
    {
        $this->assertSame([150_000_000, 340_000_000, 600_000_000, 5_000_000_000], array_map(F::top(...), F::BAITS));
        foreach (F::BAITS as $bait) {
            $cuts = F::TIERS[intdiv($bait, F::UNIT)][1];
            $biggest = array_key_first(array_filter($cuts)); // rong, hoi, chep, ro: the first fish with any odds
            $this->assertSame(F::PRIZES[$biggest], F::top($bait), "bait $bait");
        }
    }

    /** RTP 96.5% for every bait, cuts in order and inside 65536: a typo in the table pays the wrong odds forever. */
    public function testEveryBaitPaysBack965Percent(): void
    {
        foreach (F::BAITS as $bait) {
            $cuts = F::TIERS[intdiv($bait, F::UNIT)][1];
            $paid = 0;
            foreach ($cuts as $i => $cut) {
                $this->assertGreaterThanOrEqual($cuts[$i - 1] ?? 0, $cut, "cuts of bait $bait in order");
                $paid += ($cut - ($cuts[$i - 1] ?? 0)) / 65536 * F::PRIZES[$i];
            }
            $this->assertLessThanOrEqual(65536, end($cuts));
            $this->assertEqualsWithDelta(0.965, $paid / $bait, 0.0005, "RTP of bait $bait");
        }
    }

    public function testBaitsStopAtFishingMaxBait(): void
    {
        $this->env('FISHING_MAX_BAIT', '300000000');
        $this->assertSame([100_000_000, 200_000_000, 300_000_000], F::baits());
        $this->env('FISHING_MAX_BAIT', '100000000');
        $this->assertSame([100_000_000], F::baits());
        $this->env('FISHING_MAX_BAIT', null);
        $this->assertSame(F::BAITS, F::baits(), 'unset = every bait');
    }

    /** One secret per bait box, from the mnemonic alone: the same after a restart, however .env quotes the mnemonic. */
    public function testSecretOf(): void
    {
        $box1 = str_repeat('a1', 32);
        $box2 = str_repeat('b2', 32);
        $this->env('HOUSE_MNEMONIC', 'test word list');
        $s = F::secretOf($box1);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $s);
        $this->assertSame($s, F::secretOf($box1), 'deterministic');
        $this->assertNotSame($s, F::secretOf($box2), 'one per box');
        $this->env('HOUSE_MNEMONIC', '"test word list"');
        $this->assertSame($s, F::secretOf($box1), 'quotes from .env do not change it');
        $this->env('HOUSE_MNEMONIC', 'other word list');
        $this->assertNotSame($s, F::secretOf($box1), 'another house, another secret');
    }

    /** Registers as the node gives them: hex or {serializedValue}; a missing, broken or wrongly typed one is null. */
    public function testRegisters(): void
    {
        $pk = str_repeat('ab', 32);
        $box = ['additionalRegisters' => ['R4' => '0e02abcd', 'R5' => ['serializedValue' => '040a'], 'R6' => "08cd02$pk", 'R7' => 'zz']];
        $this->assertSame('abcd', F::reg($box, 'R4', 'Coll[Byte]'));
        $this->assertSame(5, F::reg($box, 'R5', 'Int'));
        $this->assertSame("02$pk", F::reg($box, 'R6', 'SigmaProp'));
        $this->assertNull(F::reg($box, 'R4', 'Int'), 'wrong type');
        $this->assertNull(F::reg($box, 'R7', 'Int'), 'not a register');
        $this->assertNull(F::reg($box, 'R8', 'Int'), 'missing');
        $this->assertSame('0e02abcd', F::regHex($box, 'R4'));
        $this->assertSame('040a', F::regHex($box, 'R5'));
        $this->assertSame('', F::regHex($box, 'R9'));
    }

    /** A Cast box spent by a tx we did not record: ours if it made a Revealed box for this line, else the player's take-all. */
    public function testRevealedOut(): void
    {
        $h = str_repeat('cd', 32);
        $out = fn ($addr, $r7) => ['boxId' => "box-$addr", 'address' => $addr, 'additionalRegisters' => ['R7' => "0e20$r7"]];
        $tx = ['outputs' => [$out('player', $h), $out('revealed', str_repeat('ee', 32)), $out('revealed', $h)]];
        $this->assertSame('box-revealed', F::revealedOut($tx, 'revealed', $h));
        $this->assertNull(F::revealedOut(['outputs' => [$out('player', $h)]], 'revealed', $h), 'take-all pays the player');
        $this->assertNull(F::revealedOut(null, 'revealed', $h), 'tx unknown to the node');
    }

    public function testP2pkRoundTrip(): void
    {
        $this->env('ERGO_NETWORK', 'mainnet');
        $g = '0279be667ef9dcbbac55a06295ce870b07029bfcdb2dce28d959f2815b16f81798'; // secp256k1 generator: a valid key
        $address = F::p2pk($g);
        $this->assertStringStartsWith('9', $address);
        $this->assertSame($g, Wallet::publicKey($address, 'mainnet'));
    }

    /** The database file is created owner-only (it holds the line secrets and player salts) with its table. */
    #[RunInSeparateProcess] // db() keeps its PDO in a static: a fresh process opens the temp file, never a db another test opened
    public function testDatabase(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fishing-test-');
        unlink($file);
        $this->env('FISHING_DB', $file);
        $this->assertSame(0, (int) F::query('SELECT COUNT(*) n FROM casts')[0]['n']);
        F::exec('INSERT INTO casts (castBox, baitBox, player, bait, saltHash, secret, commitment, castEnd, matchTx, createdAt, updatedAt) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            ['c', 'b', 'p', 100_000_000, 'h', 's', 'm', 7, 't', 'now', 'now']);
        // PDO binds strings: compare bare columns, never an expression of them (castEnd + ? would compare as TEXT)
        $this->assertSame(1, (int) F::query('SELECT COUNT(*) n FROM casts WHERE castEnd < ?', ['10'])[0]['n']);
        $this->assertSame('600', substr(sprintf('%o', fileperms($file)), -3), 'owner only');
        foreach (['', '-wal', '-shm'] as $x) @unlink($file . $x);
    }
}
