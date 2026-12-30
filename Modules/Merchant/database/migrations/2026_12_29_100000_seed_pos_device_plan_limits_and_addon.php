<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('plans') && Schema::hasTable('plan_limits')) {
            $planDeviceLimits = [
                'free' => 1,
                'basic' => 2,
                'pro' => 5,
                'enterprise' => -1,
            ];

            foreach ($planDeviceLimits as $planCode => $limitValue) {
                $planId = DB::table('plans')->where('code', $planCode)->value('id');
                if (! $planId) {
                    continue;
                }

                $exists = DB::table('plan_limits')
                    ->where('plan_id', $planId)
                    ->where('limit_key', 'max_pos_devices')
                    ->exists();

                if (! $exists) {
                    DB::table('plan_limits')->insert([
                        'plan_id' => $planId,
                        'limit_key' => 'max_pos_devices',
                        'limit_value' => $limitValue,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        if (Schema::hasTable('addons') && Schema::hasTable('addon_prices')) {
            $addonId = DB::table('addons')->where('code', 'extra_pos_device')->value('id');

            if (! $addonId) {
                $addonId = DB::table('addons')->insertGetId([
                    'code' => 'extra_pos_device',
                    'name' => 'Tambahan Perangkat Kasir (POS)',
                    'description' => 'Menambah kuota 1 perangkat kasir POS aktif per unit add-on.',
                    'type' => 'per_unit',
                    'target_limit_key' => 'max_pos_devices',
                    'bundle_quantity' => null,
                    'module_id' => null,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            foreach (['monthly' => 35000, 'yearly' => 350000] as $cycle => $price) {
                $priceExists = DB::table('addon_prices')
                    ->where('addon_id', $addonId)
                    ->where('billing_cycle', $cycle)
                    ->whereNull('valid_to')
                    ->exists();

                if (! $priceExists) {
                    DB::table('addon_prices')->insert([
                        'addon_id' => $addonId,
                        'billing_cycle' => $cycle,
                        'price' => $price,
                        'currency' => 'IDR',
                        'valid_from' => now(),
                        'valid_to' => null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('plan_limits')) {
            DB::table('plan_limits')->where('limit_key', 'max_pos_devices')->delete();
        }

        if (Schema::hasTable('addons')) {
            $addonId = DB::table('addons')->where('code', 'extra_pos_device')->value('id');
            if ($addonId && Schema::hasTable('addon_prices')) {
                DB::table('addon_prices')->where('addon_id', $addonId)->delete();
            }
            DB::table('addons')->where('code', 'extra_pos_device')->delete();
        }
    }
};
