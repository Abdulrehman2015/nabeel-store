<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class CustomerUdharPayment extends Model
{
    use HasFactory;

    protected $table = 'customer_udhar_payments';

    protected $fillable = [
        'user_id',
        'order_id',
        'received_by',
        'amount',
        'previous_pending',
        'remaining_pending',
        'payment_method',
        'payment_date',
        'notes',
        'allocated_orders',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'previous_pending' => 'decimal:2',
        'remaining_pending' => 'decimal:2',
        'payment_date' => 'date',
        'allocated_orders' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * Ensure table exists on shared hosting before migrations are run manually.
     */
    public static function ensureTableExists(): void
    {
        try {
            if (!Schema::hasTable('customer_udhar_payments')) {
                Schema::create('customer_udhar_payments', function (Blueprint $table) {
                    $table->id();
                    $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                    $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
                    $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
                    $table->decimal('amount', 10, 2);
                    $table->decimal('previous_pending', 10, 2)->default(0.00);
                    $table->decimal('remaining_pending', 10, 2)->default(0.00);
                    $table->string('payment_method', 30)->default('cash');
                    $table->date('payment_date')->index();
                    $table->text('notes')->nullable();
                    $table->json('allocated_orders')->nullable();
                    $table->timestamps();

                    $table->index(['user_id', 'payment_date']);
                });
            }

            if (Schema::hasTable('orders') && !Schema::hasColumn('orders', 'udhar_repaid_amount')) {
                Schema::table('orders', function (Blueprint $table) {
                    $table->decimal('udhar_repaid_amount', 10, 2)->default(0.00)->after('balance_amount');
                });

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
        } catch (\Throwable $e) {
            Log::warning('Ensure customer_udhar_payments table notice: ' . $e->getMessage());
        }
    }

    /**
     * SQL expression for initial cash/payment collected on an order at checkout
     * (excludes unpaid udhar and excludes subsequent udhar repayments).
     */
    public static function checkoutCollectedSql(string $tablePrefix = ''): string
    {
        $adv = $tablePrefix ? "{$tablePrefix}.advance_amount" : 'advance_amount';
        $rep = $tablePrefix ? "{$tablePrefix}.udhar_repaid_amount" : 'udhar_repaid_amount';

        return "COALESCE(SUM(CASE WHEN {$adv} > COALESCE({$rep}, 0) THEN {$adv} - COALESCE({$rep}, 0) ELSE 0 END), 0)";
    }
}
