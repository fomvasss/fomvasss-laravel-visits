<?php

declare(strict_types=1);

namespace Fomvasss\Visits\Support;

use Fomvasss\Visits\Models\Event;
use Fomvasss\Visits\Models\Scopes\WithoutBotsScope;

/**
 * Where the visitor of a conversion came from, as a plain array to keep on the host model:
 * the session of the conversion on the top level (last touch — what filters and reports use),
 * the visitor's very first touch under `first`. Self-contained, so the host's copy survives
 * visits:prune.
 */
class AttributionSnapshot
{
    /**
     * @return array<string, mixed>|null null when the event has no session/visitor anymore (pruned)
     */
    public static function fromEvent(Event $event): ?array
    {
        $session = ModelResolver::session()::withoutGlobalScope(WithoutBotsScope::class)->find($event->session_id);
        $visitor = ModelResolver::visitor()::withoutGlobalScope(WithoutBotsScope::class)->find($event->visitor_id);

        if (! $session || ! $visitor) {
            return null;
        }

        return [
            'source' => $session->utm_source,
            'medium' => $session->utm_medium,
            'campaign' => $session->utm_campaign,
            'content' => $session->utm_content,
            'term' => $session->utm_term,
            'ref' => $session->ref,
            'referrer_host' => $session->referrer_host,
            'landing_url' => $session->landing_url,
            'search_term' => $session->search_term,
            'params' => $session->extra_params ?: null,
            'device_type' => $session->device_type,
            'country_code' => $session->country_code,
            'city' => $session->city,
            'first' => [
                'source' => $visitor->utm_source,
                'medium' => $visitor->utm_medium,
                'campaign' => $visitor->utm_campaign,
                'content' => $visitor->utm_content,
                'term' => $visitor->utm_term,
                'ref' => $visitor->ref,
                'referrer_host' => $visitor->first_referrer_host,
                'landing_url' => $visitor->first_landing_url,
                'seen_at' => $visitor->first_seen_at?->toIso8601String(),
            ],
            'event' => $event->name,
            'recorded_at' => $event->created_at?->toIso8601String(),
            'visitor_id' => $visitor->getKey(),
            'session_id' => $session->getKey(),
        ];
    }
}
