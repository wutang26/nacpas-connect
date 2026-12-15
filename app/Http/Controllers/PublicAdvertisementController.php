<?php

namespace App\Http\Controllers;

use App\Models\Advertisement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class PublicAdvertisementController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('PublicAdvertisements/Create');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'advertiser_name' => [
                'required',
                'string',
                'max:150',
            ],
            'business_name' => [
                'nullable',
                'string',
                'max:150',
            ],
            'contact_name' => [
                'nullable',
                'string',
                'max:150',
            ],
            'contact_email' => [
                'nullable',
                'required_without:contact_phone',
                'email',
                'max:150',
            ],
            'contact_phone' => [
                'nullable',
                'required_without:contact_email',
                'string',
                'max:30',
            ],
            'title' => [
                'required',
                'string',
                'max:150',
            ],
            'message' => [
                'required',
                'string',
                'max:500',
            ],
            'image' => [
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],
            'logo' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
            ],
            'image_alt' => [
                'nullable',
                'string',
                'max:180',
            ],
            'cta_text' => [
                'nullable',
                'string',
                'max:50',
            ],
            'destination_url' => [
                'nullable',
                'url',
                'max:2048',
                'regex:/^https:\/\/.+/i',
            ],
        ]);

        $storedFiles = [];

        try {
            $imageOptimizer = app(\App\Services\AdvertisementImageOptimizer::class);

            $imagePath = $imageOptimizer->store(
                $request->file('image'),
                'nacpasi/advertisements',
                1280,
                80
            );

            if (!$imagePath) {
                throw new \RuntimeException(
                    'Advertisement image could not be stored.'
                );
            }

            $storedFiles[] = $imagePath;

            $logoPath = null;

            if ($request->hasFile('logo')) {
                $logoPath = $imageOptimizer->store(
                    $request->file('logo'),
                    'nacpasi/advertisements/logos',
                    512,
                    82
                );

                if (!$logoPath) {
                    throw new \RuntimeException(
                        'Advertisement logo could not be stored.'
                    );
                }

                $storedFiles[] = $logoPath;
            }

            DB::transaction(function () use (
                $validated,
                $imagePath,
                $logoPath
            ) {
                Advertisement::create([
                    // Public submissions are not assigned
                    // to an organization or site yet.
                    'organization_id' => null,
                    'site_id' => null,

                    'advertiser_name' => $validated['advertiser_name'],
                    'business_name' => $validated['business_name'] ?? null,
                    'contact_name' => $validated['contact_name'] ?? null,
                    'contact_email' => $validated['contact_email'] ?? null,
                    'contact_phone' => $validated['contact_phone'] ?? null,

                    'title' => $validated['title'],
                    'message' => $validated['message'],
                    'image_path' => $imagePath,
                    'logo_path' => $logoPath,
                    'image_alt' => $validated['image_alt'] ?? null,
                    'cta_text' => $validated['cta_text'] ?? null,
                    'destination_url' => $validated['destination_url'] ?? null,

                    'status' => Advertisement::STATUS_SUBMITTED,
                    'is_active' => false,

                    // No authenticated submitter for public requests.
                    'submitted_by' => null,
                    'submitted_at' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            foreach ($storedFiles as $path) {
                Storage::disk('public')->delete($path);
            }

            report($exception);

            throw ValidationException::withMessages([
                'advertisement' =>
                    'Ombi halikufanikiwa kuhifadhiwa. Tafadhali jaribu tena.',
            ]);
        }

        return redirect()
            ->route('advertisements.public.create')
            ->with(
                'success',
                'Ombi lako limepokelewa. Timu ya NACPASI italikagua kabla ya kuchapishwa.'
            );
    }
}
