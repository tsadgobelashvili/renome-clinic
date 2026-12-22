<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Shared transaction lock for drawer closing, posting, additions and corrections. */
final class CashboxWorkflow
{
    public static function transaction(callable $callback): mixed
    {
        return DB::transaction(function () use ($callback) {
            self::lock();

            return $callback();
        }, 3);
    }

    public static function lock(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Cash workflow requires a transaction.');
        }
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(?, ?)', [20261222, 2359]);
        } elseif (DB::connection()->getDriverName() !== 'sqlite') {
            throw new \RuntimeException('Cash workflow lock supports PostgreSQL and isolated SQLite tests only.');
        }
    }
}
