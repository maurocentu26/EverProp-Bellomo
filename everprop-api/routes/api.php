<?php

use App\Domain\Collections\CollectionBillingController;
use App\Domain\Collections\CollectionEmailController;
use App\Domain\Collections\CollectionsController;
use App\Domain\CRM\Http\Controllers\AdminLeadController;
use App\Domain\CRM\Http\Controllers\AdminLeadFollowUpController;
use App\Domain\CRM\Http\Controllers\AdminPortfolioController;
use App\Domain\CRM\Http\Controllers\AdminVisitController;
use App\Domain\CRM\Http\Controllers\CommercialStatisticsController;
use App\Domain\CRM\Http\Controllers\PublicLeadController;
use App\Domain\Identity\Http\Controllers\AdminNotificationController;
use App\Domain\Identity\Http\Controllers\AdminUserController;
use App\Domain\Identity\Http\Controllers\AuthController;
use App\Domain\Identity\Http\Controllers\PasswordRecoveryController;
use App\Domain\Identity\Http\Controllers\WebPushController;
use App\Domain\Identity\RotatorRoleBoundary;
use App\Domain\Integrations\Http\Controllers\ReceiveWebhookController;
use App\Domain\Inventory\Http\Controllers\AdminProjectController;
use App\Domain\Inventory\Http\Controllers\AdminPropertyController;
use App\Domain\Inventory\Http\Controllers\AdminPropertyFeatureController;
use App\Domain\Inventory\Http\Controllers\AdminPropertyMediaController;
use App\Domain\Inventory\Http\Controllers\ProjectIntakeController;
use App\Domain\Inventory\Http\Controllers\ProjectLandingController;
use App\Domain\Inventory\Http\Controllers\PublicProjectController;
use App\Domain\Inventory\Http\Controllers\PublicPropertyController;
use Illuminate\Support\Facades\Route;

Route::middleware(['tenant', 'throttle:login'])->group(function (): void {
    Route::post('/auth/login', [AuthController::class, 'login'])->name('auth.login');
    Route::post('/auth/activate', [AdminUserController::class, 'activate']);
});

Route::middleware(['tenant', 'throttle:password-recovery'])->group(function (): void {
    Route::post('/auth/forgot-password', [PasswordRecoveryController::class, 'requestLink']);
    Route::post('/auth/reset-password', [PasswordRecoveryController::class, 'reset']);
});

