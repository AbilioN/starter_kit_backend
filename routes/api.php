<?php

use App\Http\Controllers\Api\Admin\AgentDocumentController;
use App\Http\Controllers\Api\Admin\AdminController;
use App\Http\Controllers\Api\Admin\PermissionController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\RegisterController;
use App\Http\Controllers\Api\Auth\VerifyEmailController;
use App\Http\Controllers\Api\Auth\ResendVerificationCodeController;
use App\Http\Controllers\Api\Auth\AdminLoginController;
use App\Http\Controllers\Api\Auth\AdminRegisterController;
use App\Http\Controllers\Api\Admin\AgendaVocabularyController;
use App\Http\Controllers\Api\Admin\AgendaController;
use App\Http\Controllers\Api\Admin\AppointmentController;
use App\Http\Controllers\Api\Admin\AgentActionController;
use App\Http\Controllers\Api\Admin\DataExportController;
use App\Http\Controllers\Api\Admin\DataImportController;
use App\Http\Controllers\Api\Admin\FilterPresetController;
use App\Http\Controllers\Api\Admin\RouteController;
use App\Http\Controllers\Api\Admin\CustomFieldController;
use App\Http\Controllers\Api\Admin\DashboardController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\Admin\RoleController;
use App\Http\Controllers\Api\Admin\AuditController;
use App\Http\Controllers\Api\Admin\FileController;
use App\Http\Controllers\Api\Admin\ImpersonationController;
use App\Http\Controllers\Api\Admin\NotificationController as AdminNotificationController;
use App\Http\Controllers\Api\Admin\SettingController;
use App\Http\Controllers\Api\Chat\ChatController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\Internal\AgentToolController;
use App\Http\Controllers\Api\Internal\UserAgentToolController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\UserProfileController;
use App\Http\Controllers\Api\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\Auth\ResetPasswordController;
use App\Http\Controllers\Api\Admin\AdminProfileController;
use App\Http\Controllers\Api\Admin\ChatController as AdminChatController;
use App\Http\Controllers\Api\Admin\TenantController;
use App\Http\Controllers\Api\Admin\AssistantController;
use App\Http\Controllers\Api\Admin\TemplateController;
use App\Http\Controllers\Api\Admin\ActivityController;
use App\Http\Controllers\Api\Admin\ContactController;
use App\Http\Controllers\Api\Admin\DealController;
use App\Http\Controllers\Api\Admin\PipelineController;
use App\Http\Controllers\Api\Admin\Events\EventController;
use App\Http\Controllers\Api\Admin\Events\EventGuestController;
use App\Http\Controllers\Api\Admin\Events\EventChargeController;
use App\Http\Controllers\Api\Admin\Events\EventMenuController;
use App\Http\Controllers\Api\Admin\Menus\MenuController;
use App\Http\Controllers\Api\Admin\Events\SeatSaleController;
use App\Http\Controllers\Api\Admin\Plans\ElementTypeController;
use App\Http\Controllers\Api\Admin\Plans\GeneratorController;
use App\Http\Controllers\Api\Admin\Plans\LayoutController;
use App\Http\Controllers\Api\Admin\Plans\ResourceController;
use App\Http\Controllers\Api\Public\PublicSubscriptionPlanController;
use App\Http\Controllers\Api\Public\PublicTenantSignupController;
use App\Http\Controllers\Api\Admin\ContactPortalController;
use App\Http\Controllers\Api\Admin\PublicProfileController;
use App\Http\Controllers\Api\Platform\JwksController;
use App\Http\Controllers\Api\Platform\PlatformController;
use App\Http\Controllers\Api\Portal\PortalChargeController;
use App\Http\Controllers\Api\Portal\PortalController;
use App\Http\Controllers\Api\Portal\PortalProposalController;
use App\Http\Controllers\Api\Admin\Proposals\ProposalController;
use App\Http\Controllers\Api\Admin\Proposals\ProposalSettingsController;
use App\Http\Controllers\Api\Admin\Reminders\ReminderSettingsController;
use App\Http\Controllers\Api\Admin\Sales\SalesDashboardController;
use App\Http\Controllers\Api\Admin\Leads\LeadFormController;
use App\Http\Controllers\Api\Portal\PortalEventController;
use App\Http\Controllers\Api\Portal\PortalGuestController;
use App\Http\Controllers\Api\Portal\PortalMenuController;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
| Everything below is wrapped in `tenant.identify`, which resolves the
| tenant from the request's subdomain before anything else runs (Admin/
| User data itself lives per-tenant). GodAdmin's own routes (routes/god.php,
| Sprint 0.3) are registered separately and are never wrapped by this.
|
*/

