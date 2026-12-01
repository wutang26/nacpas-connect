<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Site;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class ReportsController extends Controller
{
    private function manageableOrganizations(Request $request)
    {
        $user = $request->user();

        if ($user->hasRole('super_admin')) {
            return Organization::query();
        }

        return Organization::query()->where(function ($query) use ($user) {
            $query->where('owner_user_id', $user->id)
                ->orWhereHas('users', function ($members) use ($user) {
                    $members->where('users.id', $user->id)
                        ->where('organization_user.status', 'active')
                        ->whereIn('organization_user.role', [
                            'owner',
                            'admin',
                            'manager',
                        ]);
                });
        });
    }

    private function visibleSites(Request $request)
    {
        $user = $request->user();

        if ($user->hasRole('super_admin')) {
            return Site::query();
        }

        $organizationIds = $this->manageableOrganizations($request)
            ->select('id');

        return Site::query()->where(function ($query) use ($user, $organizationIds) {
            $query->whereIn('organization_id', $organizationIds)
                ->orWhereHas('users', function ($members) use ($user) {
                    $members->where('users.id', $user->id)
                        ->where('site_user.status', 'active');
                });
        });
    }

    public function index(Request $request)
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'organization_id' => ['nullable', 'integer'],
            'site_id' => ['nullable', 'integer'],
        ]);

        $from = !empty($validated['date_from'])
            ? Carbon::createFromFormat('Y-m-d', $validated['date_from'])->startOfDay()
            : now()->startOfMonth()->startOfDay();

        $to = !empty($validated['date_to'])
            ? Carbon::createFromFormat('Y-m-d', $validated['date_to'])->endOfDay()
            : now()->endOfDay();

        $siteQuery = $this->visibleSites($request);

        if (!empty($validated['organization_id'])) {
            $siteQuery->where('organization_id', $validated['organization_id']);
        }

        if (!empty($validated['site_id'])) {
            $siteQuery->where('id', $validated['site_id']);
        }

        $siteIds = $siteQuery->pluck('id')->all();

        $availableSitesQuery = $this->visibleSites($request);

        if (!empty($validated['organization_id'])) {
            $availableSitesQuery->where(
                'organization_id',
                $validated['organization_id']
            );
        }

        $sites = $availableSitesQuery
            ->orderBy('name')
            ->get(['id', 'name', 'organization_id']);

        $organizations = $this->manageableOrganizations($request)
            ->orderBy('name')
            ->get(['id', 'name']);

        /*
         * WiFi customer revenue.
         * Only successful payments are counted.
         * Currency totals are kept separate.
         */
        $wifiRevenue = DB::table('payments')
            ->join('subscriptions', 'subscriptions.id', '=', 'payments.subscription_id')
            ->whereIn('subscriptions.site_id', $siteIds)
            ->where('payments.status', 'successful')
            ->whereBetween('payments.paid_at', [$from, $to])
            ->select(
                'payments.currency',
                DB::raw('COUNT(*) as transactions'),
                DB::raw('SUM(payments.amount) as total')
            )
            ->groupBy('payments.currency')
            ->orderBy('payments.currency')
            ->get();

        /*
         * NACPASI SaaS revenue.
         * This is separate from end-customer WiFi payments.
         */
        $organizationIds = $this->manageableOrganizations($request)
            ->pluck('id')
            ->all();

        $saasRevenue = DB::table('saas_payments')
            ->join(
                'organization_subscriptions',
                'organization_subscriptions.id',
                '=',
                'saas_payments.organization_subscription_id'
            )
            ->whereIn('organization_subscriptions.organization_id', $organizationIds)
            ->where('saas_payments.status', 'successful')
            ->whereBetween('saas_payments.paid_at', [$from, $to])
            ->select(
                'saas_payments.currency',
                DB::raw('COUNT(*) as transactions'),
                DB::raw('SUM(saas_payments.amount) as total')
            )
            ->groupBy('saas_payments.currency')
            ->orderBy('saas_payments.currency')
            ->get();

        $customerStats = [
            'total' => DB::table('customers')
                ->whereIn('site_id', $siteIds)
                ->whereBetween('created_at', [$from, $to])
                ->count(),

            'active' => DB::table('customers')
                ->whereIn('site_id', $siteIds)
                ->where('status', 'active')
                ->whereBetween('created_at', [$from, $to])
                ->count(),

            'blocked' => DB::table('customers')
                ->whereIn('site_id', $siteIds)
                ->where('status', 'blocked')
                ->whereBetween('created_at', [$from, $to])
                ->count(),
        ];

        $subscriptionStats = [
            'total' => DB::table('subscriptions')
                ->whereIn('site_id', $siteIds)
                ->whereBetween('created_at', [$from, $to])
                ->count(),

            'active' => DB::table('subscriptions')
                ->whereIn('site_id', $siteIds)
                ->where('status', 'active')
                ->whereBetween('created_at', [$from, $to])
                ->count(),

            'expired' => DB::table('subscriptions')
                ->whereIn('site_id', $siteIds)
                ->where('status', 'expired')
                ->whereBetween('created_at', [$from, $to])
                ->count(),
        ];

        $voucherStats = [
            'created' => DB::table('vouchers')
                ->whereIn('site_id', $siteIds)
                ->whereBetween('created_at', [$from, $to])
                ->count(),

            'available' => DB::table('vouchers')
                ->whereIn('site_id', $siteIds)
                ->where('status', 'available')
                ->whereBetween('created_at', [$from, $to])
                ->count(),

            'assigned' => DB::table('vouchers')
                ->whereIn('site_id', $siteIds)
                ->where('status', 'assigned')
                ->whereBetween('created_at', [$from, $to])
                ->count(),

            'redeemed' => DB::table('voucher_redemptions')
                ->whereIn('site_id', $siteIds)
                ->whereBetween('redeemed_at', [$from, $to])
                ->count(),

            'void' => DB::table('vouchers')
                ->whereIn('site_id', $siteIds)
                ->where('status', 'void')
                ->whereBetween('created_at', [$from, $to])
                ->count(),
        ];

        /*
         * Retail value of redeemed vouchers.
         * This is not the same as agent wholesale purchases.
         */
        $voucherRetail = DB::table('voucher_redemptions')
            ->join('vouchers', 'vouchers.id', '=', 'voucher_redemptions.voucher_id')
            ->whereIn('voucher_redemptions.site_id', $siteIds)
            ->whereBetween('voucher_redemptions.redeemed_at', [$from, $to])
            ->select(
                'vouchers.currency',
                DB::raw('COUNT(*) as vouchers'),
                DB::raw('SUM(vouchers.retail_price) as total')
            )
            ->groupBy('vouchers.currency')
            ->orderBy('vouchers.currency')
            ->get();

        /*
         * Wholesale purchases by voucher agents.
         */
        $voucherWholesale = DB::table('voucher_agent_purchases')
            ->whereIn('site_id', $siteIds)
            ->where('status', 'paid')
            ->whereBetween('paid_at', [$from, $to])
            ->select(
                'currency',
                DB::raw('COUNT(*) as purchases'),
                DB::raw('SUM(total_amount) as total')
            )
            ->groupBy('currency')
            ->orderBy('currency')
            ->get();

        $sessionStats = DB::table('wifi_sessions')
            ->whereIn('site_id', $siteIds)
            ->whereBetween('started_at', [$from, $to])
            ->selectRaw('
                COUNT(*) as total,
                SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as active,
                SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as expired,
                COALESCE(SUM(bytes_in), 0) as bytes_in,
                COALESCE(SUM(bytes_out), 0) as bytes_out
            ', ['active', 'expired'])
            ->first();

        return Inertia::render('Reports/Index', [
            'filters' => [
                'date_from' => $from->toDateString(),
                'date_to' => $to->toDateString(),
                'organization_id' => $validated['organization_id'] ?? '',
                'site_id' => $validated['site_id'] ?? '',
            ],

            'organizations' => $organizations,
            'sites' => $sites,

            'summary' => [
                'customers' => $customerStats['total'],
                'subscriptions' => $subscriptionStats['total'],
                'vouchers_redeemed' => $voucherStats['redeemed'],
                'wifi_sessions' => (int) ($sessionStats->total ?? 0),
            ],

            'customerStats' => $customerStats,
            'subscriptionStats' => $subscriptionStats,
            'voucherStats' => $voucherStats,
            'sessionStats' => [
                'total' => (int) ($sessionStats->total ?? 0),
                'active' => (int) ($sessionStats->active ?? 0),
                'expired' => (int) ($sessionStats->expired ?? 0),
                'bytes_in' => (int) ($sessionStats->bytes_in ?? 0),
                'bytes_out' => (int) ($sessionStats->bytes_out ?? 0),
                'total_bytes' => (int) (($sessionStats->bytes_in ?? 0) + ($sessionStats->bytes_out ?? 0)),
            ],

            'wifiRevenue' => $wifiRevenue,
            'saasRevenue' => $saasRevenue,
            'voucherRetail' => $voucherRetail,
            'voucherWholesale' => $voucherWholesale,
        ]);
    }
}
