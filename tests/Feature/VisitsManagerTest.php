<?php

declare(strict_types=1);

namespace Fomvasss\Visits\Tests\Feature;

use Fomvasss\Visits\Facades\Visits;
use Fomvasss\Visits\Jobs\IdentifyVisitorJob;
use Fomvasss\Visits\Jobs\RecordVisitJob;
use Fomvasss\Visits\Models\Event;
use Fomvasss\Visits\Models\Session;
use Fomvasss\Visits\Models\Visitor;
use Fomvasss\Visits\Support\VisitorIdentityMerger;
use Fomvasss\Visits\Tests\Fixtures\TestOrder;
use Fomvasss\Visits\Tests\Fixtures\TestUser;
use Fomvasss\Visits\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

class VisitsManagerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(Request::class, Request::create('https://example.test/checkout', 'POST'));
    }

    public function test_track_dispatches_an_action_event_with_the_given_eventable_and_meta(): void
    {
        Queue::fake();

        $order = TestOrder::create(['title' => 'Order #1']);

        Visits::track('order.placed', $order, ['amount' => 42.5]);

        Queue::assertPushed(RecordVisitJob::class, function ($job) use ($order) {
            return $job->payload->type === Event::TYPE_ACTION
                && $job->payload->name === 'order.placed'
                && $job->payload->eventableType === TestOrder::class
                && $job->payload->eventableId === $order->id
                && $job->payload->meta === ['amount' => 42.5];
        });
    }

    public function test_track_queues_the_visitor_cookie(): void
    {
        Queue::fake();

        Visits::track('lead.created');

        $queued = collect(Cookie::getQueuedCookies())
            ->first(fn ($cookie) => $cookie->getName() === config('visits.cookie.name'));

        $this->assertNotNull($queued);
        $this->assertNotEmpty($queued->getValue());
    }

    public function test_track_does_nothing_when_package_disabled(): void
    {
        Queue::fake();
        config(['visits.enabled' => false]);

        Visits::track('lead.created');

        Queue::assertNotPushed(RecordVisitJob::class);
    }

    public function test_track_works_without_an_eventable_model(): void
    {
        Queue::fake();

        Visits::track('newsletter.subscribed');

        Queue::assertPushed(RecordVisitJob::class, fn ($job) => $job->payload->name === 'newsletter.subscribed'
            && $job->payload->eventableType === null);
    }

    public function test_track_inherits_visitor_from_a_prior_eventable_event_when_request_has_no_identity(): void
    {
        Queue::fake();

        $order = TestOrder::create(['title' => 'Order #1']);
        $visitor = Visitor::factory()->create();
        $session = Session::factory()->create(['visitor_id' => $visitor->id]);
        Event::factory()->create([
            'session_id' => $session->id, 'visitor_id' => $visitor->id,
            'type' => Event::TYPE_ACTION, 'name' => 'order.placed',
            'eventable_type' => TestOrder::class, 'eventable_id' => $order->id,
        ]);

        Visits::track('order.paid', $order, ['amount' => 42.5], inheritFrom: 'order.placed');

        Queue::assertPushed(RecordVisitJob::class, fn ($job) => $job->payload->token === $visitor->token);
    }

    public function test_an_inherited_event_joins_the_visitors_last_session_and_keeps_its_data(): void
    {
        \Stevebauman\Location\Facades\Location::fake([]);

        $order = TestOrder::create(['title' => 'Order #1']);
        $visitor = Visitor::factory()->create(['country_code' => 'UA', 'browser' => 'Firefox']);
        $session = Session::factory()->create([
            'visitor_id' => $visitor->id,
            'is_bot' => false,
            'last_activity_at' => now()->subHours(3), // timed out long ago
        ]);
        Event::factory()->create([
            'session_id' => $session->id, 'visitor_id' => $visitor->id,
            'type' => Event::TYPE_ACTION, 'name' => 'order.placed',
            'eventable_type' => TestOrder::class, 'eventable_id' => $order->id,
        ]);

        // the payment provider's webhook: its own IP and User-Agent, no visitor identity
        $this->app->instance(Request::class, Request::create('https://example.test/webhook', 'POST', server: [
            'REMOTE_ADDR' => '198.51.100.7',
            'HTTP_USER_AGENT' => 'Stripe/1.0 (+https://stripe.com/docs/webhooks)',
        ]));

        Visits::track('order.paid', $order, inheritFrom: 'order.placed');

        $this->assertSame(1, Session::withoutGlobalScopes()->count());
        $paid = Event::withoutGlobalScopes()->where('name', 'order.paid')->sole();
        $this->assertSame($session->id, $paid->session_id);
        $this->assertFalse((bool) $paid->is_bot);
        $this->assertSame('UA', $visitor->fresh()->country_code);
        $this->assertSame('Firefox', $visitor->fresh()->browser);
    }

    public function test_track_prefers_request_identity_over_inherit_from(): void
    {
        Queue::fake();

        $order = TestOrder::create(['title' => 'Order #1']);
        $otherVisitor = Visitor::factory()->create();
        $session = Session::factory()->create(['visitor_id' => $otherVisitor->id]);
        Event::factory()->create([
            'session_id' => $session->id, 'visitor_id' => $otherVisitor->id,
            'type' => Event::TYPE_ACTION, 'name' => 'order.placed',
            'eventable_type' => TestOrder::class, 'eventable_id' => $order->id,
        ]);

        $cookieToken = '44444444-4444-4444-4444-444444444444';
        $request = Request::create('https://example.test/paid', 'POST');
        $request->cookies->set((string) config('visits.cookie.name'), $cookieToken);
        $this->app->instance(Request::class, $request);

        Visits::track('order.paid', $order, ['amount' => 42.5], inheritFrom: 'order.placed');

        Queue::assertPushed(RecordVisitJob::class, fn ($job) => $job->payload->token === $cookieToken);
    }

    public function test_track_generates_fresh_token_when_inherit_from_has_no_matching_event(): void
    {
        Queue::fake();

        $order = TestOrder::create(['title' => 'Order #1']);

        Visits::track('order.paid', $order, ['amount' => 42.5], inheritFrom: 'order.placed');

        Queue::assertPushed(RecordVisitJob::class, fn ($job) => is_string($job->payload->token) && Str::isUuid($job->payload->token));
    }

    public function test_identify_links_the_current_visitor_to_the_given_user_without_a_login_event(): void
    {
        $cookieToken = '44444444-4444-4444-4444-444444444444';
        $request = Request::create('https://example.test/checkout', 'POST');
        $request->cookies->set((string) config('visits.cookie.name'), $cookieToken);
        $this->app->instance(Request::class, $request);

        $visitor = Visitor::factory()->create(['token' => $cookieToken, 'user_type' => null, 'user_id' => null]);
        $user = TestUser::create(['name' => 'Guest', 'email' => 'guest@example.test']);

        Visits::identify($user);

        $visitor->refresh();
        $this->assertSame(TestUser::class, $visitor->user_type);
        $this->assertSame((string) $user->id, $visitor->user_id);
    }

    public function test_identify_does_nothing_when_the_request_has_no_identity(): void
    {
        Queue::fake();
        $user = TestUser::create(['name' => 'Guest', 'email' => 'guest@example.test']);

        Visits::identify($user);

        $this->assertSame(0, Visitor::withBots()->count());
        Queue::assertNotPushed(IdentifyVisitorJob::class);
    }

    public function test_identify_queues_the_link_when_the_visitor_is_not_written_yet(): void
    {
        // a guest checking out seconds after landing: the visitor's first RecordVisitJob is still queued
        Queue::fake();
        $token = '55555555-5555-5555-5555-555555555555';
        $request = Request::create('https://example.test/checkout', 'POST');
        $request->headers->set('X-Visitor-Id', $token);
        $this->app->instance(Request::class, $request);
        $user = TestUser::create(['name' => 'Guest', 'email' => 'guest@example.test']);

        Visits::identify($user);

        Queue::assertPushed(IdentifyVisitorJob::class, fn ($job) => $job->token === $token
            && $job->userType === TestUser::class
            && (string) $job->userId === (string) $user->id);
    }

    public function test_queued_identify_links_the_visitor_once_it_exists(): void
    {
        $token = '66666666-6666-6666-6666-666666666666';
        $user = TestUser::create(['name' => 'Guest', 'email' => 'guest@example.test']);
        $visitor = Visitor::factory()->create(['token' => $token, 'user_type' => null, 'user_id' => null]);

        (new IdentifyVisitorJob(TestUser::class, $user->id, $token))->handle(app(VisitorIdentityMerger::class));

        $visitor->refresh();
        $this->assertSame(TestUser::class, $visitor->user_type);
        $this->assertSame((string) $user->id, $visitor->user_id);
    }

    public function test_queued_identify_is_released_while_the_visitor_is_missing(): void
    {
        $user = TestUser::create(['name' => 'Guest', 'email' => 'guest@example.test']);
        $job = (new IdentifyVisitorJob(TestUser::class, $user->id, '77777777-7777-7777-7777-777777777777'))->withFakeQueueInteractions();

        $job->handle(app(VisitorIdentityMerger::class));

        $job->assertReleased(15);
    }

    public function test_inherit_from_finds_the_visitor_before_its_event_is_written(): void
    {
        // API checkout a second after the cart was created: cart.created is still in the queue
        Queue::fake();
        $order = TestOrder::create(['title' => 'Order #1']);

        Visits::track('cart.created', $order);
        $cartToken = Queue::pushed(RecordVisitJob::class)->first()->payload->token;

        Visits::track('order.placed', $order, inheritFrom: 'cart.created');

        $this->assertSame(0, Event::withBots()->count());
        Queue::assertPushed(RecordVisitJob::class, fn ($job) => $job->payload->name === 'order.placed' && $job->payload->token === $cartToken);

        $user = TestUser::create(['name' => 'Guest', 'email' => 'guest@example.test']);
        Visits::identify($user, $order, 'cart.created');

        Queue::assertPushed(IdentifyVisitorJob::class, fn ($job) => $job->token === $cartToken);
    }

    public function test_identify_inherits_the_visitor_when_the_request_has_no_identity(): void
    {
        // API checkout of a frontend that sends no X-Visitor-Id: link the visitor of the cart
        $order = TestOrder::create(['title' => 'Order #1']);
        $visitor = Visitor::factory()->create(['user_type' => null, 'user_id' => null]);
        $session = Session::factory()->create(['visitor_id' => $visitor->id]);
        Event::factory()->create([
            'session_id' => $session->id, 'visitor_id' => $visitor->id,
            'type' => Event::TYPE_ACTION, 'name' => 'cart.created',
            'eventable_type' => TestOrder::class, 'eventable_id' => $order->id,
        ]);
        $user = TestUser::create(['name' => 'Guest', 'email' => 'guest@example.test']);

        Visits::identify($user, $order, 'cart.created');

        $this->assertSame((string) $user->id, $visitor->refresh()->user_id);
    }

    public function test_whoami_uses_the_current_request_by_default(): void
    {
        \Stevebauman\Location\Facades\Location::fake([]);

        $data = Visits::whoami();

        $this->assertArrayHasKey('ip', $data);
        $this->assertArrayHasKey('device', $data);
        $this->assertArrayHasKey('geo', $data);
    }

    public function test_whoami_accepts_an_explicit_request(): void
    {
        \Stevebauman\Location\Facades\Location::fake([]);

        $request = Request::create('/?utm_source=newsletter', 'GET');
        $request->headers->set('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');

        $data = Visits::whoami($request);

        $this->assertTrue($data['bot']['is_bot']);
        $this->assertSame('newsletter', $data['tracking_params']['utm']['utm_source']);
    }

    public function test_whoami_writes_nothing_to_the_database(): void
    {
        \Stevebauman\Location\Facades\Location::fake([]);

        Visits::whoami();

        $this->assertSame(0, \Fomvasss\Visits\Models\Visitor::withBots()->count());
    }

    public function test_whoami_accepts_an_explicit_ip_to_look_up(): void
    {
        \Stevebauman\Location\Facades\Location::fake([
            '198.51.100.20' => \Stevebauman\Location\Position::make(['driver' => 'ip-api', 'country_code' => 'DE']),
        ]);

        $data = Visits::whoami(ip: '198.51.100.20');

        $this->assertSame('198.51.100.20', $data['ip']);
        $this->assertSame('DE', $data['geo']['country_code']);
    }
}
