<?php

declare(strict_types=1);

namespace Fomvasss\Visits\Contracts;

/**
 * A model that keeps where its visitor came from — a snapshot of UTM, referrer and click IDs taken
 * at the conversion (Visits::track('order.placed', $order)) and written into one of its own
 * columns. Implemented by the HasVisitAttribution trait; see the StoreVisitAttribution listener.
 */
interface StoresVisitAttribution
{
    /** Column the snapshot is written to (JSON). */
    public function visitAttributionColumn(): string;

    /** Whether a conversion with this event name should store the snapshot. */
    public function storesVisitAttributionFor(string $event): bool;
}
