<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AccountUnlockedMail;
use App\Models\ActivityLog;
use App\Models\CustomerUdharPayment;
use App\Models\Order;
use App\Models\OrderHistory;
use App\Models\OtpCode;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class AdminCustomerController extends Controller
{
    public function index(Request $request)
    {
        $query = User::where('role', 'customer')
            ->withCount('orders')
            ->latest();

        $status = $request->query('status');
        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'suspended') {
            $query->where('is_active', false);
        } elseif ($status === 'with_orders') {
            $query->has('orders');
        }

        if ($request->filled('search')) {
            $s = trim($request->query('search'));
            $query->where(function ($q) use ($s) {
                $q->where('name', 'LIKE', "%{$s}%")
                    ->orWhere('email', 'LIKE', "%{$s}%")
                    ->orWhere('phone', 'LIKE', "%{$s}%");
            });
        }

        $customers = $query->paginate(15)->withQueryString();

        $stats = [
            'total' => User::where('role', 'customer')->count(),
            'active' => User::where('role', 'customer')->where('is_active', true)->count(),
            'suspended' => User::where('role', 'customer')->where('is_active', false)->count(),
            'with_orders' => User::where('role', 'customer')->has('orders')->count(),
        ];

        return view('admin.customers.index', compact('customers', 'stats'));
    }

    private function customerOrdersQuery(User $user): Builder
    {
        $phone = trim((string) ($user->phone ?? ''));
        $email = trim((string) ($user->email ?? ''));

        return Order::excludeStaffConsumption()
            ->where(function ($q) use ($user, $phone, $email) {
                $q->where('user_id', $user->id);

                if (($phone !== '' && $phone !== '-') || ($email !== '' && $email !== 'pos@nandjminimart.com')) {
                    $q->orWhere(function ($sub) use ($phone, $email) {
                        $sub->whereNull('user_id')
                            ->where(function ($match) use ($phone, $email) {
                                if ($phone !== '' && $phone !== '-') {
                                    $match->orWhere('customer_phone', $phone);
                                }
                                if ($email !== '' && $email !== 'pos@nandjminimart.com') {
                                    $match->orWhere('customer_email', $email);
                                }
                            });
                    });
                }
            });
    }

    public function show(Request $request, User $user)
    {
        if ($user->role !== 'customer') {
            abort(404);
        }

        CustomerUdharPayment::ensureTableExists();
        $user->load('addresses');

        $filter = $request->query('filter', 'all_time');
        if (!in_array($filter, ['all_time', 'monthly', 'date_range'], true)) {
            $filter = 'all_time';
        }

        $month = $request->query('month', now()->format('Y-m'));
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $onlyPending = $request->boolean('only_pending');

        // All-time summary across all valid (non-cancelled/refunded/rejected) orders
        $allValidOrders = $this->customerOrdersQuery($user)
            ->whereNotIn('order_status', ['cancelled', 'refunded', 'payment_rejected'])
            ->get(['id', 'grand_total', 'advance_amount', 'balance_amount', 'payment_status', 'order_status', 'created_at']);

        $allTimeStats = [
            'orders_count' => $allValidOrders->count(),
            'total_bill' => round((float) $allValidOrders->sum('grand_total'), 2),
            'total_paid' => round((float) $allValidOrders->sum('advance_amount'), 2),
            'pending_udhar' => round((float) $allValidOrders->sum('balance_amount'), 2),
            'udhar_returned' => round((float) CustomerUdharPayment::where('user_id', $user->id)->sum('amount'), 2),
        ];

        // Filtered orders query
        $ordersQuery = $this->customerOrdersQuery($user)->with('items')->latest();

        if ($filter === 'monthly' && preg_match('/^\d{4}-\d{2}$/', (string) $month)) {
            [$y, $m] = explode('-', $month);
            $ordersQuery->whereYear('created_at', (int) $y)->whereMonth('created_at', (int) $m);
        } elseif ($filter === 'date_range') {
            if ($startDate) {
                $ordersQuery->whereDate('created_at', '>=', $startDate);
            }
            if ($endDate) {
                $ordersQuery->whereDate('created_at', '<=', $endDate);
            }
        }

        if ($onlyPending) {
            $ordersQuery->where('balance_amount', '>', 0)
                ->whereNotIn('order_status', ['cancelled', 'refunded', 'payment_rejected']);
        }

        $orders = $ordersQuery->get();

        $filteredValidOrders = $orders->reject(fn ($o) => in_array($o->order_status, ['cancelled', 'refunded', 'payment_rejected'], true));
        $filteredStats = [
            'orders_count' => $filteredValidOrders->count(),
            'total_bill' => round((float) $filteredValidOrders->sum('grand_total'), 2),
            'total_paid' => round((float) $filteredValidOrders->sum('advance_amount'), 2),
            'pending_udhar' => round((float) $filteredValidOrders->sum('balance_amount'), 2),
        ];

        // Pending orders available for targeted or FIFO udhar deduction
        $pendingOrders = $this->customerOrdersQuery($user)
            ->where('balance_amount', '>', 0)
            ->whereNotIn('order_status', ['cancelled', 'refunded', 'payment_rejected'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // Udhar repayment history (filtered by same date filter if active)
        $paymentsQuery = CustomerUdharPayment::with(['receivedBy:id,name', 'order:id,order_number'])
            ->where('user_id', $user->id)
            ->latest('payment_date')
            ->latest('id');

        if ($filter === 'monthly' && preg_match('/^\d{4}-\d{2}$/', (string) $month)) {
            [$y, $m] = explode('-', $month);
            $paymentsQuery->whereYear('payment_date', (int) $y)->whereMonth('payment_date', (int) $m);
        } elseif ($filter === 'date_range') {
            if ($startDate) {
                $paymentsQuery->whereDate('payment_date', '>=', $startDate);
            }
            if ($endDate) {
                $paymentsQuery->whereDate('payment_date', '<=', $endDate);
            }
        }

        $udharPayments = $paymentsQuery->get();

        return view('admin.customers.show', compact(
            'user',
            'orders',
            'allTimeStats',
            'filteredStats',
            'pendingOrders',
            'udharPayments',
            'filter',
            'month',
            'startDate',
            'endDate',
            'onlyPending'
        ));
    }

    public function storeUdharPayment(Request $request, User $user)
    {
        if ($user->role !== 'customer') {
            abort(404);
        }

        CustomerUdharPayment::ensureTableExists();

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'payment_method' => 'required|string|in:cash,duitnow_qr,card,bank_transfer',
            'payment_date' => 'nullable|date',
            'order_id' => 'nullable|integer|exists:orders,id',
            'notes' => 'nullable|string|max:500',
        ]);

        $amountToPay = round((float) $validated['amount'], 2);
        $paymentDate = !empty($validated['payment_date'])
            ? Carbon::parse($validated['payment_date'])->toDateString()
            : now()->toDateString();

        $result = DB::transaction(function () use ($user, $validated, $amountToPay, $paymentDate) {
            $pendingOrders = $this->customerOrdersQuery($user)
                ->where('balance_amount', '>', 0)
                ->whereNotIn('order_status', ['cancelled', 'refunded', 'payment_rejected'])
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $totalPending = round((float) $pendingOrders->sum('balance_amount'), 2);

            if ($totalPending <= 0) {
                return ['error' => 'This customer currently has no pending udhar balance.'];
            }

            $targetOrderId = !empty($validated['order_id']) ? (int) $validated['order_id'] : null;
            if ($targetOrderId) {
                $targetOrder = $pendingOrders->firstWhere('id', $targetOrderId);
                if (!$targetOrder) {
                    return ['error' => 'Selected order does not have a pending udhar balance for this customer.'];
                }
                if ($amountToPay > (float) $targetOrder->balance_amount + 0.001) {
                    return ['error' => 'Amount exceeds selected order pending balance (RM ' . number_format((float) $targetOrder->balance_amount, 2) . ').'];
                }
                $ordersToApply = collect([$targetOrder]);
            } else {
                if ($amountToPay > $totalPending + 0.001) {
                    return ['error' => 'Amount (RM ' . number_format($amountToPay, 2) . ') exceeds total pending udhar (RM ' . number_format($totalPending, 2) . ').'];
                }
                $ordersToApply = $pendingOrders;
            }

            $remainingToApply = $amountToPay;
            $allocatedOrders = [];

            foreach ($ordersToApply as $order) {
                if ($remainingToApply <= 0) {
                    break;
                }

                $orderBalance = round((float) $order->balance_amount, 2);
                $apply = round(min($remainingToApply, $orderBalance), 2);
                if ($apply <= 0) {
                    continue;
                }

                $newPaid = round((float) $order->advance_amount + $apply, 2);
                $newBalance = round(max(0, $orderBalance - $apply), 2);
                $newPaymentStatus = $newBalance <= 0 ? 'verified' : 'partial';

                $order->advance_amount = $newPaid;
                $order->balance_amount = $newBalance;
                $order->udhar_repaid_amount = round((float) ($order->udhar_repaid_amount ?? 0) + $apply, 2);
                $order->payment_status = $newPaymentStatus;
                if ($newBalance <= 0 && !$order->payment_verified_at) {
                    $order->payment_verified_at = now();
                    $order->payment_verified_by = auth()->id();
                }
                if (is_null($order->user_id)) {
                    $order->user_id = $user->id;
                }
                $order->save();

                OrderHistory::create([
                    'order_id' => $order->id,
                    'status_from' => $order->order_status,
                    'status_to' => $order->order_status,
                    'comment' => 'Udhar payment of RM ' . number_format($apply, 2) . ' (' . strtoupper(str_replace('_', ' ', $validated['payment_method'])) . ') received by ' . auth()->user()->name . '. Remaining order balance: RM ' . number_format($newBalance, 2) . '.',
                    'changed_by' => auth()->id(),
                ]);

                $allocatedOrders[] = [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'applied' => $apply,
                    'remaining_after' => $newBalance,
                ];

                $remainingToApply = round($remainingToApply - $apply, 2);
            }

            $appliedTotal = round($amountToPay - $remainingToApply, 2);
            $newTotalPending = round(max(0, $totalPending - $appliedTotal), 2);

            $paymentRecord = CustomerUdharPayment::create([
                'user_id' => $user->id,
                'order_id' => $targetOrderId,
                'received_by' => auth()->id(),
                'amount' => $appliedTotal,
                'previous_pending' => $totalPending,
                'remaining_pending' => $newTotalPending,
                'payment_method' => $validated['payment_method'],
                'payment_date' => $paymentDate,
                'notes' => $validated['notes'] ?? null,
                'allocated_orders' => $allocatedOrders,
            ]);

            ActivityLog::log('customer.udhar_payment_received', $user, [
                'payment_id' => $paymentRecord->id,
                'amount' => $appliedTotal,
                'previous_pending' => $totalPending,
                'remaining_pending' => $newTotalPending,
                'payment_method' => $validated['payment_method'],
                'received_by' => auth()->user()->name,
            ]);

            return [
                'success' => true,
                'applied' => $appliedTotal,
                'remaining' => $newTotalPending,
            ];
        });

        if (isset($result['error'])) {
            return redirect()->back()->with('error', $result['error'])->withInput();
        }

        return redirect()->route('admin.customers.show', $user)
            ->with('success', 'Udhar payment of RM ' . number_format($result['applied'], 2) . ' recorded! Remaining pending udhar: RM ' . number_format($result['remaining'], 2) . '.');
    }

    public function toggleStatus(User $user)
    {
        $willBeActive = ! $user->is_active;

        if ($willBeActive) {
            // UNLOCKING / ACTIVATING CUSTOMER
            // 1. Generate new secure temporary password
            $temporaryPassword = 'NJ#' . random_int(100000, 999999);

            // 2. Update user credentials and unlock
            $user->password = Hash::make($temporaryPassword);
            $user->is_active = true;
            $user->save();

            // 3. Clear failed OTP cycles and invalid codes
            Cache::forget("otp_failed_cycles:" . strtolower($user->email));
            OtpCode::where('identifier', strtolower($user->email))->delete();

            ActivityLog::log('customer.account_unlocked', $user, [
                'admin_id' => auth()->id(),
                'email' => $user->email,
            ]);

            // 4. Send email immediately to the customer with new password
            try {
                Mail::to($user->email)->send(new AccountUnlockedMail($user, $temporaryPassword));
                $emailStatus = "An email with the new login password ({$temporaryPassword}) has been sent immediately to {$user->email}.";
            } catch (\Throwable $e) {
                Log::error("Failed to send account unlocked email to {$user->email}: " . $e->getMessage());
                $emailStatus = "Account is unlocked, but email sending failed. New password: {$temporaryPassword}";
            }

            return redirect()->back()->with('success', "Customer account '{$user->name}' has been unlocked. {$emailStatus}");
        }

        // SUSPENDING / DEACTIVATING CUSTOMER
        $user->is_active = false;
        $user->save();

        ActivityLog::log('customer.account_suspended', $user, [
            'admin_id' => auth()->id(),
            'email' => $user->email,
        ]);

        return redirect()->back()->with('success', "Customer account '{$user->name}' has been suspended.");
    }

    public function destroy(User $user)
    {
        if ($user->role !== 'customer') {
            return redirect()->back()->with('error', 'Cannot delete administrative or staff accounts.');
        }

        if ($user->id === auth()->id()) {
            return redirect()->back()->with('error', 'You cannot delete your own account.');
        }

        $customerName = $user->name;
        $customerEmail = $user->email;

        ActivityLog::log('customer.deleted', null, [
            'deleted_user_id' => $user->id,
            'name' => $customerName,
            'email' => $customerEmail,
            'deleted_by' => auth()->id(),
        ]);

        $user->delete();

        return redirect()->route('admin.customers.index')
            ->with('success', "Customer '{$customerName}' has been permanently deleted.");
    }

    public function deleteAll(Request $request)
    {
        $customers = User::where('role', 'customer')
            ->where('id', '!=', auth()->id())
            ->get();

        $count = $customers->count();

        foreach ($customers as $customer) {
            $customer->delete();
        }

        ActivityLog::log('customers.deleted_all', null, [
            'count' => $count,
            'deleted_by' => auth()->id(),
        ]);

        return redirect()->route('admin.customers.index')
            ->with('success', "All {$count} registered customer accounts have been permanently deleted.");
    }
}

