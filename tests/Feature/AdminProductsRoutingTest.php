<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminProductsRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_products_links_actions_and_archived_products_work_without_404(): void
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

        $activeProduct = Product::create([
            'name' => 'Milo 1kg',
            'slug' => 'milo-1kg',
            'sku' => 'MILO-1KG',
            'category_id' => $category->id,
            'price' => 18.50,
            'purchase_price' => 14.00,
            'stock_quantity' => 25,
            'is_active' => true,
        ]);

        $archivedEmptySlugProduct = Product::create([
            'name' => 'Draft Item',
            'slug' => '',
            'sku' => 'DRAFT-001',
            'category_id' => $category->id,
            'price' => 9.90,
            'purchase_price' => 6.00,
            'stock_quantity' => 5,
            'is_active' => false,
        ]);

        // 1. Admin Products index renders Edit & View links cleanly
        $indexRes = $this->actingAs($admin)->get(route('admin.products.index'));
        $indexRes->assertOk()
            ->assertSee(route('admin.products.edit', $activeProduct->id))
            ->assertSee(route('product.show', $activeProduct->slug))
            ->assertSee(route('admin.products.edit', $archivedEmptySlugProduct->id))
            ->assertSee(route('product.show', $archivedEmptySlugProduct->id));

        // 2. Edit Product links work by ID and by slug (active and archived)
        $this->actingAs($admin)->get(route('admin.products.edit', $activeProduct->id))->assertOk();
        $this->actingAs($admin)->get('/admin/products/' . $activeProduct->slug . '/edit')->assertOk();
        $this->actingAs($admin)->get(route('admin.products.edit', $archivedEmptySlugProduct->id))->assertOk();

        // 3. Admin show redirects to edit
        $this->actingAs($admin)
            ->get(route('admin.products.show', $activeProduct->id))
            ->assertRedirect(route('admin.products.edit', $activeProduct->id));

        // 4. View Product on storefront works for active, archived (as staff), and empty-slug products
        $this->actingAs($admin)->get(route('product.show', $activeProduct->slug))->assertOk();
        $this->actingAs($admin)->get(route('product.show', $archivedEmptySlugProduct->id))->assertOk();

        // 5. Update archived product works without 404
        $this->actingAs($admin)->put(route('admin.products.update', $archivedEmptySlugProduct->id), [
            'category_id' => $category->id,
            'name' => 'Draft Item Updated',
            'sku' => 'DRAFT-001',
            'price' => 10.50,
            'stock_quantity' => 8,
        ])->assertRedirect(route('admin.products.index'));

        $this->assertDatabaseHas('products', [
            'id' => $archivedEmptySlugProduct->id,
            'name' => 'Draft Item Updated',
        ]);

        // 6. Suggestions & Export endpoints work
        $this->actingAs($admin)->getJson(route('admin.products.suggestions', ['q' => 'Milo']))
            ->assertOk()
            ->assertJson(['success' => true]);
    }
}
