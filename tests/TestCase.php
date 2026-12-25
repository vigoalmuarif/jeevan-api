<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Modules\Core\Abstracts\BaseModel;
use Modules\Inventory\Services\StockService;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        BaseModel::clearGuardableColumnsCache();
        StockService::resetSchemaCache();
    }
}
