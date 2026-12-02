<?php

namespace Folklore\Mediatheque\Tests\Feature\Models;

use Closure;
use Folklore\Mediatheque\Compat\Deprecation;
use Folklore\Mediatheque\Contracts\Models\Media as MediaContract;
use Folklore\Mediatheque\Exceptions\InvalidConfig;
use Folklore\Mediatheque\Models\Media;
use Folklore\Mediatheque\Models\PipelineJob;
use Folklore\Mediatheque\Support\Models;
use Folklore\Mediatheque\Testing\Models\FakeMedia;
use Folklore\Mediatheque\Tests\Feature\Models\Fixtures\ContractOnlyPipelineJob;
use Folklore\Mediatheque\Tests\Feature\Models\Fixtures\TenantMedia;
use Folklore\Mediatheque\Tests\TestCase;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\Test;

/**
 * The four `models.*` are the package's models or models that extend them,
 * checked when the application boots ([public API, decision 1](../../../docs/public-api.md)).
 */
class ModelsCheckTest extends TestCase
{
    /**
     * What the next application sets before it boots.
     *
     * @var (Closure(Application): void)|null
     */
    private ?Closure $before = null;

    protected function setUp(): void
    {
        Deprecation::flush();

        parent::setUp();
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        if ($this->before !== null) {
            ($this->before)($app);
        }
    }

    private function boot(Closure $before): void
    {
        $this->before = $before;
        $this->refreshApplication();
    }

    #[Test]
    public function the_package_models_and_models_that_extend_them_boot(): void
    {
        $this->boot(fn (Application $app) => $app['config']->set('mediatheque.models.media', TenantMedia::class));

        $this->assertSame(TenantMedia::class, Models::media());
        $this->assertSame(PipelineJob::class, Models::pipelineJob());
    }

    #[Test]
    public function a_model_that_only_implements_the_contract_is_refused_when_the_application_boots(): void
    {
        $this->expectException(InvalidConfig::class);
        $this->expectExceptionMessage(sprintf('The config value mediatheque.models.pipeline_job is invalid: expected %s or a model that extends it.', PipelineJob::class));

        $this->boot(fn (Application $app) => $app['config']->set('mediatheque.models.pipeline_job', ContractOnlyPipelineJob::class));
    }

    #[Test]
    public function a_1x_binding_to_a_class_that_does_not_extend_the_package_model_is_refused_when_the_application_boots(): void
    {
        $this->expectException(InvalidConfig::class);
        $this->expectExceptionMessage(sprintf('The config value mediatheque.models.media is invalid: expected %s or a model that extends it.', Media::class));

        $this->boot(fn (Application $app) => $app->bind(MediaContract::class, fn () => new FakeMedia(1, 'med_1', 'image', 'Image')));
    }

    #[Test]
    public function a_model_set_after_boot_is_checked_when_it_is_read(): void
    {
        config(['mediatheque.models.pipeline_job' => ContractOnlyPipelineJob::class]);

        $this->expectException(InvalidConfig::class);

        Models::pipelineJob();
    }
}
