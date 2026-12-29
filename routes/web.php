<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Portal\HotspotController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\WifiNetworkController;
use App\Http\Controllers\Admin\QrCodeController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\PermissionController;
use App\Http\Controllers\Admin\PlatformSettingController;
use App\Http\Controllers\Admin\EmailConfigurationController;
use App\Http\Controllers\Admin\HardwareDashboardController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\DeviceAssetController;
use App\Http\Controllers\Admin\NetworkConnectionController;
use App\Http\Controllers\Admin\OrganizationController;
use App\Http\Controllers\Admin\SiteController;
use App\Http\Controllers\Admin\AdvertisementController;
use App\Http\Controllers\Admin\SaasPlanController;
use App\Http\Controllers\Admin\OrganizationSubscriptionController;
use App\Http\Controllers\Admin\SaasPaymentController;
use App\Http\Controllers\Admin\FastLipaCollectionController;
use App\Http\Controllers\Admin\CaptivePortalSessionController;
use App\Http\Controllers\Admin\VoucherBatchController;
use App\Http\Controllers\VoucherPrintController;
use App\Http\Controllers\Admin\VoucherAgentController;
use App\Http\Controllers\Admin\VoucherAgentPurchaseController;
use App\Http\Controllers\Admin\VoucherReportController;
use App\Http\Controllers\Admin\VoucherDashboardController;
use App\Http\Controllers\Agent\VoucherAgentDashboardController;
use App\Http\Controllers\Admin\ReportsController;
use App\Http\Controllers\PublicAdvertisementController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Organization;
use App\Models\Site;
use App\Models\SaasPlan;
use App\Models\Customer;
use Inertia\Inertia;

// Route::get('/', function () {
//     return Inertia::render('Welcome', [
//         'canLogin' => Route::has('login'),
//         'canRegister' => Route::has('register'),
//         'laravelVersion' => Application::VERSION,
//         'phpVersion' => PHP_VERSION,
//     ]);
// });

/*
|--------------------------------------------------------------------------
| Public Welcome Page
|--------------------------------------------------------------------------
*/

Route::get('/', function () {
    $saasPlans = SaasPlan::query()
        ->where('is_active', true)
        ->orderBy('price_monthly')
        ->get([
            'id',
            'name',
            'code',
            'description',
            'price_monthly',
            'price_annual',
            'currency',
            'max_sites',
            'max_users',
            'max_devices',
            'features',
        ]);

    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,

        'platformStats' => [
            'organizations' => Organization::count(),
            'sites' => Site::count(),
            'customers' => Customer::count(),
        ],

        'saasPlans' => $saasPlans,
    ]);
});

//Dshboard