// Health probes - never wrapped by `tenant.identify` (a probe has no
// subdomain and no ?tenant=, and must not fail for that reason) and never
// authenticated. /api/health is liveness and touches no dependency;
// /api/health/ready is the one that reports on them. See HealthController.
Route::get('/health', [HealthController::class, 'live']);
Route::get('/health/ready', [HealthController::class, 'ready']);

// Landlord-level public marketing/signup surface - deliberately NOT wrapped
// by `tenant.identify` below, since these run on the root domain before any
// tenant exists (a visitor hasn't picked one yet). Mirrors the reasoning in
// routes/web.php's `/signup` route.
Route::prefix('public')->group(function () {
    Route::get('/subscription-plans', [PublicSubscriptionPlanController::class, 'index'])->middleware('throttle:60,1');
    Route::get('/subscription-plans/{slug}', [PublicSubscriptionPlanController::class, 'show'])->middleware('throttle:60,1');
    Route::post('/signup', [PublicTenantSignupController::class, 'store'])->middleware('throttle:5,60');
});

// The AI worker's tool callback (roadmap 4.11). Deliberately OUTSIDE
// `tenant.identify`: the worker has no subdomain and no ?tenant=, and the
// tenant is a claim in the signed grant rather than anything the caller
// chooses. `agent.worker` 404s the route entirely when no worker key is
// configured, which is the shipped default.
//
// NOTE: ImpersonationGuard runs on the whole api group but returns early when
// there is no $request->user() — which is always the case here. It neither
// crashes nor protects this route, so ExecuteAgentToolUseCase enforces the
// read-only rule itself. See docs/11 §8 step 7.
Route::middleware(['agent.worker'])->group(function () {
    // Admin agent: curated catalogue, authorized by RBAC slug.
    Route::post('/internal/agent/tool-call', AgentToolController::class);

    // End-user agent: a separate route on purpose. It reads a different
    // registry, so it cannot resolve an admin tool even if asked by name —
    // the boundary is structural rather than a conditional (docs/15 §4).
    Route::post('/internal/agent/user/tool-call', UserAgentToolController::class);
});

// The CRM's public keys for the customer platform (root docs/29 §3).
// Tenant-less like the health probes: the key is the installation's.
Route::get('/platform/jwks.json', JwksController::class);

