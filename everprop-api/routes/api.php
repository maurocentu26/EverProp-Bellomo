<?php

use App\Domain\AgentRuntime\Knowledge\Http\AdminKnowledgeController;
use App\Domain\AgentRuntime\VisitRequests\AdminVisitRequestController;
use App\Domain\Collections\CollectionBillingController;
use App\Domain\Collections\CollectionEmailController;
use App\Domain\Collections\CollectionsController;
use App\Domain\Conversations\Http\Controllers\AdminAiSettingsController;
use App\Domain\Conversations\Http\Controllers\AdminAssistantTestSessionController;
use App\Domain\Conversations\Http\Controllers\AdminBusinessHoursController;
use App\Domain\Conversations\Http\Controllers\AdminConversationController;
use App\Domain\Conversations\Http\Controllers\MetaWhatsAppWebhookController;
use App\Domain\Conversations\Http\Controllers\PublicChatController;
use App\Domain\CRM\Http\Controllers\AdminLeadController;
use App\Domain\CRM\Http\Controllers\AdminLeadFollowUpController;
use App\Domain\CRM\Http\Controllers\AdminPortfolioController;
use App\Domain\CRM\Http\Controllers\AdminVisitController;
use App\Domain\CRM\Http\Controllers\CommercialStatisticsController;
use App\Domain\CRM\Http\Controllers\LeadInterestController;
use App\Domain\CRM\Http\Controllers\PublicLeadController;
use App\Domain\Identity\Http\Controllers\AdminNotificationController;
use App\Domain\Identity\Http\Controllers\AdminUserController;
use App\Domain\Identity\Http\Controllers\AuthController;
use App\Domain\Identity\Http\Controllers\PasswordRecoveryController;
use App\Domain\Identity\Http\Controllers\WebPushController;
use App\Domain\Identity\Http\Middleware\TouchLastActive;
use App\Domain\Identity\RotatorRoleBoundary;
use App\Domain\Integrations\Http\Controllers\InstagramConnectionController;
use App\Domain\Integrations\Http\Controllers\InstagramDataCallbackController;
use App\Domain\Integrations\Http\Controllers\MessengerConnectionController;
use App\Domain\Integrations\Http\Controllers\ReceiveWebhookController;
use App\Domain\Integrations\Http\Controllers\WhatsAppConnectionController;
use App\Domain\Inventory\Http\Controllers\AdminProjectController;
use App\Domain\Inventory\Http\Controllers\AdminPropertyController;
use App\Domain\Inventory\Http\Controllers\AdminPropertyFeatureController;
use App\Domain\Inventory\Http\Controllers\AdminPropertyMediaController;
use App\Domain\Inventory\Http\Controllers\LandingPromotionController;
use App\Domain\Inventory\Http\Controllers\ProjectIntakeController;
use App\Domain\Inventory\Http\Controllers\ProjectLandingController;
use App\Domain\Inventory\Http\Controllers\PublicProjectController;
use App\Domain\Inventory\Http\Controllers\PublicPropertyController;
use App\Domain\Usage\Http\AdminUsageController;
use Illuminate\Support\Facades\Route;

Route::middleware(['tenant', 'throttle:login'])->group(function (): void {
    Route::post('/auth/login', [AuthController::class, 'login'])->name('auth.login');
    Route::post('/auth/activate', [AdminUserController::class, 'activate']);
});

Route::middleware(['tenant', 'throttle:password-recovery'])->group(function (): void {
    Route::post('/auth/forgot-password', [PasswordRecoveryController::class, 'requestLink']);
    Route::post('/auth/reset-password', [PasswordRecoveryController::class, 'reset']);
});

