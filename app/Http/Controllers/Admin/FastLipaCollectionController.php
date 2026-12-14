<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class FastLipaCollectionController extends Controller
{
    public function index(Request $request): Response
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'in:successful,pending,cancelled'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $filters = [
            'q' => trim((string) ($validated['q'] ?? '')),
            'status' => (string) ($validated['status'] ?? ''),
            'date_from' => (string) ($validated['date_from'] ?? ''),
            'date_to' => (string) ($validated['date_to'] ?? ''),
        ];

        $baseQuery = Payment::query()
            ->where('provider', 'fastlipa');

        $query = (clone $baseQuery)->with([
            'customer:id,name,phone',
            'subscription:id,site_id,package_name,reference',
            'subscription.site:id,name',
        ]);

        if ($filters['q'] !== '') {
            $search = $filters['q'];

            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('internal_reference', 'like', "%{$search}%")
                    ->orWhere('provider_reference', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($customer) use ($search) {
                        $customer
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    })
                    ->orWhereHas('subscription', function ($subscription) use ($search) {
                        $subscription
                            ->where('package_name', 'like', "%{$search}%")
                            ->orWhere('reference', 'like', "%{$search}%");
                    })
                    ->orWhereHas('subscription.site', function ($site) use ($search) {
                        $site->where('name', 'like', "%{$search}%");
                    });
            });
        }

        if ($filters['status'] === 'successful') {
            $query->where('status', 'successful');
        } elseif ($filters['status'] === 'pending') {
            $query->where('status', 'pending');
        } elseif ($filters['status'] === 'cancelled') {
            $query->whereIn('status', ['failed', 'refunded']);
        }

        if ($filters['date_from'] !== '') {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }

        if ($filters['date_to'] !== '') {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        $payments = $query
            ->latest()
            ->paginate(15)
            ->withQueryString();

        $statistics = [
            'total' => (clone $baseQuery)->count(),

            'successful' => (clone $baseQuery)
                ->where('status', 'successful')
                ->count(),

            'pending' => (clone $baseQuery)
                ->where('status', 'pending')
                ->count(),

            'cancelled' => (clone $baseQuery)
                ->whereIn('status', ['failed', 'refunded'])
                ->count(),

            'total_collected' => (float) (clone $baseQuery)
                ->where('status', 'successful')
                ->where('currency', 'TZS')
                ->sum('amount'),
        ];

        return Inertia::render('FastLipa/Collections', [
            'payments' => $payments,
            'filters' => $filters,
            'statistics' => $statistics,
        ]);
    }
}
