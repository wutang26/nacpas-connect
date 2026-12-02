<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\Subscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PortalNotificationController extends Controller
{
    public function index(Request $request, Site $site): JsonResponse
    {
        $this->ensureActiveSite($site);

        $hashes = $this->sessionTokenHashes($request, $site);

        if (empty($hashes)) {
            return response()->json(['notifications' => []]);
        }

        $now = now();

        $subscriptions = Subscription::query()
            ->where('site_id', $site->id)
            ->whereIn('access_token_hash', $hashes)
            ->whereIn('status', ['active', 'expired'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now->copy()->addMinutes(30))
            ->where('expires_at', '>=', $now->copy()->subHours(24))
            ->orderBy('expires_at')
            ->get();

        $notifications = $subscriptions
            ->map(function (Subscription $subscription) use ($request, $site, $now) {
                $type = $subscription->expires_at->isPast()
                    ? 'expired'
                    : 'reminder';

                $dismissalKey = "portal_notification_dismissals.{$site->id}.{$subscription->id}.{$type}";

                if ($request->session()->get($dismissalKey, false)) {
                    return null;
                }

                return [
                    'subscription_reference' => $subscription->reference,
                    'type' => $type,
                    'package_name' => $subscription->package_name,
                    'expires_at' => $subscription->expires_at->toIso8601String(),
                ];
            })
            ->filter()
            ->values();

        return response()->json([
            'notifications' => $notifications,
        ]);
    }

    public function dismiss(Request $request, Site $site): JsonResponse
    {
        $this->ensureActiveSite($site);

        $validated = $request->validate([
            'subscription_reference' => ['required', 'string', 'max:100'],
            'type' => ['required', 'in:reminder,expired'],
        ]);

        $hashes = $this->sessionTokenHashes($request, $site);

        if (empty($hashes)) {
            return response()->json(['message' => 'Subscription haijathibitishwa.'], 404);
        }

        $subscription = Subscription::query()
            ->where('site_id', $site->id)
            ->where('reference', $validated['subscription_reference'])
            ->whereIn('access_token_hash', $hashes)
            ->first();

        if (!$subscription) {
            return response()->json(['message' => 'Subscription haijapatikana.'], 404);
        }

        if (
            !in_array($subscription->status, ['active', 'expired'], true)
            || !$subscription->expires_at
        ) {
            return response()->json([
                'message' => 'Subscription haijawa tayari kwa notification.',
            ], 422);
        }

        $now = now();
        $expiresAt = $subscription->expires_at;

        $expectedType = null;

        if ($expiresAt->isPast()) {
            if ($expiresAt->greaterThanOrEqualTo($now->copy()->subHours(24))) {
                $expectedType = 'expired';
            }
        } elseif ($expiresAt->lessThanOrEqualTo($now->copy()->addMinutes(30))) {
            $expectedType = 'reminder';
        }

        if ($expectedType !== $validated['type']) {
            return response()->json([
                'message' => 'Notification hii haipo tayari kufutwa.',
            ], 422);
        }

        $dismissalKey = "portal_notification_dismissals.{$site->id}.{$subscription->id}.{$expectedType}";

        $request->session()->put($dismissalKey, true);

        return response()->json(['success' => true]);
    }

    private function sessionTokenHashes(Request $request, Site $site): array
    {
        $tokens = $request->session()->get(
            "subscription_access_tokens.{$site->id}",
            []
        );

        $values = [];

        $collect = function ($value) use (&$collect, &$values): void {
            if (is_string($value) && $value !== '') {
                $values[] = $value;
                return;
            }

            if (is_array($value)) {
                foreach ($value as $item) {
                    $collect($item);
                }
            }
        };

        $collect($tokens);

        return collect($values)
            ->map(fn (string $token) => hash('sha256', $token))
            ->unique()
            ->values()
            ->all();
    }

    private function ensureActiveSite(Site $site): void
    {
        abort_unless(
            $site->status === 'active'
            && $site->organization
            && $site->organization->status === 'active',
            404
        );
    }
}
