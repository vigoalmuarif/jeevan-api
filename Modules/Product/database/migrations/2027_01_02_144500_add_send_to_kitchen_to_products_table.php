<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'send_to_kitchen')) {
                $table->boolean('send_to_kitchen')->default(true)->after('can_be_purchased');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'send_to_kitchen')) {
                $table->dropColumn('send_to_kitchen');
            }
        });
    }
};
