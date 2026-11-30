<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        return match ($request->user()->role) {
            Role::Patient => redirect()->route('patient.home'),
            Role::Admin => redirect()->route('admin.index'),
            default => redirect()->route('worklist'),
        };
    }
}
