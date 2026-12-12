<?php

declare(strict_types=1);

namespace IndianOpinion\PostEmbeddings\Index;

use IndianOpinion\PostEmbeddings\Clock;

/**
 * A lock in an option row holding a token and an expiry ten minutes ahead.
 * The drain and the backfill share it, so the same pending row is never sent
 * by both at once.
 *
 * With a database handle (production), every step is one atomic statement
 * against the options table, never the options API: add_option() checks for
 * the row and then upserts, and update_option() followed by get_option()
 * reads the caller's own cache, so two racing processes could both be told
 * they won. A fresh lock is taken with `INSERT IGNORE` on the unique
 * option_name (won when one row was inserted). A lock past its expiry is
 * taken over with an UPDATE conditioned on the exact expired value read
 * (won when one row changed), so of several takers only one wins. Refresh
 * and release are conditioned on the value this holder wrote.
 *
 * Without a handle (the unit tests' in-memory options) the options API is
 * used, which is atomic there.
 */
final class DrainLock
{
    public const OPTION = 'post_embeddings_drain_lock';
    public const TTL = 600;

    private ?string $token = null;

    /** The serialized value this holder last wrote, for the conditional writes. */
    private ?string $held = null;

    public function __construct(private readonly Clock $clock, private readonly ?\wpdb $db = null)
    {
    }

    public function acquire(): bool
    {
        $token = bin2hex(random_bytes(8));
        $value = ['token' => $token, 'expires' => $this->clock->now() + self::TTL];
        if ($this->db !== null) {
            return $this->acquireAtomic($token, $value);
        }
        if (add_option(self::OPTION, $value, '', false)) {
            $this->token = $token;

            return true;
        }
        $current = get_option(self::OPTION);
        if (self::expiresOf($current) > $this->clock->now()) {
            return false;
        }
        update_option(self::OPTION, $value, false);
        $check = get_option(self::OPTION);
        if (is_array($check) && ($check['token'] ?? null) === $token) {
            $this->token = $token;

            return true;
        }

        return false;
    }

    /**
     * Pushes the expiry of a held lock ten minutes ahead, so a long backfill
     * is not taken over between batches. False when the lock is not ours.
     */
    public function refresh(): bool
    {
        if ($this->token === null) {
            return false;
        }
        $value = ['token' => $this->token, 'expires' => $this->clock->now() + self::TTL];
        if ($this->db !== null) {
            $next = serialize($value);
            $changed = $this->db->query((string) $this->db->prepare(
                'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s',
                $this->db->options,
                $next,
                self::OPTION,
                (string) $this->held
            ));
            $this->forgetCache();
            // Zero rows changed also when the new value equals the old one
            // (refreshed twice in the same second): still ours then.
            if ($changed === 1 || ($changed === 0 && $next === $this->held && $this->rawValue() === $next)) {
                $this->held = $next;

                return true;
            }
            $this->token = null;
            $this->held = null;

            return false;
        }
        $current = get_option(self::OPTION);
        if (!is_array($current) || ($current['token'] ?? null) !== $this->token) {
            $this->token = null;

            return false;
        }
        update_option(self::OPTION, $value, false);

        return true;
    }

    public function release(): void
    {
        if ($this->token === null) {
            return;
        }
        if ($this->db !== null) {
            $this->db->query((string) $this->db->prepare(
                'DELETE FROM %i WHERE option_name = %s AND option_value = %s',
                $this->db->options,
                self::OPTION,
                (string) $this->held
            ));
            $this->forgetCache();
            $this->token = null;
            $this->held = null;

            return;
        }
        $current = get_option(self::OPTION);
        if (is_array($current) && ($current['token'] ?? null) === $this->token) {
            delete_option(self::OPTION);
        }
        $this->token = null;
    }

    /** @param array{token: string, expires: int} $value */
    private function acquireAtomic(string $token, array $value): bool
    {
        $db = $this->db;
        if ($db === null) {
            return false;
        }
        $next = serialize($value);
        $inserted = $db->query((string) $db->prepare(
            "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $db->options,
            self::OPTION,
            $next
        ));
        if ($inserted === 1) {
            return $this->won($token, $next);
        }
        $raw = $this->rawValue();
        if ($raw === null) {
            // Released between the insert and the read: the next run takes it.
            return false;
        }
        if (self::expiresInRaw($raw) > $this->clock->now()) {
            return false;
        }
        $taken = $db->query((string) $db->prepare(
            'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s',
            $db->options,
            $next,
            self::OPTION,
            $raw
        ));
        if ($taken === 1) {
            return $this->won($token, $next);
        }

        return false;
    }

    private function won(string $token, string $serialized): bool
    {
        $this->token = $token;
        $this->held = $serialized;
        $this->forgetCache();

        return true;
    }

    private function rawValue(): ?string
    {
        $db = $this->db;
        if ($db === null) {
            return null;
        }
        $raw = $db->get_var((string) $db->prepare(
            'SELECT option_value FROM %i WHERE option_name = %s',
            $db->options,
            self::OPTION
        ));

        return is_string($raw) ? $raw : null;
    }

    /** Keeps get_option() callers from reading a stale cached lock. */
    private function forgetCache(): void
    {
        wp_cache_delete(self::OPTION, 'options');
    }

    /**
     * The expiry in a stored value, read without unserializing it: the row
     * is written by this class as a serialized array with an integer
     * `expires`. Anything else counts as expired, as in the options path.
     */
    private static function expiresInRaw(string $raw): int
    {
        return preg_match('/s:7:"expires";i:(-?\d+);/', $raw, $m) === 1 ? (int) $m[1] : 0;
    }

    private static function expiresOf(mixed $value): int
    {
        return is_array($value) && isset($value['expires']) ? (int) $value['expires'] : 0;
    }
}
