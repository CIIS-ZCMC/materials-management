<?php

namespace App\Http\Controllers;

use App\Services\DashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The dashboard (step 9.1). Every logged-in user may open it (no section gate, CONTEXT.md decision 13);
 * DashboardService decides, widget by widget, what this user is allowed to receive.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardService $service): Response
    {
        return Inertia::render('dashboard', [
            'widgets' => $service->build($request->user()),
        ]);
    }
}
