<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductExpense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffPosExpenseIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_pos_records_at_purchase_price_separately_and_excludes_from_store_sales(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);

        $category = Category::create([
            'name' => 'Beverages',
            'slug' => 'beverages',
            'is_active' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Iced Coffee Can',
            'slug' => 'iced-coffee-can',
            'sku' => 'COFFEE-01',
            'price' => 5.00,           // Retail price
            'purchase_price' => 2.50,  // Purchase price
            'stock_quantity' => 20,
            'is_active' => true,
        ]);

        // Submit Staff POS checkout even if someone sends retail unit_price = 5.00
        $res = $this->actingAs($admin)->postJson(route('admin.pos.checkout'), [
            'pos_mode' => 'staff',
            'staff_members' => ['Ali', 'Bala'],
            'payment_method' => 'staff_expense',
            'items' => [
                [
                    'id' => $product->id,
                    'quantity' => 2,
                    'unit_price' => 5.00,
                ],
            ],
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'success' => true,
                'is_staff_pos' => true,
                'grand_total' => 5.00,      // 2 * 2.50 (purchase_price), NOT 2 * 5.00
                'split_per_person' => 2.50, // Split equally between Ali and Bala
                'order_id' => null,
                'receipt_url' => null,
            ]);

        // 1. Stock decremented
        $product->refresh();
        $this->assertEquals(18, $product->stock_quantity);

        // 2. Zero Order created in orders table
        $this->assertEquals(0, Order::count());

        // 3. Two ProductExpense records created at purchase price
        $this->assertEquals(2, ProductExpense::count());
        $this->assertEquals(5.00, (float) ProductExpense::sum('total_cost'));

        // 4. Dashboard shows RM 0.00 revenue and 0 orders
        $dashRes = $this->actingAs($admin)->get(route('admin.dashboard'));
        $dashRes->assertStatus(200);
        $dashRes->assertDontSee('RM 5.00');

        // 5. Expenses page supports daily & monthly filtering and shows breakdowns
        $todayStr = now('Asia/Kuala_Lumpur')->toDateString();
        $monthStr = now('Asia/Kuala_Lumpur')->format('Y-m');

        $expDaily = $this->actingAs($admin)->get(route('admin.expenses.index', ['date' => $todayStr]));
        $expDaily->assertStatus(200);
        $expDaily->assertSee('Daily Breakdown');
        $expDaily->assertSee('Monthly Summary');
        $expDaily->assertSee('Iced Coffee Can');

        $expMonthly = $this->actingAs($admin)->get(route('admin.expenses.index', ['month' => $monthStr]));
        $expMonthly->assertStatus(200);
        $expMonthly->assertSee('Iced Coffee Can');
    }
}
