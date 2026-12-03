<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tables and their timestamp columns that were previously stored in UTC
     * and need to be shifted by +8 hours for Asia/Kuala_Lumpur (MYT).
     */
    private array $tables = [
        'orders' => ['created_at', 'updated_at', 'payment_verified_at'],
        'order_items' => ['created_at', 'updated_at'],
        'order_histories' => ['created_at', 'updated_at'],
        'admin_notifications' => ['created_at', 'updated_at', 'read_at'],
        'activity_logs' => ['created_at', 'updated_at'],
        'notification_logs' => ['created_at', 'updated_at'],
        'contact_messages' => ['created_at', 'updated_at'],
        'data_requests' => ['created_at', 'updated_at', 'processed_at'],
        'product_expenses' => ['created_at', 'updated_at'],
        'otp_codes' => ['created_at', 'updated_at', 'expires_at', 'verified_at'],
        'users' => ['created_at', 'updated_at', 'email_verified_at'],
        'customer_addresses' => ['created_at', 'updated_at'],
        'products' => ['created_at', 'updated_at'],
        'categories' => ['created_at', 'updated_at'],
        'brands' => ['created_at', 'updated_at'],
        'banners' => ['created_at', 'updated_at'],
        'pages' => ['created_at', 'updated_at'],
        'page_versions' => ['created_at', 'updated_at'],
        'settings' => ['created_at', 'updated_at'],
    ];

    public function up(): void
    {
        $this->shiftTimestamps(8);
    }

    public function down(): void
    {
        $this->shiftTimestamps(-8);
    }

    private function shiftTimestamps(int $hours): void
    {
        $driver = DB::getDriverName();
        // Records created at or after 2026-12-03 18:23:00 were already written in Asia/Kuala_Lumpur (MYT).
        // UTC on 2026-12-03 had only reached ~10:45 when this migration was authored, so < 18:23:00 cleanly
        // isolates all legacy UTC records without double-shifting newly created MYT records.
        $cutoff = '2026-12-03 18:23:00';

        foreach ($this->tables as $table => $columns) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $updates = [];
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) {
                    continue;
                }

                if ($driver === 'sqlite') {
                    $sign = $hours >= 0 ? "+{$hours}" : "{$hours}";
                    $updates[$column] = DB::raw("CASE WHEN `{$column}` IS NOT NULL AND `{$column}` < '{$cutoff}' THEN datetime(`{$column}`, '{$sign} hours') ELSE `{$column}` END");
                } else {
                    $updates[$column] = DB::raw("CASE WHEN `{$column}` IS NOT NULL AND `{$column}` < '{$cutoff}' THEN DATE_ADD(`{$column}`, INTERVAL {$hours} HOUR) ELSE `{$column}` END");
                }
            }

            if (!empty($updates)) {
                DB::table($table)->update($updates);
            }
        }
    }
};
