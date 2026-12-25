<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('purchase_requests') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE purchase_requests DROP CONSTRAINT IF EXISTS purchase_requests_source_check');
            DB::statement("ALTER TABLE purchase_requests ADD CONSTRAINT purchase_requests_source_check CHECK (source IN ('manual','low_stock','stock_request'))");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('purchase_requests') && DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE purchase_requests DROP CONSTRAINT IF EXISTS purchase_requests_source_check');
            DB::statement("ALTER TABLE purchase_requests ADD CONSTRAINT purchase_requests_source_check CHECK (source IN ('manual','low_stock'))");
        }
    }
};
