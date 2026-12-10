<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SalesDashboard;
use App\Support\SalesPipeline;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * The sales dashboard (2026-11-30, Prompt v2 section 10): everything that moved off the execution page, built on
 * the opportunities. On the boss's dashboard link like the other dashboards; a signed-in supervisor sees their
 * team and an RM their own.
 */
class SalesDashboardController extends Controller
{
    public function index(Request $request, SalesDashboard $dashboard): View
    {
        $date = fn (string $k, string $default) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query($k)) ? (string) $request->query($k) : $default;
        $filters = [
            'from' => $date('from', today()->startOfMonth()->toDateString()),
            'to' => $date('to', today()->toDateString()),
            'lot' => in_array($request->query('lot'), ['0', '1', '2'], true) ? (int) $request->query('lot') : null,
            'supervisor_id' => ctype_digit((string) $request->query('supervisor_id')) ? (int) $request->query('supervisor_id') : null,
            'rm_id' => ctype_digit((string) $request->query('rm_id')) ? (int) $request->query('rm_id') : null,
            'stage' => array_key_exists((string) $request->query('stage'), SalesPipeline::STAGES) ? (string) $request->query('stage') : null,
        ];

        return view('sales.dashboard', [
            ...$dashboard->build($filters, $request->user()),
            'filters' => $filters,
            'supervisorList' => User::where('role', User::ROLE_SUPERVISOR)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'rmList' => User::where('role', User::ROLE_RM)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
