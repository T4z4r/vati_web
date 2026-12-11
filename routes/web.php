<?php

use App\Http\Controllers\Web\AccountController;
use App\Http\Controllers\Web\AppVersionController;
use App\Http\Controllers\Web\AuthController;
use App\Http\Controllers\Web\ClearRepaymentsController;
use App\Http\Controllers\Web\ComplianceController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\GroupController;
use App\Http\Controllers\Web\GroupVisitController;
use App\Http\Controllers\Web\HolidayController;
use App\Http\Controllers\Web\LoanApplicationController;
use App\Http\Controllers\Web\LoanController;
use App\Http\Controllers\Web\LoanProductController;
use App\Http\Controllers\Web\MemberController;
use App\Http\Controllers\Web\MemberDocumentController;
use App\Http\Controllers\Web\OrganizationController;
use App\Http\Controllers\Web\PaymentController;
use App\Http\Controllers\Web\RepaymentController;
use App\Http\Controllers\Web\ReportController;
use App\Http\Controllers\Web\SecurityController;
use App\Http\Controllers\Web\SystemController;
use App\Http\Controllers\Web\UserController;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => auth()->check() ? redirect()->route('admin.dashboard') : view('auth.login'))->name('home');
Route::get('locale/{locale}', function (string $locale) {
    abort_unless(in_array($locale, SetLocale::SUPPORTED, true), 404);
    session(['locale' => $locale]);

    return back();
})->name('locale.switch');
Route::middleware('guest')->group(function () {
    Route::get('login', [AuthController::class, 'create'])->name('login');
    Route::post('login', [AuthController::class, 'store'])->name('login.store')->middleware('throttle:5,1');
});

