<?php

namespace App\Services\Network;

use App\Models\Device;
use App\Models\Payment;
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
        ?string $clientIp = null,
        ?int $deviceId = null
    ): WifiSession {
        $accessToken = trim($accessToken);
        $clientMac = $this->normalizeMac($clientMac);
        $clientIp = $this->normalizeIp($clientIp);

        if ($deviceId !== null && $deviceId < 1) {
            throw new InvalidArgumentException(
                'A valid router device ID is required.'
            );
        }

        if ($accessToken === '') {
            throw new InvalidArgumentException(
                'A valid subscription access token is required.'
            );
        }

        $tokenHash = hash('sha256', $accessToken);

        return DB::transaction(function () use (
            $tokenHash,
            $clientMac,
            $clientIp,
            $deviceId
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

            if ($deviceId !== null) {
                $this->assertRouterDeviceBelongsToSite(
                    $deviceId,
                    (int) $subscription->site_id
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

            $existingSession = $this->findReusableSession(
                $subscription,
                $clientMac
            );

            if ($existingSession) {
                if (
                    $deviceId !== null &&
                    $existingSession->device_id !== null &&
                    (int) $existingSession->device_id !== $deviceId
                ) {
                    throw new InvalidArgumentException(
                        'The WiFi session is already bound to a different router device.'
                    );
                }

                if (
                    $deviceId !== null &&
                    $existingSession->device_id === null
                ) {
                    $existingSession->update([
                        'device_id' => $deviceId,
                    ]);

                    return $existingSession->fresh();
                }

                return $existingSession;
            }

            $this->assertDeviceLimit(
                $subscription,
                $clientMac
            );

            return WifiSession::create([
                'site_id' => $subscription->site_id,
                'subscription_id' => $subscription->id,
                'customer_id' => $subscription->customer_id,
                'device_id' => $deviceId,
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


    /**
     * Claim a WiFi device after FastLipa payment has been independently
     * verified and the subscription has been activated.
     *
     * This method never accepts a plaintext access token.
     */
    public function claimForVerifiedPayment(
        Payment $payment,
        Subscription $subscription,
        string $clientMac,
        ?string $clientIp = null,
        ?int $deviceId = null
    ): WifiSession {
        $clientMac = $this->normalizeMac($clientMac);

        if ($deviceId !== null && $deviceId < 1) {
            throw new InvalidArgumentException(
                'A valid router device ID is required.'
            );
        }
        $clientIp = $this->normalizeIp($clientIp);

        return DB::transaction(function () use (
            $payment,
            $subscription,
            $clientMac,
            $clientIp,
            $deviceId
        ) {
            // Keep payment-before-subscription lock order consistent
            // with the FastLipa webhook transaction.
            $lockedPayment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->id);

            $lockedSubscription = Subscription::query()
                ->lockForUpdate()
                ->findOrFail($subscription->id);

            $paymentMetadata = $lockedPayment->metadata ?? [];

            if (
                $lockedPayment->provider !== 'fastlipa' ||
                $lockedPayment->status !== 'successful' ||
                ! $lockedPayment->paid_at ||
                ! ($paymentMetadata['verified_by_fastlipa'] ?? false)
            ) {
                throw new InvalidArgumentException(
                    'A verified successful FastLipa payment is required.'
                );
            }

            if (
                (int) $lockedPayment->subscription_id !==
                (int) $lockedSubscription->id
            ) {
                throw new InvalidArgumentException(
                    'Payment does not belong to this subscription.'
                );
            }

            if (
                (int) $lockedPayment->customer_id !==
                (int) $lockedSubscription->customer_id
            ) {
                throw new InvalidArgumentException(
                    'Payment customer does not match the subscription.'
                );
            }

            $isPendingFastLipa = $lockedSubscription->status === 'pending'
                && ! $lockedSubscription->starts_at
                && ! $lockedSubscription->expires_at
                && (int) $lockedSubscription->duration_minutes > 0;

            $isActiveAndUnexpired = $lockedSubscription->status === 'active'
                && $lockedSubscription->expires_at
                && $lockedSubscription->expires_at->isFuture();

            if (! $isPendingFastLipa && ! $isActiveAndUnexpired) {
                throw new InvalidArgumentException(
                    'The subscription is not eligible for network provisioning.'
                );
            }

            if ($deviceId !== null) {
                $this->assertRouterDeviceBelongsToSite(
                    $deviceId,
                    (int) $lockedSubscription->site_id
                );
            }

            $snapshot = $lockedSubscription->package_snapshot ?? [];
            $deviceLimit = (int) ($snapshot['device_limit'] ?? 0);

            if ($deviceLimit < 1) {
                throw new InvalidArgumentException(
                    'The subscription has an invalid device limit.'
                );
            }

            $existingSession = $this->findReusableSession(
                $lockedSubscription,
                $clientMac
            );

            if ($existingSession) {
                if (
                    $deviceId !== null &&
                    $existingSession->device_id !== null &&
                    (int) $existingSession->device_id !== $deviceId
                ) {
                    throw new InvalidArgumentException(
                        'The WiFi session is already bound to a different router device.'
                    );
                }

                if (
                    $deviceId !== null &&
                    $existingSession->device_id === null
                ) {
                    $existingSession->update([
                        'device_id' => $deviceId,
                    ]);
                }

                return $existingSession->fresh();
            }

            $this->assertDeviceLimit(
                $lockedSubscription,
                $clientMac
            );

            return WifiSession::create([
                'site_id' => $lockedSubscription->site_id,
                'subscription_id' => $lockedSubscription->id,
                'customer_id' => $lockedSubscription->customer_id,
                'device_id' => $deviceId,
                'client_mac' => $clientMac,
                'client_ip' => $clientIp,
                'started_at' => null,
                'expires_at' => $lockedSubscription->expires_at,
                'provisioning_expires_at' => $isPendingFastLipa
                    ? now()->addMinutes(20)
                    : null,
                'ended_at' => null,
                'bytes_in' => 0,
                'bytes_out' => 0,
                'status' => 'pending',
            ]);
        }, 3);
    }

    /**
     * A network session may only bind to a router registered at
     * the same site as its subscription.
     */
    private function assertRouterDeviceBelongsToSite(
        int $deviceId,
        int $siteId
    ): void {
        $device = Device::query()
            ->whereKey($deviceId)
            ->lockForUpdate()
            ->first();

        if (
            ! $device ||
            (int) $device->site_id !== $siteId ||
            $device->device_type !== 'router'
        ) {
            throw new InvalidArgumentException(
                'The router device is invalid or does not belong to this site.'
            );
        }
    }

    /**
     * Reuse only a session that can still represent a live or pending connection.
     */
    private function findReusableSession(
        Subscription $subscription,
        string $clientMac
    ): ?WifiSession {
        $now = now();

        return $subscription->wifiSessions()
            ->where('client_mac', $clientMac)
            ->whereNull('ended_at')
            ->where(function ($query) use ($now) {
                $query
                    ->where(function ($pendingQuery) use ($now) {
                        $pendingQuery
                            ->where('status', 'pending')
                            ->where(function ($expiryQuery) use ($now) {
                                $expiryQuery
                                    ->where('expires_at', '>', $now)
                                    ->orWhere(function ($leaseQuery) use ($now) {
                                        $leaseQuery
                                            ->whereNull('expires_at')
                                            ->whereNotNull('provisioning_expires_at')
                                            ->where('provisioning_expires_at', '>', $now);
                                    });
                            });
                    })
                    ->orWhere(function ($activeQuery) use ($now) {
                        $activeQuery
                            ->where('status', 'active')
                            ->whereNotNull('expires_at')
                            ->where('expires_at', '>', $now);
                    });
            })
            ->latest('id')
            ->first();
    }

    /**
     * One subscription entitlement belongs to exactly one physical device.
     * Historical sessions for the same MAC allow that device to reconnect,
     * but a different MAC must never inherit the entitlement.
     */
    private function assertDeviceLimit(
        Subscription $subscription,
        string $clientMac
    ): void {
        $hasAnotherRegisteredDevice = $subscription->wifiSessions()
            ->whereNotNull('client_mac')
            ->where('client_mac', '!=', $clientMac)
            ->exists();

        if ($hasAnotherRegisteredDevice) {
            throw new InvalidArgumentException(
                'The subscription has reached its device limit.'
            );
        }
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
