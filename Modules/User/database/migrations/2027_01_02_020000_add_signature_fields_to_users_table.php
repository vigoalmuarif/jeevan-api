<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'signature_path')) {
                $table->string('signature_path', 255)->nullable()->after('avatar');
            }
            if (! Schema::hasColumn('users', 'signature_title')) {
                $table->string('signature_title', 80)->nullable()->after('signature_path');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $cols = [];
            if (Schema::hasColumn('users', 'signature_path')) {
                $cols[] = 'signature_path';
            }
            if (Schema::hasColumn('users', 'signature_title')) {
                $cols[] = 'signature_title';
            }
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
