<?php

use App\Http\Controllers\Api\V1\AgreementController;
use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ConvymesWebhookController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\DocumentTemplateController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\InboxController;
use App\Http\Controllers\Api\V1\LaunchPlanController;
use App\Http\Controllers\Api\V1\LeadController;
use App\Http\Controllers\Api\V1\MarketingController;
use App\Http\Controllers\Api\V1\MicrosoftGraphWebhookController;
use App\Http\Controllers\Api\V1\MicrosoftIntegrationController;
use App\Http\Controllers\Api\V1\MicrosoftMailController;
use App\Http\Controllers\Api\V1\ProductServiceController;
use App\Http\Controllers\Api\V1\AdminConsoleController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\UserProvisioningController;
use Illuminate\Support\Facades\Route;

// ConvyMes → CRM real-time relay (HMAC-verified, no Sanctum)
Route::post('webhooks/convymes', ConvymesWebhookController::class);

// Microsoft Graph change notifications (validationToken + mail ingest)
Route::match(['get', 'post'], 'webhooks/microsoft/graph', MicrosoftGraphWebhookController::class);

// OAuth return from Microsoft (browser redirect — no bearer token; state binds user)
Route::get('integrations/microsoft/callback', [MicrosoftIntegrationController::class, 'callback']);

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::get('sso/config', [AuthController::class, 'ssoConfig']);
    Route::get('sso/{provider}/redirect', [AuthController::class, 'ssoRedirect']);
    Route::get('sso/{provider}/callback', [AuthController::class, 'ssoCallback']);
    Route::post('sso/exchange', [AuthController::class, 'ssoExchange']);
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
    });
});

