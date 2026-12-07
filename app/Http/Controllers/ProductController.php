<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Services\SeoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function __construct(protected SeoService $seoService) {}

    public function show(string $slug)
    {
        $isStaff = auth()->check() && auth()->user()->isStaff();
        $decodedSlug = urldecode($slug);

        $query = Product::where(function ($q) use ($slug, $decodedSlug) {
            $q->where('slug', $slug);
            if ($decodedSlug !== $slug) {
                $q->orWhere('slug', $decodedSlug);
            }
        })->with(['category', 'brand', 'images']);

        if (!$isStaff) {
            $query->where('is_active', true);
        }

        $product = $query->first();

        // Also check by ID in case a link used ID instead of slug (or slug was empty)
        if (!$product && is_numeric($slug)) {
            $idQuery = Product::with(['category', 'brand', 'images'])->where('id', (int) $slug);
            if (!$isStaff) {
                $idQuery->where('is_active', true);
            }
            $product = $idQuery->first();
        }

        if (!$product) {
            return redirect()->route('category.index')->with('error', 'Product not found or is currently unavailable.');
        }

        // Related products in the same category
        $relatedProducts = $product->category_id ? Product::where('category_id', $product->category_id)
            ->where('id', '!=', $product->id)
            ->where('is_active', true)
            ->with(['brand', 'category'])
            ->take(4)
            ->get() : collect();

        // SEO & Structured Data
        $seo = $this->seoService->resolveMetadata($product);
        $breadcrumbs = [
            'Home' => url('/'),
        ];
        if ($product->category) {
            $breadcrumbs[$product->category->name] = route('category.show', $product->category->slug);
        }
        $breadcrumbs[$product->name] = route('product.show', $product->slug ?: $product->id);
        $breadcrumbsJsonLd = $this->seoService->generateBreadcrumbsJsonLd($breadcrumbs);
        $productJsonLd = $this->seoService->generateProductJsonLd($product);

        return view('storefront.product', compact(
            'product',
            'relatedProducts',
            'seo',
            'breadcrumbs',
            'breadcrumbsJsonLd',
            'productJsonLd'
        ));
    }

    /**
     * Live search suggestions JSON endpoint for instant header search.
     */
    public function liveSearch(Request $request): JsonResponse
    {
        $query = trim($request->query('q', ''));

        if (strlen($query) < 2) {
            return response()->json(['results' => []]);
        }

        $products = Product::where('is_active', true)
            ->where(function ($q) use ($query) {
                $q->where('name', 'LIKE', "%{$query}%")
                    ->orWhere('sku', 'LIKE', "%{$query}%")
                    ->orWhere('pack_size', 'LIKE', "%{$query}%");
            })
            ->with('category')
            ->take(6)
            ->get()
            ->map(function ($p) {
                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'pack_size' => $p->pack_size,
                    'sku' => $p->sku,
                    'category' => $p->category->name,
                    'price' => format_currency($p->current_price),
                    'original_price' => $p->is_on_sale ? format_currency($p->price) : null,
                    'image' => $p->image_url,
                    'url' => route('product.show', $p->slug),
                    'in_stock' => $p->in_stock,
                ];
            });

        return response()->json(['results' => $products]);
    }

    /**
     * Search results page.
     */
    public function search(Request $request)
    {
        $search = trim($request->query('q', ''));

        $query = Product::where('is_active', true)->with(['category', 'brand']);

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('sku', 'LIKE', "%{$search}%")
                    ->orWhere('pack_size', 'LIKE', "%{$search}%")
                    ->orWhere('short_description', 'LIKE', "%{$search}%");
            });
        }

        if ($request->filled('category')) {
            $cat = Category::where('slug', $request->query('category'))->first();
            if ($cat) {
                $query->where('category_id', $cat->id);
            }
        }

        $sort = $request->query('sort', 'newest');
        switch ($sort) {
            case 'price_asc':
                $query->orderBy('price', 'asc');
                break;
            case 'price_desc':
                $query->orderBy('price', 'desc');
                break;
            case 'newest':
            default:
                $query->latest('id');
                break;
        }

        $products = $query->paginate(12)->withQueryString();
        $categories = Category::active()->get();

        $seo = $this->seoService->resolveMetadata(null, 'search', [
            'title' => 'Search Results for "' . $search . '"',
            'robots' => 'noindex, follow',
        ]);

        return view('storefront.search', compact('products', 'search', 'categories', 'sort', 'seo'));
    }

    /**
     * All Products catalog page for customers.
     */
    public function index(Request $request)
    {
        $query = Product::where('is_active', true)->with(['category', 'brand']);

        // Optional search query
        if ($request->filled('q')) {
            $search = trim($request->query('q'));
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('sku', 'LIKE', "%{$search}%")
                    ->orWhere('pack_size', 'LIKE', "%{$search}%");
            });
        }

        // Optional Category filter
        if ($request->filled('category')) {
            $cat = Category::where('slug', $request->query('category'))->first();
            if ($cat) {
                $query->where('category_id', $cat->id);
            }
        }

        // Sorting
        $sort = $request->query('sort', 'newest');
        switch ($sort) {
            case 'price_asc':
                $query->orderBy('price', 'asc');
                break;
            case 'price_desc':
                $query->orderBy('price', 'desc');
                break;
            case 'name_asc':
                $query->orderBy('name', 'asc');
                break;
            case 'newest':
            default:
                $query->latest('id');
                break;
        }

        $products = $query->paginate(20)->withQueryString();
        $categories = Category::active()->get();

        $seo = $this->seoService->resolveMetadata(null, 'all_products', [
            'title' => 'All Products - ' . setting('site_name', 'N&J Mini Mart'),
            'description' => 'Browse our complete catalog of groceries, daily essentials, snacks, and beverages at N&J Mini Mart.',
        ]);

        return view('storefront.all_products', compact('products', 'categories', 'sort', 'seo'));
    }

    /**
     * All Featured Products page.
     */
    public function featured(Request $request)
    {
        $query = Product::where('is_active', true)
            ->where('is_featured', true)
            ->with(['category', 'brand', 'images']);

        // Optional Category filter
        if ($request->filled('category')) {
            $cat = Category::where('slug', $request->query('category'))->first();
            if ($cat) {
                $query->where('category_id', $cat->id);
            }
        }

        // Sorting
        $sort = $request->query('sort', 'newest');
        switch ($sort) {
            case 'price_asc':
                $query->orderBy('price', 'asc');
                break;
            case 'price_desc':
                $query->orderBy('price', 'desc');
                break;
            case 'name_asc':
                $query->orderBy('name', 'asc');
                break;
            case 'newest':
            default:
                $query->latest('id');
                break;
        }

        $products = $query->paginate(20)->withQueryString();
        $categories = Category::active()->get();
        $totalFeatured = Product::where('is_active', true)->where('is_featured', true)->count();

        $seo = $this->seoService->resolveMetadata(null, 'featured', [
            'title' => 'Featured Products - ' . setting('site_name', 'N&J Mini Mart'),
            'description' => 'Browse all hand-picked featured products and daily essentials at N&J Mini Mart.',
        ]);

        return view('storefront.featured_products', compact('products', 'categories', 'sort', 'seo', 'totalFeatured'));
    }
}

