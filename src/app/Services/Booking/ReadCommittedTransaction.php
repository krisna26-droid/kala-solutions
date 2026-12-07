<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Exceptions\BookingConflictException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class ReadCommittedTransaction
{
    /**
     * Execute a database transaction under READ COMMITTED isolation with automatic retry
     * on MySQL deadlock (error 1213) and clean mapping of duplicate key (1062) to 409 Conflict.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function run(callable $callback, int $maxDeadlockAttempts = 3): mixed
    {
        $attempt = 0;
        // A deadlock rolls back the whole InnoDB transaction, so only the outermost
        // caller may retry; nested calls must let the error bubble up to it.
        $isOutermost = DB::transactionLevel() === 0;

        while (true) {
            $attempt++;
            try {
                if ($isOutermost) {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                }

                return DB::transaction($callback);
            } catch (QueryException $e) {
                $mysqlCode = (int) ($e->errorInfo[1] ?? 0);

                // MySQL Deadlock (1213) or Lock Wait Timeout (1205) -> retry with jitter
                if ($isOutermost && in_array($mysqlCode, [1213, 1205], true) && $attempt < $maxDeadlockAttempts) {
                    usleep(random_int(15_000, 60_000) * $attempt);
                    continue;
                }

                // MySQL Duplicate Key (1062) on room_nights unique constraint -> HTTP 409 Conflict
                if ($mysqlCode === 1062 && str_contains($e->getMessage(), 'uq_room_nights_guard')) {
                    throw new BookingConflictException(
                        'Selected room is already occupied or blocked Out-of-Order for one or more dates.',
                        409,
                        $e
                    );
                }

                throw $e;
            }
        }
    }
}
