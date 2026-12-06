<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CustomerUdharPayment;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerUdharTest extends TestCase
{
    use RefreshDatabase;

    public function test_pos_udhar_orders_show_on_customer_profile_with_filters_and_repayment_deduction(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);

        $customer = User::factory()->create([
            'name' => 'Mota',
            'phone' => '01122334455',
            'role' => 'customer',
            'is_active' => true,
        ]);

        $category = Category::create([
            'name' => 'Groceries',
            'slug' => 'groceries',
            'is_active' => true,
        ]);

        $product = Product::create([
            'name' => 'Basmati Rice 5kg',
            'slug' => 'basmati-rice-5kg',
            'sku' => 'RICE-5KG',
            'category_id' => $category->id,
            'price' => 50.00,
            'purchase_price' => 35.00,
            'stock_quantity' => 100,
            'is_active' => true,
        ]);

        // 1. Place a POS Udhar order (Total 100, Paid 30, Pending 70)
        $posResponse1 = $this->actingAs($admin)->postJson(route('admin.pos.checkout'), [
            'pos_mode' => 'store',
            'user_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'customer_email' => $customer->email,
            'payment_method' => 'udhar',
            'paid_amount' => 30.00,
            'items' => [
                ['id' => $product->id, 'quantity' => 2],
            ],
        ]);

        $posResponse1->assertOk()
            ->assertJson([
                'success' => true,
                'grand_total' => 100.00,
                'paid_amount' => 30.00,
                'balance_amount' => 70.00,
                'payment_status' => 'partial',
            ]);

        // 2. Place a second POS Udhar order (Total 50, Paid 0, Pending 50)
        $posResponse2 = $this->actingAs($admin)->postJson(route('admin.pos.checkout'), [
            'pos_mode' => 'store',
            'user_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'customer_email' => $customer->email,
            'payment_method' => 'udhar',
            'paid_amount' => 0.00,
            'items' => [
                ['id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $posResponse2->assertOk()
            ->assertJson([
                'success' => true,
                'grand_total' => 50.00,
                'paid_amount' => 0.00,
                'balance_amount' => 50.00,
                'payment_status' => 'unpaid',
            ]);

        // 3. Visit Customer Profile and verify records, cards, and 3 columns
        $profileResponse = $this->actingAs($admin)->get(route('admin.customers.show', $customer));
        $profileResponse->assertOk()
            ->assertSee('Total Bill Amount')
            ->assertSee('Paid Amount')
            ->assertSee('Pending Amount')
            ->assertSee('120.00') // Total Pending Udhar (70 + 50)
            ->assertSee('150.00') // Total Bill (100 + 50)
            ->assertSee('30.00'); // Total Paid

        // 4. Test Monthly & Date Range filters
        $this->actingAs($admin)
            ->get(route('admin.customers.show', ['user' => $customer->id, 'filter' => 'monthly', 'month' => now()->format('Y-m')]))
            ->assertOk()
            ->assertSee('120.00');

        $this->actingAs($admin)
            ->get(route('admin.customers.show', ['user' => $customer->id, 'filter' => 'date_range', 'start_date' => '2020-01-01', 'end_date' => '2020-01-31']))
            ->assertOk()
            ->assertSee('No orders recorded for this customer in the selected filter.');

        // 5. Record an Udhar repayment of RM 80.00 (should settle Order 1's 70.00 and deduct 10.00 from Order 2)
        $repayResponse = $this->actingAs($admin)->post(route('admin.customers.udhar-payment', $customer), [
            'amount' => 80.00,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
            'notes' => 'Customer returned RM 80 today',
        ]);

        $repayResponse->assertRedirect(route('admin.customers.show', $customer));

        $orders = Order::where('user_id', $customer->id)->orderBy('id')->get();
        $this->assertEquals(100.00, (float) $orders[0]->advance_amount);
        $this->assertEquals(0.00, (float) $orders[0]->balance_amount);
        $this->assertEquals('verified', $orders[0]->payment_status);

        $this->assertEquals(10.00, (float) $orders[1]->advance_amount);
        $this->assertEquals(40.00, (float) $orders[1]->balance_amount);
        $this->assertEquals('partial', $orders[1]->payment_status);

        $payment = CustomerUdharPayment::where('user_id', $customer->id)->first();
        $this->assertNotNull($payment);
        $this->assertEquals(80.00, (float) $payment->amount);
        $this->assertEquals(120.00, (float) $payment->previous_pending);
        $this->assertEquals(40.00, (float) $payment->remaining_pending);
    }

    public function test_unpaid_udhar_is_excluded_from_sales_until_repaid_across_multiple_orders(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);

        $customer = User::factory()->create([
            'name' => 'Mota',
            'phone' => '01122334455',
            'role' => 'customer',
            'is_active' => true,
        ]);

        $category = Category::create([
            'name' => 'Snacks',
            'slug' => 'snacks',
            'is_active' => true,
        ]);

        $item1 = Product::create([
            'name' => 'Snack 1RM',
            'slug' => 'snack-1rm',
            'sku' => 'SNK-1',
            'category_id' => $category->id,
            'price' => 1.00,
            'purchase_price' => 0.70,
            'stock_quantity' => 50,
            'is_active' => true,
        ]);

        $item350 = Product::create([
            'name' => 'Snack 3.50RM',
            'slug' => 'snack-350rm',
            'sku' => 'SNK-350',
            'category_id' => $category->id,
            'price' => 3.50,
            'purchase_price' => 2.50,
            'stock_quantity' => 50,
            'is_active' => true,
        ]);

        // Place 3 Udhar orders: 1.00, 3.50, 3.50 = 8.00 total unpaid udhar
        foreach ([$item1, $item350, $item350] as $prod) {
            $this->actingAs($admin)->postJson(route('admin.pos.checkout'), [
                'pos_mode' => 'store',
                'user_id' => $customer->id,
                'customer_name' => $customer->name,
                'customer_phone' => $customer->phone,
                'customer_email' => $customer->email,
                'payment_method' => 'udhar',
                'paid_amount' => 0.00,
                'items' => [['id' => $prod->id, 'quantity' => 1]],
            ])->assertOk();
        }

        // Before any payment, Dashboard & POS shift summary sales MUST be 0.00
        $this->actingAs($admin)
            ->getJson(route('admin.dashboard', ['ajax' => 1]))
            ->assertOk()
            ->assertJson(['revenueFormatted' => 'RM 0.00']);

        $this->actingAs($admin)
            ->getJson(route('admin.pos.shift-summary'))
            ->assertOk()
            ->assertJson(['total_sales' => 0]);

        // Customer returns RM 5.00 today
        $this->actingAs($admin)->post(route('admin.customers.udhar-payment', $customer), [
            'amount' => 5.00,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
            'notes' => 'Partial udhar repayment of 5 RM',
        ])->assertRedirect();

        // Orders should be settled FIFO: 1.00 paid, 3.50 paid, 0.50 paid (3.00 pending)
        $orders = Order::where('user_id', $customer->id)->orderBy('id')->get();
        $this->assertEquals(0.00, (float) $orders[0]->balance_amount);
        $this->assertEquals(0.00, (float) $orders[1]->balance_amount);
        $this->assertEquals(0.50, (float) $orders[2]->advance_amount);
        $this->assertEquals(3.00, (float) $orders[2]->balance_amount);
        $this->assertEquals('partial', $orders[2]->payment_status);

        // Now Dashboard & POS shift summary MUST show RM 5.00 in sales (not 8.00!)
        $this->actingAs($admin)
            ->getJson(route('admin.dashboard', ['ajax' => 1]))
            ->assertOk()
            ->assertJson(['revenueFormatted' => 'RM 5.00']);

        $this->actingAs($admin)
            ->getJson(route('admin.pos.shift-summary'))
            ->assertOk()
            ->assertJson([
                'total_sales' => 5,
                'cash_sales' => 5,
            ]);
    }
}
