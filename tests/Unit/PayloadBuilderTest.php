<?php

declare(strict_types=1);

namespace Fomvasss\Visits\Tests\Unit;

use Fomvasss\Visits\Models\Event;
use Fomvasss\Visits\Support\LocaleResolver;
use Fomvasss\Visits\Support\PayloadBuilder;
use Fomvasss\Visits\Support\SearchTermExtractor;
use Fomvasss\Visits\Support\TrackingParamsExtractor;
use Fomvasss\Visits\Tests\Fixtures\TestOrder;
use Fomvasss\Visits\Tests\Fixtures\TestUser;
use Fomvasss\Visits\Tests\TestCase;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

class PayloadBuilderTest extends TestCase
{
    private function builder(): PayloadBuilder
    {
        return new PayloadBuilder(new TrackingParamsExtractor(), new SearchTermExtractor(), new LocaleResolver());
    }

    public function test_builds_page_view_payload_from_request(): void
    {
        $request = Request::create('https://example.test/pricing?utm_source=google', 'GET');
        $request->headers->set('referer', 'https://google.com/search');
        $request->headers->set('User-Agent', 'TestAgent/1.0');

        $payload = $this->builder()->build($request, 'tok123', Event::TYPE_PAGE_VIEW);

        $this->assertSame('tok123', $payload->token);
        $this->assertSame(Event::TYPE_PAGE_VIEW, $payload->type);
        $this->assertSame('https://example.test/pricing?utm_source=google', $payload->url);
        $this->assertSame('https://google.com/search', $payload->referrer);
        $this->assertSame('TestAgent/1.0', $payload->userAgent);
        $this->assertSame(['utm_source' => 'google'], $payload->utm);
        $this->assertNull($payload->authUserType);
        $this->assertNull($payload->authUserId);
        $this->assertNull($payload->eventableType);
    }

    public function test_explicit_url_wins_over_request_full_url(): void
    {
        $request = Request::create('https://example.test/visits/collect', 'POST');

        $payload = $this->builder()->build(
            $request,
            'tok123',
            Event::TYPE_PAGE_VIEW,
            url: 'https://spa.example.test/dashboard',
        );

        $this->assertSame('https://spa.example.test/dashboard', $payload->url);
    }

    public function test_captures_the_current_requests_route_name(): void
    {
        $request = Request::create('https://example.test/pricing', 'GET');
        $route = (new Route('GET', 'pricing', []))->name('pricing.show');
        $request->setRouteResolver(fn () => $route);

        $payload = $this->builder()->build($request, 'tok123', Event::TYPE_PAGE_VIEW);

        $this->assertSame('pricing.show', $payload->routeName);
    }

    public function test_route_name_is_null_when_url_is_overridden(): void
    {
        // an explicit $url (the /visits/collect case) means the *current* request's own route
        // (visits.collect) is never the page being reported — must not leak through as route_name
        $request = Request::create('https://example.test/visits/collect', 'POST');
        $route = (new Route('POST', 'visits/collect', []))->name('visits.collect');
        $request->setRouteResolver(fn () => $route);

        $payload = $this->builder()->build(
            $request,
            'tok123',
            Event::TYPE_PAGE_VIEW,
            url: 'https://spa.example.test/dashboard',
        );

        $this->assertNull($payload->routeName);
    }

    public function test_captures_authenticated_user(): void
    {
        $user = new TestUser(['id' => 42]);
        $user->exists = true;
        $user->id = 42;

        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        $payload = $this->builder()->build($request, 'tok123', Event::TYPE_PAGE_VIEW);

        $this->assertSame(TestUser::class, $payload->authUserType);
        $this->assertSame(42, $payload->authUserId);
    }

    /**
     * A host that registers Relation::morphMap() (a common Laravel convention) makes
     * getMorphClass() return the alias, not the FQCN — HasVisits::visitorProfiles() (morphMany)
     * filters by that same alias when reading, so writing the raw FQCN here would silently
     * never match, even though the row is otherwise linked correctly.
     */
    public function test_captures_authenticated_user_morph_alias_when_morph_map_registered(): void
    {
        Relation::morphMap(['app_user' => TestUser::class]);

        try {
            $user = new TestUser(['id' => 42]);
            $user->exists = true;
            $user->id = 42;

            $request = Request::create('/');
            $request->setUserResolver(fn () => $user);

            $payload = $this->builder()->build($request, 'tok123', Event::TYPE_PAGE_VIEW);

            $this->assertSame('app_user', $payload->authUserType);
        } finally {
            Relation::morphMap([], false);
        }
    }

    public function test_captures_eventable_model_and_meta_for_actions(): void
    {
        $order = new TestOrder(['id' => 7]);
        $order->exists = true;
        $order->id = 7;

        $request = Request::create('/');

        $payload = $this->builder()->build(
            $request,
            'tok123',
            Event::TYPE_ACTION,
            name: 'order.placed',
            eventable: $order,
            meta: ['amount' => 99.5],
        );

        $this->assertSame('order.placed', $payload->name);
        $this->assertSame(TestOrder::class, $payload->eventableType);
        $this->assertSame(7, $payload->eventableId);
        $this->assertSame(['amount' => 99.5], $payload->meta);
    }

    public function test_captures_eventable_morph_alias_when_morph_map_registered(): void
    {
        Relation::morphMap(['order' => TestOrder::class]);

        try {
            $order = new TestOrder(['id' => 7]);
            $order->exists = true;
            $order->id = 7;

            $request = Request::create('/');

            $payload = $this->builder()->build(
                $request,
                'tok123',
                Event::TYPE_ACTION,
                name: 'order.placed',
                eventable: $order,
            );

            $this->assertSame('order', $payload->eventableType);
        } finally {
            Relation::morphMap([], false);
        }
    }

    public function test_referrer_from_the_sites_own_host_is_dropped(): void
    {
        $request = Request::create('https://example.test/cart', 'GET');
        $request->headers->set('referer', 'https://www.example.test/catalog?page=2');

        $payload = $this->builder()->build($request, 'tok123', Event::TYPE_PAGE_VIEW);

        $this->assertNull($payload->referrer);
        $this->assertNull($payload->searchTerm);
    }

    public function test_referrer_from_the_reported_pages_host_is_dropped(): void
    {
        $request = Request::create('https://api.example.test/visits/collect', 'POST');

        $payload = $this->builder()->build($request, 'tok123', Event::TYPE_PAGE_VIEW, url: 'https://shop.example.test/cart', referrer: 'https://shop.example.test/catalog');

        $this->assertNull($payload->referrer);
    }

    public function test_referrer_from_a_configured_internal_host_is_dropped(): void
    {
        // a frontend on another origin calling the API: its pages are the Referer of every API call
        config(['visits.internal_hosts' => ['Shop.Example.test']]);
        $request = Request::create('https://api.example.test/api/cart/checkout', 'POST');
        $request->headers->set('referer', 'https://www.shop.example.test/');

        $payload = $this->builder()->build($request, 'tok123', Event::TYPE_ACTION, name: 'order.placed');

        $this->assertNull($payload->referrer);
    }

    public function test_external_referrer_is_kept(): void
    {
        config(['visits.internal_hosts' => ['shop.example.test']]);
        $request = Request::create('https://example.test/', 'GET');
        $request->headers->set('referer', 'https://www.google.com/search?q=shoes');

        $payload = $this->builder()->build($request, 'tok123', Event::TYPE_PAGE_VIEW);

        $this->assertSame('https://www.google.com/search?q=shoes', $payload->referrer);
    }
}
