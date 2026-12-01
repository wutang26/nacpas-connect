<?php

namespace App\Services\Network;

use App\Models\Subscription;
use App\Models\VoucherRedemption;
use App\Models\WifiSession;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class DeviceClaimService
{
    public function claim(
        string $accessToken,
        string $clientMac,
        ?string $clientIp = null
    ): WifiSession {
        $accessToken = trim($accessToken);
        $clientMac = $this->normalizeMac($clientMac);
        $clientIp = $this->normalizeIp($clientIp);

        if ($accessToken === '') {
            throw new InvalidArgumentException(
                'A valid subscription access token is required.'
            );
        }

        $tokenHash = hash('sha256', $accessToken);

        return DB::transaction(function () use (
            $tokenHash,
            $clientMac,
            $clientIp
        ) {
            $subscription = Subscription::query()
                ->where('access_token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if (! $subscription) {
                throw new InvalidArgumentException(
                    'Invalid subscription access token.'
                );
            }

            if ($subscription->status !== 'active') {
                throw new InvalidArgumentException(
                    'The subscription is not active.'
                );
            }

            if (
                ! $subscription->expires_at ||
                $subscription->expires_at->lessThanOrEqualTo(now())
            ) {
                throw new InvalidArgumentException(
                    'The subscription has expired.'
                );
            }

            $snapshot = $subscription->package_snapshot ?? [];
            $isVoucher = ($snapshot['purchase_method'] ?? null) === 'voucher';

            $hasConfirmedPayment = $subscription->payments()
                ->where('status', 'successful')
                ->whereNotNull('paid_at')
                ->exists();

            if (! $hasConfirmedPayment && $isVoucher) {
                $voucherId = (int) ($snapshot['voucher_id'] ?? 0);

                $hasValidRedemption = VoucherRedemption::query()
                    ->where('subscription_id', $subscription->id)
                    ->where('site_id', $subscription->site_id)
                    ->where('customer_id', $subscription->customer_id)
                    ->where('package_id', $subscription->package_id)
                    ->where('voucher_id', $voucherId)
                    ->whereHas('voucher', function ($query) use ($subscription) {
                        $query->where('status', 'redeemed')
                            ->where('site_id', $subscription->site_id);
                    })
                    ->exists();

                if (! $hasValidRedemption) {
                    throw new InvalidArgumentException(
                        'The voucher redemption could not be verified.'
                    );
                }
            } elseif (! $hasConfirmedPayment) {
                throw new InvalidArgumentException(
                    'The subscription does not have a confirmed successful payment.'
                );
            }

            $deviceLimit = (int) ($snapshot['device_limit'] ?? 0);

            if ($deviceLimit < 1) {
                throw new InvalidArgumentException(
                    'The subscription has an invalid device limit.'
                );
            }

            $existingSession = $subscription->wifiSessions()
                ->where('client_mac', $clientMac)
                ->first();

            if ($existingSession) {
                return $existingSession;
            }

            $registeredDevices = $subscription->wifiSessions()
                ->whereNotNull('client_mac')
                ->count();

            if ($registeredDevices >= $deviceLimit) {
                throw new InvalidArgumentException(
                    'The subscription has reached its device limit.'
                );
            }

            return WifiSession::create([
                'site_id' => $subscription->site_id,
                'subscription_id' => $subscription->id,
                'customer_id' => $subscription->customer_id,
                'client_mac' => $clientMac,
                'client_ip' => $clientIp,
                'started_at' => null,
                'expires_at' => $subscription->expires_at,
                'ended_at' => null,
                'bytes_in' => 0,
                'bytes_out' => 0,
                'status' => 'pending',
            ]);
        }, 3);
    }

    private function normalizeMac(string $mac): string
    {
        $mac = strtoupper(str_replace('-', ':', trim($mac)));

        if (! preg_match('/^(?:[0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac)) {
            throw new InvalidArgumentException(
                'A valid client MAC address is required.'
            );
        }

        return $mac;
    }

    private function normalizeIp(?string $ip): ?string
    {
        if ($ip === null || trim($ip) === '') {
            return null;
        }

        $ip = trim($ip);

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException(
                'The client IP address is invalid.'
            );
        }

        return $ip;
    }
}
