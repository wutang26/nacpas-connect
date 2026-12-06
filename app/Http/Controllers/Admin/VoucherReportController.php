<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\Voucher;
use App\Models\VoucherAgent;
use App\Models\VoucherAgentPurchase;
use App\Models\VoucherRedemption;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class VoucherReportController extends Controller
{
    /**
     * Return only sites the authenticated user is allowed to manage.
     */
    private function manageableSites(Request $request)
    {
        $user = $request->user();

        if ($user->hasRole('super_admin')) {
            return Site::query();
        }

        $organizationIds = $user->ownedOrganizations()
            ->pluck('id')
            ->merge(
                $user->organizations()
                    ->wherePivot('status', 'active')
                    ->wherePivotIn('role', ['owner', 'admin', 'manager'])
                    ->pluck('organizations.id')
            )
            ->unique();

        $siteIds = $user->sites()
            ->wherePivot('status', 'active')
            ->wherePivotIn('role', ['owner', 'manager'])
            ->pluck('sites.id');

        return Site::query()->where(function ($query) use ($organizationIds, $siteIds) {
            $query->whereIn('organization_id', $organizationIds)
                ->orWhereIn('id', $siteIds);
        });
    }

    /**
     * Validate report filters and prepare the selected date range.
     */
    private function reportFilters(Request $request): array
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'site_id' => ['nullable', 'integer'],
        ]);

        $timezone = config('app.timezone', 'Africa/Dar_es_Salaam');

        $from = !empty($validated['date_from'])
            ? Carbon::createFromFormat('!Y-m-d', $validated['date_from'], $timezone)
            : now($timezone)->startOfMonth();

        $to = !empty($validated['date_to'])
            ? Carbon::createFromFormat('!Y-m-d', $validated['date_to'], $timezone)->endOfDay()
            : now($timezone)->endOfDay();

        return [$validated, $from, $to];
    }

    /**
     * Voucher report dashboard.
     */
    public function index(Request $request): Response
    {
        [$filters, $from, $to] = $this->reportFilters($request);

        // Begin with the user's authorized site scope.
        $manageableSites = $this->manageableSites($request);

        // Apply site filter only inside the authorized scope.
        if (!empty($filters['site_id'])) {
            $manageableSites->where('id', $filters['site_id']);
        }

        $siteIds = $manageableSites->select('id');

        // Voucher redemptions within the selected period.
        // $redemptions = VoucherRedemption::query()
        //     ->with([
        //         'site:id,name',
        //         'agent.user:id,name',
        //         'package:id,name',
        //         'customer:id,name,phone',
        //     ])
        //     ->whereIn('site_id', $siteIds)
        //     ->whereBetween('redeemed_at', [$from, $to])
        //     ->latest('redeemed_at')
        //     ->paginate(20)
        //     ->withQueryString();

        $redemptionQuery = VoucherRedemption::query()
            ->with([
                'site:id,name',
                'agent.user:id,name',
                'package:id,name',
                'customer:id,name,phone',
                'voucher:id,retail_price',
            ])
            ->whereIn('voucher_redemptions.site_id', $siteIds)
            ->whereBetween('voucher_redemptions.redeemed_at', [$from, $to])
            ->latest('voucher_redemptions.redeemed_at');

        $redemptions = $request->boolean('print')
            ? $redemptionQuery->get()
            : $redemptionQuery->paginate(20)->withQueryString();

                // Current voucher inventory for the selected sites.
                $vouchers = Voucher::query()
                    ->whereIn('site_id', $siteIds);

        // Agent purchases paid during the selected period.
        $purchases = VoucherAgentPurchase::query()
            ->whereIn('site_id', $siteIds)
            ->where('status', 'paid')
            ->whereBetween('paid_at', [$from, $to]);

        // Redemptions during the selected period.
        $periodRedemptions = VoucherRedemption::query()
            ->whereIn('site_id', $siteIds)
            ->whereBetween('redeemed_at', [$from, $to]);

        $statistics = [
            // Current inventory figures.
            'total_vouchers' => (clone $vouchers)->count(),
            'available' => (clone $vouchers)
                ->where('status', 'available')
                ->count(),
            'assigned' => (clone $vouchers)
                ->where('status', 'assigned')
                ->count(),
            'redeemed' => (clone $vouchers)
                ->where('status', 'redeemed')
                ->count(),

            // Selected-period activity.
            'period_redemptions' => (clone $periodRedemptions)->count(),
            'paid_purchases' => (clone $purchases)->count(),
            'wholesale_revenue' => (clone $purchases)->sum('total_amount'),
            'redemption_retail_value' => VoucherRedemption::query()
                ->join('vouchers', 'vouchers.id', '=', 'voucher_redemptions.voucher_id')
                ->whereIn('voucher_redemptions.site_id', $siteIds)
                ->whereBetween('voucher_redemptions.redeemed_at', [$from, $to])
                ->sum('vouchers.retail_price'),

            // Current active voucher agents.
            'agents' => VoucherAgent::query()
                ->whereIn('site_id', $siteIds)
                ->where('status', 'active')
                ->count(),
        ];

        // Available site options are always restricted to authorized sites.
        $sites = $this->manageableSites($request)
            ->orderBy('name')
            ->get(['id', 'name']);

        return Inertia::render('Vouchers/Reports/Index', [
            'redemptions' => $redemptions,
            'statistics' => $statistics,
            'filters' => [
                'date_from' => $from->toDateString(),
                'date_to' => $to->toDateString(),
                'site_id' => $filters['site_id'] ?? '',
            ],
            'sites' => $sites,
        ]);
    }
}