Route::get('/dashboard', function (Request $request) {
    $user = $request->user();

    $isSuperAdmin = $user->hasRole('super_admin');

    /*
    |--------------------------------------------------------------------------
    | Accessible Organizations
    |--------------------------------------------------------------------------
    */

    $organizationsQuery = Organization::query();

    if (!$isSuperAdmin) {
        $organizationsQuery->where(function ($query) use ($user) {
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

    $organizationIds = $organizationsQuery
        ->pluck('id')
        ->all();

    $organizationsCount = count($organizationIds);

    /*
    |--------------------------------------------------------------------------
    | Accessible Sites
    |--------------------------------------------------------------------------
    */

    $sitesQuery = Site::query();

    if (!$isSuperAdmin) {
        $sitesQuery->where(function ($query) use ($user, $organizationIds) {
            $query->whereIn('organization_id', $organizationIds)
                ->orWhereHas('users', function ($members) use ($user) {
                    $members->where('users.id', $user->id)
                        ->where('site_user.status', 'active');
                });
        });
    }

    $siteIds = $sitesQuery->pluck('id')->all();

    $sitesCount = count($siteIds);

    /*
    |--------------------------------------------------------------------------
    | Platform Users
    |--------------------------------------------------------------------------
    */

    if ($isSuperAdmin) {
        $platformUsersCount = DB::table('users')->count();
    } else {
        $platformUsersCount = DB::table('users')
            ->where(function ($query) use ($user, $organizationIds, $siteIds) {
                // Include the currently authenticated user.
                $query->where('users.id', $user->id);

                // Users belonging to accessible organizations.
                if (!empty($organizationIds)) {
                    $query->orWhereExists(function ($subquery) use ($organizationIds) {
                        $subquery->select(DB::raw(1))
                            ->from('organization_user')
                            ->whereColumn('organization_user.user_id', 'users.id')
                            ->whereIn('organization_user.organization_id', $organizationIds)
                            ->where('organization_user.status', 'active');
                    });
                }

                // Users assigned directly to accessible sites.
                if (!empty($siteIds)) {
                    $query->orWhereExists(function ($subquery) use ($siteIds) {
                        $subquery->select(DB::raw(1))
                            ->from('site_user')
                            ->whereColumn('site_user.user_id', 'users.id')
                            ->whereIn('site_user.site_id', $siteIds)
                            ->where('site_user.status', 'active');
                    });
                }
            })
            ->distinct()
            ->count('users.id');
    }

    /*
    |--------------------------------------------------------------------------
    | SaaS Revenue
    |--------------------------------------------------------------------------
    */

    $settings = $request->attributes->get('platform_settings', []);
    $currency = $settings['currency'] ?? 'TZS';

    $saasRevenueQuery = DB::table('saas_payments')
        ->join(
            'organization_subscriptions',
            'organization_subscriptions.id',
            '=',
            'saas_payments.organization_subscription_id'
        )
        ->where('saas_payments.status', 'successful')
        ->where('saas_payments.currency', $currency);

    if (!$isSuperAdmin) {
        $saasRevenueQuery->whereIn(
            'organization_subscriptions.organization_id',
            $organizationIds
        );
    }

    $saasRevenue = (float) $saasRevenueQuery
        ->sum('saas_payments.amount');

    /*
    |--------------------------------------------------------------------------
    | Dashboard Response
    |--------------------------------------------------------------------------
    */

    return Inertia::render('Dashboard', [
        'dashboardStats' => [
            'organizations' => $organizationsCount,
            'sites' => $sitesCount,
            'platformUsers' => $platformUsersCount,
            'saasRevenue' => $saasRevenue,
            'currency' => $currency,
        ],
    ]);
})->middleware(['auth', 'verified'])->name('dashboard');


Route::middleware('auth')->group(function () {

    Route::resource('packages', PackageController::class)
    ->except(['show'])
    ->middleware('verified');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::resource('wifi-networks', WifiNetworkController::class)
    ->except(['show'])
    ->middleware('verified');
});

/*
|--------------------------------------------------------------------------
| QR Code Management
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('qr-codes')
    ->name('admin.qr-codes.')
    ->group(function () {

        Route::get('/', [QrCodeController::class, 'index'])
            ->middleware('permission:platform.qr_codes.view')
            ->name('index');

        Route::post('/sites/{site}/generate', [
            QrCodeController::class,
            'generate',
        ])
            ->middleware('permission:platform.qr_codes.manage')
            ->name('generate');

        Route::get('/{qrCode}/image', [
            QrCodeController::class,
            'image',
        ])
            ->middleware('permission:platform.qr_codes.view')
            ->name('image');

        Route::get('/{qrCode}/download', [
            QrCodeController::class,
            'download',
        ])
            ->middleware('permission:platform.qr_codes.view')
            ->name('download');
    });


/*
|--------------------------------------------------------------------------
| User Management
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('users')
    ->name('users.')
    ->group(function () {

        Route::get('/', [UserController::class, 'index'])
            ->name('index');

        Route::get('/{user}', [UserController::class, 'show'])
            ->name('show');

        Route::post('/{user}/verify-email', [UserController::class, 'verifyEmail'])
    ->name('verify-email');

        Route::put('/{user}', [UserController::class, 'update'])
            ->middleware('permission:platform.users.manage')
            ->name('update');
    });
    

    /*
|--------------------------------------------------------------------------
| Role Management
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('roles')
    ->name('roles.')
    ->controller(RoleController::class)
    ->group(function () {

        Route::get('/', 'index')->name('index');

        Route::get('/create', 'create')->name('create');

        Route::post('/', 'store')->name('store');

        Route::get('/{role}/edit', 'edit')->name('edit');

        Route::put('/{role}', 'update')->name('update');

        Route::delete('/{role}', 'destroy')->name('destroy');
    });

    /*
|--------------------------------------------------------------------------
| Permission Management
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('permissions')
    ->name('permissions.')
    ->controller(PermissionController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
    });

    
    /*
|--------------------------------------------------------------------------
| Platform Settings
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('settings')
    ->name('settings.')
    ->controller(PlatformSettingController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::put('/', 'update')->name('update');
    });


    /*
|--------------------------------------------------------------------------
| Email Configuration
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('settings/email')
    ->name('settings.email.')
    ->controller(EmailConfigurationController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::put('/', 'update')->name('update');
        Route::post('/test', 'test')->name('test');
    });
    
/*

|--------------------------------------------------------------------------
| Customer Captive Portal
|--------------------------------------------------------------------------
*/

Route::prefix('portal')
    ->name('portal.')
    ->group(function () {

        Route::get('/{site:slug}', [HotspotController::class, 'show'])
            ->name('show');

        Route::get('/{site:slug}/context/{contextToken}/status', [
            HotspotController::class,
            'mikrotikIdentityStatus',
        ])
            ->middleware('throttle:60,1')
            ->whereUuid('contextToken')
            ->name('context.status');

        Route::get('/{site:slug}/notifications', [
            \App\Http\Controllers\Portal\PortalNotificationController::class,
            'index',
        ])->name('notifications.index');

        Route::post('/{site:slug}/notifications/dismiss', [
            \App\Http\Controllers\Portal\PortalNotificationController::class,
            'dismiss',
        ])->middleware('throttle:30,1')->name('notifications.dismiss');

        Route::post('/{site:slug}/checkout', [
            \App\Http\Controllers\Portal\PaymentController::class,
            'checkout'
        ])
            ->middleware('throttle:portal-checkout')
            ->name('checkout');

        Route::post('/{site:slug}/redeem-voucher', [
    \App\Http\Controllers\Portal\VoucherController::class,
    'redeem',
])
    ->middleware('throttle:portal-voucher')
    ->name('voucher.redeem');
    
        Route::post('/{site:slug}/payment/{reference}/recover', [
            \App\Http\Controllers\Portal\PaymentController::class,
            'recoverFastLipa',
        ])
            ->middleware('throttle:5,1')
            ->name('payment.recover');

        Route::get('/{site:slug}/payment/{reference}', [
            \App\Http\Controllers\Portal\PaymentController::class,
            'pending'
        ])
            ->name('payment.pending');
    });




/*
|--------------------------------------------------------------------------
| Hardware Management
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth',
    'verified',
    'permission:hardware.dashboard.view',
])
    ->prefix('hardware')
    ->name('hardware.')
    ->controller(HardwareDashboardController::class)
    ->group(function () {
        Route::get('/', 'index')->name('dashboard');

    });


/*
|--------------------------------------------------------------------------
| Hardware Device Asset Tracking
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('hardware/assets')
    ->name('hardware.assets.')
    ->controller(DeviceAssetController::class)
    ->group(function () {
        Route::get('/', 'index')
            ->middleware('permission:hardware.inventory.view')
            ->name('index');

        Route::get('/create', 'create')
            ->middleware('permission:hardware.inventory.manage')
            ->name('create');

        Route::post('/', 'store')
            ->middleware('permission:hardware.inventory.manage')
            ->name('store');
    });


/*
|--------------------------------------------------------------------------
| Hardware Products Catalogue
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('hardware/products')
    ->name('hardware.products.')
    ->controller(ProductController::class)
    ->group(function () {
        Route::get('/', 'index')
            ->middleware('permission:hardware.products.view')
            ->name('index');

        Route::get('/create', 'create')
            ->middleware('permission:hardware.products.manage')
            ->name('create');

        Route::post('/', 'store')
            ->middleware('permission:hardware.products.manage')
            ->name('store');

        Route::get('/{product}/edit', 'edit')
            ->middleware('permission:hardware.products.manage')
            ->name('edit');

        Route::put('/{product}', 'update')
            ->middleware('permission:hardware.products.manage')
            ->name('update');

        Route::delete('/{product}', 'destroy')
            ->middleware('permission:hardware.products.manage')
            ->name('destroy');
    });


    Route::middleware(['auth', 'verified', 'permission:network.management.view'])
    ->get('/network-technologies', [NetworkConnectionController::class, 'technologiesIndex'])
    ->name('network-technologies');

    Route::middleware(['auth', 'verified', 'permission:network.management.view'])
    ->get('/network-integrations/mikrotik', [NetworkConnectionController::class, 'mikrotikIndex'])
    ->name('network-integrations.mikrotik');

Route::middleware(['auth', 'verified', 'permission:network.management.view'])
    ->get('/network-management/routeros-agent', [\App\Http\Controllers\Admin\NetworkOperationsController::class, 'routerOsAgent'])
    ->name('network-operations.routeros-agent');

Route::middleware(['auth', 'verified', 'permission:network.management.view'])
    ->get('/network-management/hotspot', [\App\Http\Controllers\Admin\NetworkOperationsController::class, 'hotspot'])
    ->name('network-operations.hotspot');

Route::middleware(['auth', 'verified', 'permission:network.management.view'])
    ->get('/network-management/sms', [\App\Http\Controllers\Admin\NetworkOperationsController::class, 'sms'])
    ->name('network-operations.sms');

Route::middleware(['auth', 'verified', 'permission:network.management.view'])
    ->get('/network-management/online-users', [\App\Http\Controllers\Admin\NetworkOperationsController::class, 'onlineUsers'])
    ->name('network-operations.online-users');


/*
|--------------------------------------------------------------------------
| Network Connection Monitor
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth',
    'verified',
])
    ->prefix('network-connections')
    ->name('network-connections.')
    ->controller(NetworkConnectionController::class)
    ->group(function () {

        Route::get('/', 'index')
            ->middleware('permission:network.management.view')
            ->name('index');

            //Mikrotik
            Route::post('/mikrotik', 'registerMikrotik')
        ->middleware([
            'permission:network.devices.manage',
            'throttle:5,1',
        ])
        ->name('mikrotik.register');

        Route::post('/mikrotik/{integration}/token', 'regenerateMikrotikToken')
            ->middleware([
                'permission:network.devices.manage',
                'throttle:3,1',
            ])
            ->whereNumber('integration')
            ->name('mikrotik.token.regenerate');


        Route::post('/mikrotik/{integration}/sessions/{session}/disconnect', 'disconnectMikrotik')
            ->middleware([
                'permission:network.devices.manage',
                'throttle:20,1',
            ])
            ->whereNumber('integration')
            ->whereNumber('session')
            ->name('mikrotik.sessions.disconnect');

        Route::post('/{integration}/test', 'test')
            ->middleware([
                'permission:network.management.view',
                'throttle:5,1',
            ])
            ->name('test');

        Route::put('/{integration}/settings', 'updateOmadaSettings')
            ->middleware([
                'permission:network.credentials.manage',
                'throttle:5,1',
            ])
            ->name('settings.update');
    });

/*
|--------------------------------------------------------------------------
| Organization Management
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('organizations')
    ->name('organizations.')
    ->controller(OrganizationController::class)
    ->group(function () {
        Route::get('/', 'index')
            ->middleware('permission:platform.organizations.view')
            ->name('index');

        Route::get('/create', 'create')
            ->middleware('permission:platform.organizations.create')
            ->name('create');

        Route::post('/', 'store')
            ->middleware('permission:platform.organizations.create')
            ->name('store');

        Route::get('/{organization}/edit', 'edit')
            ->middleware('permission:platform.organizations.update')
            ->name('edit');

        Route::get('/{organization}', 'show')
            ->middleware('permission:platform.organizations.view')
            ->name('show');

        Route::put('/{organization}', 'update')
            ->middleware('permission:platform.organizations.update')
            ->name('update');
    });


/*
|--------------------------------------------------------------------------
| Site Management
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('sites')
    ->name('sites.')
    ->controller(SiteController::class)
    ->group(function () {
        Route::get('/', 'index')
            ->middleware('permission:platform.sites.view')
            ->name('index');

        Route::get('/create', 'create')
            ->middleware('permission:platform.sites.create')
            ->name('create');

        Route::post('/', 'store')
            ->middleware('permission:platform.sites.create')
            ->name('store');

        Route::get('/{site}/edit', 'edit')
            ->middleware('permission:platform.sites.update')
            ->name('edit');

        Route::get('/{site}', 'show')
            ->middleware('permission:platform.sites.view')
            ->name('show');

        Route::put('/{site}', 'update')
            ->middleware('permission:platform.sites.update')
            ->name('update');
    });


/*
|--------------------------------------------------------------------------
| SaaS Plans Management
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('saas-plans')
    ->name('saas-plans.')
    ->controller(SaasPlanController::class)
    ->group(function () {
        Route::get('/', 'index')
            ->middleware('permission:platform.saas_plans.view')
            ->name('index');

        Route::get('/create', 'create')
            ->middleware('permission:platform.saas_plans.manage')
            ->name('create');

        Route::post('/', 'store')
            ->middleware('permission:platform.saas_plans.manage')
            ->name('store');

        Route::get('/{saasPlan}/edit', 'edit')
            ->middleware('permission:platform.saas_plans.manage')
            ->name('edit');

        Route::get('/{saasPlan}', 'show')
            ->middleware('permission:platform.saas_plans.view')
            ->name('show');

        Route::put('/{saasPlan}', 'update')
            ->middleware('permission:platform.saas_plans.manage')
            ->name('update');
    });


    //Saas Plan SUbsrcriptions
    
/*
|--------------------------------------------------------------------------
| SaaS Subscriptions Management
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('subscriptions')
    ->name('subscriptions.')
    ->controller(OrganizationSubscriptionController::class)
    ->group(function () {
        Route::get('/', 'index')
            ->middleware('permission:platform.subscriptions.view')
            ->name('index');

        Route::get('/create', 'create')
            ->middleware('permission:platform.subscriptions.manage')
            ->name('create');

        Route::post('/', 'store')
            ->middleware('permission:platform.subscriptions.manage')
            ->name('store');

        Route::get('/{subscription}/edit', 'edit')
            ->middleware('permission:platform.subscriptions.manage')
            ->name('edit');

        Route::get('/{subscription}', 'show')
            ->middleware('permission:platform.subscriptions.view')
            ->name('show');

        Route::put('/{subscription}', 'update')
            ->middleware('permission:platform.subscriptions.manage')
            ->name('update');
    });

    /*
|--------------------------------------------------------------------------
| SaaS Payment Management
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('saas-payments')
    ->name('saas-payments.')
    ->controller(SaasPaymentController::class)
    ->group(function () {
        Route::get('/', 'index')
            ->middleware('permission:platform.payments.view')
            ->name('index');

        Route::get('/{saasPayment}', 'show')
            ->whereNumber('saasPayment')
            ->middleware('permission:platform.payments.view')
            ->name('show');
    });

/*
|--------------------------------------------------------------------------
| FastLipa Collections
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('finance/fastlipa/collections')
    ->name('fastlipa.collections.')
    ->controller(FastLipaCollectionController::class)
    ->group(function () {
        Route::get('/', 'index')
            ->middleware('permission:platform.payments.view')
            ->name('index');
    });

/*
|--------------------------------------------------------------------------
| Captive Portal Session Monitoring
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('captive-portal-sessions')
    ->name('captive-portal-sessions.')
    ->controller(CaptivePortalSessionController::class)
    ->group(function () {

        Route::get('/', 'index')
            ->middleware('permission:network.management.view')
            ->name('index');

    });


/*
|--------------------------------------------------------------------------
| Voucher Batch Management
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('vouchers')
    ->name('vouchers.')
    ->group(function () {

        Route::get('/dashboard', [VoucherDashboardController::class, 'index'])
            ->middleware('role:super_admin')
            ->name('dashboard');

        Route::get('/batches', [VoucherBatchController::class, 'index'])
            ->middleware('permission:voucher.management.view')
            ->name('batches.index');

        Route::get('/batches/create', [VoucherBatchController::class, 'create'])
            ->middleware('permission:voucher.management.manage')
            ->name('batches.create');

        Route::post('/batches', [VoucherBatchController::class, 'store'])
            ->middleware('permission:voucher.management.manage')
            ->name('batches.store');

        Route::get('/batches/{batch}', [VoucherBatchController::class, 'show'])
            ->whereNumber('batch')
            ->middleware('permission:voucher.management.view')
            ->name('batches.show');

        Route::get('/batches/{batch}/print', [VoucherPrintController::class, 'batch'])
            ->whereNumber('batch')
            ->middleware('permission:voucher.management.manage')
            ->name('batches.print');

        Route::patch('/batches/{batch}/close', [VoucherBatchController::class, 'close'])
            ->whereNumber('batch')
            ->middleware('permission:voucher.management.manage')
            ->name('batches.close');

        Route::get('/agents', [VoucherAgentController::class, 'index'])
            ->middleware('permission:voucher.agents.view')
            ->name('agents.index');

        Route::post('/agents', [VoucherAgentController::class, 'store'])
            ->middleware('permission:voucher.agents.manage')
            ->name('agents.store');

        Route::patch('/agents/{agent}', [VoucherAgentController::class, 'update'])
            ->whereNumber('agent')
            ->middleware('permission:voucher.agents.manage')
            ->name('agents.update');

        Route::get('/purchases', [VoucherAgentPurchaseController::class, 'index'])
            ->middleware('permission:voucher.agents.view')
            ->name('purchases.index');

        Route::post('/purchases/{purchase}/confirm', [
            VoucherAgentPurchaseController::class,
            'confirm',
        ])
            ->whereNumber('purchase')
            ->middleware('permission:voucher.agents.manage')
            ->name('purchases.confirm');

        Route::post('/purchases/{purchase}/cancel', [
            VoucherAgentPurchaseController::class,
            'cancel',
        ])
            ->whereNumber('purchase')
            ->middleware('permission:voucher.agents.manage')
            ->name('purchases.cancel');

        Route::get('/reports', [VoucherReportController::class, 'index'])
            ->middleware('permission:voucher.reports.view')
            ->name('reports.index');
    });


/*
|--------------------------------------------------------------------------
| Advertisement Management
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('advertisements')
    ->name('advertisements.')
    ->controller(AdvertisementController::class)
    ->group(function () {

        Route::get('/', 'index')
            ->middleware('permission:advertising.view')
            ->name('index');

        Route::get('/create', 'create')
            ->middleware('permission:advertising.submit')
            ->name('create');

        Route::post('/', 'store')
            ->middleware('permission:advertising.submit')
            ->name('store');

        Route::get('/{advertisement}/edit', 'edit')
            ->whereNumber('advertisement')
            ->middleware('permission:advertising.manage')
            ->name('edit');

        Route::put('/{advertisement}', 'update')
            ->whereNumber('advertisement')
            ->middleware('permission:advertising.manage')
            ->name('update');

        Route::post('/{advertisement}/assign', 'assign')
            ->whereNumber('advertisement')
            ->middleware('permission:advertising.manage')
            ->name('assign');

        Route::post('/{advertisement}/review', 'review')
            ->whereNumber('advertisement')
            ->middleware('permission:advertising.review')
            ->name('review');

        Route::post('/{advertisement}/approve', 'approve')
            ->whereNumber('advertisement')
            ->middleware('permission:advertising.approve')
            ->name('approve');

        Route::post('/{advertisement}/publish', 'publish')
            ->whereNumber('advertisement')
            ->middleware('permission:advertising.publish')
            ->name('publish');

        Route::post('/{advertisement}/reject', 'reject')
            ->whereNumber('advertisement')
            ->middleware('permission:advertising.review')
            ->name('reject');

        Route::post('/{advertisement}/deactivate', 'deactivate')
            ->whereNumber('advertisement')
            ->middleware('permission:advertising.publish')
            ->name('deactivate');

    });


/*
|--------------------------------------------------------------------------
| Voucher Agent Portal
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth',
    'verified',
    'permission:voucher.agent.dashboard',
])
    ->prefix('voucher-agent')
    ->name('voucher-agent.')
    ->controller(VoucherAgentDashboardController::class)
    ->group(function () {

        Route::get('/', 'index')->name('dashboard');

        Route::get('/print', [VoucherPrintController::class, 'agent'])
            ->name('print');

        Route::get('/batches', 'availableBatches')
            ->name('batches');

        Route::post('/purchases', 'requestPurchase')
            ->middleware('throttle:10,1')
            ->name('purchases.store');
    });

/*
|--------------------------------------------------------------------------
| Customer Management
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])
    ->prefix('customers')
    ->name('customers.')
    ->controller(\App\Http\Controllers\Admin\CustomerController::class)
    ->group(function () {
        Route::get('/', 'index')
            ->middleware('permission:platform.customers.view')
            ->name('index');

        Route::get('/{customer}', 'show')
            ->middleware('permission:platform.customers.view')
            ->name('show');

        Route::put('/{customer}', 'update')
            ->middleware('permission:platform.customers.manage')
            ->name('update');
    });

    //Report Controller
Route::get('/reports', [ReportsController::class, 'index'])
    ->middleware(['auth', 'verified', 'permission:platform.reports.view'])
    ->name('reports.index');

/*
|--------------------------------------------------------------------------
| Public Advertisement Applications
|--------------------------------------------------------------------------
*/

Route::middleware('throttle:5,1')
    ->prefix('advertise')
    ->name('advertisements.public.')
    ->controller(PublicAdvertisementController::class)
    ->group(function () {
        Route::get('/', 'create')
            ->name('create');

        Route::post('/', 'store')
            ->name('store');
    });

require __DIR__.'/auth.php';
