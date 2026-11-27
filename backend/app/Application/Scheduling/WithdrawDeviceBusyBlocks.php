<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use App\Domain\Scheduling\BusySource;
use App\Models\User;

/**
 * DELETE /me/busy-blocks: the caller turned calendar access off, or no calendar is marked Busy
 * any more. An empty PUT cannot say that - it asserts "free for the whole window" - so this
 * removes the device blocks AND the sync cursor, returning the caller to "unknown" in every
 * availability search. Idempotent: withdrawing twice, or before any sync, does nothing.
 * Manual blocks, should a writer for them ever exist, are not the device's to withdraw.
 */
final readonly class WithdrawDeviceBusyBlocks
{
    public function __construct(private BusyBlockRepository $blocks) {}

    public function execute(User $actor): void
    {
        $this->blocks->forget($actor->id, BusySource::Device);
    }
}
