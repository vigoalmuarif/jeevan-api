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
            if (! Schema::hasColumn('users', 'active_session_id')) {
                $table->string('active_session_id', 128)->nullable()->after('remember_token');
                $table->index('active_session_id', 'users_active_session_id_idx');
            }
            if (! Schema::hasColumn('users', 'active_session_device_id')) {
                $table->unsignedBigInteger('active_session_device_id')->nullable()->after('active_session_id');
                $table->index('active_session_device_id', 'users_active_session_device_idx');
            }
            if (! Schema::hasColumn('users', 'active_session_started_at')) {
                $table->timestamp('active_session_started_at')->nullable()->after('active_session_device_id');
            }
            if (! Schema::hasColumn('users', 'active_session_ip')) {
                $table->string('active_session_ip', 45)->nullable()->after('active_session_started_at');
            }
            if (! Schema::hasColumn('users', 'active_session_user_agent')) {
                $table->string('active_session_user_agent', 512)->nullable()->after('active_session_ip');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach ([
                'users_active_session_id_idx',
                'users_active_session_device_idx',
            ] as $index) {
                try {
                    $table->dropIndex($index);
                } catch (Throwable) {
                    // ignore if missing
                }
            }

            foreach ([
                'active_session_user_agent',
                'active_session_ip',
                'active_session_started_at',
                'active_session_device_id',
                'active_session_id',
            ] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
