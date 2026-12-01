<?php

namespace Folklore\Mediatheque\Tests\Unit\Upgrade;

use Folklore\Mediatheque\Upgrade\JsonDataColumns;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class JsonDataColumnsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $fixtures = dirname(__DIR__, 2).'/fixtures/json-data';
        require_once $fixtures.'/JsonDataCast.php';
        require_once $fixtures.'/app/Models/Page.php';
        require_once $fixtures.'/app/Models/Article.php';
        require_once $fixtures.'/app/Models/Report.php';
    }

    #[Test]
    public function the_columns_cast_with_json_data_cast_are_found_by_model(): void
    {
        $this->assertSame(['pages.data' => 'App\Models\Page'], JsonDataColumns::of(['App\Models\Page', 'App\Models\Article', 'stdClass']));
    }

    #[Test]
    public function a_model_that_needs_constructor_arguments_is_left_out(): void
    {
        $this->assertSame(['pages.data' => 'App\Models\Page'], JsonDataColumns::of(['App\Models\Report', 'App\Models\Page']));
    }
}
