<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Advertisement;
use App\Models\Organization;
use App\Models\Site;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AdvertisementController extends Controller
{
    private function isSuperAdmin(Request $request): bool
    {
        return $request->user()?->hasRole('super_admin') ?? false;
    }

    public function assign(
        Request $request,
        Advertisement $advertisement
    ): RedirectResponse {
        abort_unless(
            $this->isSuperAdmin($request),
            403,
            'Super Admin pekee ndiye anayeruhusiwa kuassign maombi ya matangazo.'
        );

        $validated = $request->validate([
            'organization_id' => [
                'required',
                'integer',
                'exists:organizations,id',
            ],
            'site_id' => [
                'nullable',
                'integer',
                'exists:sites,id',
            ],
        ]);

        $organization = Organization::query()
            ->whereKey($validated['organization_id'])
            ->where('status', 'active')
            ->firstOrFail();

        $siteId = null;

        if (!empty($validated['site_id'])) {
            $site = Site::query()
                ->whereKey($validated['site_id'])
                ->where('organization_id', $organization->id)
                ->where('status', 'active')
                ->firstOrFail();

            $siteId = $site->id;
        }

        DB::transaction(function () use (
            $advertisement,
            $organization,
            $siteId
        ) {
            $lockedAdvertisement = Advertisement::query()
                ->whereKey($advertisement->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $lockedAdvertisement->organization_id === null
                    && $lockedAdvertisement->site_id === null,
                409,
                'Tangazo hili tayari limeassigniwa.'
            );

            abort_unless(
                $lockedAdvertisement->status === Advertisement::STATUS_SUBMITTED
                    && !$lockedAdvertisement->is_active,
                422,
                'Tangazo hili haliko katika hali inayoruhusu assignment.'
            );

            $lockedAdvertisement->update([
                'organization_id' => $organization->id,
                'site_id' => $siteId,
            ]);
        });

        return back()->with(
            'success',
            'Tangazo limeassigniwa kwenye organization na site iliyochaguliwa.'
        );
    }

    private function manageableOrganizations(Request $request)
    {
        $user = $request->user();

        if ($user->hasRole('super_admin')) {
            return Organization::query();
        }

        if (!$user->hasRole('organization_manager')) {
            return Organization::query()->whereRaw('1 = 0');
        }

        return Organization::query()
            ->where(function ($query) use ($user) {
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

    private function manageableSites(Request $request)
    {
        $user = $request->user();

        if ($user->hasRole('super_admin')) {
            return Site::query();
        }

        if ($user->hasRole('site_manager')) {
            return Site::query()
                ->whereHas('users', function ($members) use ($user) {
                    $members->where('users.id', $user->id)
                        ->where('site_user.status', 'active')
                        ->whereIn('site_user.role', [
                            'owner',
                            'manager',
                        ]);
                });
        }

        if ($user->hasRole('organization_manager')) {
            $organizationIds = $this->manageableOrganizations($request)
                ->select('id');

            return Site::query()
                ->whereIn('organization_id', $organizationIds);
        }

        return Site::query()->whereRaw('1 = 0');
    }

    private function visibleAdvertisements(Request $request)
    {
        $user = $request->user();

        if ($user->hasRole('super_admin')) {
            return Advertisement::query();
        }

        if ($user->hasRole('site_manager')) {
            $siteIds = $this->manageableSites($request)
                ->select('sites.id');

            return Advertisement::query()
                ->whereIn('site_id', $siteIds);
        }

        if ($user->hasRole('organization_manager')) {
            $organizationIds = $this->manageableOrganizations($request)
                ->select('id');

            return Advertisement::query()
                ->whereIn('organization_id', $organizationIds);
        }

        return Advertisement::query()->whereRaw('1 = 0');
    }

    private function manageableAdvertisement(
        Request $request,
        Advertisement $advertisement
    ): Advertisement {
        $user = $request->user();

        if ($user->hasRole('super_admin')) {
            return $advertisement;
        }

        if ($user->hasRole('site_manager')) {
            abort_unless(
                $advertisement->site_id !== null
                    && $this->manageableSites($request)
                        ->whereKey($advertisement->site_id)
                        ->exists(),
                404
            );

            return $advertisement;
        }

        if ($user->hasRole('organization_manager')) {
            abort_unless(
                $advertisement->organization_id !== null
                    && $this->manageableOrganizations($request)
                        ->whereKey($advertisement->organization_id)
                        ->exists(),
                404
            );

            return $advertisement;
        }

        abort(404);
    }

    public function index(Request $request): Response
    {
        $base = $this->visibleAdvertisements($request);

        $advertisements = (clone $base)
            ->with([
                'organization:id,name',
                'site:id,name',
                'submitter:id,name',
            ])
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = trim($request->string('q')->toString());

                $query->where(function ($search) use ($term) {
                    $search->where('title', 'like', "%{$term}%")
                        ->orWhere('advertiser_name', 'like', "%{$term}%")
                        ->orWhere('business_name', 'like', "%{$term}%");
                });
            })
            ->when($request->filled('status'), fn ($query) =>
                $query->where('status', $request->input('status'))
            )
            ->when($request->filled('organization_id'), fn ($query) =>
                $query->where(
                    'organization_id',
                    $request->integer('organization_id')
                )
            )
            ->latest()
            ->paginate(15)
            ->withQueryString()
            ->through(function ($advertisement) {
                $advertisement->image_url = $advertisement->image_path
                    ? Storage::disk('public')->url($advertisement->image_path)
                    : null;

                $advertisement->logo_url = $advertisement->logo_path
                    ? Storage::disk('public')->url($advertisement->logo_path)
                    : null;

                return $advertisement;
            });

        return Inertia::render('Advertisements/Index', [
            'advertisements' => $advertisements,
            'filters' => $request->only([
                'q',
                'status',
                'organization_id',
            ]),
            'organizations' => $this->manageableOrganizations($request)
                ->orderBy('name')
                ->get(['id', 'name']),
            'sites' => $this->manageableSites($request)
                ->where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'organization_id', 'name']),
            'statistics' => [
                'total' => (clone $base)->count(),
                'submitted' => (clone $base)
                    ->where('status', 'submitted')->count(),
                'under_review' => (clone $base)
                    ->where('status', 'under_review')->count(),
                'approved' => (clone $base)
                    ->where('status', 'approved')->count(),
                'published' => (clone $base)
                    ->where('status', 'published')
                    ->where('is_active', true)
                    ->count(),
                'rejected' => (clone $base)
                    ->where('status', 'rejected')->count(),
                'unassigned' => $this->isSuperAdmin($request)
                    ? (clone $base)
                        ->whereNull('organization_id')
                        ->whereNull('site_id')
                        ->where('status', Advertisement::STATUS_SUBMITTED)
                        ->count()
                    : 0,
            ],
            'permissions' => [
                'canSubmit' => $request->user()->can('advertising.submit'),
                'canReview' => $request->user()->can('advertising.review'),
                'canApprove' => $request->user()->can('advertising.approve'),
                'canPublish' => $request->user()->can('advertising.publish'),
                'canManage' => $request->user()->can('advertising.manage'),
                'canAssign' => $this->isSuperAdmin($request)
                    && $request->user()->can('advertising.manage'),
                'isSuperAdmin' => $this->isSuperAdmin($request),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        $organizations = $this->manageableOrganizations($request)
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['id', 'name']);

        $sites = $this->manageableSites($request)
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['id', 'organization_id', 'name']);

        abort_if(
            $organizations->isEmpty() && $sites->isEmpty(),
            403,
            'Hakuna organization au site active unayoweza kusimamia.'
        );

        return Inertia::render('Advertisements/Create', [
            'organizations' => $organizations,
            'sites' => $sites,
            'siteOnly' => !$this->isSuperAdmin($request)
                && $request->user()->hasRole('site_manager'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $siteManager = !$this->isSuperAdmin($request)
            && $request->user()->hasRole('site_manager');

        $validated = $request->validate([
            'organization_id' => [
                $siteManager ? 'nullable' : 'required',
                'integer',
                'exists:organizations,id',
            ],
            'site_id' => [
                $siteManager ? 'required' : 'nullable',
                'integer',
                'exists:sites,id',
            ],

            'advertiser_name' => ['required', 'string', 'max:150'],
            'business_name' => ['nullable', 'string', 'max:150'],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'contact_email' => ['nullable', 'email', 'max:150'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'title' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:500'],
            // 'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'images' => ['nullable', 'array', 'max:5'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'image_alt' => ['nullable', 'string', 'max:180'],
            'cta_text' => ['nullable', 'string', 'max:50'],
            'destination_url' => [
                'nullable',
                'url',
                'max:2048',
                'regex:/^https:\/\/.+/i',
            ],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        if ($siteManager) {
            // Derive organization from the manager's authorized site.
            $site = $this->manageableSites($request)
                ->whereKey($validated['site_id'])
                ->where('status', 'active')
                ->firstOrFail();

            $organization = Organization::query()
                ->whereKey($site->organization_id)
                ->where('status', 'active')
                ->firstOrFail();
        } else {
            $organization = $this->manageableOrganizations($request)
                ->whereKey($validated['organization_id'])
                ->where('status', 'active')
                ->firstOrFail();

            $site = null;

            if (!empty($validated['site_id'])) {
                $site = $this->manageableSites($request)
                    ->whereKey($validated['site_id'])
                    ->where('organization_id', $organization->id)
                    ->where('status', 'active')
                    ->firstOrFail();
            }
        }

        // $imagePath = $request->file('image')
        //     ? $request->file('image')->store('advertisements', 'public')
        //     : null;

                $imageOptimizer = app(\App\Services\AdvertisementImageOptimizer::class);

        $imagePaths = collect($request->file('images', []))
            ->map(fn ($image) => $imageOptimizer->store(
                $image,
                'nacpasi/advertisements',
                1280,
                80
            ))
            ->values()
            ->all();

        // Hifadhi picha ya kwanza pia kwenye field ya zamani
        // ili matangazo ya zamani yaendelee kuendana na mfumo.
        $imagePath = $imagePaths[0] ?? null;

        $logoPath = $request->file('logo')
            ? $imageOptimizer->store(
                $request->file('logo'),
                'nacpasi/advertisements/logos',
                512,
                82
            )
            : null;


        Advertisement::create([
    ...collect($validated)->except([
        'image',
        'images',
        'logo',
        'organization_id',
        'site_id',
    ])->all(),

    'organization_id' => $organization->id,
    'site_id' => $site?->id,

    'image_path' => $imagePath,
    'images' => $imagePaths,

    'logo_path' => $logoPath,

    'status' => Advertisement::STATUS_SUBMITTED,
    'is_active' => false,
    'submitted_by' => $request->user()->id,
    'submitted_at' => now(),
]);

        return redirect()
            ->route('advertisements.index')
            ->with('success', 'Tangazo limewasilishwa kwa ajili ya ukaguzi.');
    }

    public function review(
        Request $request,
        Advertisement $advertisement
    ): RedirectResponse {
        $this->manageableAdvertisement($request, $advertisement);

        abort_unless(
            $advertisement->status === Advertisement::STATUS_SUBMITTED,
            422,
            'Tangazo hili haliwezi kuanzishwa ukaguzi katika hatua yake ya sasa.'
        );

        $advertisement->update([
            'status' => Advertisement::STATUS_UNDER_REVIEW,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'review_notes' => $request->validate([
                'review_notes' => ['nullable', 'string', 'max:2000'],
            ])['review_notes'] ?? null,
        ]);

        return back()->with('success', 'Tangazo limehamishiwa kwenye ukaguzi.');
    }

    public function approve(
        Request $request,
        Advertisement $advertisement
    ): RedirectResponse {
        $this->manageableAdvertisement($request, $advertisement);

        abort_unless(
            $advertisement->status === Advertisement::STATUS_UNDER_REVIEW,
            422,
            'Tangazo lazima liwe kwenye ukaguzi kabla ya kuidhinishwa.'
        );

        $advertisement->update([
            'status' => Advertisement::STATUS_APPROVED,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'rejection_reason' => null,
        ]);

        return back()->with('success', 'Tangazo limeidhinishwa.');
    }

    public function publish(
        Request $request,
        Advertisement $advertisement
    ): RedirectResponse {
        $this->manageableAdvertisement($request, $advertisement);

        abort_unless(
            $advertisement->status === Advertisement::STATUS_APPROVED,
            422,
            'Tangazo lazima liidhinishwe kabla ya kuchapishwa.'
        );

        $advertisement->update([
            'status' => Advertisement::STATUS_PUBLISHED,
            'is_active' => true,
            'published_by' => $request->user()->id,
            'published_at' => now(),
        ]);

        return back()->with('success', 'Tangazo limechapishwa.');
    }

    public function reject(
        Request $request,
        Advertisement $advertisement
    ): RedirectResponse {
        $this->manageableAdvertisement($request, $advertisement);

        abort_unless(
            in_array($advertisement->status, [
                Advertisement::STATUS_SUBMITTED,
                Advertisement::STATUS_UNDER_REVIEW,
            ], true),
            422,
            'Tangazo hili haliwezi kukataliwa katika hatua yake ya sasa.'
        );

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:2000'],
        ]);

        $advertisement->update([
            'status' => Advertisement::STATUS_REJECTED,
            'is_active' => false,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'rejection_reason' => $validated['rejection_reason'],
        ]);

        return back()->with('success', 'Tangazo limekataliwa.');
    }

    public function deactivate(
        Request $request,
        Advertisement $advertisement
    ): RedirectResponse {
        $this->manageableAdvertisement($request, $advertisement);

        abort_unless(
            $advertisement->status === Advertisement::STATUS_PUBLISHED,
            422,
            'Ni tangazo lililochapishwa pekee linaloweza kusitishwa.'
        );

        $advertisement->update([
            'is_active' => false,
        ]);

        return back()->with('success', 'Tangazo limesitishwa.');
    }


public function edit(
    Request $request,
    Advertisement $advertisement
): Response {
    $this->manageableAdvertisement($request, $advertisement);

    $imagePaths = $advertisement->images ?: [];

    if (empty($imagePaths) && $advertisement->image_path) {
        $imagePaths = [$advertisement->image_path];
    }

    $images = collect($imagePaths)
        ->filter()
        ->map(fn ($path) => [
            'path' => $path,
            'url' => Storage::disk('public')->url($path),
        ])
        ->values();

    return Inertia::render('Advertisements/Create', [
        'organizations' => $this->manageableOrganizations($request)
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['id', 'name']),

        'sites' => $this->manageableSites($request)
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['id', 'organization_id', 'name']),

        'siteOnly' => !$this->isSuperAdmin($request)
            && $request->user()->hasRole('site_manager'),

        'advertisement' => [
            'id' => $advertisement->id,
            'organization_id' => $advertisement->organization_id,
            'site_id' => $advertisement->site_id,
            'organization_name' => Organization::query()
                ->whereKey($advertisement->organization_id)
                ->value('name'),
            'site_name' => $advertisement->site_id
                ? Site::query()->whereKey($advertisement->site_id)->value('name')
                : null,
            'advertiser_name' => $advertisement->advertiser_name,
            'business_name' => $advertisement->business_name,
            'contact_name' => $advertisement->contact_name,
            'contact_email' => $advertisement->contact_email,
            'contact_phone' => $advertisement->contact_phone,
            'title' => $advertisement->title,
            'message' => $advertisement->message,
            'image_alt' => $advertisement->image_alt,
            'cta_text' => $advertisement->cta_text,
            'destination_url' => $advertisement->destination_url,
            'starts_at' => $advertisement->starts_at?->format('Y-m-d\TH:i'),
            'ends_at' => $advertisement->ends_at?->format('Y-m-d\TH:i'),
            'images' => $images,
        ],
    ]);
}

public function update(
    Request $request,
    Advertisement $advertisement
): RedirectResponse {
    $this->manageableAdvertisement($request, $advertisement);

    $validated = $request->validate([
        'advertiser_name' => ['required', 'string', 'max:150'],
        'business_name' => ['nullable', 'string', 'max:150'],
        'contact_name' => ['nullable', 'string', 'max:150'],
        'contact_email' => ['nullable', 'email', 'max:150'],
        'contact_phone' => ['nullable', 'string', 'max:30'],
        'title' => ['required', 'string', 'max:150'],
        'message' => ['required', 'string', 'max:500'],
        'images' => ['nullable', 'array', 'max:5'],
        'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        'image_alt' => ['nullable', 'string', 'max:180'],
        'cta_text' => ['nullable', 'string', 'max:50'],
        'destination_url' => [
            'nullable',
            'url',
            'max:2048',
            'regex:/^https:\/\/.+/i',
        ],
        'starts_at' => ['nullable', 'date'],
        'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
    ]);

    $oldImagePaths = $advertisement->images ?: [];

    if (empty($oldImagePaths) && $advertisement->image_path) {
        $oldImagePaths = [$advertisement->image_path];
    }

    $newImagePaths = [];

    if ($request->hasFile('images')) {
        $imageOptimizer = app(
            \App\Services\AdvertisementImageOptimizer::class
        );

        $newImagePaths = collect($request->file('images'))
            ->map(fn ($image) => $imageOptimizer->store(
                $image,
                'nacpasi/advertisements',
                1280,
                80
            ))
            ->values()
            ->all();
    }

    $imagePaths = !empty($newImagePaths)
        ? $newImagePaths
        : $oldImagePaths;

    try {
        $advertisement->update([
            ...collect($validated)->except('images')->all(),

            'images' => $imagePaths,
            'image_path' => $imagePaths[0] ?? null,

            // Editing requires a fresh approval workflow.
            'status' => Advertisement::STATUS_SUBMITTED,
            'is_active' => false,

            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_notes' => null,
            'approved_by' => null,
            'approved_at' => null,
            'published_by' => null,
            'published_at' => null,
            'rejection_reason' => null,
        ]);
    } catch (\Throwable $exception) {
        foreach ($newImagePaths as $path) {
            Storage::disk('public')->delete($path);
        }

        throw $exception;
    }

    // Delete replaced images only after the database update succeeds.
    if (!empty($newImagePaths)) {
        $pathsToDelete = array_diff(
            $oldImagePaths,
            $newImagePaths
        );

        foreach ($pathsToDelete as $path) {
            Storage::disk('public')->delete($path);
        }
    }

    return redirect()
        ->route('advertisements.index')
        ->with(
            'success',
            'Tangazo limehaririwa na kurudishwa kwenye ukaguzi.'
        );
}

}