Route::middleware(['tenant', 'auth:sanctum'])->group(function (): void {
    Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

    Route::prefix('admin')->name('admin.')->middleware(RotatorRoleBoundary::class)->group(function (): void {
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::post('/users', [AdminUserController::class, 'store']);
        Route::patch('/users/{user}/role', [AdminUserController::class, 'changeRole'])->whereUuid('user');
        Route::post('/users/{user}/activation', [AdminUserController::class, 'renew']);
        Route::get('/payment-agreements', [CollectionsController::class, 'agreements']);
        Route::post('/payment-agreements', [CollectionsController::class, 'store']);
        Route::get('/payment-agreements/{agreement}', [CollectionsController::class, 'show']);
        Route::get('/installments', [CollectionsController::class, 'installments']);
        Route::get('/installments/{installment}/email-preview', [CollectionEmailController::class, 'preview']);
        Route::get('/installments/{installment}/payments', [CollectionsController::class, 'payments']);
        Route::post('/installments/{installment}/payments', [CollectionsController::class, 'pay']);
        Route::post('/payments/{payment}/reverse', [CollectionsController::class, 'reverse']);
        Route::get('/collections/summary', [CollectionsController::class, 'summary']);
        Route::get('/collections/billing-export', [CollectionBillingController::class, 'export']);
        Route::get('/collections/leads', [CollectionsController::class, 'leads']);
        Route::get('/project-intakes', [ProjectIntakeController::class, 'index']);
        Route::post('/project-intakes', [ProjectIntakeController::class, 'store'])->middleware('throttle:30,1');
        Route::get('/project-intakes/{project}', [ProjectIntakeController::class, 'show'])->whereUuid('project');
        Route::post('/project-intakes/{project}/units', [ProjectIntakeController::class, 'storeUnit'])->whereUuid('project')->middleware('throttle:30,1');
        Route::get('/web/projects', [ProjectLandingController::class, 'index']);
        Route::get('/projects/{project}/landing', [ProjectLandingController::class, 'show'])->whereUuid('project');
        Route::put('/projects/{project}/landing', [ProjectLandingController::class, 'update'])->whereUuid('project')->middleware('throttle:30,1');
        Route::get('/projects/{project}/landing/media', [ProjectLandingController::class, 'assets'])->whereUuid('project');
        Route::post('/projects/{project}/landing/media/upload-url', [ProjectLandingController::class, 'createUploadUrl'])->whereUuid('project')->middleware('throttle:30,1');
        Route::post('/projects/{project}/landing/media/confirm', [ProjectLandingController::class, 'confirmUpload'])->whereUuid('project')->middleware('throttle:30,1');
        Route::delete('/projects/{project}/landing/media', [ProjectLandingController::class, 'deleteAsset'])->whereUuid('project')->middleware('throttle:30,1');
        Route::apiResource('projects', AdminProjectController::class);
        Route::patch('/projects/{project}/publish', [AdminProjectController::class, 'publish'])
            ->name('projects.publish');

        Route::post('/properties/batch-generate', [AdminPropertyController::class, 'batchGenerate'])
            ->name('properties.batch-generate');
        Route::apiResource('properties', AdminPropertyController::class);
        Route::patch('/properties/{property}/publish', [AdminPropertyController::class, 'publish'])
            ->name('properties.publish');

        Route::apiResource('properties.features', AdminPropertyFeatureController::class)
            ->parameters(['features' => 'feature']);
        Route::apiResource('properties.media', AdminPropertyMediaController::class)
            ->parameters(['media' => 'media']);

        Route::get('lead-advisors', [AdminLeadController::class, 'advisors']);
        Route::get('/commercial-statistics', CommercialStatisticsController::class)->middleware('throttle:30,1');
        Route::get('leads/profile-suggestions', [AdminLeadController::class, 'profileSuggestions']);
        Route::get('portfolio', [AdminPortfolioController::class, 'index']);
        Route::get('portfolio-settings', [AdminPortfolioController::class, 'settings']);
        Route::put('portfolio-settings', [AdminPortfolioController::class, 'updateSettings']);
        Route::get('leads/{lead}/portfolio', [AdminPortfolioController::class, 'show'])->whereUuid('lead');
        Route::post('leads/{lead}/portfolio', [AdminPortfolioController::class, 'store'])->whereUuid('lead');
        Route::delete('leads/{lead}/portfolio', [AdminPortfolioController::class, 'destroy'])->whereUuid('lead');
        Route::apiResource('leads', AdminLeadController::class);
        Route::get('/visits', [AdminVisitController::class, 'index']);
        Route::post('/visits', [AdminVisitController::class, 'store']);
        Route::patch('/visits/{visit}/cancel', [AdminVisitController::class, 'cancel']);
        Route::get('/visits/today', [AdminVisitController::class, 'today'])->name('visits.today');
        Route::post('/leads/{lead}/properties', [AdminLeadController::class, 'attachProperty'])->name('leads.properties.attach');
        Route::patch('/leads/{lead}/properties/{property}', [AdminLeadController::class, 'updateProperty'])->name('leads.properties.update');
        Route::delete('/leads/{lead}/properties/{property}', [AdminLeadController::class, 'detachProperty'])->name('leads.properties.detach');
        Route::get('/follow-ups', [AdminLeadFollowUpController::class, 'indexAll'])->name('follow-ups.index-all');
        Route::get('/leads/{lead}/follow-ups', [AdminLeadFollowUpController::class, 'index'])->name('leads.follow-ups.index');
        Route::post('/leads/{lead}/follow-ups', [AdminLeadFollowUpController::class, 'store'])->name('leads.follow-ups.store');

        Route::get('/push/config', [WebPushController::class, 'config']);
        Route::post('/push/subscriptions', [WebPushController::class, 'store'])->middleware('throttle:30,1');
        Route::delete('/push/subscriptions', [WebPushController::class, 'destroy']);
        Route::get('/notifications', [AdminNotificationController::class, 'index'])->name('notifications.index');
        Route::get('/notifications/count', [AdminNotificationController::class, 'count'])->name('notifications.count');
        Route::post('/notifications/mark-all-read', [AdminNotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-read');
        Route::patch('/notifications/{id}/read', [AdminNotificationController::class, 'markAsRead'])->name('notifications.read');
        Route::patch('/notifications/{id}/unread', [AdminNotificationController::class, 'markAsUnread'])->name('notifications.unread');
        Route::delete('/notifications/{id}', [AdminNotificationController::class, 'destroy'])->name('notifications.destroy');
        Route::delete('/notifications', [AdminNotificationController::class, 'destroyAll'])->name('notifications.destroy-all');
    });
});

Route::middleware('tenant')->group(function (): void {
    Route::get('/public/landing/projects', [ProjectLandingController::class, 'snapshot'])->middleware('throttle:120,1');
    Route::get('/public/projects', [PublicProjectController::class, 'index'])->name('public.projects.index');
    Route::get('/public/projects/{project}', [PublicProjectController::class, 'show'])->name('public.projects.show');
    Route::get('/public/properties', [PublicPropertyController::class, 'index'])->name('public.properties.index');
    Route::get('/public/properties/{property}', [PublicPropertyController::class, 'show'])->name('public.properties.show');

    Route::post('/public/leads', PublicLeadController::class)
        ->middleware('throttle:public-leads')
        ->name('public.leads.store');

    Route::post('/webhooks/{integrationPublicId}', ReceiveWebhookController::class)
        ->whereUuid('integrationPublicId')
        ->middleware('throttle:webhooks')
        ->name('webhooks.receive');
});

Route::fallback(static fn () => response()->json([
    'message' => 'Endpoint not found.',
    'code' => 'NOT_FOUND',
], 404));
