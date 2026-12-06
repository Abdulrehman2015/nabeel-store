<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CustomerUdharPayment;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AdminDashboardController extends Controller
{
    public function index(Request $request)
    {
        if (!auth()->user()->isAdmin()) {
            return redirect()->route('admin.pos.index');
        }

        $tz = 'Asia/Kuala_Lumpur';
        $today = Carbon::today($tz);

        $rawStart = $request->query('start_date', $request->query('date'));
        $rawEnd = $request->query('end_date', $rawStart);
        $isFiltered = filled($rawStart);

        if ($isFiltered) {
            try {
                $startDate = Carbon::parse($rawStart, $tz)->startOfDay();
                $endDate = Carbon::parse($rawEnd ?: $rawStart, $tz)->startOfDay();
            } catch (\Throwable $e) {
                $startDate = $today->copy();
                $endDate = $today->copy();
                $isFiltered = false;
            }
            if ($startDate->gt($endDate)) {
                [$startDate, $endDate] = [$endDate, $startDate];
            }
        } else {
            $startDate = $today->copy();
            $endDate = $today->copy();
        }

        $rangeStart = $startDate->copy()->startOfDay();
        $rangeEnd = $endDate->copy()->endOfDay();
        $isSingleDay = $startDate->isSameDay($endDate);
        $isTodayRange = $isSingleDay && $startDate->isSameDay($today);
        $rangeLabel = $isSingleDay
            ? $startDate->format('D, M d, Y')
            : $startDate->format('M d') . ' – ' . $endDate->format('M d, Y');
        $rangeShortLabel = $isSingleDay
            ? ($isTodayRange ? 'Today (' . $startDate->format('d M') . ')' : $startDate->format('d M Y'))
            : $startDate->format('d M') . ' – ' . $endDate->format('d M');

        $startDateInput = $startDate->format('Y-m-d');
        $endDateInput = $endDate->format('Y-m-d');

        // Key Metrics (strictly in Malaysia timezone Asia/Kuala_Lumpur, excluding Staff POS consumption)
        CustomerUdharPayment::ensureTableExists();
        $todayOrdersCount = Order::excludeStaffConsumption()->whereBetween('created_at', [$rangeStart, $rangeEnd])->count();
        $validStatuses = ['confirmed', 'processing', 'out_for_delivery', 'delivered'];
        $collectedSql = CustomerUdharPayment::checkoutCollectedSql();
        $checkoutRevenue = (float) Order::excludeStaffConsumption()
            ->whereBetween('created_at', [$rangeStart, $rangeEnd])
            ->whereIn('order_status', $validStatuses)
            ->selectRaw("{$collectedSql} as total")
            ->value('total');
        $udharCollected = (float) CustomerUdharPayment::whereDate('payment_date', '>=', $rangeStart->toDateString())
            ->whereDate('payment_date', '<=', $rangeEnd->toDateString())
            ->sum('amount');
        $todayRevenue = round($checkoutRevenue + $udharCollected, 2);

        // Check if purchase_price exists in DB schema (handles legacy / unmigrated hosting gracefully)
        $hasPurchasePrice = \Illuminate\Support\Facades\Schema::hasColumn('products', 'purchase_price');
        $itemCostSql = $hasPurchasePrice ? 'COALESCE(products.purchase_price, products.price * 0.70, 0)' : 'COALESCE(products.price * 0.70, 0)';
        $inventoryCostSql = $hasPurchasePrice ? 'COALESCE(purchase_price, price * 0.70, 0)' : 'COALESCE(price * 0.70, 0)';

        // Sales Profit Engine: Sale Product Price - Purchase Product Price = Profit (excluding Staff POS)
        $salesProfitQuery = \DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->whereIn('orders.order_status', $validStatuses)
            ->where(function ($q) {
                $q->whereNull('orders.delivery_zone')
                  ->orWhere('orders.delivery_zone', '!=', 'staff_consumption');
            })
            ->where('orders.order_number', 'NOT LIKE', 'STF-%');

        // Current month confirmed sales breakdown (Monthly Data in MYT)
        $monthStart = Carbon::now($tz)->startOfMonth();
        $monthEnd = Carbon::now($tz)->endOfMonth();

        $monthlySales = (clone $salesProfitQuery)
            ->whereBetween('orders.created_at', [$monthStart, $monthEnd])
            ->selectRaw("
                COALESCE(SUM(order_items.line_total), 0) as total_sale,
                COALESCE(SUM(order_items.quantity * {$itemCostSql}), 0) as total_cost
            ")->first();

        $monthlySaleRevenue = (float) ($monthlySales->total_sale ?? 0);
        $monthlyPurchaseCost = (float) ($monthlySales->total_cost ?? 0);
        $monthlyProfit = round($monthlySaleRevenue - $monthlyPurchaseCost, 2);
        $monthlyProfitMargin = $monthlySaleRevenue > 0 ? round(($monthlyProfit / $monthlySaleRevenue) * 100, 1) : 0;

        // Selected date/range realized sales profit (MYT)
        $todaySales = (clone $salesProfitQuery)
            ->whereBetween('orders.created_at', [$rangeStart, $rangeEnd])
            ->selectRaw("
                COALESCE(SUM(order_items.line_total), 0) as total_sale,
                COALESCE(SUM(order_items.quantity * {$itemCostSql}), 0) as total_cost
            ")->first();

        $todaySaleRevenue = (float) ($todaySales->total_sale ?? 0);
        $todayPurchaseCost = (float) ($todaySales->total_cost ?? 0);
        $todayProfit = round($todaySaleRevenue - $todayPurchaseCost, 2);
        $todayProfitMargin = $todaySaleRevenue > 0 ? round(($todayProfit / $todaySaleRevenue) * 100, 1) : 0;

        // Catalog inventory stock potential profit
        $catalogStats = Product::where('is_active', true)->selectRaw("
            COALESCE(SUM(price * stock_quantity), 0) as total_retail_value,
            COALESCE(SUM({$inventoryCostSql} * stock_quantity), 0) as total_inventory_cost,
            COALESCE(SUM(price), 0) as total_catalog_sale,
            COALESCE(SUM({$inventoryCostSql}), 0) as total_catalog_purchase
        ")->first();

        $totalInventoryValue = (float) ($catalogStats->total_retail_value ?? 0);
        $totalInventoryCost = (float) ($catalogStats->total_inventory_cost ?? 0);
        $potentialInventoryProfit = round($totalInventoryValue - $totalInventoryCost, 2);
        $inventoryProfitMargin = $totalInventoryValue > 0 ? round(($potentialInventoryProfit / $totalInventoryValue) * 100, 1) : 0;

        $pendingPaymentsCount = $isFiltered
            ? Order::excludeStaffConsumption()->whereBetween('created_at', [$rangeStart, $rangeEnd])->where('order_status', 'pending_payment_verification')->count()
            : Order::excludeStaffConsumption()->where('order_status', 'pending_payment_verification')->count();
        $pendingOrdersCount = $isFiltered
            ? Order::excludeStaffConsumption()->whereBetween('created_at', [$rangeStart, $rangeEnd])->whereIn('order_status', ['confirmed', 'processing'])->count()
            : Order::excludeStaffConsumption()->whereIn('order_status', ['confirmed', 'processing'])->count();

        if ($request->ajax() || $request->wantsJson() || $request->boolean('ajax')) {
            return response()->json([
                'isFiltered' => $isFiltered,
                'isSingleDay' => $isSingleDay,
                'isTodayRange' => $isTodayRange,
                'rangeLabel' => $rangeLabel,
                'rangeShortLabel' => $rangeShortLabel,
                'startDateInput' => $startDateInput,
                'endDateInput' => $endDateInput,
                'revenueLabel' => $isTodayRange ? "Today's Revenue" : ($isSingleDay ? 'Date Revenue' : 'Range Revenue'),
                'revenueFormatted' => format_currency($todayRevenue),
                'profitLabel' => $isTodayRange ? "Today's Gross Profit" : ($isSingleDay ? 'Date Gross Profit' : 'Range Gross Profit'),
                'profitFormatted' => format_currency($todayProfit),
                'profitMargin' => $todayProfitMargin,
                'ordersLabel' => $isTodayRange ? "Today's Orders" : ($isSingleDay ? 'Date Orders' : 'Range Orders'),
                'ordersCount' => (int) $todayOrdersCount,
                'pendingPaymentsCount' => (int) $pendingPaymentsCount,
                'pendingOrdersCount' => (int) $pendingOrdersCount,
            ]);
        }

        // Low stock products alert (<= individual low_stock_threshold, default 10)
        $hasThreshold = \Illuminate\Support\Facades\Schema::hasColumn('products', 'low_stock_threshold');
        $rawCondition = $hasThreshold ? 'stock_quantity <= COALESCE(low_stock_threshold, 10)' : 'stock_quantity <= 10';

        $lowStockProducts = Product::where('is_active', true)
            ->whereRaw($rawCondition)
            ->orderBy('stock_quantity', 'asc')
            ->take(8)
            ->get();

        $lowStockCount = Product::where('is_active', true)
            ->whereRaw($rawCondition)
            ->count();

        // Recent Orders (excluding Staff POS)
        $recentOrders = Order::excludeStaffConsumption()->with('items')
            ->latest()
            ->take(8)
            ->get();

        // 7-day Sales Chart Data
        $chartDates = [];
        $chartRevenue = [];
        $chartOrders = [];

        for ($i = 6; $i >= 0; $i--) {
            $date = Carbon::today($tz)->subDays($i);
            $dayStart = $date->copy()->startOfDay();
            $dayEnd = $date->copy()->endOfDay();
            $dateStr = $date->format('M d');
            $chartDates[] = $dateStr;

            $dayCheckoutRev = (float) Order::excludeStaffConsumption()
                ->whereBetween('created_at', [$dayStart, $dayEnd])
                ->whereIn('order_status', ['confirmed', 'processing', 'out_for_delivery', 'delivered'])
                ->selectRaw("{$collectedSql} as total")
                ->value('total');
            $dayUdharRev = (float) CustomerUdharPayment::whereDate('payment_date', $date->toDateString())->sum('amount');
            $rev = $dayCheckoutRev + $dayUdharRev;

            $cnt = Order::excludeStaffConsumption()->whereBetween('created_at', [$dayStart, $dayEnd])->count();

            $chartRevenue[] = round($rev, 2);
            $chartOrders[] = $cnt;
        }

        $sevenDayRevenueTotal = array_sum($chartRevenue);
        $sevenDayOrdersTotal = array_sum($chartOrders);

        // Wholesale fulfillment pipeline counts
        $pipelineCounts = [
            'pending_verification' => Order::excludeStaffConsumption()->where('order_status', 'pending_payment_verification')->count(),
            'confirmed' => Order::excludeStaffConsumption()->where('order_status', 'confirmed')->count(),
            'processing' => Order::excludeStaffConsumption()->where('order_status', 'processing')->count(),
            'out_for_delivery' => Order::excludeStaffConsumption()->where('order_status', 'out_for_delivery')->count(),
            'delivered' => Order::excludeStaffConsumption()->where('order_status', 'delivered')->count(),
        ];

        $totalActiveProducts = Product::where('is_active', true)->count();
        $totalOrdersCount = Order::excludeStaffConsumption()->count();

        return view('admin.dashboard', compact(
            'isFiltered',
            'isSingleDay',
            'isTodayRange',
            'rangeLabel',
            'rangeShortLabel',
            'startDateInput',
            'endDateInput',
            'todayOrdersCount',
            'todayRevenue',
            'monthlySaleRevenue',
            'monthlyPurchaseCost',
            'monthlyProfit',
            'monthlyProfitMargin',
            'todaySaleRevenue',
            'todayPurchaseCost',
            'todayProfit',
            'todayProfitMargin',
            'totalInventoryValue',
            'totalInventoryCost',
            'potentialInventoryProfit',
            'inventoryProfitMargin',
            'pendingPaymentsCount',
            'pendingOrdersCount',
            'lowStockProducts',
            'lowStockCount',
            'recentOrders',
            'chartDates',
            'chartRevenue',
            'chartOrders',
            'sevenDayRevenueTotal',
            'sevenDayOrdersTotal',
            'pipelineCounts',
            'totalActiveProducts',
            'totalOrdersCount'
        ));
    }

    /**
     * Poll endpoint for in-app notification bell and instantaneous order alert (every 5-6 seconds).
     * Excludes in-store walk-in POS counter orders so bell sound & popups only trigger for online customer orders.
     */
    public function pollNotifications(Request $request): JsonResponse
    {
        $lastOrderId = (int) $request->query('last_order_id', 0);

        // Only count online orders awaiting payment verification (excludes walk-in POS sales)
        $pendingPayments = Order::where('order_status', 'pending_payment_verification')
            ->where('delivery_zone', '!=', 'pos_counter')
            ->where('order_number', 'NOT LIKE', 'POS-%')
            ->count();

        // Only track latest online storefront orders
        $latestOnlineOrder = Order::where('delivery_zone', '!=', 'pos_counter')
            ->where('order_number', 'NOT LIKE', 'POS-%')
            ->latest('id')
            ->first();
        $latestOrderId = $latestOnlineOrder ? (int) $latestOnlineOrder->id : 0;

        $newOrders = [];
        if ($lastOrderId > 0 && $latestOrderId > $lastOrderId) {
            $newOrders = Order::with('items')
                ->where('id', '>', $lastOrderId)
                ->where('delivery_zone', '!=', 'pos_counter')
                ->where('order_number', 'NOT LIKE', 'POS-%')
                ->orderBy('id', 'desc')
                ->take(5)
                ->get()
                ->map(function ($order) {
                    $itemsCount = $order->items ? (int) $order->items->sum('quantity') : 1;
                    
                    try {
                        $alreadyNotified = \App\Models\AdminNotification::where('type', 'order')
                            ->whereJsonContains('data->order_id', $order->id)
                            ->exists();
                        if (!$alreadyNotified) {
                            \App\Models\AdminNotification::create([
                                'type' => 'order',
                                'level' => 'success',
                                'title' => "New Online Order #{$order->order_number}",
                                'message' => "Customer {$order->customer_name} placed an order for RM " . number_format((float) $order->grand_total, 2) . " via " . ($order->payment_method ?? 'Online') . ".",
                                'url' => route('admin.orders.show', $order->id),
                                'action_text' => 'View Order',
                                'data' => ['order_id' => $order->id, 'order_number' => $order->order_number],
                                'is_read' => false,
                            ]);
                        }
                    } catch (\Throwable $e) {}

                    return [
                        'id' => $order->id,
                        'order_number' => $order->order_number,
                        'customer_name' => $order->customer_name ?: 'Online Shopper',
                        'customer_phone' => $order->customer_phone ?: '',
                        'grand_total' => number_format((float) $order->grand_total, 2),
                        'items_count' => $itemsCount ?: 1,
                        'payment_method' => $order->payment_method,
                        'order_status' => $order->order_status,
                        'time_ago' => $order->created_at ? $order->created_at->diffForHumans() : 'just now',
                        'url' => route('admin.orders.show', $order),
                    ];
                });
        }

        // Track low stock products based on individual low_stock_threshold
        $rawCondition = 'stock_quantity <= COALESCE(low_stock_threshold, 10)';

        $lowStockProducts = Product::where('is_active', true)
            ->whereRaw($rawCondition)
            ->orderBy('stock_quantity', 'asc')
            ->take(6)
            ->get()
            ->map(function ($product) {
                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'stock_quantity' => (int) $product->stock_quantity,
                    'low_stock_threshold' => (int) ($product->low_stock_threshold ?? 10),
                    'url' => route('admin.products.edit', $product),
                ];
            });
        $lowStockCount = Product::where('is_active', true)
            ->whereRaw($rawCondition)
            ->count();

        return response()->json([
            'pending_payments' => $pendingPayments,
            'low_stock_count' => $lowStockCount,
            'low_stock_items' => $lowStockProducts,
            'total_alerts' => $pendingPayments + $lowStockCount,
            'latest_order_id' => $latestOrderId,
            'latest_order_number' => $latestOnlineOrder?->order_number,
            'latest_order_time' => $latestOnlineOrder?->created_at?->diffForHumans(),
            'has_new_orders' => count($newOrders) > 0,
            'new_orders' => $newOrders,
            'csrf_token' => csrf_token(),
        ]);
    }
}

