<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('orders', 'udhar_repaid_amount')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->decimal('udhar_repaid_amount', 10, 2)->default(0.00)->after('balance_amount');
            });

            // Backfill from existing udhar payments if any exist
            if (Schema::hasTable('customer_udhar_payments')) {
                $payments = DB::table('customer_udhar_payments')->get(['allocated_orders']);
                foreach ($payments as $p) {
                    $allocs = json_decode($p->allocated_orders ?? '[]', true);
                    if (!is_array($allocs)) {
                        continue;
                    }
                    foreach ($allocs as $alloc) {
                        $oid = $alloc['order_id'] ?? null;
                        $applied = (float) ($alloc['applied'] ?? 0);
                        if ($oid && $applied > 0) {
                            DB::table('orders')->where('id', $oid)->increment('udhar_repaid_amount', $applied);
                        }
                    }
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'udhar_repaid_amount')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('udhar_repaid_amount');
            });
        }
    }
};