Route::prefix('admin')->name('admin.')->middleware(['auth', 'branch.access'])->group(function () {
    Route::post('logout', [AuthController::class, 'destroy'])->name('logout');
    Route::get('account', [AccountController::class, 'show'])->name('account.show');
    Route::put('account', [AccountController::class, 'updateProfile'])->name('account.update');
    Route::put('account/password', [AccountController::class, 'updatePassword'])->name('account.password');
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard')->middleware('permission:view-dashboard');

    Route::get('members/export/{format}', [MemberController::class, 'exportList'])->whereIn('format', ['pdf', 'xlsx'])->name('members.export.list')->middleware('permission:view-members');
    Route::get('groups/export/{format}', [GroupController::class, 'export'])->whereIn('format', ['pdf', 'xlsx'])->name('groups.export.list')->middleware('permission:view-groups');
    Route::get('group-visits/export/{format}', [GroupVisitController::class, 'export'])->whereIn('format', ['pdf', 'xlsx'])->name('group-visits.export.list')->middleware('permission:view-group-visits');
    Route::get('loan-applications/export/{format}', [LoanApplicationController::class, 'exportList'])->whereIn('format', ['pdf', 'xlsx'])->name('loan-applications.export.list')->middleware('permission:view-loan-applications');
    Route::get('loans/export/{format}', [LoanController::class, 'export'])->whereIn('format', ['pdf', 'xlsx'])->name('loans.export.list')->middleware('permission:view-loans');
    Route::get('repayments/export/{format}', [RepaymentController::class, 'export'])->whereIn('format', ['pdf', 'xlsx'])->name('repayments.export.list')->middleware('permission:view-payments');

    Route::get('organization', [OrganizationController::class, 'index'])->name('organization.index')->middleware('role:super_admin|head_office_admin');
    Route::post('regions', [OrganizationController::class, 'storeRegion'])->name('regions.store')->middleware('role:super_admin|head_office_admin');
    Route::post('areas', [OrganizationController::class, 'storeArea'])->name('areas.store')->middleware('role:super_admin|head_office_admin');
    Route::post('branches', [OrganizationController::class, 'storeBranch'])->name('branches.store')->middleware('role:super_admin|head_office_admin');
    Route::resource('users', UserController::class)->middleware('role:super_admin|head_office_admin');
    Route::get('roles/permissions', [UserController::class, 'rolePermissions'])
        ->name('roles.permissions.index')->middleware('role:super_admin|head_office_admin');

    Route::put('roles/{role}/permissions', [UserController::class, 'updateRolePermissions'])
        ->name('roles.permissions.update')->middleware('role:super_admin|head_office_admin');

    Route::resource('groups', GroupController::class)->only(['create', 'store'])->middleware('permission:create-groups');
    Route::resource('groups', GroupController::class)->only(['edit', 'update'])->middleware('permission:edit-groups');
    Route::resource('groups', GroupController::class)->only(['destroy'])->middleware('permission:delete-groups');
    Route::resource('groups', GroupController::class)->only(['index', 'show'])->middleware('permission:view-groups');
    Route::resource('members', MemberController::class)->only(['create', 'store'])->middleware('permission:create-members');
    Route::resource('members', MemberController::class)->only(['edit', 'update'])->middleware('permission:edit-members');
    Route::resource('members', MemberController::class)->only(['destroy'])->middleware('permission:delete-members');
    Route::resource('members', MemberController::class)->only(['index', 'show'])->middleware('permission:view-members');
    Route::get('members/{member}/export', [MemberController::class, 'export'])->name('members.export')->middleware('permission:view-members');
    Route::put('members/{member}/kyc', [MemberController::class, 'updateKyc'])->name('members.kyc.update')->middleware('permission:edit-members');
    Route::post('members/{member}/documents', [MemberDocumentController::class, 'store'])->name('members.documents.store')->middleware('permission:edit-members');
    Route::delete('members/{member}/documents/{document}', [MemberDocumentController::class, 'destroy'])->name('members.documents.destroy')->middleware('permission:delete-members');
    Route::get('members/{member}/documents/{document}/download', [MemberDocumentController::class, 'download'])->name('members.documents.download')->middleware('permission:view-members');
    Route::get('members/{member}/documents/{document}/view', [MemberDocumentController::class, 'view'])->name('members.documents.view')->middleware('permission:view-members');
    Route::resource('loan-products', LoanProductController::class)->only(['create', 'store', 'edit', 'update', 'destroy'])->middleware('role:super_admin|head_office_admin');
    Route::resource('loan-products', LoanProductController::class)->only(['index', 'show'])->middleware('role:super_admin|head_office_admin');

    Route::resource('group-visits', GroupVisitController::class)->only(['index', 'create', 'store', 'show', 'destroy'])->middleware('permission:view-group-visits');

    Route::resource('loan-applications', LoanApplicationController::class)->only(['create', 'store', 'edit', 'update', 'destroy'])->middleware('permission:create-loan-applications');
    Route::resource('loan-applications', LoanApplicationController::class)->only(['index', 'show'])->middleware('permission:view-loan-applications');
    Route::post('loan-applications/correct-repayments', [LoanApplicationController::class, 'correctRepayments'])->name('loan-applications.correct-repayments')->middleware('role:super_admin|head_office_admin');
    Route::post('loan-applications/{loanApplication}/correct-security-credit', [LoanApplicationController::class, 'correctSecurityCredit'])->name('loan-applications.correct-security-credit')->middleware('role:super_admin|head_office_admin');
    Route::post('loan-applications/check-missing-loans', [LoanApplicationController::class, 'checkMissingLoans'])->name('loan-applications.check-missing-loans')->middleware('role:super_admin|head_office_admin');
    Route::post('loan-applications/create-missing-loans', [LoanApplicationController::class, 'createMissingLoans'])->name('loan-applications.create-missing-loans')->middleware('role:super_admin|head_office_admin');
    Route::get('loan-applications/{loanApplication}/export', [LoanApplicationController::class, 'export'])
        ->name('loan-applications.export')->middleware('permission:view-loan-applications');
    Route::post('loan-applications/{loanApplication}/submit', [LoanApplicationController::class, 'submit'])->name('loan-applications.submit')->middleware('permission:create-loan-applications');
    Route::post('loan-applications/{loanApplication}/witnesses', [LoanApplicationController::class, 'witness'])->name('loan-applications.witnesses.store')->middleware('permission:manage-group-witnesses');
    Route::post('loan-applications/{loanApplication}/approve', [LoanApplicationController::class, 'approve'])->name('loan-applications.approve')->middleware('permission:approve-loan-applications');
    Route::post('loan-applications/{loanApplication}/reject', [LoanApplicationController::class, 'reject'])->name('loan-applications.reject')->middleware('permission:reject-loan-applications');
    Route::put('loan-applications/{loanApplication}/compliance/applicant', [ComplianceController::class, 'applicant'])->name('loan-applications.compliance.applicant')->middleware('permission:manage-loan-compliance');
    Route::post('loan-applications/{loanApplication}/compliance/guarantors', [ComplianceController::class, 'guarantor'])->name('loan-applications.compliance.guarantors')->middleware('permission:manage-loan-compliance');
    Route::put('loan-applications/{loanApplication}/compliance/nominees', [ComplianceController::class, 'nominees'])->name('loan-applications.compliance.nominees')->middleware('permission:manage-loan-compliance');
    Route::post('loan-applications/{loanApplication}/compliance/documents', [ComplianceController::class, 'document'])->name('loan-applications.compliance.documents')->middleware('permission:manage-loan-compliance');
    Route::post('loan-applications/{loanApplication}/compliance/documents/{loanDocument}/verify', [ComplianceController::class, 'verifyDocument'])->name('loan-applications.compliance.documents.verify')->middleware('permission:verify-loan-documents');
    Route::get('loan-applications/{loanApplication}/documents/{loanDocument}/view', [ComplianceController::class, 'viewDocument'])->name('loan-applications.documents.view')->middleware('permission:view-loan-applications');
    Route::get('loan-applications/{loanApplication}/documents/{loanDocument}/download', [ComplianceController::class, 'downloadDocument'])->name('loan-applications.documents.download')->middleware('permission:view-loan-applications');
    Route::post('loan-applications/{loanApplication}/cancel', [ComplianceController::class, 'cancel'])->name('loan-applications.cancel')->middleware('permission:create-loan-applications');

    Route::get('repayments/clear', [ClearRepaymentsController::class, 'index'])->name('repayments.clear')->middleware('role:super_admin|head_office_admin');
    Route::post('repayments/clear', [ClearRepaymentsController::class, 'store'])->name('repayments.clear.store')->middleware('role:super_admin|head_office_admin');
    Route::get('repayments/expected', [RepaymentController::class, 'expected'])->name('repayments.expected')->middleware('permission:view-payments');
    Route::get('repayments', [RepaymentController::class, 'index'])->name('repayments.index')->middleware('permission:view-payments');
    Route::get('loans', [LoanController::class, 'index'])->name('loans.index')->middleware('permission:view-loans');
    Route::get('loans/overdue', [LoanController::class, 'overdue'])->name('loans.overdue')->middleware('permission:view-loans');
    Route::get('loans/{loan}', [LoanController::class, 'show'])->name('loans.show')->middleware('permission:view-loans');
    Route::post('loans/{loan}/holiday-correction', [LoanController::class, 'correctHolidaySchedule'])->name('loans.holiday-correction')->middleware('role:super_admin|head_office_admin');
    Route::post('loans/{loan}/disburse', [LoanController::class, 'disburse'])->name('loans.disburse')->middleware('permission:disburse-loans');
    Route::post('loans/{loan}/settle', [LoanController::class, 'settle'])->name('loans.settle')->middleware('permission:settle-loans');
    Route::post('loans/{loan}/cycles', [LoanController::class, 'storeCycle'])->name('loans.cycles.store')->middleware('permission:edit-loans');
    Route::post('loans/{loan}/installments', [LoanController::class, 'recordInstallment'])->name('loans.installments.store')->middleware('permission:collect-payments');
    Route::post('loans/{loan}/security-transactions', [LoanController::class, 'recordSecurityTransaction'])->name('loans.security-transactions.store')->middleware('permission:manage-security');
    Route::post('loans/{loan}/payments', [PaymentController::class, 'store'])->name('payments.store')->middleware('permission:collect-payments');
    Route::post('loans/{loan}/correct', [LoanController::class, 'correct'])->name('loans.correct')->middleware('role:super_admin|head_office_admin');
    Route::post('loans/{loan}/revert', [LoanController::class, 'revert'])->name('loans.revert')->middleware('role:super_admin|head_office_admin');
    Route::post('payments/{payment}/reverse', [PaymentController::class, 'reverse'])->name('payments.reverse')->middleware('permission:reverse-payments');
    Route::post('members/{member}/security', [SecurityController::class, 'store'])->name('security.store')->middleware('permission:manage-security');
    Route::post('members/{member}/security-payoff', [SecurityController::class, 'payOff'])->name('security.payoff')->middleware('permission:manage-security');
    Route::post('members/{member}/passbook-replacements', [ComplianceController::class, 'passbook'])->name('members.passbook-replacements.store')->middleware('permission:replace-passbooks');
    Route::post('loans/{loan}/default-notices', [ComplianceController::class, 'defaultNotice'])->name('loans.default-notices.store')->middleware('permission:issue-default-notices');
    Route::post('loans/{loan}/clearance', [ComplianceController::class, 'clearance'])->name('loans.clearance.store')->middleware('permission:authorize-loan-clearances');

    Route::get('reports', [ReportController::class, 'index'])->name('reports.index')->middleware('role:super_admin|head_office_admin');

    Route::prefix('system')->name('system.')->middleware('role:super_admin|head_office_admin')->group(function () {
        Route::view('api-docs', 'admin.system.api-docs')->name('api-docs');
        Route::get('/', [SystemController::class, 'overview'])->name('overview');
        Route::get('audit', [SystemController::class, 'audit'])->name('audit');
        Route::get('holidays', [HolidayController::class, 'index'])->name('holidays.index');
        Route::post('holidays', [HolidayController::class, 'store'])->name('holidays.store');
        Route::post('holidays/import', [HolidayController::class, 'import'])->name('holidays.import');
        Route::post('holidays/confirm-all', [HolidayController::class, 'confirmAll'])->name('holidays.confirm-all');
        Route::post('holidays/rebuild-all', [HolidayController::class, 'rebuildAll'])->name('holidays.rebuild-all');
        Route::post('holidays/normalize-interest', [HolidayController::class, 'normalizeHolidayInterestAll'])->name('holidays.normalize-interest');
        Route::post('holidays/correct', [HolidayController::class, 'correct'])->name('holidays.correct');
        Route::put('holidays/{holiday}', [HolidayController::class, 'update'])->name('holidays.update');
        Route::delete('holidays/{holiday}', [HolidayController::class, 'destroy'])->name('holidays.destroy');
        Route::get('settings', [SystemController::class, 'settings'])->name('settings');
        Route::put('settings', [SystemController::class, 'updateSettings'])->name('settings.update');
        Route::post('settings/test-mail', [SystemController::class, 'testMail'])->name('settings.test-mail')->middleware('throttle:5,1');
        Route::get('data', [SystemController::class, 'data'])->name('data');
        Route::get('data/preview', [SystemController::class, 'preview'])->name('data.preview');
        Route::get('data/tables/preview', [SystemController::class, 'previewTable'])->name('data.tables.preview');
        Route::post('data/tables/delete', [SystemController::class, 'forceDeleteTable'])->name('data.tables.delete');
        Route::get('data/vat-correct/preview', [SystemController::class, 'vatCorrectPreview'])->name('data.vat-correct.preview');
        Route::post('data/vat-correct', [SystemController::class, 'vatCorrect'])->name('data.vat-correct');
        Route::get('data/repayments/mark-completed/preview', [SystemController::class, 'markRepaymentsCompletedPreview'])->name('data.repayments.mark-completed.preview');
        Route::post('data/repayments/mark-completed', [SystemController::class, 'markRepaymentsCompleted'])->name('data.repayments.mark-completed');
        Route::get('app-versions', [AppVersionController::class, 'index'])->name('app-versions');
        Route::post('app-versions', [AppVersionController::class, 'store'])->name('app-versions.store');
        Route::delete('app-versions/{appVersion}', [AppVersionController::class, 'destroy'])->name('app-versions.destroy');
        Route::get('app-versions/{appVersion}/download', [AppVersionController::class, 'download'])->name('app-versions.download');
        Route::post('app-versions/{appVersion}/toggle-latest', [AppVersionController::class, 'toggleLatest'])->name('app-versions.toggle-latest');
    });
    Route::post('system/data/purge', [SystemController::class, 'purge'])->name('system.data.purge')->middleware('role:super_admin|head_office_admin');
});
