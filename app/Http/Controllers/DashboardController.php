<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Dashboard\ExecutiveDashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request, ExecutiveDashboardService $dashboardService): Response
    {
        /** @var User $user */
        $user = $request->user();

        $rawPeriod = $request->query('period', 'this_month');
        $period = is_string($rawPeriod) ? $rawPeriod : 'this_month';

        return Inertia::render('Dashboard', $dashboardService->buildForUser($user, $period));
    }
}
