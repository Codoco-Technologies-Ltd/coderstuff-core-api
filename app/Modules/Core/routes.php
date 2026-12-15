<?php

use App\Modules\Core\Access\Http\AssignmentController;
use App\Modules\Core\Access\Http\DelegationController;
use App\Modules\Core\Access\Http\RequirePermission;
use App\Modules\Core\Access\Http\RoleController;
use App\Modules\Core\Access\Http\UserController;
use App\Modules\Core\Approvals\Http\PipelineController;
use App\Modules\Core\Approvals\Http\RequestController;
use App\Modules\Core\Audit\Http\AuditController;
use App\Modules\Core\Billing\Http\Entitled;
use App\Modules\Core\Billing\Http\EntitlementController;
use App\Modules\Core\Billing\Http\PaymentCallbackController;
use App\Modules\Core\Billing\Http\PaymentController;
use App\Modules\Core\Billing\Http\WritableCompany;
use App\Modules\Core\Files\Http\FileController;
use App\Modules\Core\Forms\Http\FormController;
use App\Modules\Core\Forms\Http\SubmissionController;
use App\Modules\Core\Http\HealthController;
use App\Modules\Core\Identity\Http\AccountController;
use App\Modules\Core\Identity\Http\AuthController;
use App\Modules\Core\Identity\Http\CredentialController;
use App\Modules\Core\Identity\Http\RequireMfa;
use App\Modules\Core\Identity\Http\SameOrigin;
use App\Modules\Core\Identity\Sessions;
use App\Modules\Core\Internal\RecipientController;
use App\Modules\Core\Internal\ServiceToken;
use App\Modules\Core\Organisation\Http\SettingsController;
use App\Modules\Core\Organisation\Http\UnitController;
use Illuminate\Support\Facades\Route;

// No middleware: probes send no session, token or tenant.
Route::get('health', [HealthController::class, 'live']);
Route::get('ready', [HealthController::class, 'ready']);
Route::get('.well-known/jwks.json', fn (Sessions $sessions) => ['keys' => [$sessions->jwk()]]);

// For our other services only. No company address: the company is named in the signed token.
Route::post('internal/v1/recipients', RecipientController::class)->middleware(ServiceToken::class.':notification');

// For the payment gateways: no company address and no token. Each call is checked with the gateway itself.
Route::middleware('throttle:60,1')->group(function (): void {
    Route::match(['get', 'post'], 'payments/{gateway}/return', [PaymentCallbackController::class, 'back'])->where('gateway', 'sslcommerz|bkash')->name('payments.return');
    Route::post('webhooks/payments/{gateway}', [PaymentCallbackController::class, 'notify'])->where('gateway', 'sslcommerz|bkash')->name('payments.webhook');
});

