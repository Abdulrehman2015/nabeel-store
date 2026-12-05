<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AdminDashboardMetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_dashboard_shows_today_profit_in_top_card_and_monthly_data_in_formula_block(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);

        $category = Category::create([
            'name' => 'Groceries',
            'slug' => 'groceries',
            'is_active' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Test Rice 5kg',
            'slug' => 'test-rice-5kg',
            'sku' => 'RICE-5KG',
            'price' => 100.00,
            'purchase_price' => 60.00,
            'stock_quantity' => 50,
            'is_active' => true,
        ]);

        // 1. Today's confirmed order: Sale 100, Cost 60 => Profit 40 (40%)
        $todayOrder = Order::create([
            'user_id' => $admin->id,
            'order_number' => 'ORD-TODAY-001',
            'customer_name' => 'Today Customer',
            'customer_email' => 'today@example.com',
            'customer_phone' => '0123456789',
            'delivery_address' => '123 Test Street',
            'delivery_city' => 'Puchong',
            'delivery_state' => 'Selangor',
            'delivery_postcode' => '47100',
            'delivery_zone' => 'free',
            'latitude' => 3.139003,
            'longitude' => 101.686855,
            'distance_km' => 1.5,
            'subtotal' => 100.00,
            'grand_total' => 100.00,
            'advance_amount' => 100.00,
            'balance_amount' => 0.00,
            'order_status' => 'confirmed',
            'payment_status' => 'paid',
        ]);
        OrderItem::create([
            'order_id' => $todayOrder->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'unit_price' => 100.00,
            'quantity' => 1,
            'line_total' => 100.00,
        ]);

        // 2. Last month's confirmed order (must NOT appear in Today's card OR Current Month formula)
        $lastMonthDate = Carbon::now()->subMonthNoOverflow()->startOfMonth()->addDays(5);
        $lastMonthOrder = Order::create([
            'user_id' => $admin->id,
            'order_number' => 'ORD-OLD-001',
            'customer_name' => 'Old Customer',
            'customer_email' => 'old@example.com',
            'customer_phone' => '0123456788',
            'delivery_address' => '456 Old Street',
            'delivery_city' => 'Puchong',
            'delivery_state' => 'Selangor',
            'delivery_postcode' => '47100',
            'delivery_zone' => 'free',
            'latitude' => 3.139003,
            'longitude' => 101.686855,
            'distance_km' => 1.5,
            'subtotal' => 500.00,
            'grand_total' => 500.00,
            'advance_amount' => 500.00,
            'balance_amount' => 0.00,
            'order_status' => 'delivered',
            'payment_status' => 'paid',
        ]);
        $lastMonthOrder->created_at = $lastMonthDate;
        $lastMonthOrder->save();

        OrderItem::create([
            'order_id' => $lastMonthOrder->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'unit_price' => 100.00,
            'quantity' => 5,
            'line_total' => 500.00,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response->assertStatus(200);
        $response->assertSee('Gross Profit');
        $response->assertSee('RM 40.00');
        $response->assertSee('+40% margin');
        $response->assertSee('Monthly Profit');
        $response->assertDontSee('RM 240.00');
        $response->assertDontSee('RM 600.00');

        // 3. Filtering by last month's date range updates the KPI cards to that range
        $rangeResponse = $this->actingAs($admin)->get(route('admin.dashboard', [
            'start_date' => $lastMonthDate->format('Y-m-d'),
            'end_date' => $lastMonthDate->format('Y-m-d'),
        ]));

        $rangeResponse->assertStatus(200);
        $rangeResponse->assertSee('Date Revenue');
        $rangeResponse->assertSee('RM 500.00');
        $rangeResponse->assertSee('RM 200.00');

        // 4. AJAX endpoint returns JSON without full page reload
        $ajaxResponse = $this->actingAs($admin)->getJson(route('admin.dashboard', [
            'start_date' => $lastMonthDate->format('Y-m-d'),
            'end_date' => $lastMonthDate->format('Y-m-d'),
            'ajax' => 1,
        ]));

        $ajaxResponse->assertStatus(200)
            ->assertJson([
                'isFiltered' => true,
                'isSingleDay' => true,
                'revenueFormatted' => 'RM 500.00',
                'profitFormatted' => 'RM 200.00',
                'ordersCount' => 1,
            ]);
    }
}
