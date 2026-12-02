<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use Illuminate\Http\Request;

class LobbyController extends Controller
{
    public function home()
    {
        // If a tenant subdomain or custom domain is active, go straight to login
        if (app()->bound('current_company') && app('current_company')) {
            return redirect()->route('login');
        }

        return view('lobby.home');
    }

    public function about()
    {
        return view('lobby.about');
    }

    public function features()
    {
        return view('lobby.features');
    }

    public function pricing()
    {
        $plans = Plan::where('is_active', true)->orderBy('price_monthly')->get();
        return view('lobby.pricing', compact('plans'));
    }

    public function contact()
    {
        return view('lobby.contact');
    }
}
