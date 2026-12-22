<?php

namespace App\Http\Controllers;

use App\Models\Category;

class MenuController extends Controller
{
    // Active menu tree for the till to render + cache offline.
    public function index()
    {
        return Category::query()
            ->where('is_active', true)
            ->orderBy('position')
            ->with(['menuItems' => fn ($q) => $q->where('is_active', true)->orderBy('position')->with('variations')])
            ->get();
    }
}
