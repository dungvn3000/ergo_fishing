<?php

namespace App\Commands;

use App\Libraries\Fishing as F;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Ergo\Wallet;
use InvalidArgumentException;
use RuntimeException;

/** Sends ERG out of the house wallet (game + treasury), to take profit or empty it. Shows what it will do and asks first. */
class Send extends BaseCommand
{
    protected $group       = 'ErgoFishing';
    protected $name        = 'fishing:send';
    protected $description = 'Send ERG from the house wallet to an address (asks first).';
    protected $usage       = 'fishing:send <address> [<ERG>] [--keep <ERG>] [--dry-run] [--yes]';
    protected $arguments   = [
        'address' => 'Where to send.',
        'ERG'     => 'Amount in ERG (or --keep).',
    ];
    protected $options = [
        '--keep'    => 'Instead of an amount: send everything but this many ERG (--keep 0 empties the wallet).',
        '--dry-run' => 'Build and sign the transaction, do not send it.',
        '--yes'     => 'Do not ask for confirmation.',
    ];

    public function run(array $params)
    {
        // the same lock as fishing:run: a match at the same moment would pick a box this spends
        $lock = fopen(WRITEPATH . 'fishing.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            CLI::error('fishing:run is in progress, try again in a moment.');
            return EXIT_ERROR;
        }
        try {
            $this->send($params);
        } catch (RuntimeException|InvalidArgumentException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }
        return EXIT_SUCCESS;
    }

    private function send(array $params): void
    {
        $to = $params[0] ?? throw new InvalidArgumentException('usage: php spark ' . $this->usage);
        if (! Wallet::isValidAddress($to, F::network())) throw new InvalidArgumentException('not a ' . F::network() . " address: $to");
        if (in_array($to, [F::address(F::GAME), F::address(F::TREASURY)], true)) throw new InvalidArgumentException('that is a house address itself');
        $keep = CLI::getOption('keep');
        if ((($params[1] ?? null) === null) === ($keep === null)) throw new InvalidArgumentException('give an amount in ERG or --keep <ERG>, not both');

        $total = F::houseBalance();
        $amount = $keep !== null ? $total - (int) Wallet::toNano((string) $keep) - F::FEE : (int) Wallet::toNano((string) $params[1]);
        if ($amount < F::MIN_BOX) throw new RuntimeException('nothing to send (min 0.001 ERG): the house has ' . Wallet::fromNano((string) $total) . ' ERG');
        if ($amount + F::FEE > $total) {
            throw new RuntimeException(sprintf('the house has %s ERG: it cannot pay %s ERG + fee', Wallet::fromNano((string) $total), Wallet::fromNano((string) $amount)));
        }

        $dryRun = (bool) CLI::getOption('dry-run');
        $left = $total - $amount - F::FEE;
        CLI::write(sprintf('Send %s ERG to %s. The house keeps %s ERG.', Wallet::fromNano((string) $amount), $to, Wallet::fromNano((string) $left)));
        $open = (int) F::query('SELECT COUNT(*) n FROM casts WHERE ending IS NULL')[0]['n'];
        // open lines need house boxes to pay their reveal fees, or players take the whole Cast box after revealEnd
        if ($open > 0 && $left < F::FEE + F::MIN_BOX) CLI::write("Warning: $open lines are open and the house would have nothing left to reveal them.", 'yellow');
        if (! $dryRun && ! CLI::getOption('yes') && CLI::prompt('Send it?', ['n', 'y']) !== 'y') {
            CLI::write('Not sent.');
            return;
        }
        // boxes of both house addresses can be spent; change goes to the first, the game account
        $r = F::wallet()->send($to, (string) $amount, fee: (string) F::FEE, index: [F::GAME, F::TREASURY], dryRun: $dryRun);
        CLI::write('tx: ' . $r['txId'] . ($dryRun ? ' (dry run, not sent)' : ''));
    }
}