Route::middleware('auth:sanctum')->group(function () {
    // Admin console (system administrator — no operational CRM modules)
    Route::get('admin/overview', [AdminConsoleController::class, 'overview']);

    // User provisioning (SSO / Staff → operational roles)
    Route::get('users/provisioning', [UserProvisioningController::class, 'index']);
    Route::put('users/{user}/assign-role', [UserProvisioningController::class, 'assignRole']);

    // Settings & stages (admin)
    Route::get('stages', [SettingsController::class, 'stages']);
    Route::get('settings/general', [SettingsController::class, 'getGeneral']);
    Route::put('settings/general', [SettingsController::class, 'updateGeneral']);
    Route::get('settings/system-notifications', [SettingsController::class, 'getSystemNotifications']);
    Route::post('settings/system-notifications', [SettingsController::class, 'storeSystemNotification']);
    Route::patch('settings/system-notifications/{systemNotification}', [SettingsController::class, 'updateSystemNotification']);
    Route::get('settings/checklists', [SettingsController::class, 'getChecklists']);
    Route::put('settings/checklists', [SettingsController::class, 'updateChecklists']);
    Route::get('settings/lead-picklists/defaults', [SettingsController::class, 'getLeadPicklistDefaults']);
    Route::post('settings/lead-picklists/restore/{key}', [SettingsController::class, 'restoreLeadPicklist']);
    Route::get('settings/lead-picklists', [SettingsController::class, 'getLeadPicklists']);
    Route::put('settings/lead-picklists', [SettingsController::class, 'updateLeadPicklists']);
    Route::get('roles', [SettingsController::class, 'roles']);

    Route::middleware('crm.operational')->group(function () {
    // Dashboard
    Route::get('dashboard/metrics', [DashboardController::class, 'metrics']);

    // Leads & pipeline
    Route::get('leads/schema', [LeadController::class, 'schema'])->middleware('crm.sales');
    Route::apiResource('leads', LeadController::class)->middleware('crm.sales');
    Route::post('leads/{lead}/engagements', [LeadController::class, 'storeEngagement'])->middleware('crm.sales');
    Route::post('leads/{lead}/convert', [LeadController::class, 'convert'])->middleware('crm.sales');
    Route::post('leads/{lead}/link-customer', [LeadController::class, 'linkCustomer'])->middleware('crm.sales');
    Route::post('leads/{lead}/reopen', [LeadController::class, 'reopen'])->middleware('crm.sales');

    // Appointments
    Route::apiResource('appointments', AppointmentController::class)
        ->only(['index', 'store', 'update'])
        ->middleware('crm.sales');

    // Customers & checklists
    Route::apiResource('customers', CustomerController::class)
        ->only(['index', 'show', 'update'])
        ->middleware('crm.sales');

    Route::get('documents/capabilities', [DocumentTemplateController::class, 'capabilities']);
    Route::get('documents/templates', [DocumentTemplateController::class, 'index']);
    Route::post('documents/templates', [DocumentTemplateController::class, 'store']);
    Route::get('documents/templates/{documentTemplate}/download', [DocumentTemplateController::class, 'download']);
    Route::put('customers/{customer}/checklist/{itemId}', [CustomerController::class, 'toggleChecklist'])
        ->middleware('crm.sales');

    // Catalogue
    Route::apiResource('products-services', ProductServiceController::class);

    // Agreements (NDA / MoU / Contract)
    Route::apiResource('agreements', AgreementController::class)->middleware('crm.sales');
    Route::post('agreements/{agreement}/document', [AgreementController::class, 'uploadDocument'])->middleware('crm.sales');
    Route::get('agreements/{agreement}/document', [AgreementController::class, 'downloadDocument'])->middleware('crm.sales');

    // Launch plans & dependencies
    Route::apiResource('launch-plans', LaunchPlanController::class)->middleware('crm.sales');
    Route::post('launch-plans/{launchPlan}/dependencies', [LaunchPlanController::class, 'storeDependency'])
        ->middleware('crm.sales');
    Route::put('launch-dependencies/{dependency}', [LaunchPlanController::class, 'updateDependency'])
        ->middleware('crm.sales');

    // Marketing
    Route::get('marketing/channels', [MarketingController::class, 'channels']);
    Route::post('marketing/channels', [MarketingController::class, 'storeChannel']);
    Route::get('marketing/campaigns', [MarketingController::class, 'campaigns']);
    Route::post('marketing/campaigns', [MarketingController::class, 'storeCampaign']);
    Route::post('marketing/campaigns/{campaign}/submit', [MarketingController::class, 'submitCampaign']);
    Route::post('marketing/campaigns/{campaign}/decide', [MarketingController::class, 'decideCampaign']);
    Route::get('marketing/posts', [MarketingController::class, 'posts']);
    Route::post('marketing/posts', [MarketingController::class, 'storePost']);
    Route::put('marketing/posts/{post}', [MarketingController::class, 'updatePost']);

    // Omnichannel inbox (ConvyMes — Facebook / Viber / LINE)
    Route::middleware('inbox.agent')->group(function () {
        Route::get('inbox/stats', [InboxController::class, 'stats']);
        Route::post('inbox/sync', [InboxController::class, 'sync']);
        Route::get('inbox/conversations', [InboxController::class, 'index']);
        Route::get('inbox/conversations/{conversation}', [InboxController::class, 'show']);
        Route::post('inbox/conversations/{conversation}/claim', [InboxController::class, 'claim']);
        Route::post('inbox/conversations/{conversation}/assign', [InboxController::class, 'assign']);
        Route::post('inbox/conversations/{conversation}/release', [InboxController::class, 'release']);
        Route::post('inbox/conversations/{conversation}/reply', [InboxController::class, 'reply']);
        Route::put('inbox/conversations/{conversation}/status', [InboxController::class, 'updateStatus']);
        Route::post('inbox/conversations/{conversation}/link', [InboxController::class, 'link']);
    });

    // Microsoft 365 (delegated mail — Business Basic compatible)
    Route::get('integrations/microsoft/status', [MicrosoftIntegrationController::class, 'status']);
    Route::post('integrations/microsoft/connect', [MicrosoftIntegrationController::class, 'connect']);
    Route::delete('integrations/microsoft/disconnect', [MicrosoftIntegrationController::class, 'disconnect']);
    Route::post('leads/{lead}/email', [MicrosoftMailController::class, 'sendLead'])->middleware('crm.sales');
    Route::post('customers/{customer}/email', [MicrosoftMailController::class, 'sendCustomer'])->middleware('crm.sales');

    }); // crm.operational
});
