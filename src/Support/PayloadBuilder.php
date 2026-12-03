<?php

declare(strict_types=1);

namespace Fomvasss\Visits\Support;

use Fomvasss\Visits\DTO\VisitPayload;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Single builder shared by the page-view middleware, the /visits/collect ingest endpoint
 * (JS beacon + custom actions posted from JS) and Visits::track() (custom actions from PHP) —
 * one place assembling the payload so all three entry points stay consistent.
 */
class PayloadBuilder
{
    public function __construct(
        private readonly TrackingParamsExtractor $paramsExtractor,
        private readonly SearchTermExtractor $searchTermExtractor,
        private readonly LocaleResolver $localeResolver,
    ) {
    }

    public function build(
        Request $request,
        string $token,
        string $type,
        ?string $name = null,
        ?Model $eventable = null,
        ?array $meta = null,
        ?string $url = null,
        bool $recordEvent = true,
        ?string $referrer = null,
        bool $inherited = false,
    ): VisitPayload {
        $locale = $this->localeResolver->resolve($request);
        $authUser = $request->user();

        if ($url === null) {
            $referrer = $request->header('referer');
            $query = $request->query();
        } else {
            // the JS beacon: the collect request's own Referer is the page itself, so attribution
            // comes from document.referrer and the reported page's query. The collect request's
            // query still counts for clients that append UTM to the endpoint; the page's wins
            parse_str((string) parse_url($url, PHP_URL_QUERY), $pageQuery);
            $query = array_merge($request->query(), $pageQuery);
        }

        // a click from the site's own pages (or from a configured frontend of the same app) is
        // navigation, not a source the visitor came from
        if ($referrer && $this->isInternalReferrer($referrer, $url ?? $request->fullUrl(), $request)) {
            $referrer = null;
        }

        return new VisitPayload(
            token: $token,
            type: $type,
            name: $name,
            // explicit $url wins — the /visits/collect endpoint's own URL is never the page the
            // JS beacon is reporting (SPA route change), the client sends the real one instead.
            url: $url ?? $request->fullUrl(),
            // same reasoning: only capture the *current* request's matched route when nothing
            // overrode the URL — otherwise this would resolve to visits.collect itself, not the
            // page the client is reporting.
            routeName: $url === null ? $request->route()?->getName() : null,
            ip: $request->ip(),
            userAgent: (string) $request->userAgent(),
            referrer: $referrer,
            searchTerm: $this->searchTermExtractor->extract($referrer),
            utm: $this->paramsExtractor->extractCore($query),
            extraParams: $this->paramsExtractor->extractExtra($query),
            locale: $locale['locale'],
            browserLanguage: $locale['browser_language'],
            // getMorphClass() (not ::class) — respects the host's Relation::morphMap() alias
            // when registered, so HasVisits::visitorProfiles()/visitEvents() (which resolve the
            // *current* model's own getMorphClass() to filter) actually match what gets written.
            authUserType: $authUser instanceof Model ? $authUser->getMorphClass() : ($authUser ? $authUser::class : null),
            authUserId: $authUser?->getAuthIdentifier(),
            eventableType: $eventable?->getMorphClass(),
            eventableId: $eventable?->getKey(),
            meta: $meta,
            recordEvent: $recordEvent,
            inherited: $inherited,
        );
    }

    private function isInternalReferrer(string $referrer, string $url, Request $request): bool
    {
        $host = $this->normalizeHost(parse_url($referrer, PHP_URL_HOST));

        if ($host === null) {
            return false;
        }

        $internal = array_map(fn ($value) => $this->normalizeHost((string) $value), (array) config('visits.internal_hosts', []));
        $internal[] = $this->normalizeHost($request->getHost());
        $internal[] = $this->normalizeHost(parse_url($url, PHP_URL_HOST));

        return in_array($host, $internal, true);
    }

    private function normalizeHost(mixed $host): ?string
    {
        if (! is_string($host) || $host === '') {
            return null;
        }

        $host = strtolower($host);

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
