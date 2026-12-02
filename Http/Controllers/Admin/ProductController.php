<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ProductController extends Controller
{
    public function index()
    {
        $products   = Product::orderBy('sort_order')->orderBy('name')->get();
        $categories = $products->pluck('category')->filter()->unique()->sort()->values();
        return view('admin.products.index', compact('products', 'categories'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'          => 'required|string|max:100',
            'category'      => 'nullable|string|max:100',
            'cost_price'    => 'required|numeric|min:0',
            'selling_price' => 'required|numeric|min:0',
            'image'         => 'nullable|image|max:4096',
            'stock_quantity'=> 'nullable|integer|min:0',
            'track_stock'   => 'nullable|boolean',
            'is_active'     => 'nullable|boolean',
            'sort_order'    => 'nullable|integer|min:0',
        ]);

        $validated['branch_id']      = auth()->user()->branch_id ?? session('active_branch_id');
        $validated['is_active']      = $request->boolean('is_active', true);
        $validated['track_stock']    = $request->boolean('track_stock', false);
        $validated['stock_quantity'] = $validated['stock_quantity'] ?? 0;
        $validated['sort_order']     = $validated['sort_order'] ?? 0;

        if ($request->hasFile('image')) {
            $validated['image'] = $request->file('image')->store('products', 'public');
        }

        Product::create($validated);

        return redirect()->back()->with('success', 'Product created.');
    }

    public function update(Request $request, Product $product)
    {
        $validated = $request->validate([
            'name'          => 'required|string|max:100',
            'category'      => 'nullable|string|max:100',
            'cost_price'    => 'required|numeric|min:0',
            'selling_price' => 'required|numeric|min:0',
            'image'         => 'nullable|image|max:4096',
            'stock_quantity'=> 'nullable|integer|min:0',
            'track_stock'   => 'nullable|boolean',
            'is_active'     => 'nullable|boolean',
            'sort_order'    => 'nullable|integer|min:0',
        ]);

        $validated['is_active']   = $request->boolean('is_active', true);
        $validated['track_stock'] = $request->boolean('track_stock', false);

        if ($request->hasFile('image')) {
            if ($product->image) {
                Storage::disk('public')->delete($product->image);
            }
            $validated['image'] = $request->file('image')->store('products', 'public');
        }

        $product->update($validated);

        return redirect()->back()->with('success', 'Product updated.');
    }

    public function destroy(Product $product)
    {
        if ($product->image) {
            Storage::disk('public')->delete($product->image);
        }
        $product->delete();
        return redirect()->back()->with('success', 'Product deleted.');
    }
}