Route::middleware(['tenant.identify'])->group(function () {

    // What the customer platform's server calls (root docs/29 §5.2): a
    // signed, single-use server token for this tenant (`platform.server`).
    // Answers are docs/29's bare shapes; refusals are `{ message, code }`.
    Route::prefix('platform/v1')->middleware('platform.server')->group(function () {
        Route::post('/inquiries', [PlatformController::class, 'inquiry']);
        Route::post('/contacts/{ref}/link', [PlatformController::class, 'link']);
        Route::get('/profile', [PlatformController::class, 'profile']);
    });

    // The customer portal (root docs/29 §5.7): a client of this business,
    // with the platform's portal token, acting as their tenant user.
    // Self-scoped — anything not theirs is a 404.
    Route::prefix('portal/v1')->middleware(['portal.auth', 'throttle:240,1'])->group(function () {
        // A prospect reaches these and nothing else (root docs/32 §5.1).
        Route::get('/me', [PortalController::class, 'me']);
        Route::get('/home', [PortalController::class, 'home']);

        // Proposals (root docs/32 §5.2): read, accepted (signed) or declined
        // by the person, client or prospect.
        Route::get('/proposals', [PortalProposalController::class, 'index']);
        Route::get('/proposals/{id}', [PortalProposalController::class, 'show']);
        Route::get('/proposals/{id}/pdf', [PortalProposalController::class, 'pdf']);
        Route::get('/proposals/{id}/signed-pdf', [PortalProposalController::class, 'signedPdf']);
        Route::post('/proposals/{id}/accept', [PortalProposalController::class, 'accept']);
        Route::post('/proposals/{id}/decline', [PortalProposalController::class, 'decline']);

        // Everything else is a client's: a prospect gets 403 `not_a_client`.
        Route::middleware('portal.client')->group(function () {
            Route::get('/element-types', [PortalController::class, 'elementTypes']);
            Route::get('/events', [PortalEventController::class, 'index']);
            Route::get('/events/{id}', [PortalEventController::class, 'show']);
            Route::put('/events/{id}/plan', [PortalEventController::class, 'savePlan']);
            Route::post('/events/{id}/guests', [PortalGuestController::class, 'store']);
            Route::put('/events/{id}/seats/{seatId}', [PortalGuestController::class, 'seat']);
            Route::patch('/guests/{id}', [PortalGuestController::class, 'update']);
            Route::delete('/guests/{id}', [PortalGuestController::class, 'destroy']);

            // The menu (root docs/30 §4.6): 403 `module_off` unless the menu
            // module is on for the event.
            Route::get('/events/{id}/menu', [PortalMenuController::class, 'show']);
            Route::put('/events/{id}/menu', [PortalMenuController::class, 'update']);
            Route::post('/events/{id}/menu/submit', [PortalMenuController::class, 'submit']);
            Route::put('/events/{id}/guests/{guestId}/dishes', [PortalMenuController::class, 'dishes']);

            // Simulated payments (root docs/31 §4.4): 403 `module_off` unless
            // the payments module is on for the event. No money moves.
            Route::get('/events/{id}/charges', [PortalChargeController::class, 'index']);
            Route::post('/events/{id}/charges/{chargeId}/pay', [PortalChargeController::class, 'pay']);
        });
    });

    Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
        return $request->user();
    });

    // Public settings (no auth required)
    Route::get('/settings/public', [SettingController::class, 'public']);

    // Public tenant branding - resolved by tenant.identify above, no login
    // required so Nuxt can theme the login page before auth.
    Route::get('/tenant/theme', [TenantController::class, 'theme']);

    // Auth routes
    Route::post('/login', LoginController::class);
    Route::post('/register', RegisterController::class);
    Route::post('/verify-email', VerifyEmailController::class);
    Route::post('/resend-verification-code', ResendVerificationCodeController::class);
    Route::post('/forgot-password', ForgotPasswordController::class);
    Route::post('/reset-password', ResetPasswordController::class);

    // User notifications + profile
    Route::middleware(['auth:sanctum'])->group(function () {
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);

        Route::get('/user/me', [UserProfileController::class, 'show']);
        Route::patch('/user/me', [UserProfileController::class, 'update']);
        Route::patch('/user/password', [UserProfileController::class, 'changePassword']);
    });

    // Chat routes
    Route::middleware(['auth:sanctum', 'update.last.seen'])->group(function () {
        Route::post('/chat/create-private', [ChatController::class, 'createPrivateChat']);
        Route::post('/chat/create-group', [ChatController::class, 'createGroupChat']);
        Route::post('/chat/{chatId}/send', [ChatController::class, 'sendMessageToChat']);
        Route::get('/chat/{chatId}/messages', [ChatController::class, 'getChatMessages']);
        Route::post('/chat/{chatId}/read', [ChatController::class, 'markMessagesAsRead']);
        Route::get('/chat/{chatId}/unread-count', [ChatController::class, 'getUnreadCount']);
        Route::get('/chat/conversation/{otherUserId}/{otherUserType}', [ChatController::class, 'getConversation']);
        Route::get('/chats', [ChatController::class, 'getChats']);
        Route::post('/broadcasting/auth', [ChatController::class, 'broadcastAuth']);

        // Message edit / delete
        Route::patch('/chat/{chatId}/messages/{messageId}', [ChatController::class, 'editMessage']);
        Route::delete('/chat/{chatId}/messages/{messageId}', [ChatController::class, 'deleteMessage']);

        // User search
        Route::get('/users/search', [ChatController::class, 'searchUsers']);

        // Group chat management
        Route::post('/chat/{chatId}/participants', [ChatController::class, 'addParticipant']);
        Route::delete('/chat/{chatId}/participants/{userId}', [ChatController::class, 'removeParticipant']);
        Route::delete('/chat/{chatId}/leave', [ChatController::class, 'leaveChat']);
        Route::patch('/chat/{chatId}/name', [ChatController::class, 'renameChat']);
    });

    // Admin Auth routes
    Route::prefix('admin')->group(function () {
        Route::post('/login', AdminLoginController::class);
        Route::post('/register', AdminRegisterController::class);

        // Protected admin routes
        Route::middleware(['auth:sanctum', 'admin.auth', 'update.last.seen'])->group(function () {

            // GodAdmin support session (roadmap 5.6). `stop` is named because
            // ImpersonationGuard exempts it by name — otherwise a read-only
            // session could never end itself, since ending is a POST.
            Route::get('/impersonation', [ImpersonationController::class, 'show'])->name('admin.impersonation.show');
            Route::post('/impersonation/stop', [ImpersonationController::class, 'stop'])->name('admin.impersonation.stop');

            // Role management routes
            Route::get('/roles', [RoleController::class, 'index']);
            Route::post('/role/create', [RoleController::class, 'create']);
            Route::put('/role/update', [RoleController::class, 'update']);
            Route::post('/role/delete', [RoleController::class, 'delete']);
            Route::post('/role/update-permissions', [RoleController::class, 'updatePermissions']);
            Route::get('/permissions', [PermissionController::class, 'index']);


            // Admin self-profile (current authenticated admin)
            Route::get('/me', [AdminProfileController::class, 'show']);
            Route::patch('/me', [AdminProfileController::class, 'update']);
            Route::patch('/me/password', [AdminProfileController::class, 'changePassword']);
            // POST, não PATCH: o PHP não parseia multipart num PATCH nativo.
            // Fora de `tenant.owner` — todo admin pode ter foto.
            Route::post('/me/avatar', [AdminProfileController::class, 'uploadAvatar']);
            Route::delete('/me/avatar', [AdminProfileController::class, 'removeAvatar']);

            // Admin management routes
            Route::get('/admins', [AdminController::class, 'index']);
            Route::post('/admins', [AdminController::class, 'create']);
            Route::put('/admins', [AdminController::class, 'update']);
            Route::delete('/admins', [AdminController::class, 'delete']);

            // User management routes
            Route::get('/users', [UserController::class, 'index']);
            Route::get('/users/{id}', [UserController::class, 'show']);
            Route::post('/users', [UserController::class, 'create']);
            Route::put('/users/{id}', [UserController::class, 'update']);
            Route::delete('/users/{id}', [UserController::class, 'delete']);

            // Dashboard
            Route::get('/dashboard', [DashboardController::class, 'index']);

            // Settings routes
            Route::get('/settings', [SettingController::class, 'index']);
            Route::get('/settings/{key}', [SettingController::class, 'show']);
            Route::put('/settings/{key}', [SettingController::class, 'update']);
            Route::put('/settings', [SettingController::class, 'updateMany']);

            // The business in the platform's directory (root docs/29 §5.6):
            // `setting-read` to see, `setting-update` to publish.
            Route::get('/public-profile', [PublicProfileController::class, 'show']);
            Route::put('/public-profile', [PublicProfileController::class, 'update']);

            // Admin notifications
            Route::get('/notifications', [AdminNotificationController::class, 'index']);
            Route::get('/notifications/unread-count', [AdminNotificationController::class, 'unreadCount']);
            Route::post('/notifications/{id}/read', [AdminNotificationController::class, 'markRead']);
            Route::post('/notifications/read-all', [AdminNotificationController::class, 'markAllRead']);

            // Admin chat management (requires chat-manage permission)
            Route::get('/chats', [AdminChatController::class, 'allChats']);
            Route::get('/chats/{chatId}/messages', [AdminChatController::class, 'chatMessages']);

            // The knowledge a tenant gives its assistant: its own manuals,
            // policies and rules. `document-read` to look, `document-manage`
            // to write — the write is what decides whether a document is
            // internal or published to every end user.
            Route::get('/agent-documents', [AgentDocumentController::class, 'index']);
            Route::get('/agent-documents/{id}', [AgentDocumentController::class, 'show']);
            Route::post('/agent-documents', [AgentDocumentController::class, 'store']);
            Route::post('/agent-documents/{id}', [AgentDocumentController::class, 'update']);
            Route::delete('/agent-documents/{id}', [AgentDocumentController::class, 'destroy']);

            // AI assistants available to chat with (tenant-scoped, active only)
            Route::get('/assistants', [AssistantController::class, 'index']);

            // Agenda — one endpoint returns the whole screen (grid, counts,
            // cards and their menus) for the requested view/date/grouping.
            Route::get('/agenda', [AgendaController::class, 'index']);

            // The words this tenant's agenda uses. Reading needs
            // `appointment-read` (the agenda screen already draws them);
            // writing needs `appointment-manage`, because renaming the
            // statuses everyone books into is configuration rather than
            // booking. Retire, never delete: appointments hold a real foreign
            // key to these rows.
            Route::get('/agenda/vocabulary', [AgendaVocabularyController::class, 'index']);
            Route::post('/agenda/types', [AgendaVocabularyController::class, 'storeType']);
            Route::patch('/agenda/types/{id}', [AgendaVocabularyController::class, 'updateType']);
            Route::delete('/agenda/types/{id}', [AgendaVocabularyController::class, 'retireType']);
            Route::post('/agenda/statuses', [AgendaVocabularyController::class, 'storeStatus']);
            Route::patch('/agenda/statuses/{id}', [AgendaVocabularyController::class, 'updateStatus']);
            Route::delete('/agenda/statuses/{id}', [AgendaVocabularyController::class, 'retireStatus']);

            // Reading one record, so the panel's edit dialog has something to
            // open with. Its response carries the custom-field context too, so
            // the form draws its controls without a second request.
            Route::get('/appointments/{id}', [AppointmentController::class, 'show']);
            Route::post('/appointments', [AppointmentController::class, 'store']);
            Route::patch('/appointments/{id}', [AppointmentController::class, 'update']);
            // Its own route: the one-click change a triage screen makes
            // constantly should not require sending the rest of the record.
            Route::patch('/appointments/{id}/status', [AppointmentController::class, 'changeStatus']);
            Route::delete('/appointments/{id}', [AppointmentController::class, 'destroy']);

            // Saved filters (CRM roadmap 2.2): a screen's query under a name,
            // kept for one admin or published as a button for everyone. Each
            // route requires the screen's own read permission; publishing
            // needs `filter-preset-manage`.
            Route::get('/filter-presets', [FilterPresetController::class, 'index']);
            Route::post('/filter-presets', [FilterPresetController::class, 'store']);
            Route::patch('/filter-presets/{id}', [FilterPresetController::class, 'update']);
            Route::delete('/filter-presets/{id}', [FilterPresetController::class, 'destroy']);

            // Contacts, deals and pipelines (root docs/27). Contacts and deals
            // carry the agenda's row rule; `*-read-all` lifts it. Activities
            // follow the contact (or deal) they are logged on. Pipelines are
            // read by the CRM screens and written with `pipeline-manage`.
            Route::get('/contacts', [ContactController::class, 'index']);
            Route::post('/contacts', [ContactController::class, 'store']);
            Route::get('/contacts/{id}', [ContactController::class, 'show']);
            Route::patch('/contacts/{id}', [ContactController::class, 'update']);
            Route::delete('/contacts/{id}', [ContactController::class, 'destroy']);
            // The customer portal (root docs/29 §5.4): `contact-update` on a
            // contact the admin may read.
            Route::post('/contacts/{id}/portal-invite', [ContactPortalController::class, 'invite']);
            Route::post('/contacts/{id}/portal-end', [ContactPortalController::class, 'end']);

            Route::get('/deals', [DealController::class, 'index']);
            Route::get('/deals/board', [DealController::class, 'board']);
            Route::post('/deals', [DealController::class, 'store']);
            Route::get('/deals/{id}', [DealController::class, 'show']);
            Route::patch('/deals/{id}', [DealController::class, 'update']);
            Route::patch('/deals/{id}/stage', [DealController::class, 'moveStage']);
            Route::delete('/deals/{id}', [DealController::class, 'destroy']);

            Route::get('/activities', [ActivityController::class, 'index']);
            Route::post('/activities', [ActivityController::class, 'store']);
            Route::patch('/activities/{id}', [ActivityController::class, 'update']);
            Route::delete('/activities/{id}', [ActivityController::class, 'destroy']);

            // Proposals and contracts (root docs/32 §5.3): reading follows
            // the deal (`deal-read`, the row rule); changing needs
            // `proposal-manage` and edit rights on the deal.
            Route::get('/proposals', [ProposalController::class, 'index']);
            Route::get('/proposal-settings', [ProposalSettingsController::class, 'show']);
            Route::put('/proposal-settings', [ProposalSettingsController::class, 'update']);

            // Reminders and notices (root docs/33 §7): `setting-read` to
            // read, `setting-update` to change.
            Route::get('/reminder-settings', [ReminderSettingsController::class, 'show']);
            Route::put('/reminder-settings', [ReminderSettingsController::class, 'update']);

            // The sales dashboard (root docs/34 §3): `deal-read`, over the
            // deals the reader can read.
            Route::get('/sales-dashboard', [SalesDashboardController::class, 'show']);

            // Lead forms on the tenant's own website (root docs/35 §4):
            // `lead-form-manage`. The public pages are in routes/forms.php.
            Route::get('/lead-forms', [LeadFormController::class, 'index']);
            Route::get('/lead-forms/options', [LeadFormController::class, 'options']);
            Route::post('/lead-forms', [LeadFormController::class, 'store']);
            Route::get('/lead-forms/{id}', [LeadFormController::class, 'show']);
            Route::put('/lead-forms/{id}', [LeadFormController::class, 'update']);
            Route::post('/lead-forms/{id}/regenerate-key', [LeadFormController::class, 'regenerateKey']);
            Route::delete('/lead-forms/{id}', [LeadFormController::class, 'destroy']);
            Route::get('/deals/{id}/proposals', [ProposalController::class, 'forDeal']);
            Route::post('/deals/{id}/proposals', [ProposalController::class, 'store']);
            Route::get('/proposals/{id}', [ProposalController::class, 'show']);
            Route::patch('/proposals/{id}', [ProposalController::class, 'update']);
            Route::get('/proposals/{id}/preview', [ProposalController::class, 'preview']);
            Route::post('/proposals/{id}/send', [ProposalController::class, 'send']);
            Route::post('/proposals/{id}/new-version', [ProposalController::class, 'newVersion']);
            Route::post('/proposals/{id}/withdraw', [ProposalController::class, 'withdraw']);
            Route::post('/proposals/{id}/record-acceptance', [ProposalController::class, 'recordAcceptance']);
            Route::get('/proposals/{id}/pdf', [ProposalController::class, 'pdf']);
            Route::get('/proposals/{id}/signed-pdf', [ProposalController::class, 'signedPdf']);

            Route::get('/pipelines', [PipelineController::class, 'index']);
            Route::post('/pipelines', [PipelineController::class, 'store']);
            Route::patch('/pipelines/{id}', [PipelineController::class, 'update']);
            Route::delete('/pipelines/{id}', [PipelineController::class, 'retire']);
            Route::post('/pipelines/{id}/stages', [PipelineController::class, 'storeStage']);
            Route::put('/pipelines/{id}/stage-order', [PipelineController::class, 'reorderStages']);
            Route::patch('/pipeline-stages/{id}', [PipelineController::class, 'updateStage']);
            Route::delete('/pipeline-stages/{id}', [PipelineController::class, 'retireStage']);

            // Spaces and floor plans (root docs/28). Configuration: read with
            // `resource-read`, drawn and changed with `resource-manage`.
            // Saving a plan is a version check (409 when someone saved in
            // between), and the document never reaches the audit log.
            Route::get('/resources', [ResourceController::class, 'index']);
            Route::post('/resources', [ResourceController::class, 'store']);
            Route::get('/resources/{id}', [ResourceController::class, 'show']);
            Route::patch('/resources/{id}', [ResourceController::class, 'update']);
            Route::delete('/resources/{id}', [ResourceController::class, 'retire']);
            Route::get('/resources/{id}/structure', [ResourceController::class, 'structure']);
            Route::put('/resources/{id}/structure', [ResourceController::class, 'saveStructure']);
            Route::post('/resources/{id}/layouts', [LayoutController::class, 'store']);

            Route::get('/space-layouts/{id}', [LayoutController::class, 'show']);
            Route::put('/space-layouts/{id}/document', [LayoutController::class, 'saveDocument']);
            Route::patch('/space-layouts/{id}', [LayoutController::class, 'update']);
            Route::delete('/space-layouts/{id}', [LayoutController::class, 'retire']);
            Route::post('/space-layouts/{id}/duplicate', [LayoutController::class, 'duplicate']);

            Route::get('/plan-element-types', [ElementTypeController::class, 'index']);
            Route::post('/plan-element-types', [ElementTypeController::class, 'store']);
            Route::patch('/plan-element-types/{id}', [ElementTypeController::class, 'update']);
            Route::delete('/plan-element-types/{id}', [ElementTypeController::class, 'retire']);

            Route::post('/plan-generators/{generator}', [GeneratorController::class, 'generate']);

            // Events on a space (root docs/28 §3, §9, §14): the booking that
            // takes the date (never sold twice), its own copy of a layout,
            // guests and seating, and the box office. A deal's event follows
            // the deal's permissions; the tenant's own event needs `event-*`;
            // selling needs `seat-sell`.
            Route::get('/events', [EventController::class, 'index']);
            Route::post('/events', [EventController::class, 'store']);
            Route::get('/events/{id}', [EventController::class, 'show']);
            Route::patch('/events/{id}', [EventController::class, 'update']);
            Route::post('/events/{id}/confirm', [EventController::class, 'confirm']);
            Route::post('/events/{id}/extend-hold', [EventController::class, 'extendHold']);
            Route::post('/events/{id}/release', [EventController::class, 'release']);
            Route::put('/events/{id}/plan', [EventController::class, 'savePlan']);

            Route::post('/events/{id}/guests', [EventGuestController::class, 'store']);
            Route::put('/events/{id}/seats/{seatId}', [EventGuestController::class, 'seat']);
            Route::patch('/event-guests/{id}', [EventGuestController::class, 'update']);
            Route::delete('/event-guests/{id}', [EventGuestController::class, 'destroy']);

            // What the client gets in the portal (root docs/30 §3.2), and the
            // event's menu (§4.7): read by whoever sees the event, changed —
            // never locked for staff — by whoever may edit it.
            Route::patch('/events/{id}/portal-modules', [EventController::class, 'portalModules']);
            Route::get('/events/{id}/menu', [EventMenuController::class, 'show']);
            Route::put('/events/{id}/menu', [EventMenuController::class, 'update']);
            Route::post('/events/{id}/menu/approve', [EventMenuController::class, 'approve']);
            Route::post('/events/{id}/menu/reopen', [EventMenuController::class, 'reopen']);
            Route::patch('/events/{id}/menu/settings', [EventMenuController::class, 'settings']);
            Route::get('/events/{id}/menu/sheet', [EventMenuController::class, 'sheet']);
            Route::put('/events/{id}/guests/{guestId}/dishes', [EventMenuController::class, 'dishes']);

            // The tenant's menus (root docs/30 §4.1, §4.7): written with
            // `menu-manage`, retired and never deleted.
            Route::get('/menus', [MenuController::class, 'index']);
            Route::post('/menus', [MenuController::class, 'store']);
            Route::patch('/menus/order', [MenuController::class, 'reorder']);
            Route::put('/menus/{id}', [MenuController::class, 'update']);
            Route::delete('/menus/{id}', [MenuController::class, 'retire']);
            Route::post('/menus/{id}/photo', [MenuController::class, 'storePhoto']);
            Route::delete('/menus/{id}/photo', [MenuController::class, 'destroyPhoto']);
            // A dish's photos (root docs/31 §3): up to six, `menu-manage`.
            Route::post('/menu-options/{optionId}/photos', [MenuController::class, 'storeDishPhoto']);
            Route::patch('/menu-options/{optionId}/photos/order', [MenuController::class, 'reorderDishPhotos']);
            Route::delete('/menu-option-photos/{id}', [MenuController::class, 'destroyDishPhoto']);

            // An event's charges (root docs/31 §4.5), simulated payments:
            // read by whoever sees the event, changed with `payment-manage`
            // and edit rights on it. Literal segments before {id}.
            Route::get('/events/{id}/charges', [EventChargeController::class, 'index']);
            Route::post('/events/{id}/charges', [EventChargeController::class, 'store']);
            Route::post('/events/{id}/charges/plan', [EventChargeController::class, 'plan']);
            Route::patch('/events/{id}/charges/order', [EventChargeController::class, 'reorder']);
            Route::patch('/charges/{id}', [EventChargeController::class, 'update']);
            Route::post('/charges/{id}/mark-paid', [EventChargeController::class, 'markPaid']);
            Route::post('/charges/{id}/mark-unpaid', [EventChargeController::class, 'markUnpaid']);
            Route::post('/charges/{id}/cancel', [EventChargeController::class, 'cancel']);

            Route::put('/events/{id}/prices', [SeatSaleController::class, 'prices']);
            Route::post('/events/{id}/sales', [SeatSaleController::class, 'store']);
            Route::get('/seat-sales', [SeatSaleController::class, 'index']);
            Route::patch('/seat-sales/{id}', [SeatSaleController::class, 'update']);
            Route::post('/seat-sales/{id}/cancel', [SeatSaleController::class, 'cancel']);

            // Import and export (CRM roadmap Phase 3). Each needs its own
            // permission — `data-import`, `data-export` — on top of the
            // entity's. Every step after an upload answers 202 and runs as a
            // chain of short jobs on the `data-transfer` queue.
            Route::get('/imports', [DataImportController::class, 'index']);
            Route::post('/imports', [DataImportController::class, 'store']);
            Route::get('/imports/{id}', [DataImportController::class, 'show']);
            Route::get('/imports/{id}/lines', [DataImportController::class, 'lines']);
            Route::post('/imports/{id}/dry-run', [DataImportController::class, 'dryRun']);
            Route::post('/imports/{id}/run', [DataImportController::class, 'run']);
            Route::post('/imports/{id}/undo', [DataImportController::class, 'undo']);
            // Literal segment before {id}.
            Route::get('/exports/columns', [DataExportController::class, 'columns']);
            Route::get('/exports', [DataExportController::class, 'index']);
            Route::post('/exports', [DataExportController::class, 'store']);
            Route::get('/exports/{id}', [DataExportController::class, 'show']);
            Route::get('/exports/{id}/download', [DataExportController::class, 'download']);

            // The AI helper's proposals: a writing tool only stores one, and
            // the write happens here, when the person it was made for
            // confirms the card. Permissions are checked at confirmation.
            Route::get('/agent-actions/{id}', [AgentActionController::class, 'show']);
            Route::get('/agent-actions/{id}/preview', [AgentActionController::class, 'preview']);
            Route::post('/agent-actions/{id}/confirm', [AgentActionController::class, 'confirm']);
            Route::post('/agent-actions/{id}/cancel', [AgentActionController::class, 'cancel']);

            // Tenant-defined fields — the CONFIGURATION screen only.
            //
            // Reading a field's values is not here: an entity's own endpoint
            // carries its custom fields as context, so the panel never makes a
            // second request to draw a form or a card. This controller exists
            // for the separate, larger, differently-permissioned job of
            // inventing them.
            //
            // Literal segments before any {parameter}, matching the
            // /templates/fields precedent.
            Route::get('/custom-fields', [CustomFieldController::class, 'index']);
            Route::post('/custom-fields', [CustomFieldController::class, 'store']);
            Route::post('/custom-fields/{host}/reconcile', [CustomFieldController::class, 'reconcile']);
            // Correcting a field, and retiring one. The type and filterability
            // are deliberately not editable here: both are a rebuild with their
            // own reconciler mode. Retire renames and drops the index; the real
            // DROP COLUMN stays in `fields:purge` behind --confirm.
            Route::patch('/custom-fields/{id}', [CustomFieldController::class, 'update']);
            Route::delete('/custom-fields/{id}', [CustomFieldController::class, 'destroy']);

            // Route optimisation, server-side (key, ledger and cache all stay
            // out of the browser).
            Route::post('/routes/optimize', [RouteController::class, 'optimize']);

            // File management
            Route::get('/files', [FileController::class, 'index']);
            Route::post('/files', [FileController::class, 'upload']);
            Route::delete('/files/{id}', [FileController::class, 'delete']);

            // Templates (email/SMS/PDF/AI-prompt content)
            // Before /templates/{id} — otherwise 'fields' is captured as an id.
            Route::get('/templates/fields', [TemplateController::class, 'fields']);
            Route::post('/templates/validate', [TemplateController::class, 'validateBody']);
            Route::get('/templates', [TemplateController::class, 'index']);
            Route::post('/templates', [TemplateController::class, 'store']);
            Route::get('/templates/{id}', [TemplateController::class, 'show']);
            Route::put('/templates/{id}', [TemplateController::class, 'update']);
            Route::delete('/templates/{id}', [TemplateController::class, 'destroy']);
            Route::get('/templates/{id}/background', [TemplateController::class, 'listBackground']);
            Route::post('/templates/{id}/background', [TemplateController::class, 'uploadBackground']);
            Route::delete('/templates/{id}/background/{fileId}', [TemplateController::class, 'deleteBackground']);
            Route::get('/templates/{id}/translations', [TemplateController::class, 'translations']);
            Route::post('/templates/{id}/preview', [TemplateController::class, 'preview']);

            // Tenant subscription plan / branding (tenant owner only)
            Route::middleware('tenant.owner')->group(function () {
                Route::patch('/tenant/subscription-plan', [TenantController::class, 'updateSubscriptionPlan']);
                Route::patch('/tenant/branding', [TenantController::class, 'updateBranding']);
                Route::get('/tenant/subscription-history', [TenantController::class, 'subscriptionHistory']);
            });

            // Audit routes
            Route::prefix('audit')->group(function () {
                Route::get('/', [AuditController::class, 'index']);
                Route::get('/{id}', [AuditController::class, 'show']);
                Route::get('/model/{type}/{id}', [AuditController::class, 'modelHistory']);
                Route::get('/user/{type}/{id}', [AuditController::class, 'userActivity']);
                Route::get('/action/{action}', [AuditController::class, 'byAction']);
                Route::get('/tag/{tag}', [AuditController::class, 'byTag']);
            });

        });
    });

    // File serve — authenticated download/stream for local-disk files
    Route::middleware('auth:sanctum')->get('/files/serve/{encodedPath}', [FileController::class, 'serve'])
        ->where('encodedPath', '.+');

    // Broadcast routes for private channels
    Route::middleware('auth:sanctum')->post('/broadcasting/auth', function (Request $request) {
        return \Illuminate\Support\Facades\Broadcast::auth($request);
    });

});
