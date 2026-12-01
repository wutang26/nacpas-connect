<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Http\RedirectResponse;

class CustomerController extends Controller
{
    /**
     * Sites visible to the authenticated user.
     * Uses the same tenant access rules as SiteController.
     */
    private function visibleSites(Request $request)
    {
        $user = $request->user();

        if ($user->hasRole('super_admin')) {
            return Site::query();
        }

        return Site::query()
            ->where(function ($query) use ($user) {
                $query->whereHas('organization', function ($organization) use ($user) {
                    $organization
                        ->where('owner_user_id', $user->id)
                        ->orWhereHas('users', function ($members) use ($user) {
                            $members->where('users.id', $user->id)
                                ->where('organization_user.status', 'active')
                                ->whereIn('organization_user.role', [
                                    'owner',
                                    'admin',
                                    'manager',
                                ]);
                        });
                })->orWhereHas('users', function ($members) use ($user) {
                    $members->where('users.id', $user->id)
                        ->where('site_user.status', 'active');
                });
            });
    }

    /**
     * Customers restricted to the user's visible sites.
     */
    private function visibleCustomers(Request $request)
    {
        return Customer::query()
            ->whereIn(
                'site_id',
                $this->visibleSites($request)->select('sites.id')
            );
    }

    /**
     * Customer directory.
     */
    public function index(Request $request): Response
    {
        $base = $this->visibleCustomers($request);

        $customers = (clone $base)
            ->with('site:id,name')
            ->withCount([
                'subscriptions',
                'payments',
                'wifiSessions',
                'voucherRedemptions',
            ])
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = trim($request->string('q')->toString());

                $query->where(function ($search) use ($term) {
                    $search->where('name', 'like', "%{$term}%")
                        ->orWhere('phone', 'like', "%{$term}%")
                        ->orWhere('email', 'like', "%{$term}%");
                });
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->input('status'));
            })
            ->when($request->filled('site_id'), function ($query) use ($request) {
                $query->whereIn(
                    'site_id',
                    $this->visibleSites($request)
                        ->whereKey($request->integer('site_id'))
                        ->select('sites.id')
                );
            })
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('Customers/Index', [
            'customers' => $customers,

            'filters' => $request->only([
                'q',
                'status',
                'site_id',
            ]),

            'sites' => $this->visibleSites($request)
                ->orderBy('name')
                ->get(['id', 'name']),

            'statistics' => [
                'total' => (clone $base)->count(),
                'active' => (clone $base)->where('status', 'active')->count(),
                'blocked' => (clone $base)->where('status', 'blocked')->count(),
            ],

            'canManage' => $request->user()->can('platform.customers.manage'),
        ]);
    }

    /**
     * Customer profile and transaction history.
     */
    public function show(Request $request, Customer $customer): Response
    {
        $customer = $this->visibleCustomers($request)
            ->whereKey($customer->id)
            ->with([
                'site:id,name',

                'voucherRedemptions' => fn ($query) => $query
                    ->with([
                        'voucher:id,code_suffix,status',
                        'package:id,name',
                        'agent.user:id,name',
                        'wifiSession:id,client_mac,client_ip,status',
                    ])
                    ->latest('redeemed_at'),

                'subscriptions' => fn ($query) => $query
                    ->with([
                        'package:id,name',
                        'wifiSessions',
                    ])
                    ->latest(),

                'payments' => fn ($query) => $query
                    ->with('subscription:id,reference')
                    ->latest(),

                'wifiSessions' => fn ($query) => $query
                    ->with('subscription:id,reference')
                    ->latest(),
            ])
            ->firstOrFail();

        return Inertia::render('Customers/Show', [
            'customer' => $customer,
            'canManage' => $request->user()->can('platform.customers.manage'),
        ]);
    }

    /**
     * Update customer information and status.
     * Phone and site ownership are intentionally immutable here.
     */
    public function update(
        Request $request,
        Customer $customer
    ): RedirectResponse {
        abort_unless(
            $request->user()->can('platform.customers.manage'),
            403
        );

        $customer = $this->visibleCustomers($request)
            ->whereKey($customer->id)
            ->firstOrFail();

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'status' => [
                'required',
                Rule::in(['active', 'blocked']),
            ],
        ]);

        $customer->update($validated);

        return redirect()
            ->route('customers.show', $customer)
            ->with('success', 'Customer information updated successfully.');
    }
}