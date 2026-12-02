<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\LoyaltyTransaction;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LoyaltyController extends Controller
{
    public function index(Request $request)
    {
        $query = LoyaltyTransaction::with(['customer', 'booking']);

        if ($request->type) {
            $query->where('type', $request->type);
        }
        if ($request->customer_id) {
            $query->where('customer_id', $request->customer_id);
        }

        $transactions = $query->latest()->paginate(20);
        $customers = Customer::orderBy('first_name')->get();
        $totalPointsIssued = LoyaltyTransaction::where('type', 'earned')->sum('points');
        $totalPointsRedeemed = LoyaltyTransaction::where('type', 'redeemed')->sum('points');

        return view('admin.loyalty.index', compact('transactions', 'customers', 'totalPointsIssued', 'totalPointsRedeemed'));
    }

    public function addBonusPoints(Request $request)
    {
        $request->validate([
            'customer_id' => ['required', Rule::exists($this->branchConn() . '.customers', 'id')],
            'points' => 'required|integer|min:1',
            'description' => 'required|string',
        ]);

        $customer = Customer::findOrFail($request->customer_id);
        $customer->addLoyaltyPoints($request->points, $request->description);

        return back()->with('success', "{$request->points} bonus points added to {$customer->full_name}.");
    }

    public function customerHistory(Customer $customer)
    {
        $transactions = $customer->loyaltyTransactions()->with('booking')->latest()->paginate(20);
        return view('admin.loyalty.customer', compact('customer', 'transactions'));
    }
}
