<?php

namespace App\Services\Vouchers;

use App\Models\Customer;
use App\Models\Package;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VoucherRedemptionService
{
    public function redeem(
        Site $site,
        string $code,
        string $phone
    ): array {
        $canonicalCode = $this->normalizeCode($code);
        $phone = $this->normalizePhone($phone);

        $result = DB::transaction(function () use (
            $site,
            $canonicalCode,
            $phone
        ) {
            $lockedSite = Site::query()
                ->with('organization')
                ->lockForUpdate()
                ->find($site->id);

            if (
                ! $lockedSite ||
                $lockedSite->status !== 'active' ||
                $lockedSite->organization?->status !== 'active'
            ) {
                throw ValidationException::withMessages([
                    'voucher_code' => 'Huduma ya WiFi haipatikani kwa sasa.',
                ]);
            }


            /*
             * Lock order must match VoucherAgentPurchaseService:
             * batch -> purchase -> agent -> voucher.
             *
             * First read the voucher without a lock to discover its batch.
             * The batch lock serializes this redemption with purchase
             * confirmation and voucher allocation.
             */
            $voucherReference = Voucher::query()
                ->where('code_hash', hash('sha256', $canonicalCode))
                ->first();

            if (
                ! $voucherReference ||
                (int) $voucherReference->site_id !== (int) $lockedSite->id
            ) {
                throw ValidationException::withMessages([
                    'voucher_code' => 'Voucher si sahihi au si ya eneo hili.',
                ]);
            }

            $batch = \App\Models\VoucherBatch::query()
                ->whereKey($voucherReference->voucher_batch_id)
                ->lockForUpdate()
                ->first();

            if (
                ! $batch ||
                $batch->status !== 'active' ||
                (int) $batch->site_id !== (int) $lockedSite->id ||
                ($batch->expires_at && $batch->expires_at->lessThanOrEqualTo(now()))
            ) {
                throw ValidationException::withMessages([
                    'voucher_code' => 'Voucher hii imeisha muda au batch yake imefungwa.',
                ]);
            }

            // Re-read after obtaining the batch lock. Allocation cannot
            // change this voucher while this transaction holds that lock.
            $voucherSnapshot = Voucher::query()
                ->whereKey($voucherReference->id)
                ->first();

            if (! $voucherSnapshot) {
                throw ValidationException::withMessages([
                    'voucher_code' => 'Voucher haipatikani.',
                ]);
            }

            $purchase = null;
            $agent = null;

            if ($voucherSnapshot->status === 'assigned') {
                $purchase = $voucherSnapshot->agentPurchase()
                    ->lockForUpdate()
                    ->first();

                $agent = $voucherSnapshot->agent()
                    ->lockForUpdate()
                    ->first();
            }

            // Voucher is deliberately locked last.
            $voucher = Voucher::query()
                ->whereKey($voucherSnapshot->id)
                ->lockForUpdate()
                ->first();

            if (
                ! $voucher ||
                (int) $voucher->site_id !== (int) $lockedSite->id ||
                (int) $voucher->voucher_batch_id !== (int) $batch->id ||
                $voucher->status !== $voucherSnapshot->status ||
                $voucher->voucher_agent_id !== $voucherSnapshot->voucher_agent_id ||
                $voucher->voucher_agent_purchase_id !== $voucherSnapshot->voucher_agent_purchase_id
            ) {
                throw ValidationException::withMessages([
                    'voucher_code' =>
                        'Hali ya voucher imebadilika. Tafadhali jaribu tena.',
                ]);
            }

            if (! in_array($voucher->status, ['available', 'assigned'], true)) {
                throw ValidationException::withMessages([
                    'voucher_code' => 'Voucher hii imeshatumika au imefungwa.',
                ]);
            }

            if (
                $voucher->expires_at &&
                $voucher->expires_at->lessThanOrEqualTo(now())
            ) {
                throw ValidationException::withMessages([
                    'voucher_code' => 'Voucher hii imeisha muda.',
                ]);
            }

            if ($voucher->status === 'assigned') {
                if (
                    ! $purchase ||
                    ! $agent ||
                    $agent->status !== 'active' ||
                    $purchase->status !== 'paid' ||
                    ! $purchase->paid_at ||
                    (int) $purchase->voucher_agent_id !== (int) $agent->id ||
                    (int) $purchase->voucher_batch_id !== (int) $batch->id ||
                    (int) $purchase->site_id !== (int) $lockedSite->id
                ) {
                    throw ValidationException::withMessages([
                        'voucher_code' =>
                            'Voucher ya wakala haijathibitishwa kuwa imelipiwa.',
                    ]);
                }
            } elseif (
                $voucher->voucher_agent_id !== null ||
                $voucher->voucher_agent_purchase_id !== null
            ) {
                throw ValidationException::withMessages([
                    'voucher_code' => 'Taarifa za voucher hazilingani na hali yake.',
                ]);
            }

            $package = Package::query()
                ->whereKey($voucher->package_id)
                ->where('site_id', $lockedSite->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (
                ! $package ||
                (int) $batch->package_id !== (int) $package->id
            ) {
                throw ValidationException::withMessages([
                    'voucher_code' => 'Kifurushi cha voucher hakipatikani.',
                ]);
            }


            $customer = Customer::query()
                ->where('site_id', $lockedSite->id)
                ->where('phone', $phone)
                ->lockForUpdate()
                ->first();

            if (! $customer) {
                $customer = Customer::create([
                    'site_id' => $lockedSite->id,
                    'phone' => $phone,
                    'status' => 'active',
                ]);
            }

            if ($customer->status !== 'active') {
                throw ValidationException::withMessages([
                    'phone' => 'Namba hii ya simu imezuiwa kutumia huduma.',
                ]);
            }

            $now = now();
            $expiresAt = $now->copy()->addMinutes(
                (int) $package->duration_minutes
            );

            $deviceLimit = (int) $package->device_limit;

            if ($deviceLimit < 1) {
                throw ValidationException::withMessages([
                    'voucher_code' => 'Kifurushi kina device limit isiyo sahihi.',
                ]);
            }

            $accessToken = Str::random(64);

            $snapshot = [
                'package_id' => $package->id,
                'name' => $package->name,
                'description' => $package->description,
                'price' => (string) $voucher->retail_price,
                'currency' => $voucher->currency,
                'duration_minutes' => (int) $package->duration_minutes,
                'download_speed_kbps' => $package->download_speed_kbps,
                'upload_speed_kbps' => $package->upload_speed_kbps,
                'data_limit_bytes' => $package->data_limit_bytes,
                'device_limit' => $deviceLimit,
                'purchase_method' => 'voucher',
                'voucher_id' => $voucher->id,
            ];

            $subscription = Subscription::create([
                'site_id' => $lockedSite->id,
                'customer_id' => $customer->id,
                'package_id' => $package->id,
                'reference' => 'NCP-SUB-' . Str::upper(Str::random(16)),
                'package_name' => $package->name,
                'amount' => $voucher->retail_price,
                'duration_minutes' => $package->duration_minutes,
                'package_snapshot' => $snapshot,
                'access_token_hash' => hash('sha256', $accessToken),
                'status' => 'active',
                'starts_at' => $now,
                'expires_at' => $expiresAt,
                'activated_at' => $now,
            ]);


            VoucherRedemption::create([
                'voucher_id' => $voucher->id,
                'voucher_batch_id' => $batch->id,
                'site_id' => $lockedSite->id,
                'package_id' => $package->id,
                'voucher_agent_id' => $voucher->voucher_agent_id,
                'customer_id' => $customer->id,
                'subscription_id' => $subscription->id,
                'wifi_session_id' => null,
                'client_mac' => null,
                'client_ip' => null,
                'redeemed_at' => $now,
            ]);

            $voucher->update([
                'status' => 'redeemed',
                'redeemed_at' => $now,
            ]);


            return [
                'subscription' => $subscription,
                'access_token' => $accessToken,
            ];
        }, 3);

        return $result;
    }

    private function normalizeCode(string $code): string
    {
        $code = strtoupper(trim($code));
        $raw = preg_replace('/[\\s-]+/', '', $code);

        if (str_starts_with($raw, 'NCP')) {
            $raw = substr($raw, 3);
        }

        if (! preg_match('/^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]+$/', $raw)) {
            throw ValidationException::withMessages([
                'voucher_code' => 'Ingiza voucher code sahihi.',
            ]);
        }

        // New format: NCP + 8 random characters.
        if (strlen($raw) === 8) {
            return 'NCP' . $raw;
        }

        // Legacy format: 16 random characters, with or without NCP prefix.
        if (strlen($raw) === 16) {
            return 'NCP-' . implode('-', str_split($raw, 4));
        }

        throw ValidationException::withMessages([
            'voucher_code' => 'Ingiza voucher code sahihi.',
        ]);
    }

    private function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[\s\-()]/', '', trim($phone));

        if (str_starts_with($phone, '0')) {
            $phone = '+255' . substr($phone, 1);
        } elseif (str_starts_with($phone, '255')) {
            $phone = '+' . $phone;
        } elseif (preg_match('/^[67][0-9]{8}$/', $phone)) {
            $phone = '+255' . $phone;
        }

        if (! preg_match('/^\+255[67][0-9]{8}$/', $phone)) {
            throw ValidationException::withMessages([
                'phone' => 'Tafadhali ingiza namba sahihi ya simu ya Tanzania.',
            ]);
        }

        return $phone;
    }
}
