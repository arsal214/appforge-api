<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AppConfigController;
use App\Http\Controllers\Api\AppController;
use App\Http\Controllers\Api\AppUserController;
use App\Http\Controllers\Api\AppVersionController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BusinessProfileController;
use App\Http\Controllers\Api\CatalogueImportController;
use App\Http\Controllers\Api\CredentialController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\GeoController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\PaletteController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PublicConfigController;
use App\Http\Controllers\Api\PushCampaignController;
use App\Http\Controllers\Api\SiteEventController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\TemplateController;
use App\Http\Controllers\Api\TenantDataController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\WaitlistController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::middleware('throttle:20,1')->group(function () {
        Route::post('register', [AuthController::class, 'register']);
        Route::post('login', [AuthController::class, 'login']);

        Route::get('invites/{token}', [AuthController::class, 'invite']);
        Route::post('invites/{token}', [AuthController::class, 'acceptInvite']);

        Route::post('forgot-password', [PasswordResetController::class, 'forgot']);
        Route::post('reset-password', [PasswordResetController::class, 'reset']);
    });

    Route::middleware(['auth:sanctum', 'throttle:panel'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
    });
});

Route::get('templates', [TemplateController::class, 'index']);

Route::middleware('throttle:public-config')
    ->get('public/configs/{app}', [PublicConfigController::class, 'show']);

Route::middleware('throttle:public-devices')
    ->post('public/apps/{app}/devices', [DeviceController::class, 'store']);

Route::middleware('throttle:public-events')
    ->post('public/apps/{app}/events', [EventController::class, 'store']);

Route::middleware('throttle:public-orders')
    ->post('public/apps/{app}/orders', [OrderController::class, 'store']);

Route::middleware('throttle:public-geo')
    ->get('public/apps/{app}/geo', [GeoController::class, 'show']);

Route::middleware('throttle:public-accounts')->group(function () {
    Route::post('public/apps/{app}/users', [AppUserController::class, 'register']);
    Route::post('public/apps/{app}/sessions', [AppUserController::class, 'login']);
    Route::post('public/apps/{app}/password-resets', [AppUserController::class, 'forgot']);
    Route::post('public/apps/{app}/password-resets/confirm', [AppUserController::class, 'reset']);
    Route::get('public/apps/{app}/me', [AppUserController::class, 'me']);
    Route::patch('public/apps/{app}/me', [AppUserController::class, 'update']);
    Route::post('public/apps/{app}/me/photo', [AppUserController::class, 'storePhoto']);
    Route::delete('public/apps/{app}/me/photo', [AppUserController::class, 'destroyPhoto']);
    Route::delete('public/apps/{app}/me', [AppUserController::class, 'destroy']);
    Route::get('public/apps/{app}/me/orders', [AppUserController::class, 'orders']);
    Route::delete('public/apps/{app}/sessions/current', [AppUserController::class, 'logout']);
});

Route::middleware('throttle:public-waitlist')
    ->post('public/waitlist', [WaitlistController::class, 'store']);

Route::middleware('throttle:public-site-events')
    ->post('public/site-events', [SiteEventController::class, 'store']);

