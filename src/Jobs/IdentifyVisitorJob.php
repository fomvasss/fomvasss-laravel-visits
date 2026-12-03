<?php

declare(strict_types=1);

namespace Fomvasss\Visits\Jobs;

use Fomvasss\Visits\Support\VisitorIdentityMerger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Visits::identify() for a visitor whose row doesn't exist yet: its first RecordVisitJob is
 * still in the queue (a guest who checks out seconds after landing, a queue that lags behind
 * during a deploy). Dispatched to the same queue, so it normally runs after that job; with
 * several workers it may still come first, so it is released and retried a few times.
 */
class IdentifyVisitorJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 4;

    public int $backoff = 15;

    public function __construct(
        public readonly string $userType,
        public readonly int|string $userId,
        public readonly string $token,
    ) {
    }

    public function handle(VisitorIdentityMerger $merger): void
    {
        $class = Relation::getMorphedModel($this->userType) ?? $this->userType;
        $user = class_exists($class) ? (new $class())->newQueryWithoutScopes()->find($this->userId) : null;

        if (! $user instanceof Authenticatable) {
            return;
        }

        if (! $merger->merge($user, $this->token) && $this->attempts() < $this->tries) {
            $this->release($this->backoff);
        }
    }
}
