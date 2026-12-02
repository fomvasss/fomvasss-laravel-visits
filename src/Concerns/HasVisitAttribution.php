<?php

declare(strict_types=1);

namespace Fomvasss\Visits\Concerns;

/**
 * Stores the visit attribution snapshot on the model at its first matching conversion.
 * Use together with HasVisits and implement StoresVisitAttribution:
 *
 *   class Order extends Model implements StoresVisitAttribution
 *   {
 *       use HasVisits, HasVisitAttribution;
 *
 *       protected string $visitAttributionColumn = 'attribution';    // optional, default 'attribution'
 *       protected array $visitAttributionEvents = ['order.placed'];  // optional, default: any conversion
 *   }
 */
trait HasVisitAttribution
{
    public function initializeHasVisitAttribution(): void
    {
        $this->mergeCasts([$this->visitAttributionColumn() => 'array']);
    }

    public function visitAttributionColumn(): string
    {
        return property_exists($this, 'visitAttributionColumn') ? $this->visitAttributionColumn : 'attribution';
    }

    public function storesVisitAttributionFor(string $event): bool
    {
        $events = property_exists($this, 'visitAttributionEvents') ? $this->visitAttributionEvents : null;

        return $events === null || in_array($event, $events, true);
    }
}