Route::middleware(['auth:sanctum', 'throttle:panel'])->group(function () {
    Route::get('apps', [AppController::class, 'index']);
    Route::get('apps/trashed', [AppController::class, 'trashed']);
    Route::post('apps', [AppController::class, 'store'])->middleware('allow:build');
    Route::get('apps/{app}', [AppController::class, 'show']);
    Route::patch('apps/{app}', [AppController::class, 'update'])->middleware('allow:build');
    Route::delete('apps/{app}', [AppController::class, 'destroy'])->middleware('allow:build');
    Route::post('apps/{app}/restore', [AppController::class, 'restore'])->middleware('allow:build');
    Route::delete('apps/{app}/permanently', [AppController::class, 'forceDestroy'])->middleware('allow:build');

    Route::get('apps/{app}/config', [AppConfigController::class, 'show']);
    Route::get('palettes', [PaletteController::class, 'index']);
    Route::put('palettes', [PaletteController::class, 'update'])->middleware('allow:build');
    Route::put('apps/{app}/config', [AppConfigController::class, 'update'])->middleware('allow:build');

    Route::get('apps/{app}/versions', [AppVersionController::class, 'index']);
    Route::post('apps/{app}/versions', [AppVersionController::class, 'store'])->middleware('allow:build');
    Route::post('apps/{app}/versions/{version}/restore', [AppVersionController::class, 'restore'])->middleware('allow:build');

    Route::middleware('allow:build')->group(function () {
        Route::get('apps/{app}/credentials', [CredentialController::class, 'index']);
        Route::put('apps/{app}/credentials/{type}', [CredentialController::class, 'store']);
        Route::delete('apps/{app}/credentials/{type}', [CredentialController::class, 'destroy']);

        Route::post('apps/{app}/catalogue/import', [CatalogueImportController::class, 'store'])
            ->middleware('throttle:catalogue-import');
    });

    Route::get('apps/{app}/push', [PushCampaignController::class, 'index']);
    Route::post('apps/{app}/push', [PushCampaignController::class, 'store'])->middleware('allow:build');
    Route::get('apps/{app}/push/audience', [PushCampaignController::class, 'audience']);
    Route::post('apps/{app}/push/{campaign}/send', [PushCampaignController::class, 'send'])->middleware('allow:build');
    Route::delete('apps/{app}/push/{campaign}', [PushCampaignController::class, 'destroy'])->middleware('allow:build');

    Route::get('apps/{app}/analytics', [AnalyticsController::class, 'show']);

    Route::get('apps/{app}/orders', [OrderController::class, 'index']);

    Route::post('apps/{app}/orders/test', [OrderController::class, 'storeTest'])
        ->middleware('allow:build');
    Route::delete('apps/{app}/orders/test', [OrderController::class, 'clearTests'])
        ->middleware('allow:build');

    Route::patch('apps/{app}/orders/{order}', [OrderController::class, 'update']);

    Route::get('uploads', [UploadController::class, 'index']);

    Route::post('uploads', [UploadController::class, 'store'])
        ->middleware(['throttle:60,1', 'allow:build']);

    Route::delete('uploads/{upload}', [UploadController::class, 'destroy'])
        ->middleware('allow:build');

    Route::get('profiles', [BusinessProfileController::class, 'index']);
    Route::get('profiles/{profile}', [BusinessProfileController::class, 'show']);
    Route::post('profiles', [BusinessProfileController::class, 'store'])->middleware('allow:build');
    Route::put('profiles/{profile}', [BusinessProfileController::class, 'update'])->middleware('allow:build');
    Route::delete('profiles/{profile}', [BusinessProfileController::class, 'destroy'])->middleware('allow:build');

    Route::patch('account', [AccountController::class, 'update']);

    // Slow on purpose: with a borrowed session this is a place to guess the
    // current password, six tries a minute at most.
    Route::put('account/password', [AccountController::class, 'password'])
        ->middleware('throttle:6,1');

    Route::middleware('allow:team')->group(function () {
        Route::get('team', [TeamController::class, 'index']);
        Route::post('team/invites', [TeamController::class, 'store']);
        Route::delete('team/invites/{invite}', [TeamController::class, 'destroy']);
        Route::patch('team/members/{user}', [TeamController::class, 'updateMember']);
        Route::delete('team/members/{user}', [TeamController::class, 'destroyMember']);

        Route::patch('organization', [OrganizationController::class, 'update']);
    });

    Route::middleware('allow:account')->group(function () {
        Route::get('account/export', [TenantDataController::class, 'export'])
            ->middleware('throttle:4,1');

        Route::get('account/activity', [TenantDataController::class, 'activity']);

        Route::delete('organization', [TenantDataController::class, 'destroy']);
        Route::post('organization/reopen', [TenantDataController::class, 'reopen']);
    });
});
