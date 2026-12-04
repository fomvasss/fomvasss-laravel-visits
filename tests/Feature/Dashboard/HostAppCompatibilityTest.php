<?php

declare(strict_types=1);

namespace Fomvasss\Visits\Tests\Feature\Dashboard;

use Fomvasss\Visits\Models\Session;
use Fomvasss\Visits\Models\Visitor;
use Fomvasss\Visits\Tests\TestCase;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;

/**
 * The dashboard renders inside someone else's app: whoami may be turned off, the app may
 * switch the default paginator to Bootstrap, and a theme package may take over @js.
 */
class HostAppCompatibilityTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('visits.whoami.enabled', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // same shape as igaster/laravel-theme: @js(file) becomes an asset include
        Blade::extend(fn (string $value) => preg_replace('/\@js\s*\(([^)]*)\)/', "<?php echo '$1'; ?>", $value));
        Paginator::useBootstrap();
    }

    protected function tearDown(): void
    {
        Paginator::useTailwind();
        parent::tearDown();
    }

    public function test_every_dashboard_page_renders(): void
    {
        foreach (['visits.index', 'visits.campaigns', 'visits.sessions', 'visits.visitors', 'visits.me', 'visits.live'] as $route) {
            $this->get(route($route))->assertOk();
        }
    }

    public function test_lists_paginate_with_their_own_markup(): void
    {
        config(['visits.dashboard.per_page' => 1]);
        Visitor::factory()->count(2)->create();
        Session::factory()->count(2)->create();

        foreach (['visits.sessions', 'visits.visitors'] as $route) {
            $this->get(route($route))
                ->assertOk()
                ->assertSee('aria-label="Pagination Navigation"', false)
                ->assertDontSee('class="pagination"', false);
        }
    }
}