Route::middleware(['tenant', 'auth:sanctum', TouchLastActive::class])->group(function (): void {
    Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

    Route::prefix('admin')->name('admin.')->middleware(RotatorRoleBoundary::class)->group(function (): void {
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::get('/integrations/instagram/config', [InstagramConnectionController::class, 'config']);
        Route::post('/integrations/instagram/authorize', [InstagramConnectionController::class, 'authorize'])->middleware('throttle:6,1');
        Route::post('/integrations/instagram/connect', [InstagramConnectionController::class, 'connect'])->middleware('throttle:6,1');
        Route::post('/integrations/instagram/{integration}/refresh', [InstagramConnectionController::class, 'refresh'])->whereUuid('integration')->middleware('throttle:6,1');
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
        Route::get('/web/promotions', [LandingPromotionController::class, 'index']);
        Route::put('/web/promotions', [LandingPromotionController::class, 'update'])->middleware('throttle:30,1');
        Route::get('/projects/{project}/landing', [ProjectLandingController::class, 'show'])->whereUuid('project');
        Route::put('/projects/{project}/landing', [ProjectLandingController::class, 'update'])->whereUuid('project')->middleware('throttle:30,1');
        Route::put('/projects/{project}/landing/draft', [ProjectLandingController::class, 'saveDraft'])->whereUuid('project')->middleware('throttle:30,1');
        Route::delete('/projects/{project}/landing/draft', [ProjectLandingController::class, 'discardDraft'])->whereUuid('project')->middleware('throttle:30,1');
        Route::post('/projects/{project}/landing/publish', [ProjectLandingController::class, 'publish'])->whereUuid('project')->middleware('throttle:30,1');
        Route::get('/projects/{project}/landing/versions', [ProjectLandingController::class, 'versions'])->whereUuid('project');
        Route::post('/projects/{project}/landing/versions/{version}/restore', [ProjectLandingController::class, 'restoreVersion'])->whereUuid('project')->whereNumber('version')->middleware('throttle:30,1');
        Route::post('/projects/{project}/landing/preview-token', [ProjectLandingController::class, 'previewToken'])->whereUuid('project')->middleware('throttle:30,1');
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

        Route::get('commercial-statistics', CommercialStatisticsController::class)->middleware('throttle:30,1');
        Route::get('lead-advisors', [AdminLeadController::class, 'advisors']);
        Route::get('lead-interest-suggestions', [LeadInterestController::class, 'suggestions'])->name('leads.interests.suggestions');
        // EVP-336: POST so the typed name stays out of URLs and access logs; own throttle key so it never spends other routes' quota.
        Route::post('lead-name-project-suggestions', [LeadInterestController::class, 'nameProjectSuggestions'])->middleware('throttle:60,1,lead-name-suggestions');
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
        Route::get('/leads/{lead}/project-suggestions', [LeadInterestController::class, 'leadProjectSuggestions']);
        Route::delete('/leads/{lead}/project-suggestions', [LeadInterestController::class, 'dismissProjectSuggestions']);
        Route::post('/leads/{lead}/interests', [LeadInterestController::class, 'store'])->name('leads.interests.store');
        Route::patch('/leads/{lead}/interests/{interest}', [LeadInterestController::class, 'update'])->name('leads.interests.update');
        Route::delete('/leads/{lead}/interests/{interest}', [LeadInterestController::class, 'destroy'])->name('leads.interests.destroy');
        Route::get('/follow-ups', [AdminLeadFollowUpController::class, 'indexAll'])->name('follow-ups.index-all');
        Route::get('/leads/{lead}/follow-ups', [AdminLeadFollowUpController::class, 'index'])->name('leads.follow-ups.index');
        Route::post('/leads/{lead}/follow-ups', [AdminLeadFollowUpController::class, 'store'])->name('leads.follow-ups.store');

        Route::get('/leads/{lead}/whatsapp', [AdminConversationController::class, 'leadWhatsapp'])->whereUuid('lead')->middleware('throttle:30,1');
        Route::post('/leads/{lead}/whatsapp', [AdminConversationController::class, 'startLeadWhatsapp'])->whereUuid('lead')->middleware('throttle:30,1');
        Route::get('/conversations', [AdminConversationController::class, 'index'])->middleware('throttle:120,1');
        Route::get('/conversations/possible-leads/count', [AdminConversationController::class, 'possibleLeadsCount'])->middleware('throttle:120,1');
        Route::get('/conversations/{conversation}/messages', [AdminConversationController::class, 'messages'])->whereUuid('conversation');
        Route::post('/conversations/{conversation}/takeover', [AdminConversationController::class, 'takeover'])->whereUuid('conversation');
        Route::post('/conversations/{conversation}/resume', [AdminConversationController::class, 'resume'])->whereUuid('conversation');
        Route::post('/conversations/{conversation}/messages', [AdminConversationController::class, 'reply'])->whereUuid('conversation');
        Route::post('/conversations/{conversation}/notes', [AdminConversationController::class, 'note'])->whereUuid('conversation')->middleware('throttle:30,1');
        Route::get('/conversations/{conversation}/templates', [AdminConversationController::class, 'templates'])->whereUuid('conversation')->middleware('throttle:30,1');
        Route::post('/conversations/{conversation}/template', [AdminConversationController::class, 'sendTemplate'])->whereUuid('conversation')->middleware('throttle:30,1');
        Route::post('/conversations/{conversation}/attachments', [AdminConversationController::class, 'attach'])->whereUuid('conversation')->middleware('throttle:30,1');
        Route::get('/conversations/{conversation}/media/{sequence}', [AdminConversationController::class, 'media'])->whereUuid('conversation')->whereNumber('sequence')->middleware('throttle:120,1');
        Route::post('/conversations/{conversation}/lead', [AdminConversationController::class, 'lead'])->whereUuid('conversation')->middleware('throttle:30,1');
        Route::get('/conversations/{conversation}/trace', [AdminConversationController::class, 'trace'])->whereUuid('conversation')->middleware('throttle:60,1');
        Route::post('/conversations/{conversation}/suggestion', [AdminConversationController::class, 'suggest'])->whereUuid('conversation')->middleware('throttle:copilot');
        Route::post('/conversations/{conversation}/reopen', [AdminConversationController::class, 'reopen'])->whereUuid('conversation');
        Route::post('/conversations/{conversation}/close', [AdminConversationController::class, 'close'])->whereUuid('conversation');
        Route::post('/conversations/{conversation}/resolve-unknown', [AdminConversationController::class, 'resolveUnknown'])->whereUuid('conversation');

        Route::get('/conversations-ai', [AdminAiSettingsController::class, 'show']);
        Route::put('/conversations-ai', [AdminAiSettingsController::class, 'update'])->middleware('throttle:30,1');
        Route::get('/assistant/widget', [AdminAiSettingsController::class, 'widget'])->middleware('throttle:60,1');
        Route::get('/assistant/test-sessions', [AdminAssistantTestSessionController::class, 'index'])->middleware('throttle:assistant-test-sessions');
        Route::post('/assistant/test-sessions', [AdminAssistantTestSessionController::class, 'store'])->middleware('throttle:assistant-test-sessions');
        Route::get('/assistant/test-sessions/{session}', [AdminAssistantTestSessionController::class, 'show'])->whereUuid('session')->middleware('throttle:assistant-test-sessions');
        Route::post('/assistant/test-sessions/{session}/messages', [AdminAssistantTestSessionController::class, 'sendMessage'])->whereUuid('session')->middleware('throttle:assistant-test-sessions');
        Route::put('/assistant/test-sessions/{session}/messages/{sequence}/review', [AdminAssistantTestSessionController::class, 'reviewMessage'])->whereUuid('session')->whereNumber('sequence')->middleware('throttle:assistant-test-sessions');
        Route::post('/assistant/test-sessions/{session}/finish', [AdminAssistantTestSessionController::class, 'finish'])->whereUuid('session')->middleware('throttle:assistant-test-sessions');
        Route::get('/business-hours', [AdminBusinessHoursController::class, 'show']);
        Route::put('/business-hours', [AdminBusinessHoursController::class, 'update'])->middleware('throttle:30,1');

        Route::get('/assistant/usage', [AdminUsageController::class, 'show']);
        Route::get('/knowledge', [AdminKnowledgeController::class, 'index']);
        Route::post('/knowledge', [AdminKnowledgeController::class, 'store'])->middleware('throttle:30,1');
        Route::post('/knowledge/{document}/approve', [AdminKnowledgeController::class, 'approve'])->whereUuid('document')->middleware('throttle:30,1');
        Route::post('/knowledge/{document}/revoke', [AdminKnowledgeController::class, 'revoke'])->whereUuid('document');
        Route::put('/knowledge/{document}/project', [AdminKnowledgeController::class, 'assignProject'])->whereUuid('document')->middleware('throttle:30,1');
        Route::get('/knowledge/projects', [AdminKnowledgeController::class, 'projects']);
        Route::put('/knowledge/projects/{project}/financing', [AdminKnowledgeController::class, 'financing'])->whereUuid('project')->middleware('throttle:30,1');

        Route::get('/visit-requests', [AdminVisitRequestController::class, 'index']);
        Route::post('/visit-requests/{visitRequest}/confirm', [AdminVisitRequestController::class, 'confirm'])->whereUuid('visitRequest');
        Route::post('/visit-requests/{visitRequest}/decline', [AdminVisitRequestController::class, 'decline'])->whereUuid('visitRequest');

        Route::get('/integrations/whatsapp/config', [WhatsAppConnectionController::class, 'config']);
        Route::post('/integrations/whatsapp/connect', [WhatsAppConnectionController::class, 'connect'])->middleware('throttle:6,1');
        Route::post('/integrations/whatsapp/{integration}/disconnect', [WhatsAppConnectionController::class, 'disconnect'])
            ->whereUuid('integration')->middleware('throttle:6,1');

        // EVP-245: Facebook Page (Messenger) with Facebook Login for Business.
        Route::get('/integrations/messenger/config', [MessengerConnectionController::class, 'config']);
        Route::post('/integrations/messenger/authorize', [MessengerConnectionController::class, 'authorize'])->middleware('throttle:6,1');
        Route::post('/integrations/messenger/pages', [MessengerConnectionController::class, 'pages'])->middleware('throttle:6,1');
        Route::post('/integrations/messenger/connect', [MessengerConnectionController::class, 'connect'])->middleware('throttle:6,1');
        Route::post('/integrations/messenger/{integration}/disconnect', [MessengerConnectionController::class, 'disconnect'])
            ->whereUuid('integration')->middleware('throttle:6,1');

        Route::get('/push/config', [WebPushController::class, 'config']);
        Route::post('/push/subscriptions', [WebPushController::class, 'store'])->middleware('throttle:30,1');
        Route::delete('/push/subscriptions', [WebPushController::class, 'destroy']);
        Route::put('/push/subscriptions/preferences', [WebPushController::class, 'preferences'])->middleware('throttle:30,1');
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
    Route::get('/public/landing/promotions', [LandingPromotionController::class, 'snapshot'])->middleware('throttle:120,1');
    Route::get('/public/landing/preview', [ProjectLandingController::class, 'preview'])->middleware('throttle:60,1');
    Route::get('/public/projects', [PublicProjectController::class, 'index'])->name('public.projects.index');
    Route::get('/public/projects/{project}', [PublicProjectController::class, 'show'])->name('public.projects.show');
    Route::get('/public/properties', [PublicPropertyController::class, 'index'])->name('public.properties.index');
    Route::get('/public/properties/{property}', [PublicPropertyController::class, 'show'])->name('public.properties.show');

    Route::middleware('throttle:public-chat')->group(function (): void {
        Route::post('/public/chat/sessions', [PublicChatController::class, 'start']);
        Route::post('/public/chat/messages', [PublicChatController::class, 'send']);
    });
    Route::get('/public/chat/messages', [PublicChatController::class, 'messages'])->middleware('throttle:public-chat-read');
    Route::get('/public/chat/media/{sequence}', [PublicChatController::class, 'media'])->whereNumber('sequence')->middleware('throttle:public-chat-read');

    Route::post('/public/leads', PublicLeadController::class)
        ->middleware('throttle:public-leads')
        ->name('public.leads.store');

    Route::post('/webhooks/{integrationPublicId}', ReceiveWebhookController::class)
        ->whereUuid('integrationPublicId')
        ->middleware('throttle:webhooks')
        ->name('webhooks.receive');
});

// Meta app-level webhook (every tenant). No tenant middleware: the tenant is derived from the
// signed payload's channel account mapping inside the controller.
Route::middleware('throttle:meta-webhooks')->group(function (): void {
    Route::get('/webhooks/meta', [MetaWhatsAppWebhookController::class, 'verify']);
    Route::post('/webhooks/meta', [MetaWhatsAppWebhookController::class, 'receive']);
    Route::get('/webhooks/meta/instagram', [MetaWhatsAppWebhookController::class, 'verify'])->name('meta.instagram.verify');
    Route::post('/webhooks/meta/instagram', [MetaWhatsAppWebhookController::class, 'receive'])->name('meta.instagram.receive');
    // EVP-356: Instagram Login deauthorize and data-deletion callbacks (signed_request, tenant from our own mapping).
    Route::post('/webhooks/meta/instagram/deauthorize', [InstagramDataCallbackController::class, 'deauthorize'])->name('meta.instagram.deauthorize');
    Route::post('/webhooks/meta/instagram/data-deletion', [InstagramDataCallbackController::class, 'delete'])->name('meta.instagram.data-deletion');
    Route::get('/webhooks/meta/instagram/data-deletion/{code}', [InstagramDataCallbackController::class, 'status'])
        ->where('code', '[a-f0-9]{16}-[a-f0-9]{16}')->name('meta.instagram.deletion-status');
    Route::get('/webhooks/meta/whatsapp', [MetaWhatsAppWebhookController::class, 'verify']);
    Route::post('/webhooks/meta/whatsapp', [MetaWhatsAppWebhookController::class, 'receive']);
});

Route::fallback(static fn () => response()->json([
    'message' => 'Endpoint not found.',
    'code' => 'NOT_FOUND',
], 404));
