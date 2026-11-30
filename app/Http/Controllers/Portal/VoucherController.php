<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\Vouchers\VoucherRedemptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class VoucherController extends Controller
{
    public function redeem(
        Request $request,
        Site $site,
        VoucherRedemptionService $redemptionService
    ): RedirectResponse {
        abort_if(
            $site->status !== 'active' ||
            $site->organization?->status !== 'active',
            404
        );

        $validated = $request->validate([
            'voucher_code' => [
                'required',
                'string',
                'max:40',
            ],
            'phone' => [
                'required',
                'string',
                'max:30',
            ],
        ]);

        $result = $redemptionService->redeem(
            $site,
            $validated['voucher_code'],
            $validated['phone']
        );

        /*
         * Keep the original access token server-side.
         * Never expose it in the URL or Inertia response.
         */
        $request->session()->put(
            "subscription_access_tokens.{$site->id}.voucher.{$result['subscription']->reference}",
            $result['access_token']
        );

        return back()->with(
            'success',
            'Voucher imekubaliwa na kifurushi chako kimeanzishwa. Unaweza kuendelea kulingana na utaratibu wa mtandao wa eneo hili.'
        );
    }
}
