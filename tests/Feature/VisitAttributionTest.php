<?php

declare(strict_types=1);

namespace Fomvasss\Visits\Tests\Feature;

use Fomvasss\Visits\DTO\VisitPayload;
use Fomvasss\Visits\Facades\Visits;
use Fomvasss\Visits\Jobs\RecordVisitJob;
use Fomvasss\Visits\Models\Event;
use Fomvasss\Visits\Models\Session;
use Fomvasss\Visits\Tests\Fixtures\AttributedOrder;
use Fomvasss\Visits\Tests\Fixtures\TestOrder;
use Fomvasss\Visits\Tests\TestCase;
use Illuminate\Support\Carbon;

class VisitAttributionTest extends TestCase
{
    private const TOKEN = 'tok_' . 'attribution000000000000000000000000000';

    protected function setUp(): void
    {
        parent::setUp();

        \Stevebauman\Location\Facades\Location::fake();
    }

    public function test_conversion_stores_last_session_and_first_touch_on_the_model(): void
    {
        $order = AttributedOrder::create(['title' => 'A']);

        // first touch: Google Ads, then a new session from a Facebook campaign that converts
        Carbon::setTestNow('2026-01-01 12:00:00');
        RecordVisitJob::dispatchSync($this->payload([
            'url' => 'https://shop.test/catalog?utm_source=google',
            'referrer' => 'https://www.google.com/',
            'utm' => ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => '123'],
            'extraParams' => ['gclid' => 'g-1'],
        ]));

        Carbon::setTestNow('2026-01-03 12:00:00');
        RecordVisitJob::dispatchSync($this->payload([
            'url' => 'https://shop.test/pillows',
            'referrer' => 'https://l.facebook.com/',
            'utm' => ['utm_source' => 'facebook', 'utm_medium' => 'cpc', 'utm_campaign' => 'black_friday', 'utm_content' => 'video'],
            'extraParams' => ['fbclid' => 'f-1'],
        ]));
        RecordVisitJob::dispatchSync($this->conversion($order, 'order.placed'));
        Carbon::setTestNow();

        $attribution = $order->fresh()->attribution;

        $this->assertSame('facebook', $attribution['source']);
        $this->assertSame('black_friday', $attribution['campaign']);
        $this->assertSame('video', $attribution['content']);
        $this->assertSame('l.facebook.com', $attribution['referrer_host']);
        $this->assertSame('https://shop.test/pillows', $attribution['landing_url']);
        $this->assertSame(['fbclid' => 'f-1'], $attribution['params']);
        $this->assertSame('google', $attribution['first']['source']);
        $this->assertSame('123', $attribution['first']['campaign']);
        $this->assertSame('www.google.com', $attribution['first']['referrer_host']);
        $this->assertSame('order.placed', $attribution['event']);
        $this->assertSame(Session::query()->latest('started_at')->value('id'), $attribution['session_id']);
    }

    public function test_first_conversion_wins(): void
    {
        $order = AttributedOrder::create(['title' => 'A']);

        RecordVisitJob::dispatchSync($this->payload(['utm' => ['utm_source' => 'google']]));
        RecordVisitJob::dispatchSync($this->conversion($order, 'order.placed'));

        $order->forceFill(['attribution' => ['source' => 'manual']])->save();
        RecordVisitJob::dispatchSync($this->conversion($order, 'order.placed'));

        $this->assertSame(['source' => 'manual'], $order->fresh()->attribution);
    }

    public function test_only_configured_events_store_it(): void
    {
        $order = AttributedOrder::create(['title' => 'A']);

        RecordVisitJob::dispatchSync($this->payload(['utm' => ['utm_source' => 'google']]));
        RecordVisitJob::dispatchSync($this->conversion($order, 'order.paid'));

        $this->assertNull($order->fresh()->attribution);
    }

    public function test_models_without_the_contract_are_left_alone(): void
    {
        $order = TestOrder::create(['title' => 'A']);

        RecordVisitJob::dispatchSync($this->payload(['utm' => ['utm_source' => 'google']]));
        RecordVisitJob::dispatchSync($this->conversion($order, 'order.placed', TestOrder::class));

        $this->assertNull(\DB::table('test_orders')->where('id', $order->id)->value('attribution'));
        $this->assertSame(2, Event::count());
    }

    public function test_attribution_for_computes_the_snapshot_without_saving(): void
    {
        $order = TestOrder::create(['title' => 'A']);

        RecordVisitJob::dispatchSync($this->payload(['utm' => ['utm_source' => 'newsletter', 'utm_medium' => 'email']]));
        RecordVisitJob::dispatchSync($this->conversion($order, 'order.placed', TestOrder::class));

        $attribution = Visits::attributionFor($order, 'order.placed');

        $this->assertSame('newsletter', $attribution['source']);
        $this->assertSame('email', $attribution['medium']);
        $this->assertNull(Visits::attributionFor($order, 'order.paid'));
    }

    private function conversion(object $order, string $name, string $class = AttributedOrder::class): VisitPayload
    {
        return $this->payload([
            'type' => Event::TYPE_ACTION,
            'name' => $name,
            'url' => 'https://shop.test/checkout',
            'eventableType' => $class,
            'eventableId' => $order->id,
        ]);
    }

    private function payload(array $overrides = []): VisitPayload
    {
        return new VisitPayload(...array_merge([
            'token' => self::TOKEN,
            'type' => Event::TYPE_PAGE_VIEW,
            'name' => null,
            'url' => 'https://shop.test/',
            'routeName' => null,
            'ip' => '203.0.113.10',
            'userAgent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            'referrer' => null,
            'searchTerm' => null,
            'utm' => [],
            'extraParams' => [],
            'locale' => 'en',
            'browserLanguage' => 'en',
            'authUserType' => null,
            'authUserId' => null,
            'eventableType' => null,
            'eventableId' => null,
            'meta' => null,
        ], $overrides));
    }
}
