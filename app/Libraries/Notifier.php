<?php

namespace App\Libraries;

/**
 * Operator e-mail from `fishing:run` when the house is in trouble: lines close to their reveal deadline still unrevealed
 * (past it, players take the whole Cast box), or the run failing again and again. Recipient from .env NOTIFY_EMAIL
 * (unset = off), SMTP from CodeIgniter's email.* settings. NOTIFY_OUTBOX=<file> appends the mails to that file instead
 * of sending them (local development, tests).
 */
final class Notifier
{
    public const REPEAT = 1800; // while a problem lasts, mail again at most this often: the reveal window is only ~1 hour

    public static function enabled(): bool
    {
        return (bool) env('NOTIFY_EMAIL');
    }

    /** Sends a plain-text mail; false (logged) on failure, so the caller retries on its next run. */
    public static function send(string $subject, string $body): bool
    {
        if ($outbox = env('NOTIFY_OUTBOX')) {
            return file_put_contents($outbox, "To: " . env('NOTIFY_EMAIL') . "\nSubject: $subject\n\n$body\n---\n", FILE_APPEND | LOCK_EX) !== false;
        }
        $email = service('email');
        $email->setTo(env('NOTIFY_EMAIL'));
        $email->setSubject($subject);
        $email->setMailType('text');
        $email->setMessage($body);
        if ($email->send(false)) return true;
        log_message('error', 'fishing notify: mail not sent: {debug}', ['debug' => $email->printDebugger(['headers'])]);
        return false;
    }

    /**
     * Whether to mail about $kind now: while $bad, once and then every REPEAT seconds; $state[$kind] remembers the last
     * mail and is cleared once the problem is gone, so the next one mails at once.
     */
    public static function due(array &$state, string $kind, bool $bad, int $now): bool
    {
        if (! $bad) {
            unset($state[$kind]);
            return false;
        }
        if (isset($state[$kind]) && $now - $state[$kind] < self::REPEAT) return false;
        $state[$kind] = $now;
        return true;
    }
}
