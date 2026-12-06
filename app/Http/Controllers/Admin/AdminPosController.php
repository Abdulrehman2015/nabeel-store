<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\CustomerUdharPayment;
use App\Models\Order;
use App\Models\OrderHistory;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AdminPosController extends Controller
{
    /**
     * Display the Point of Sale (POS) interface.
     */
    public function index(): View
    {
        // All products with categories and brands (available in POS regardless of active status in online storefront)
        $products = Product::with(['category:id,name,slug', 'brand:id,name'])
            ->orderBy('name')
            ->get()
            ->map(function ($product) {
                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku ?? '',
                    'category_id' => $product->category_id,
                    'category_name' => $product->category?->name ?? 'Uncategorized',
                    'brand_name' => $product->brand?->name ?? '',
                    'pack_size' => $product->pack_size ?? '',
                    'unit_description' => $product->unit_description ?? '',
                    'price' => (float) $product->price,
                    'sale_price' => ($product->sale_price !== null && (float) $product->sale_price > 0) ? (float) $product->sale_price : null,
                    'effective_price' => ($product->sale_price !== null && (float) $product->sale_price > 0) ? (float) $product->sale_price : (float) $product->price,
                    'purchase_price' => ($product->purchase_price !== null && (float) $product->purchase_price > 0)
                        ? (float) $product->purchase_price
                        : (($product->sale_price !== null && (float) $product->sale_price > 0) ? (float) $product->sale_price : (float) $product->price),
                    'stock_quantity' => (int) $product->stock_quantity,
                    'has_custom_image' => !empty($product->featured_image),
                    'image_url' => $product->featured_image
                        ? (str_starts_with($product->featured_image, 'http') ? $product->featured_image : asset('storage/' . $product->featured_image))
                        : asset('images/default-product.png'),
                ];
            });

        // Categories with products for POS filter tabs
        $categories = Category::withCount('products')
            ->having('products_count', '>', 0)
            ->orderBy('sort_order')
            ->get()
            ->map(function ($cat) {
                return [
                    'id' => $cat->id,
                    'name' => $cat->name,
                    'slug' => $cat->slug,
                    'products_count' => (int) $cat->products_count,
                    'image_url' => $cat->image_url,
                    'icon' => $cat->icon,
                ];
            });

        // Customers for quick lookup
        $customers = User::where('role', 'customer')
            ->select('id', 'name', 'phone', 'email')
            ->orderBy('name')
            ->get();

        $currentUser = auth()->user();
        $isCashier = !$currentUser->isAdmin();

        // Today's POS statistics query
        $todayPosQuery = Order::whereDate('created_at', today())
            ->where('delivery_zone', 'pos_counter')
            ->where('order_status', 'delivered');

        // Professional Cashier Isolation:
        // If a cashier / non-admin is logged in, strictly count ONLY their own sales
        if ($isCashier) {
            $todayPosQuery->where(function ($q) use ($currentUser) {
                $q->where('cashier_id', $currentUser->id)
                  ->orWhere('payment_verified_by', $currentUser->id);
            });
        } elseif (request()->filled('cashier_id')) {
            // Admin can view specific cashier or all
            $todayPosQuery->where('cashier_id', request()->query('cashier_id'));
        }

        $todayPosOrders = $todayPosQuery->get();

        CustomerUdharPayment::ensureTableExists();
        $todayUdharPayments = CustomerUdharPayment::whereDate('payment_date', today())->get();

        $collectedFn = fn ($o) => max(0, (float) $o->advance_amount - (float) ($o->udhar_repaid_amount ?? 0));
        $todaySales = round($todayPosOrders->sum($collectedFn) + (float) $todayUdharPayments->sum('amount'), 2);
        $todayTransactions = $todayPosOrders->count();

        // Payment method breakdown for shift balancing (includes udhar repayments collected today)
        $cashSales = round($todayPosOrders->where('payment_method', 'cash')->sum($collectedFn)
            + (float) $todayUdharPayments->where('payment_method', 'cash')->sum('amount'), 2);
        $qrSales = round($todayPosOrders->where('payment_method', 'duitnow_qr')->sum($collectedFn)
            + (float) $todayUdharPayments->where('payment_method', 'duitnow_qr')->sum('amount'), 2);
        $cardSales = round($todayPosOrders->where('payment_method', 'card')->sum($collectedFn)
            + (float) $todayUdharPayments->where('payment_method', 'card')->sum('amount'), 2);

        // Cashiers list for Admin view switch
        $allCashiers = $currentUser->isAdmin()
            ? User::whereIn('role', ['admin', 'staff', 'cashier'])->select('id', 'name', 'role')->orderBy('name')->get()
            : collect();

        // Brands for quick product creation (all brands available in POS)
        $brands = \App\Models\Brand::select('id', 'name')->orderBy('name')->get();

        // Staff members for Staff POS consumption mode
        \App\Models\ProductExpense::ensureTableExists();
        $staffUsers = User::whereIn('role', ['admin', 'staff', 'cashier'])
            ->select('id', 'name', 'role')
            ->orderBy('name')
            ->get();
        $expenseStaffNames = \App\Models\ProductExpense::distinct()
            ->whereNotNull('staff_name')
            ->pluck('staff_name');
        $staffMembers = $staffUsers->pluck('name')
            ->merge($expenseStaffNames)
            ->filter()
            ->unique()
            ->values()
            ->all();
        if (empty($staffMembers)) {
            $staffMembers = ['N&I Mini Mart', 'Dispatch Staff'];
        }

        return view('admin.pos.index', compact(
            'products',
            'categories',
            'brands',
            'customers',
            'staffMembers',
            'todaySales',
            'todayTransactions',
            'cashSales',
            'qrSales',
            'cardSales',
            'allCashiers',
            'isCashier'
        ));
    }

    /**
     * Process POS sale checkout.
     */
    public function checkout(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.original_price' => 'nullable|numeric|min:0',
            'items.*.discount_price' => 'nullable|numeric|min:0',
            'payment_method' => 'required|string|in:cash,duitnow_qr,card,udhar,staff_expense',
            'amount_tendered' => 'nullable|numeric|min:0',
            'paid_amount' => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'customer_name' => 'nullable|string|max:100',
            'customer_phone' => 'nullable|string|max:30',
            'customer_email' => 'nullable|email|max:100',
            'user_id' => 'nullable|integer|exists:users,id',
            'notes' => 'nullable|string|max:500',
            'pos_mode' => 'nullable|string|in:store,staff',
            'staff_members' => 'nullable|array',
            'staff_members.*' => 'string|max:100',
        ]);

        $isStaffPos = ($validated['pos_mode'] ?? 'store') === 'staff';
        $staffMembers = [];
        if ($isStaffPos) {
            \App\Models\ProductExpense::ensureTableExists();
            $staffMembers = array_values(array_filter(array_map('trim', $validated['staff_members'] ?? [])));
            if (empty($staffMembers)) {
                $staffMembers = [auth()->user()->name ?? 'Staff'];
            }
        }
        $staffCount = max(1, count($staffMembers));

        return DB::transaction(function () use ($validated, $isStaffPos, $staffMembers, $staffCount) {
            $productIds = collect($validated['items'])->pluck('id');
            $products = Product::whereIn('id', $productIds)->lockForUpdate()->get()->keyBy('id');

            $calculatedSubtotal = 0;
            $orderItemsData = [];

            foreach ($validated['items'] as $item) {
                $product = $products->get($item['id']);
                if (!$product) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Product could not be found.',
                    ], 422);
                }

                if ($product->stock_quantity < $item['quantity']) {
                    return response()->json([
                        'success' => false,
                        'message' => "Insufficient stock for '{$product->name}'. Available: {$product->stock_quantity}, requested: {$item['quantity']}.",
                    ], 422);
                }

                // Staff POS strictly uses Purchase / Cost Price (never retail price)
                $costPrice = (float) ($product->purchase_price !== null && (float) $product->purchase_price > 0
                    ? $product->purchase_price
                    : ($product->sale_price ?? $product->price));
                $retailPrice = (float) ($product->sale_price ?? $product->price);
                $catalogPrice = $isStaffPos ? $costPrice : $retailPrice;

                $originalPrice = isset($item['original_price']) && is_numeric($item['original_price'])
                    ? round((float) $item['original_price'], 2)
                    : $catalogPrice;

                if ($isStaffPos) {
                    $unitPrice = round($costPrice, 2);
                } elseif (isset($item['unit_price']) && is_numeric($item['unit_price']) && (float) $item['unit_price'] >= 0) {
                    $unitPrice = round((float) $item['unit_price'], 2);
                } else {
                    $unitPrice = $catalogPrice;
                }

                $qty = (int) $item['quantity'];
                $lineTotal = round($unitPrice * $qty, 2);
                $calculatedSubtotal += $lineTotal;

                // Decrement inventory in real-time
                $product->decrement('stock_quantity', $qty);

                // If Staff POS mode: record ONLY into product_expenses (separate from store sales/orders)
                if ($isStaffPos) {
                    $splitLineTotal = round($lineTotal / $staffCount, 2);
                    $splitUnitCost = round($unitPrice / $staffCount, 2);
                    $expenseDate = now('Asia/Kuala_Lumpur')->toDateString();

                    foreach ($staffMembers as $member) {
                        \App\Models\ProductExpense::create([
                            'product_id' => $product->id,
                            'product_name' => $product->name,
                            'product_sku' => $product->sku ?? '',
                            'user_id' => auth()->id(),
                            'staff_name' => $member,
                            'category' => 'staff_consumption',
                            'quantity' => $qty,
                            'unit_cost' => $splitUnitCost,
                            'total_cost' => $splitLineTotal,
                            'reason' => "Staff POS Consumption at Purchase Price (Divided equally among {$staffCount} member(s): " . implode(', ', $staffMembers) . ")",
                            'expense_date' => $expenseDate,
                        ]);
                    }
                }

                $orderItemsData[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'sku' => $product->sku ?? null,
                    'pack_size' => $product->pack_size ?? null,
                    'unit_price' => $unitPrice,
                    'original_price' => $originalPrice,
                    'quantity' => $qty,
                    'line_total' => $lineTotal,
                    'image' => $product->featured_image,
                ];
            }

            $calculatedSubtotal = round($calculatedSubtotal, 2);

            // Staff POS is strictly a separate internal expense record (never added to store sales/orders)
            if ($isStaffPos) {
                $splitPerPerson = round($calculatedSubtotal / $staffCount, 2);

                ActivityLog::log('pos.staff_consumption', null, [
                    'is_staff_pos' => true,
                    'staff_members' => $staffMembers,
                    'staff_count' => $staffCount,
                    'total_cost' => $calculatedSubtotal,
                    'split_per_person' => $splitPerPerson,
                    'cashier' => auth()->user()->name,
                ]);

                return response()->json([
                    'success' => true,
                    'is_staff_pos' => true,
                    'staff_members' => $staffMembers,
                    'staff_count' => $staffCount,
                    'split_per_person' => $splitPerPerson,
                    'order_id' => null,
                    'order_number' => 'STF-' . now('Asia/Kuala_Lumpur')->format('Ymd-His'),
                    'grand_total' => $calculatedSubtotal,
                    'subtotal' => $calculatedSubtotal,
                    'discount' => 0,
                    'tendered' => $calculatedSubtotal,
                    'change_due' => 0,
                    'payment_method' => 'staff_expense',
                    'customer_name' => 'Staff: ' . implode(', ', $staffMembers),
                    'receipt_url' => null,
                    'expenses_url' => route('admin.expenses.index'),
                ]);
            }

            $discountAmount = min($calculatedSubtotal, (float) ($validated['discount_amount'] ?? 0));
            $grandTotal = round(max(0, $calculatedSubtotal - $discountAmount), 2);

            // Resolve customer user_id (auto-link by phone/email if cashier typed details without selecting)
            $customerUserId = $validated['user_id'] ?? null;
            if (!$isStaffPos && !$customerUserId) {
                $phoneInput = trim($validated['customer_phone'] ?? '');
                $emailInput = trim($validated['customer_email'] ?? '');
                if (($phoneInput !== '' && $phoneInput !== '-') || ($emailInput !== '' && $emailInput !== 'pos@nandjminimart.com')) {
                    $matchedCustomer = User::where('role', 'customer')
                        ->where(function ($q) use ($phoneInput, $emailInput) {
                            if ($phoneInput !== '' && $phoneInput !== '-') {
                                $q->orWhere('phone', $phoneInput);
                            }
                            if ($emailInput !== '' && $emailInput !== 'pos@nandjminimart.com') {
                                $q->orWhere('email', $emailInput);
                            }
                        })
                        ->first();
                    if ($matchedCustomer) {
                        $customerUserId = $matchedCustomer->id;
                    }
                }
            }

            $isUdhar = !$isStaffPos && $validated['payment_method'] === 'udhar';
            if ($isUdhar && !$customerUserId) {
                throw new \Illuminate\Validation\ValidationException(
                    \Illuminate\Support\Facades\Validator::make([], []),
                    response()->json([
                        'success' => false,
                        'message' => 'Please select or create a customer for Udhar / Credit orders.',
                    ], 422)
                );
            }

            if ($isUdhar) {
                $paidNow = round(min($grandTotal, max(0, (float) ($validated['paid_amount'] ?? 0))), 2);
                $balanceAmount = round(max(0, $grandTotal - $paidNow), 2);
                $advancePercentage = $grandTotal > 0 ? round(($paidNow / $grandTotal) * 100, 2) : 0.00;
                $paymentStatus = $balanceAmount <= 0 ? 'verified' : ($paidNow > 0 ? 'partial' : 'unpaid');
                $tendered = $paidNow;
                $changeDue = 0.00;
            } else {
                $paidNow = $grandTotal;
                $balanceAmount = 0.00;
                $advancePercentage = 100.00;
                $paymentStatus = 'verified';
                $tendered = (float) ($validated['amount_tendered'] ?? $grandTotal);
                $changeDue = max(0, round($tendered - $grandTotal, 2));
            }

            // Generate POS Order Number (STF- for Staff POS, POS- for Store POS)
            $year = date('Y');
            $prefix = $isStaffPos ? ('STF-' . $year . '-') : ('POS-' . $year . '-');
            $latestPos = Order::where('order_number', 'LIKE', $prefix . '%')
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($latestPos) {
                $lastNumber = (int) Str::afterLast($latestPos->order_number, '-');
                $nextNumber = $lastNumber + 1;
            } else {
                $nextNumber = $isStaffPos ? 5001 : 1001; // Start POS serial
            }

            $orderNumber = $prefix . str_pad((string) $nextNumber, 5, '0', STR_PAD_LEFT);

            if ($isStaffPos) {
                $customerName = 'Staff: ' . implode(', ', $staffMembers) . ' (' . $staffCount . ' persons)';
                $customerPhone = 'Staff Consumption';
                $customerEmail = 'staff@store.com';
                $splitPerPerson = round($grandTotal / $staffCount, 2);
                $notes = "Staff POS Consumption at Cost Price. Total: RM " . number_format($grandTotal, 2) . ". Split: RM " . number_format($splitPerPerson, 2) . " each among {$staffCount} staff (" . implode(', ', $staffMembers) . "). Cashier: " . auth()->user()->name;
                if (!empty($validated['notes'])) {
                    $notes .= ' | Note: ' . $validated['notes'];
                }
            } else {
                $customerName = trim($validated['customer_name'] ?? '') ?: 'Walk-in Customer';
                $customerPhone = trim($validated['customer_phone'] ?? '') ?: '-';
                $customerEmail = trim($validated['customer_email'] ?? '') ?: 'pos@nandjminimart.com';

                $notes = 'In-store POS counter checkout by ' . auth()->user()->name . '.';
                if (!empty($validated['notes'])) {
                    $notes .= ' Note: ' . $validated['notes'];
                }
                if ($validated['payment_method'] === 'cash') {
                    $notes .= ' Tendered: RM ' . number_format($tendered, 2) . ', Change: RM ' . number_format($changeDue, 2);
                } elseif ($isUdhar) {
                    $notes .= ' Udhar Order — Paid Now: RM ' . number_format($paidNow, 2) . ', Pending Udhar: RM ' . number_format($balanceAmount, 2);
                }
            }

            $order = Order::create([
                'order_number' => $orderNumber,
                'user_id' => $customerUserId,
                'cashier_id' => auth()->id(),
                'customer_name' => $customerName,
                'customer_phone' => $customerPhone,
                'customer_email' => $customerEmail,
                'delivery_address' => $isStaffPos ? 'Store Staff Consumption' : 'N&J Mini Mart Counter (Walk-in POS)',
                'delivery_city' => 'Puchong',
                'floor' => 0,
                'landmark' => $isStaffPos ? 'Staff Consumption Desk' : 'In-Store Register #1',
                'order_notes' => $validated['notes'] ?? null,
                'latitude' => (float) setting('store_latitude', 1.5206574),
                'longitude' => (float) setting('store_longitude', 103.6616431),
                'distance_km' => 0.00,
                'delivery_zone' => $isStaffPos ? 'staff_consumption' : 'pos_counter',
                'subtotal' => $calculatedSubtotal,
                'floor_charge' => 0.00,
                'delivery_charge' => 0.00,
                'grand_total' => $grandTotal,
                'advance_percentage' => $advancePercentage,
                'advance_amount' => $paidNow,
                'balance_amount' => $balanceAmount,
                'payment_method' => $validated['payment_method'],
                'payment_reference' => ($isStaffPos ? 'STF-' : 'POS-') . strtoupper($validated['payment_method']) . '-' . strtoupper(Str::random(6)),
                'payment_proof_path' => null,
                'payment_status' => $paymentStatus,
                'payment_verified_at' => $paymentStatus === 'verified' ? now() : null,
                'payment_verified_by' => $paymentStatus === 'verified' ? auth()->id() : null,
                'order_status' => 'delivered',
                'internal_notes' => $notes,
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'idempotency_token' => Str::uuid()->toString(),
            ]);

            foreach ($orderItemsData as $itemData) {
                $itemData['order_id'] = $order->id;
                OrderItem::create($itemData);
            }

            OrderHistory::create([
                'order_id' => $order->id,
                'status_from' => null,
                'status_to' => 'delivered',
                'comment' => $isStaffPos 
                    ? 'Staff internal consumption recorded at cost price and logged in Store Expenses.'
                    : 'POS in-store counter sale completed. Items handed to customer.',
                'changed_by' => auth()->id(),
            ]);

            ActivityLog::log($isStaffPos ? 'pos.staff_consumption' : 'pos.sale_completed', $order, [
                'is_staff_pos' => $isStaffPos,
                'staff_members' => $staffMembers,
                'grand_total' => $grandTotal,
                'payment_method' => $validated['payment_method'],
                'tendered' => $tendered,
                'change' => $changeDue,
                'cashier' => auth()->user()->name,
            ]);

            return response()->json([
                'success' => true,
                'is_staff_pos' => $isStaffPos,
                'staff_members' => $staffMembers,
                'staff_count' => $staffCount,
                'split_per_person' => $isStaffPos ? round($grandTotal / $staffCount, 2) : 0,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'grand_total' => $order->grand_total,
                'paid_amount' => $order->advance_amount,
                'balance_amount' => $order->balance_amount,
                'payment_status' => $order->payment_status,
                'subtotal' => $calculatedSubtotal,
                'discount' => $discountAmount,
                'tendered' => $tendered,
                'change_due' => $changeDue,
                'payment_method' => $order->payment_method,
                'customer_name' => $order->customer_name,
                'receipt_url' => route('admin.pos.receipt', $order->id),
            ]);
        });
    }

    /**
     * Void / Reopen recent POS counter sale for re-editing.
     */
    public function voidOrder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => 'required|integer|exists:orders,id',
        ]);

        $order = Order::with('items')->find($validated['order_id']);

        if (!$order) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }

        // Only allow voiding recent POS counter sales created in the last 30 minutes
        if ($order->created_at->diffInMinutes(now()) > 30) {
            return response()->json(['success' => false, 'message' => 'Order is too old to be reopened for editing.'], 422);
        }

        DB::transaction(function () use ($order) {
            // Restore inventory stock for all items
            foreach ($order->items as $item) {
                Product::where('id', $item->product_id)->increment('stock_quantity', $item->quantity);
            }

            ActivityLog::log('pos.order_reopened_reedit', $order, [
                'order_number' => $order->order_number,
                'grand_total' => $order->grand_total,
                'reopened_by' => auth()->user()->name,
            ]);

            // Delete order items, histories and the order
            $order->items()->delete();
            $order->histories()->delete();
            $order->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Order voided and reopened for counter editing.',
        ]);
    }

    /**
     * Search orders eligible for POS customer return & refund.
     */
    public function searchOrderForReturn(Request $request): JsonResponse
    {
        $q = trim((string) $request->input('q', ''));
        $orderId = $request->input('order_id');

        $query = Order::with(['items.product'])->latest('id');

        if ($orderId) {
            $query->where('id', $orderId);
        } elseif ($q !== '') {
            $query->where(function ($queryBuilder) use ($q) {
                $queryBuilder->where('order_number', 'LIKE', "%{$q}%")
                    ->orWhere('customer_name', 'LIKE', "%{$q}%")
                    ->orWhere('customer_phone', 'LIKE', "%{$q}%")
                    ->orWhereHas('items', function ($itemQ) use ($q) {
                        $itemQ->where('product_name', 'LIKE', "%{$q}%")
                              ->orWhere('sku', 'LIKE', "%{$q}%");
                    });
            });
        } else {
            // Default: show today's / recent delivered POS orders
            $query->where('order_status', 'delivered')
                  ->where('delivery_zone', 'pos_counter')
                  ->whereDate('created_at', '>=', now()->subDays(7));
        }

        // Limit results to 15
        $orders = $query->limit(15)->get();

        $formatted = $orders->map(function ($order) {
            return [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'customer_name' => $order->customer_name ?: 'Walk-in Customer',
                'customer_phone' => $order->customer_phone ?: '-',
                'order_status' => $order->order_status,
                'status_label' => $order->status_label,
                'created_at_formatted' => $order->created_at->format('d M Y, h:i A'),
                'payment_method' => strtoupper($order->payment_method),
                'grand_total' => (float) $order->grand_total,
                'subtotal' => (float) $order->subtotal,
                'is_eligible' => in_array($order->order_status, ['delivered', 'confirmed']),
                'items' => $order->items->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'product_id' => $item->product_id,
                        'product_name' => $item->product_name,
                        'sku' => $item->sku ?: ($item->product?->sku ?? ''),
                        'unit_price' => (float) $item->unit_price,
                        'original_quantity' => (int) $item->quantity,
                        'line_total' => (float) $item->line_total,
                        'current_stock' => $item->product ? (int) $item->product->stock_quantity : 0,
                        'return_quantity' => 0,
                    ];
                }),
            ];
        });

        return response()->json([
            'success' => true,
            'orders' => $formatted,
        ]);
    }

    /**
     * Process POS customer product return, restock inventory, and update sales/drawer.
     */
    public function processReturn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => 'required|integer|exists:orders,id',
            'returns' => 'required|array|min:1',
            'returns.*.item_id' => 'required|integer|exists:order_items,id',
            'returns.*.return_quantity' => 'required|integer|min:1',
            'refund_method' => 'nullable|string|in:cash,duitnow_qr,card,original',
            'reason' => 'nullable|string|max:255',
        ]);

        return DB::transaction(function () use ($validated) {
            $order = Order::with(['items.product'])->lockForUpdate()->findOrFail($validated['order_id']);

            if (in_array($order->order_status, ['cancelled', 'refunded'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'This order has already been marked as ' . $order->order_status . '.',
                ], 422);
            }

            $totalRefundAmount = 0.00;
            $restockedProducts = [];
            $returnedItemsLog = [];

            foreach ($validated['returns'] as $ret) {
                $item = $order->items->firstWhere('id', $ret['item_id']);
                if (!$item) {
                    continue;
                }

                $returnQty = min((int) $ret['return_quantity'], (int) $item->quantity);
                if ($returnQty <= 0) {
                    continue;
                }

                $unitPrice = (float) $item->unit_price;
                $lineRefund = round($unitPrice * $returnQty, 2);
                $totalRefundAmount += $lineRefund;

                // 1. Restock product in inventory
                if ($item->product_id) {
                    $product = Product::lockForUpdate()->find($item->product_id);
                    if ($product) {
                        $product->increment('stock_quantity', $returnQty);
                        $restockedProducts[] = [
                            'id' => $product->id,
                            'name' => $product->name,
                            'restocked_quantity' => $returnQty,
                            'new_stock_quantity' => (int) $product->fresh()->stock_quantity,
                        ];
                    }
                }

                $returnedItemsLog[] = "{$returnQty}x {$item->product_name} (RM " . number_format($lineRefund, 2) . ")";

                // 2. Adjust or remove order item
                $remainingQty = (int) $item->quantity - $returnQty;
                if ($remainingQty > 0) {
                    $item->update([
                        'quantity' => $remainingQty,
                        'line_total' => round($unitPrice * $remainingQty, 2),
                    ]);
                } else {
                    $item->delete();
                }
            }

            if ($totalRefundAmount <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'No valid items selected for return.',
                ], 422);
            }

            // 3. Recalculate order subtotal and grand total
            $remainingItems = $order->items()->get();
            $newSubtotal = round($remainingItems->sum('line_total'), 2);
            $isFullReturn = ($remainingItems->isEmpty() || $newSubtotal <= 0);

            $refundMethod = $validated['refund_method'] ?? 'cash';
            $reason = trim($validated['reason'] ?? '') ?: 'Customer Product Return';

            if ($isFullReturn) {
                $order->update([
                    'subtotal' => 0.00,
                    'grand_total' => 0.00,
                    'balance_amount' => 0.00,
                    'order_status' => 'refunded',
                    'payment_status' => 'refunded',
                ]);
            } else {
                $newGrandTotal = max(0, round($order->grand_total - $totalRefundAmount, 2));
                $order->update([
                    'subtotal' => $newSubtotal,
                    'grand_total' => $newGrandTotal,
                ]);
            }

            // 4. Audit History & Activity Log
            $logSummary = implode(', ', $returnedItemsLog);
            OrderHistory::create([
                'order_id' => $order->id,
                'status_from' => $order->order_status,
                'status_to' => $isFullReturn ? 'refunded' : $order->order_status,
                'comment' => "CUSTOMER RETURN PROCESSED: [{$logSummary}]. Total Refund: RM " . number_format($totalRefundAmount, 2) . " via " . strtoupper($refundMethod) . ". Products restocked to inventory. Reason: {$reason}. Cashier: " . auth()->user()->name,
                'changed_by' => auth()->id(),
            ]);

            ActivityLog::log('pos.order_returned', $order, [
                'order_number' => $order->order_number,
                'refund_amount' => $totalRefundAmount,
                'refund_method' => $refundMethod,
                'restocked_products' => $restockedProducts,
                'is_full_return' => $isFullReturn,
                'cashier' => auth()->user()->name,
            ]);

            return response()->json([
                'success' => true,
                'message' => "Return processed successfully! RM " . number_format($totalRefundAmount, 2) . " refunded and product(s) restocked to inventory.",
                'total_refund' => $totalRefundAmount,
                'is_full_return' => $isFullReturn,
                'order_number' => $order->order_number,
                'restocked_products' => $restockedProducts,
                'refund_method' => strtoupper($refundMethod),
            ]);
        });
    }

    /**
     * Display printable thermal POS receipt.
     */
    public function receipt($order): View
    {
        if ($order instanceof Order) {
            $resolvedOrder = $order;
        } else {
            $resolvedOrder = Order::where('id', $order)
                ->orWhere('order_number', $order)
                ->firstOrFail();
        }

        $resolvedOrder->load(['items.product']);

        return view('admin.pos.receipt', ['order' => $resolvedOrder]);
    }

    /**
     * Display a sample printable thermal POS receipt for testing printer slip machines.
     */
    public function testReceipt(Request $request): View
    {
        $dummyOrder = new Order([
            'id' => 99999,
            'order_number' => 'POS-' . date('Y') . '-TEST',
            'customer_name' => 'Walk-in Retail Customer',
            'customer_email' => 'pos@nandjminimart.com',
            'customer_phone' => '+60 12-345 6789',
            'subtotal' => 45.00,
            'discount_amount' => 5.00,
            'delivery_fee' => 0.00,
            'grand_total' => 40.00,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'order_status' => 'delivered',
            'delivery_zone' => 'pos_counter',
            'delivery_address' => 'N&J Mini Mart Counter (Walk-in POS)',
            'internal_notes' => 'TEST PRINT SLIP: Tendered: 50.00, Change: 10.00',
            'created_at' => now(),
        ]);

        $dummyItems = collect([
            new OrderItem([
                'product_name' => 'AYAM BRAND BAKED BEANS 24*425G',
                'sku' => 'CAN-AYM-01',
                'quantity' => 2,
                'unit_price' => 15.00,
                'line_total' => 30.00,
            ]),
            new OrderItem([
                'product_name' => '100 PLUS ISOTONIC 24*325ML',
                'sku' => 'BEV-100-01',
                'quantity' => 1,
                'unit_price' => 15.00,
                'line_total' => 15.00,
            ]),
        ]);

        $dummyOrder->setRelation('items', $dummyItems);

        return view('admin.pos.receipt', [
            'order' => $dummyOrder,
            'isTest' => true,
        ]);
    }

    /**
     * Quick create customer from POS terminal.
     */
    public function quickCustomer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'phone' => 'required|string|max:30|unique:users,phone',
            'email' => 'nullable|email|max:100|unique:users,email',
        ]);

        $email = $validated['email'] ?? 'cust_' . time() . '@nandjminimart.com';

        $customer = User::create([
            'name' => trim($validated['name']),
            'phone' => trim($validated['phone']),
            'email' => $email,
            'role' => 'customer',
            'is_active' => true,
            'password' => Hash::make(Str::random(16)),
        ]);

        return response()->json([
            'success' => true,
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'email' => $customer->email,
            ],
        ]);
    }

    /**
     * Quick add new product directly from POS terminal.
     */
    public function quickProduct(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'category_id' => 'required|integer|exists:categories,id',
            'brand_id' => 'nullable|integer|exists:brands,id',
            'price' => 'required|numeric|min:0.01',
            'sale_price' => 'nullable|numeric|lt:price',
            'stock_quantity' => 'required|integer|min:0',
            'pack_size' => 'nullable|string|max:100',
            'sku' => 'nullable|string|max:100|unique:products,sku',
        ]);

        $sku = !empty($validated['sku']) ? trim($validated['sku']) : 'POS-' . strtoupper(Str::random(6));

        $productData = [
            'name' => trim($validated['name']),
            'slug' => Str::slug($validated['name']) . '-' . Str::lower(Str::random(5)),
            'category_id' => (int) $validated['category_id'],
            'brand_id' => !empty($validated['brand_id']) ? (int) $validated['brand_id'] : null,
            'price' => (float) $validated['price'],
            'sale_price' => !empty($validated['sale_price']) ? (float) $validated['sale_price'] : null,
            'stock_quantity' => (int) $validated['stock_quantity'],
            'pack_size' => $validated['pack_size'] ?? '',
            'sku' => $sku,
            'is_active' => true,
            'purchase_price' => round((float) $validated['price'] * 0.70, 2),
            'low_stock_threshold' => 10,
        ];

        $product = Product::create($productData);
        $product->load(['category', 'brand']);

        ActivityLog::log('pos.product_quick_added', $product, [
            'name' => $product->name,
            'sku' => $product->sku,
            'price' => $product->price,
            'stock' => $product->stock_quantity,
            'added_by' => auth()->user()->name,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Product '{$product->name}' added successfully!",
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku ?? '',
                'category_id' => $product->category_id,
                'category_name' => $product->category?->name ?? 'Uncategorized',
                'brand_name' => $product->brand?->name ?? '',
                'pack_size' => $product->pack_size ?? '',
                'unit_description' => '',
                'price' => (float) $product->price,
                'sale_price' => $product->sale_price ? (float) $product->sale_price : null,
                'effective_price' => (float) ($product->sale_price ?? $product->price),
                'stock_quantity' => (int) $product->stock_quantity,
                'has_custom_image' => false,
                'image_url' => asset('images/default-product.png'),
            ],
        ]);
    }

    /**
     * Real-time Barcode / SKU resolver endpoint.
     * Called automatically by POS if a scanned barcode or SKU is not found in client-side memory.
     */
    public function findBarcode(Request $request): JsonResponse
    {
        $code = trim($request->query('code', ''));
        if ($code === '') {
            return response()->json(['success' => false, 'message' => 'No barcode provided'], 400);
        }

        // Clean barcode: strip AIM symbology prefixes (e.g. ]C1, ]e0, etc.)
        $cleanCode = preg_replace('/^\][a-zA-Z0-9]{2}/', '', $code);
        $cleanCode = trim(preg_replace('/[\r\n\t]/', '', $cleanCode));
        $alphanumeric = preg_replace('/[^a-zA-Z0-9]/', '', $cleanCode);
        $unpadded = ltrim($alphanumeric, '0');

        // Look up product in database by SKU (exact, alphanumeric, leading zero stripped, or ID)
        $product = Product::with(['category:id,name,slug', 'brand:id,name'])
            ->where(function ($q) use ($cleanCode, $alphanumeric, $unpadded) {
                $q->where('sku', $cleanCode)
                  ->orWhere('sku', $alphanumeric)
                  ->orWhereRaw("TRIM(sku) = ?", [$cleanCode])
                  ->orWhereRaw("LOWER(TRIM(sku)) = ?", [strtolower($cleanCode)]);
                
                if (!empty($unpadded)) {
                    $q->orWhereRaw("LTRIM(TRIM(sku), '0') = ?", [$unpadded]);
                }
                if (is_numeric($cleanCode)) {
                    $q->orWhere('id', (int) $cleanCode);
                }
            })
            ->first();

        // Secondary fallback: search with wildcards on SKU or exact name
        if (!$product) {
            $product = Product::with(['category:id,name,slug', 'brand:id,name'])
                ->where('sku', 'LIKE', "%{$cleanCode}%")
                ->orWhere('name', $cleanCode)
                ->first();
        }

        if (!$product) {
            return response()->json([
                'success' => false,
                'message' => "No product found in database with barcode/SKU: {$cleanCode}",
                'code' => $cleanCode,
            ], 404);
        }

        $productData = [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku ?? '',
            'category_id' => $product->category_id,
            'category_name' => $product->category?->name ?? 'Uncategorized',
            'brand_name' => $product->brand?->name ?? '',
            'pack_size' => $product->pack_size ?? '',
            'unit_description' => $product->unit_description ?? '',
            'price' => (float) $product->price,
            'sale_price' => ($product->sale_price !== null && (float) $product->sale_price > 0) ? (float) $product->sale_price : null,
            'effective_price' => ($product->sale_price !== null && (float) $product->sale_price > 0) ? (float) $product->sale_price : (float) $product->price,
            'purchase_price' => ($product->purchase_price !== null && (float) $product->purchase_price > 0)
                ? (float) $product->purchase_price
                : (($product->sale_price !== null && (float) $product->sale_price > 0) ? (float) $product->sale_price : (float) $product->price),
            'stock_quantity' => (int) $product->stock_quantity,
            'is_active' => (bool) $product->is_active,
            'has_custom_image' => !empty($product->featured_image),
            'image_url' => $product->featured_image
                ? (str_starts_with($product->featured_image, 'http') ? $product->featured_image : asset('storage/' . $product->featured_image))
                : asset('images/default-product.png'),
        ];

        return response()->json([
            'success' => true,
            'product' => $productData,
            'is_active' => (bool) $product->is_active,
            'stock_quantity' => (int) $product->stock_quantity,
        ]);
    }

    /**
     * Live sync of all products to update client-side POS state without page refresh.
     */
    public function syncProducts(): JsonResponse
    {
        $products = Product::with(['category:id,name,slug', 'brand:id,name'])
            ->orderBy('name')
            ->get()
            ->map(function ($product) {
                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku ?? '',
                    'category_id' => $product->category_id,
                    'category_name' => $product->category?->name ?? 'Uncategorized',
                    'brand_name' => $product->brand?->name ?? '',
                    'pack_size' => $product->pack_size ?? '',
                    'unit_description' => $product->unit_description ?? '',
                    'price' => (float) $product->price,
                    'sale_price' => ($product->sale_price !== null && (float) $product->sale_price > 0) ? (float) $product->sale_price : null,
                    'effective_price' => ($product->sale_price !== null && (float) $product->sale_price > 0) ? (float) $product->sale_price : (float) $product->price,
                    'purchase_price' => ($product->purchase_price !== null && (float) $product->purchase_price > 0)
                        ? (float) $product->purchase_price
                        : (($product->sale_price !== null && (float) $product->sale_price > 0) ? (float) $product->sale_price : (float) $product->price),
                    'stock_quantity' => (int) $product->stock_quantity,
                    'has_custom_image' => !empty($product->featured_image),
                    'image_url' => $product->featured_image
                        ? (str_starts_with($product->featured_image, 'http') ? $product->featured_image : asset('storage/' . $product->featured_image))
                        : asset('images/default-product.png'),
                ];
            });

        return response()->json([
            'success' => true,
            'total' => $products->count(),
            'products' => $products,
        ]);
    }

    /**
     * Cashier shift summary data & drawer balancing.
     */
    public function shiftSummary(): JsonResponse
    {
        $user = auth()->user();
        $today = today();

        $query = Order::whereDate('created_at', $today)
            ->where('delivery_zone', 'pos_counter')
            ->where('order_status', 'delivered');

        if (!$user->isAdmin()) {
            $query->where(function ($q) use ($user) {
                $q->where('cashier_id', $user->id)
                  ->orWhere('payment_verified_by', $user->id);
            });
        }

        $orders = $query->with('items')->latest()->get();

        CustomerUdharPayment::ensureTableExists();
        $todayUdharPayments = CustomerUdharPayment::whereDate('payment_date', $today)->get();
        $collectedFn = fn ($o) => max(0, (float) $o->advance_amount - (float) ($o->udhar_repaid_amount ?? 0));

        $cash = round($orders->where('payment_method', 'cash')->sum($collectedFn)
            + (float) $todayUdharPayments->where('payment_method', 'cash')->sum('amount'), 2);
        $qr = round($orders->where('payment_method', 'duitnow_qr')->sum($collectedFn)
            + (float) $todayUdharPayments->where('payment_method', 'duitnow_qr')->sum('amount'), 2);
        $card = round($orders->where('payment_method', 'card')->sum($collectedFn)
            + (float) $todayUdharPayments->where('payment_method', 'card')->sum('amount'), 2);
        $total = round($orders->sum($collectedFn) + (float) $todayUdharPayments->sum('amount'), 2);

        return response()->json([
            'cashier_name' => $user->name,
            'shift_date' => now()->format('d M Y'),
            'total_transactions' => $orders->count(),
            'total_sales' => $total,
            'cash_sales' => $cash,
            'qr_sales' => $qr,
            'card_sales' => $card,
            'orders' => $orders->map(function ($o) {
                return [
                    'id' => $o->id,
                    'order_number' => $o->order_number,
                    'customer' => $o->customer_name,
                    'time' => $o->created_at->format('h:i A'),
                    'method' => strtoupper($o->payment_method),
                    'total' => (float) $o->grand_total,
                    'items_count' => $o->items->sum('quantity'),
                    'receipt_url' => route('admin.pos.receipt', $o->id),
                ];
            }),
        ]);
    }
}

