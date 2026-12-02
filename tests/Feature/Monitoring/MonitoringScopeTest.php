<?php

namespace Folklore\Mediatheque\Tests\Feature\Monitoring;

use Folklore\Mediatheque\Contracts\Mediatheque as MediathequeContract;
use Folklore\Mediatheque\Facades\Mediatheque;
use Folklore\Mediatheque\Monitoring\Monitoring;
use Folklore\Mediatheque\Monitoring\Period;
use Folklore\Mediatheque\Tests\Concerns\CreatesMedia;
use Folklore\Mediatheque\Tests\DatabaseTestCase;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;

/**
 * `monitoringScope()` is on the contract and the fake, and its scope lives
 * as long as the request or the job that sets it (#181): a tenant's scope
 * must not narrow the next request, or job, of a reused worker.
 */
class MonitoringScopeTest extends DatabaseTestCase
{
    use CreatesMedia;

    private function mediaCount(): int
    {
        return array_sum(app(Monitoring::class)->overview(Period::lastHours(24))->media);
    }

    private function scopeToMine(): void
    {
        $this->createMedia(['name' => 'Mine']);
        $this->createMedia(['name' => 'Theirs']);
        Mediatheque::monitoringScope(fn (Builder $query) => $query->where('name', 'Mine'));
    }

    #[Test]
    public function the_fake_takes_a_monitoring_scope(): void
    {
        $fake = Mediatheque::fake();
        $fake->assertMonitoringScoped(false);

        // As a tenant middleware does, through the contract
        app(MediathequeContract::class)->monitoringScope(fn (Builder $query) => $query->where('name', 'Mine'));
        $fake->assertMonitoringScoped();

        Mediatheque::monitoringScope(null);
        $fake->assertMonitoringScoped(false);
    }

    #[Test]
    public function a_scope_narrows_the_request_that_sets_it(): void
    {
        $this->scopeToMine();

        $this->assertSame(1, $this->mediaCount());
    }

    #[Test]
    public function a_scope_does_not_reach_the_next_request_of_a_long_lived_worker(): void
    {
        $this->scopeToMine();
        $this->assertSame(1, $this->mediaCount());

        // What Octane does between two requests
        $this->app?->forgetScopedInstances();

        $this->assertSame(2, $this->mediaCount());
    }

    #[Test]
    public function a_scope_does_not_reach_the_next_job_of_a_queue_worker(): void
    {
        $this->scopeToMine();
        $this->assertSame(1, $this->mediaCount());

        // What the queue worker does before each job
        $worker = app('queue.worker');
        $this->assertInstanceOf(Worker::class, $worker);
        $reset = (new ReflectionProperty(Worker::class, 'resetScope'))->getValue($worker);
        $this->assertIsCallable($reset);
        $reset();

        $this->assertSame(2, $this->mediaCount());
    }

    #[Test]
    public function a_manager_built_before_the_request_scopes_the_request(): void
    {
        $this->createMedia(['name' => 'Mine']);
        $this->createMedia(['name' => 'Theirs']);

        // The manager is resolved in the application Octane boots once (a
        // provider's boot, or octane.warm), then each request runs in a
        // clone of it, which becomes the current container
        $base = $this->app;
        $this->assertInstanceOf(Application::class, $base);
        $manager = $base->make(MediathequeContract::class);
        $sandbox = clone $base;
        Container::setInstance($sandbox);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($sandbox);

        try {
            // As a tenant middleware does, in the request
            Mediatheque::monitoringScope(fn (Builder $query) => $query->where('name', 'Mine'));
            $this->assertSame($manager, Mediatheque::getFacadeRoot());

            // What the dashboard's controller reads, from the request's container
            $this->assertSame(1, array_sum($sandbox->make(Monitoring::class)->overview(Period::lastHours(24))->media));
        } finally {
            Container::setInstance($base);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($base);
        }

        // Octane forgets the base application's scoped instances after each request
        $base->forgetScopedInstances();
        $this->assertSame(2, $this->mediaCount());
    }
}
