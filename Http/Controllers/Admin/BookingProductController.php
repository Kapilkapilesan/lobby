<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingProduct;
use App\Models\Product;
use App\Services\TenantContext;
use App\Traits\SyncsBookingBill;
use Illuminate\Http\Request;

class BookingProductController extends Controller
{
    use SyncsBookingBill;
    public function addToBooking(Request $request, Booking $booking)
    {
        $branchConn = app(TenantContext::class)->getBranchConnection();
        $request->validate([
            'product_id' => "required|exists:{$branchConn}.products,id",
            'quantity'   => 'required|integer|min:1',
        ]);

        $product = Product::findOrFail($request->product_id);
        $qty     = (int) $request->quantity;

        // Deduct stock if tracking enabled
        if ($product->track_stock) {
            if ($product->stock_quantity < $qty) {
                return redirect()->back()->with('error', "Insufficient stock for '{$product->name}'. Available: {$product->stock_quantity}.");
            }
            $product->decrement('stock_quantity', $qty);
        }

        BookingProduct::create([
            'booking_id'    => $booking->id,
            'product_id'    => $product->id,
            'quantity'      => $qty,
            'cost_price'    => $product->cost_price,
            'selling_price' => $product->selling_price,
            'total_cost'    => round((float)$product->cost_price * $qty, 2),
            'total_selling' => round((float)$product->selling_price * $qty, 2),
        ]);

        $this->syncBookingBill($booking);

        return redirect()->back()->with('success', "'{$product->name}' added to booking.");
    }

    public function removeFromBooking(Booking $booking, BookingProduct $bookingProduct)
    {
        // Restore stock if tracking enabled
        $product = $bookingProduct->product;
        if ($product && $product->track_stock) {
            $product->increment('stock_quantity', $bookingProduct->quantity);
        }

        $bookingProduct->delete();
        $this->syncBookingBill($booking);

        return redirect()->back()->with('success', 'Product removed from booking.');
    }

}
