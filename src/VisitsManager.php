<?php

declare(strict_types=1);

namespace Fomvasss\Visits;

use Fomvasss\Visits\Jobs\IdentifyVisitorJob;
use Fomvasss\Visits\Jobs\RecordVisitJob;
use Fomvasss\Visits\Models\Event;
use Fomvasss\Visits\Models\Scopes\WithoutBotsScope;
use Fomvasss\Visits\Support\AttributionSnapshot;
use Fomvasss\Visits\Support\PayloadBuilder;
use Fomvasss\Visits\Support\RequestInspector;
use Fomvasss\Visits\Support\TokenResolver;
use Fomvasss\Visits\Support\VisitorIdentityMerger;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;

/**
 * Entry point for custom actions from host application code:
 *
 *   Visits::track('order.placed', $order, ['amount' => $order->total]);
 *
 * Goes through the same async pipeline as page views — resolves the visitor token from the
 * current request (cookie/client header), attaches to whichever Session is currently open.
 */
class VisitsManager
{
    /** how long track() remembers an eventable's visitor for inheritFrom — the stored event covers it after that */
    private const EVENTABLE_TOKEN_TTL = 60 * 60 * 24;

    public function __construct(
        private readonly Request $request,
        private readonly TokenResolver $tokenResolver,
        private readonly PayloadBuilder $payloadBuilder,
        private readonly RequestInspector $requestInspector,
        private readonly VisitorIdentityMerger $identityMerger,
    ) {
    }

    /**
     * @param  string|null  $inheritFrom  event name to inherit the visitor from when this
     *   request carries no identity signal of its own (no header/cookie) — typically a
     *   server-to-server call (a payment webhook) with no browser identity to resolve.
     *   Looks up $eventable->latestVisitEvent($inheritFrom)->first()->visitor, so $eventable must use
     *   HasVisits and already have a tracked event with that name. Ignored (and never needed)
     *   when the request already carries a real identity signal — a live browser request is
     *   always trusted over inherited history.
     */
    public function track(string $name, ?Model $eventable = null, ?array $meta = null, ?string $inheritFrom = null): void
    {
        if (! config('visits.enabled', true)) {
            return;
        }

        $inheritedToken = null;

        $token = $this->tokenResolver->resolve($this->request, function () use ($eventable, $inheritFrom, &$inheritedToken) {
            return $inheritedToken = $this->inheritedToken($eventable, $inheritFrom);
        });

        // remembered right away, not only through the queued event: a later inheritFrom (the
        // checkout of this cart a second later) must find the visitor even before RecordVisitJob ran
        if ($eventable) {
            Cache::put($this->eventableTokenKey($eventable, $name), $token, self::EVENTABLE_TOKEN_TTL);
        }

        // the calling route may not have gone through TrackVisit (e.g. a POST-only checkout
        // route, which the middleware never tracks) — queue the cookie here too so a
        // first-ever interaction that happens to be a custom action still gets one.
        Cookie::queue(
            (string) config('visits.cookie.name'),
            $token,
            (int) config('visits.cookie.ttl_minutes'),
        );

        $payload = $this->payloadBuilder->build(
            request: $this->request,
            token: $token,
            type: Event::TYPE_ACTION,
            name: $name,
            eventable: $eventable,
            meta: $meta,
            inherited: $inheritedToken !== null && $token === $inheritedToken,
        );

        RecordVisitJob::dispatch($payload)
            ->onConnection(config('visits.queue.connection'))
            ->onQueue(config('visits.queue.queue'));
    }

    /**
     * Links the current request's Visitor to $user, the same way MergeVisitorIdentity does on
     * Laravel's own Login event — but for identity established WITHOUT an actual login: a
     * guest checkout that matched or created a User by email/phone, for example. Deliberately
     * not implemented by dispatching a fake Login event — that would mislead any other Login
     * listener (a security notification, fraud check, ...) into treating a mere form submission
     * as an authenticated sign-in. Use the real Login event (or let it fire on its own via
     * Auth::attempt()/Auth::login()) for actual authentication instead.
     *
     * When the visitor's row doesn't exist yet (its first RecordVisitJob is still queued), the
     * link is queued too, on the visits queue. $eventable/$inheritFrom work as in track(): a
     * request without its own identity (an API checkout of a frontend that sends no
     * X-Visitor-Id) links the visitor of $eventable's latest $inheritFrom event instead.
     */
    public function identify(Authenticatable $user, ?Model $eventable = null, ?string $inheritFrom = null): void
    {
        if (! config('visits.enabled', true)) {
            return;
        }

        $inheritedToken = null;

        $token = $this->tokenResolver->resolve($this->request, function () use ($eventable, $inheritFrom, &$inheritedToken) {
            return $inheritedToken = $this->inheritedToken($eventable, $inheritFrom);
        });

        if ($this->identityMerger->merge($user, $token)) {
            return;
        }

        // no identity signal and nothing inherited: the token was just generated, no visitor will ever have it
        if (! $this->tokenResolver->hasRequestIdentity($this->request) && $token !== $inheritedToken) {
            return;
        }

        // the visitor's first RecordVisitJob is still queued — link it once that has run
        IdentifyVisitorJob::dispatch(
            $user instanceof Model ? $user->getMorphClass() : $user::class,
            $user->getAuthIdentifier(),
            $token,
        )
            ->onConnection(config('visits.queue.connection'))
            ->onQueue(config('visits.queue.queue'));
    }

    /** token of the visitor of $eventable's latest $inheritFrom event, for a request without its own identity */
    private function inheritedToken(?Model $eventable, ?string $inheritFrom): ?string
    {
        if (! $inheritFrom || ! $eventable) {
            return null;
        }

        $cached = Cache::get($this->eventableTokenKey($eventable, $inheritFrom));

        if (is_string($cached) || ! method_exists($eventable, 'latestVisitEvent')) {
            return $cached;
        }

        return $eventable->latestVisitEvent($inheritFrom)->first()?->visitor?->token;
    }

    private function eventableTokenKey(Model $eventable, string $name): string
    {
        return 'visits:eventable-token:' . $eventable->getMorphClass() . ':' . $eventable->getKey() . ':' . $name;
    }

    /**
     * The attribution snapshot of $model's conversion — the same array the StoreVisitAttribution
     * listener writes into a StoresVisitAttribution model, computed on demand and never saved.
     * Takes the first conversion with $event (any name when null). Needs HasVisits on $model;
     * null when there is no such conversion or its session/visitor was pruned. Useful to backfill
     * the column on models converted before it existed.
     *
     * @return array<string, mixed>|null
     */
    public function attributionFor(Model $model, ?string $event = null): ?array
    {
        if (! method_exists($model, 'firstVisitEvent')) {
            return null;
        }

        $first = $model->firstVisitEvent($event)->withoutGlobalScope(WithoutBotsScope::class)->first();

        return $first ? AttributionSnapshot::fromEvent($first) : null;
    }

    /**
     * Read-only "what do we see about the current request" snapshot — IP/geo/device/bot/UTM
     * detection, same pipeline RecordVisitJob uses. Writes nothing, sets no cookie. Useful for
     * host code (or another project depending on this package) that wants this detection
     * without going through the /visits/whoami HTTP endpoint.
     *
     * @param  string|null  $ip  look up geo for this IP instead of the request's own
     * @return array<string, mixed>
     */
    public function whoami(?Request $request = null, ?string $ip = null): array
    {
        if (! config('visits.enabled', true)) {
            return [];
        }

        return $this->requestInspector->inspect($request ?? $this->request, $ip);
    }
}
