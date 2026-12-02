<?php

declare(strict_types=1);

namespace Fomvasss\Visits\Listeners;

use Fomvasss\Visits\Contracts\StoresVisitAttribution;
use Fomvasss\Visits\Events\ConversionRecorded;
use Fomvasss\Visits\Support\AttributionSnapshot;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Writes the attribution snapshot into the conversion's model when it implements
 * StoresVisitAttribution. The first matching conversion wins: a later order.paid (often
 * inherited from a webhook) never replaces where the order came from.
 */
class StoreVisitAttribution
{
    public function handle(ConversionRecorded $conversion): void
    {
        $event = $conversion->event;
        $class = Relation::getMorphedModel((string) $event->eventable_type) ?? (string) $event->eventable_type;

        if (! class_exists($class) || ! is_subclass_of($class, StoresVisitAttribution::class) || ! is_subclass_of($class, Model::class)) {
            return;
        }

        /** @var Model&StoresVisitAttribution $model */
        $model = new $class();

        if (! $model->storesVisitAttributionFor((string) $event->name)) {
            return;
        }

        $snapshot = AttributionSnapshot::fromEvent($event);

        if ($snapshot === null) {
            return;
        }

        $column = $model->visitAttributionColumn();

        // a plain conditional update: no model events, no updated_at bump, no host global scopes
        // (a tenant scope set only in HTTP middleware) — and "first wins" holds even when two
        // conversions of the same model are processed at once
        $model->newQueryWithoutScopes()
            ->whereKey($event->eventable_id)
            ->whereNull($column)
            ->update([$column => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }
}