Route::prefix('v1')->middleware('tenant')->group(function (): void {
    // No token yet, so a page from another address must be refused here.
    Route::middleware(SameOrigin::class)->group(function (): void {
        Route::post('auth/refresh', [AuthController::class, 'refresh'])->middleware('throttle:refresh');

        Route::middleware('throttle:sign-in')->group(function (): void {
            Route::post('auth/login', [AuthController::class, 'login']);
            Route::post('auth/mfa', [AuthController::class, 'mfa']);
            Route::post('auth/password/forgot', [CredentialController::class, 'forgot']);
            Route::post('auth/password/reset', [CredentialController::class, 'reset']);
            Route::post('invitations/accept', [CredentialController::class, 'accept']);
        });
    });

    // A browser follows this with no token: the signature in the address is the permission.
    Route::get('files/{file}/download', [FileController::class, 'download'])->middleware('signed:relative')->name('files.download');

    Route::middleware('auth:token')->group(function (): void {
        // Open to an owner who has not yet set up two-step sign-in.
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('me', [AccountController::class, 'me']);
        Route::post('me/mfa', [AccountController::class, 'startMfa']);
        Route::post('me/mfa/confirm', [AccountController::class, 'confirmMfa']);
        // Not read-only: a suspended company pays here to get going again.
        Route::post('billing/invoices/{invoice}/pay', [PaymentController::class, 'store'])->whereUuid('invoice')->middleware([RequireMfa::class, 'throttle:10,1']);

        // Everything else goes here.
        Route::middleware([RequireMfa::class, WritableCompany::class])->group(function (): void {
            Route::delete('me/mfa', [AccountController::class, 'removeMfa']);
            Route::get('me/companies', [AccountController::class, 'companies']);
            Route::get('me/sessions', [AccountController::class, 'sessions']);
            Route::delete('me/sessions', [AccountController::class, 'endOtherSessions']);
            Route::delete('me/sessions/{session}', [AccountController::class, 'endSession']);
            Route::post('auth/password/change', [CredentialController::class, 'change']);

            $may = fn (string $permission): string => RequirePermission::class.":{$permission}";
            Route::get('me/permissions', [UserController::class, 'mine']);
            // Open to every member: screens hide what the plan does not include.
            Route::get('entitlements', EntitlementController::class);
            // Open to every member: each lends only what they hold.
            Route::get('delegations', [DelegationController::class, 'index']);
            Route::post('delegations', [DelegationController::class, 'store']);
            Route::delete('delegations/{delegation}', [DelegationController::class, 'destroy']);

            Route::post('files', [FileController::class, 'store'])->middleware('throttle:30,1');
            Route::get('files/{file}/link', [FileController::class, 'link']);
            Route::delete('files/{file}', [FileController::class, 'destroy']);

            // Open to every member: being asked, or having asked, is what counts.
            Route::get('approvals', [RequestController::class, 'index']);
            Route::get('approvals/{approval}', [RequestController::class, 'show']);
            Route::post('approvals/{approval}/actions', [RequestController::class, 'act']);
            Route::post('approvals/{approval}/cancel', [RequestController::class, 'cancel']);

            Route::get('pipelines', [PipelineController::class, 'index'])->middleware($may('core.pipeline.view'));
            Route::post('pipelines/test', [PipelineController::class, 'test'])->middleware($may('core.pipeline.view'));
            Route::get('pipelines/{pipeline}', [PipelineController::class, 'show'])->middleware($may('core.pipeline.view'));
            Route::post('pipelines', [PipelineController::class, 'store'])->middleware($may('core.pipeline.create'));
            Route::put('pipelines/{pipeline}', [PipelineController::class, 'update'])->middleware($may('core.pipeline.update'));
            Route::delete('pipelines/{pipeline}', [PipelineController::class, 'destroy'])->middleware($may('core.pipeline.delete'));

            // Only where the plan includes forms.
            Route::middleware(Entitled::class.':forms')->group(function () use ($may): void {
                // Every member reads the definitions and sends forms; the rest takes a permission.
                Route::get('forms', [FormController::class, 'index']);
                Route::get('forms/{form}', [FormController::class, 'show']);
                Route::post('forms', [FormController::class, 'store'])->middleware($may('core.form.create'));
                Route::put('forms/{form}', [FormController::class, 'update'])->middleware($may('core.form.update'));
                Route::delete('forms/{form}', [FormController::class, 'destroy'])->middleware($may('core.form.delete'));
                Route::post('forms/{form}/submissions', [SubmissionController::class, 'store'])->middleware('throttle:30,1,forms');
                Route::get('forms/{form}/submissions', [SubmissionController::class, 'index'])->middleware($may('core.submission.view'));
                Route::get('forms/{form}/submissions/{submission}/files/{file}/link', [SubmissionController::class, 'file'])
                    ->middleware($may('core.submission.view'));
            });

            // Every screen needs these to show dates and money.
            Route::get('settings', [SettingsController::class, 'show']);
            Route::put('settings', [SettingsController::class, 'update'])->middleware($may('core.settings.update'));

            Route::get('audit', [AuditController::class, 'index'])->middleware($may('core.audit.view'));

            Route::get('users', [UserController::class, 'index'])->middleware($may('core.assignment.view'));
            Route::get('users/{user}', [UserController::class, 'show'])->middleware($may('core.assignment.view'));
            Route::get('access/explain', [UserController::class, 'explain'])->middleware($may('core.assignment.view'));

            Route::get('permissions', [RoleController::class, 'permissions'])->middleware($may('core.role.view'));
            Route::get('roles', [RoleController::class, 'index'])->middleware($may('core.role.view'));
            Route::post('roles', [RoleController::class, 'store'])->middleware($may('core.role.create'));
            Route::put('roles/{role}', [RoleController::class, 'update'])->middleware($may('core.role.update'));
            Route::delete('roles/{role}', [RoleController::class, 'destroy'])->middleware($may('core.role.delete'));
            Route::get('assignments', [AssignmentController::class, 'index'])->middleware($may('core.assignment.view'));
            Route::post('assignments', [AssignmentController::class, 'store'])->middleware($may('core.assignment.create'));
            Route::delete('assignments/{assignment}', [AssignmentController::class, 'destroy'])->middleware($may('core.assignment.delete'));

            Route::whereIn('kind', array_keys(UnitController::KINDS))->group(function () use ($may): void {
                Route::get('{kind}', [UnitController::class, 'index'])->middleware($may('core.organisation.view'));
                Route::post('{kind}', [UnitController::class, 'store'])->middleware($may('core.organisation.create'));
                Route::put('{kind}/{unit}', [UnitController::class, 'update'])->middleware($may('core.organisation.update'));
                Route::delete('{kind}/{unit}', [UnitController::class, 'destroy'])->middleware($may('core.organisation.delete'));
            });
        });
    });
});
