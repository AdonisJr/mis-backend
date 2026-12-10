<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountingPeriodController;
use App\Http\Controllers\AssessmentCandidateController;
use App\Http\Controllers\AssessmentController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BankDepositController;
use App\Http\Controllers\CashierCloseoutController;
use App\Http\Controllers\ClassListController;
use App\Http\Controllers\ClassQuarterController;
use App\Http\Controllers\ClassRecordController;
use App\Http\Controllers\CurriculumCopyController;
use App\Http\Controllers\CurriculumEntryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DisbursementVoucherController;
use App\Http\Controllers\DiscountTypeController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EnrollmentController;
use App\Http\Controllers\FeeItemController;
use App\Http\Controllers\FeeScheduleController;
use App\Http\Controllers\FeeScheduleCopyController;
use App\Http\Controllers\FinancialReportController;
use App\Http\Controllers\GeneralLedgerController;
use App\Http\Controllers\GovernmentClaimController;
use App\Http\Controllers\GovernmentClaimLineController;
use App\Http\Controllers\GovernmentCollectionController;
use App\Http\Controllers\GradeLevelController;
use App\Http\Controllers\GradingActivityController;
use App\Http\Controllers\GradingScoreController;
use App\Http\Controllers\JournalEntryController;
use App\Http\Controllers\MobileAttendanceController;
use App\Http\Controllers\MobileAuthController;
use App\Http\Controllers\MobileGradeController;
use App\Http\Controllers\MobileNotificationController;
use App\Http\Controllers\ParentAccountController;
use App\Http\Controllers\PayeeController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentHoldController;
use App\Http\Controllers\PaymentPlanController;
use App\Http\Controllers\PaymentPlanCopyController;
use App\Http\Controllers\PostingSettingsController;
use App\Http\Controllers\ProgramController;
use App\Http\Controllers\PromissoryNoteController;
use App\Http\Controllers\PushTokenController;
use App\Http\Controllers\ReportCardController;
use App\Http\Controllers\RequirementReportController;
use App\Http\Controllers\RequirementTypeController;
use App\Http\Controllers\RfidController;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\SchoolClassController;
use App\Http\Controllers\SchoolYearController;
use App\Http\Controllers\SectionAccountController;
use App\Http\Controllers\SectionController;
use App\Http\Controllers\SectionRolloverController;
use App\Http\Controllers\StudentAccountController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\StudentDiscountController;
use App\Http\Controllers\StudentParentController;
use App\Http\Controllers\StudentRequirementController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\TeacherController;
use App\Http\Controllers\TermController;
use App\Http\Controllers\TimetableController;
use App\Http\Controllers\UnpostedEventController;
use App\Http\Controllers\YearEndCloseController;
use App\Models\Role;
use Illuminate\Support\Facades\Route;

Route::post('/rfid/scan', [RfidController::class, 'requestRfid'])->middleware('throttle:60,1');
// the `scan` prefix gives the route its own counter, otherwise it would share the relay's per-IP one
Route::post('/scan', [AttendanceController::class, 'recordScan'])->middleware('throttle:60,1,scan');

Route::prefix('mis')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);

    Route::prefix('mobile')->group(function () {
        Route::post('/login', [MobileAuthController::class, 'login']);

        Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::MOBILE_ROLES)])->group(function () {
            Route::get('/me', [MobileAuthController::class, 'fetchProfile']);
            Route::put('/password', [MobileAuthController::class, 'changePassword']);
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::delete('/push-tokens', [PushTokenController::class, 'unregisterPushToken']);

            Route::middleware('password.changed')->group(function () {
                Route::post('/push-tokens', [PushTokenController::class, 'registerPushToken']);
                Route::get('/notifications', [MobileNotificationController::class, 'listNotifications']);
                Route::put('/notifications/read-all', [MobileNotificationController::class, 'markAllNotificationsRead']);
                Route::put('/notifications/{notificationId}/read', [MobileNotificationController::class, 'markNotificationRead'])->whereUuid('notificationId');
                Route::get('/grades', [MobileGradeController::class, 'showGrades']);
                Route::get('/attendance', [MobileAttendanceController::class, 'showAttendance']);
                Route::get('/children', [MobileAuthController::class, 'listChildren'])->middleware('role:'.Role::PARENT);
            });
        });
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::EMPLOYEE_ROLES)])->group(function () {
        Route::get('/user', [AuthController::class, 'fetchCurrentUser']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/school-years/get-active', [SchoolYearController::class, 'fetchActiveSchoolYear']);
        Route::get('/school-years', [SchoolYearController::class, 'listSchoolYears']);
        Route::get('/school-years/{id}/terms', [TermController::class, 'listTerms'])->whereNumber('id');
        Route::get('/terms/get-active', [TermController::class, 'fetchActiveTerm']);
        Route::get('/grade-levels', [GradeLevelController::class, 'listGradeLevels']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::CLASS_LIST_ROLES)])->group(function () {
        Route::get('/my-classes', [ClassListController::class, 'listMyClasses']);
        Route::get('/my-advisory-section', [ClassListController::class, 'showAdvisorySection']);
        Route::get('/classes/{id}/roster', [ClassListController::class, 'showClassRoster'])->whereNumber('id');
        Route::get('/classes/{id}/quarters/{quarter}/record', [ClassRecordController::class, 'showClassRecord'])->whereNumber(['id', 'quarter']);
        Route::get('/classes/{id}/quarters/{quarter}/activities', [GradingActivityController::class, 'listActivities'])->whereNumber(['id', 'quarter']);
        Route::post('/classes/{id}/quarters/{quarter}/activities', [GradingActivityController::class, 'createActivity'])->whereNumber(['id', 'quarter']);
        Route::put('/classes/{id}/quarters/{quarter}/activities/{activityId}', [GradingActivityController::class, 'updateActivity'])->whereNumber(['id', 'quarter', 'activityId']);
        Route::delete('/classes/{id}/quarters/{quarter}/activities/{activityId}', [GradingActivityController::class, 'deleteActivity'])->whereNumber(['id', 'quarter', 'activityId']);
        Route::put('/classes/{id}/quarters/{quarter}/scores', [GradingScoreController::class, 'saveScores'])->whereNumber(['id', 'quarter']);
        Route::post('/classes/{id}/quarters/{quarter}/submit', [ClassQuarterController::class, 'submitQuarter'])->whereNumber(['id', 'quarter']);
        Route::get('/students/{id}/report-card', [ReportCardController::class, 'showReportCard'])->whereNumber('id');
        Route::get('/sections/{id}/report-cards', [ReportCardController::class, 'listSectionReportCards'])->whereNumber('id');
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::STAFF_ROLES)])->group(function () {
        Route::get('/programs', [ProgramController::class, 'listPrograms']);
        Route::get('/subjects', [SubjectController::class, 'listSubjects']);
        Route::get('/subjects/active', [SubjectController::class, 'listActiveSubjects']);
        Route::get('/curriculum-entries', [CurriculumEntryController::class, 'listEntries']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::REGISTRY_ROLES)])->group(function () {
        Route::get('/students', [StudentController::class, 'listStudents']);
        Route::post('/students', [StudentController::class, 'createStudent']);
        Route::put('/students/{id}', [StudentController::class, 'updateStudent'])->whereNumber('id');
        Route::delete('/students/{id}', [StudentController::class, 'deleteStudent'])->whereNumber('id');
        Route::get('/sections', [SectionController::class, 'listSections']);
        Route::get('/sections/{id}/rollover-preview', [SectionRolloverController::class, 'previewRollover'])->whereNumber('id');
        Route::post('/sections/{id}/rollover', [SectionRolloverController::class, 'rolloverSection'])->whereNumber('id');
        Route::put('/sections/{id}/complete', [SectionRolloverController::class, 'completeSection'])->whereNumber('id');
        Route::get('/enrollments', [EnrollmentController::class, 'listEnrollments']);
        Route::post('/enrollments', [EnrollmentController::class, 'enrollStudent']);
        Route::put('/enrollments/{id}/move', [EnrollmentController::class, 'moveEnrollment'])->whereNumber('id');
        Route::put('/enrollments/{id}/drop', [EnrollmentController::class, 'dropEnrollment'])->whereNumber('id');
        Route::put('/enrollments/{id}/transfer', [EnrollmentController::class, 'transferEnrollment'])->whereNumber('id');
        Route::put('/enrollments/{id}/complete', [EnrollmentController::class, 'completeEnrollment'])->whereNumber('id');
        Route::get('/assessments/candidates', [AssessmentCandidateController::class, 'listCandidates']);
        Route::post('/assessments/preview', [AssessmentController::class, 'previewAssessment']);
        Route::post('/assessments', [AssessmentController::class, 'createAssessment']);
        Route::post('/assessments/{id}/reassess', [AssessmentController::class, 'reassessAssessment'])->whereNumber('id');
        Route::get('/payment-plans', [PaymentPlanController::class, 'listPaymentPlans']);
        Route::get('/payment-plans/{id}', [PaymentPlanController::class, 'showPaymentPlan'])->whereNumber('id');
        Route::get('/rooms', [RoomController::class, 'listRooms']);
        Route::get('/rooms/active', [RoomController::class, 'listActiveRooms']);
        Route::get('/teachers', [TeacherController::class, 'listTeachers']);
        Route::get('/teachers/active', [TeacherController::class, 'listActiveTeachers']);
        Route::get('/classes/{id}', [SchoolClassController::class, 'showClass'])->whereNumber('id');
        Route::post('/classes', [SchoolClassController::class, 'createClass']);
        Route::put('/classes/{id}', [SchoolClassController::class, 'updateClass'])->whereNumber('id');
        Route::delete('/classes/{id}', [SchoolClassController::class, 'deleteClass'])->whereNumber('id');
        Route::post('/classes/{id}/quarters/{quarter}/reopen', [ClassQuarterController::class, 'reopenQuarter'])->whereNumber(['id', 'quarter']);
        Route::get('/sections/{id}/timetable', [TimetableController::class, 'showSectionTimetable'])->whereNumber('id');
        Route::get('/teachers/{id}/timetable', [TimetableController::class, 'listTeacherTimetable'])->whereNumber('id');
        Route::get('/rooms/{id}/timetable', [TimetableController::class, 'listRoomTimetable'])->whereNumber('id');
        Route::post('/subjects', [SubjectController::class, 'createSubject']);
        Route::put('/subjects/{id}', [SubjectController::class, 'updateSubject'])->whereNumber('id');
        Route::put('/subjects/{id}/deactivate', [SubjectController::class, 'deactivateSubject'])->whereNumber('id');
        Route::put('/subjects/{id}/reactivate', [SubjectController::class, 'reactivateSubject'])->whereNumber('id');
        Route::post('/curriculum-entries/copy', [CurriculumCopyController::class, 'copyEntries']);
        Route::post('/curriculum-entries', [CurriculumEntryController::class, 'createEntry']);
        Route::put('/curriculum-entries/{id}', [CurriculumEntryController::class, 'updateEntry'])->whereNumber('id');
        Route::delete('/curriculum-entries/{id}', [CurriculumEntryController::class, 'deleteEntry'])->whereNumber('id');
        Route::get('/students/{id}/mobile-account', [StudentAccountController::class, 'showAccount'])->whereNumber('id');
        Route::post('/students/{id}/mobile-account', [StudentAccountController::class, 'createAccount'])->whereNumber('id');
        Route::put('/students/{id}/mobile-account/password', [StudentAccountController::class, 'resetPassword'])->whereNumber('id');
        Route::put('/students/{id}/mobile-account/deactivate', [StudentAccountController::class, 'deactivateAccount'])->whereNumber('id');
        Route::put('/students/{id}/mobile-account/reactivate', [StudentAccountController::class, 'reactivateAccount'])->whereNumber('id');
        Route::post('/sections/{id}/mobile-accounts', [SectionAccountController::class, 'generateAccounts'])->whereNumber('id');
        Route::post('/rfid/open', [RfidController::class, 'openRfidChannel']);
        Route::post('/rfid/close', [RfidController::class, 'closeRfidChannel']);
        Route::put('/students/rfid/{id}', [StudentController::class, 'updateStudentRfid'])->whereNumber('id');
        Route::delete('/students/rfid/{id}', [StudentController::class, 'deleteStudentRfid'])->whereNumber('id');
        Route::get('/attendance/today', [AttendanceController::class, 'listTodayAttendance']);
        Route::get('/attendance', [AttendanceController::class, 'listAttendanceRecords']);
        Route::get('/attendance/{id}/scans', [AttendanceController::class, 'listScans'])->whereNumber('id');
        Route::get('/parents', [ParentAccountController::class, 'listParents']);
        Route::post('/parents', [ParentAccountController::class, 'createParent']);
        Route::put('/parents/{id}/password', [ParentAccountController::class, 'resetPassword'])->whereNumber('id');
        Route::put('/parents/{id}/deactivate', [ParentAccountController::class, 'deactivateParent'])->whereNumber('id');
        Route::put('/parents/{id}/reactivate', [ParentAccountController::class, 'reactivateParent'])->whereNumber('id');
        Route::get('/students/{id}/parents', [StudentParentController::class, 'listParents'])->whereNumber('id');
        Route::post('/students/{id}/parents', [StudentParentController::class, 'linkParent'])->whereNumber('id');
        Route::delete('/students/{id}/parents/{parentId}', [StudentParentController::class, 'unlinkParent'])->whereNumber(['id', 'parentId']);
        Route::get('/requirement-types', [RequirementTypeController::class, 'listRequirementTypes']);
        Route::get('/requirement-types/{id}', [RequirementTypeController::class, 'showRequirementType'])->whereNumber('id');
        Route::post('/requirement-types', [RequirementTypeController::class, 'createRequirementType']);
        Route::put('/requirement-types/{id}', [RequirementTypeController::class, 'updateRequirementType'])->whereNumber('id');
        Route::put('/requirement-types/{id}/deactivate', [RequirementTypeController::class, 'deactivateRequirementType'])->whereNumber('id');
        Route::put('/requirement-types/{id}/reactivate', [RequirementTypeController::class, 'reactivateRequirementType'])->whereNumber('id');
        Route::delete('/requirement-types/{id}', [RequirementTypeController::class, 'deleteRequirementType'])->whereNumber('id');
        Route::get('/students/{id}/requirements', [StudentRequirementController::class, 'listRequirements'])->whereNumber('id');
        Route::put('/students/{id}/requirements/{typeId}', [StudentRequirementController::class, 'updateRequirement'])->whereNumber(['id', 'typeId']);
        Route::post('/students/{id}/requirements/{typeId}/file', [StudentRequirementController::class, 'uploadRequirementFile'])->whereNumber(['id', 'typeId']);
        Route::get('/students/{id}/requirements/{typeId}/file', [StudentRequirementController::class, 'showRequirementFile'])->whereNumber(['id', 'typeId']);
        Route::delete('/students/{id}/requirements/{typeId}/file', [StudentRequirementController::class, 'deleteRequirementFile'])->whereNumber(['id', 'typeId']);
        Route::get('/reports/missing-requirements', [RequirementReportController::class, 'showMissingRequirements']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::BILLING_READ_ROLES)])->group(function () {
        Route::get('/assessments', [AssessmentController::class, 'listAssessments']);
        Route::get('/assessments/{id}', [AssessmentController::class, 'showAssessment'])->whereNumber('id');
        Route::get('/assessments/{id}/history', [AssessmentController::class, 'listHistory'])->whereNumber('id');
        Route::get('/payments', [PaymentController::class, 'listPayments']);
        Route::get('/payments/ledger', [PaymentController::class, 'showLedger']);
        Route::get('/payments/recorders', [PaymentController::class, 'listRecorders']);
        Route::get('/payments/{id}/receipt', [PaymentController::class, 'showReceipt'])->whereNumber('id');
        Route::get('/payment-holds', [PaymentHoldController::class, 'listPaymentHolds']);
        Route::get('/payment-holds/check', [PaymentHoldController::class, 'checkHold']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::ACCOUNTING_ROLES)])->group(function () {
        Route::get('/accounts', [AccountController::class, 'listAccounts']);
        Route::get('/accounts/{id}', [AccountController::class, 'showAccount'])->whereNumber('id');
        Route::post('/accounts', [AccountController::class, 'createAccount']);
        Route::put('/accounts/{id}', [AccountController::class, 'updateAccount'])->whereNumber('id');
        Route::put('/accounts/{id}/deactivate', [AccountController::class, 'deactivateAccount'])->whereNumber('id');
        Route::put('/accounts/{id}/reactivate', [AccountController::class, 'reactivateAccount'])->whereNumber('id');
        Route::delete('/accounts/{id}', [AccountController::class, 'deleteAccount'])->whereNumber('id');
        Route::get('/journal-entries', [JournalEntryController::class, 'listJournalEntries']);
        Route::get('/journal-entries/{id}', [JournalEntryController::class, 'showJournalEntry'])->whereNumber('id');
        Route::post('/journal-entries', [JournalEntryController::class, 'createJournalEntry']);
        Route::put('/journal-entries/{id}', [JournalEntryController::class, 'updateJournalEntry'])->whereNumber('id');
        Route::delete('/journal-entries/{id}', [JournalEntryController::class, 'deleteJournalEntry'])->whereNumber('id');
        Route::post('/journal-entries/{id}/post', [JournalEntryController::class, 'postJournalEntry'])->whereNumber('id');
        Route::post('/journal-entries/{id}/reverse', [JournalEntryController::class, 'reverseJournalEntry'])->whereNumber('id');
        Route::get('/general-ledger', [GeneralLedgerController::class, 'showGeneralLedger']);
        Route::get('/reports/trial-balance', [FinancialReportController::class, 'showTrialBalance']);
        Route::get('/reports/income-statement', [FinancialReportController::class, 'showIncomeStatement']);
        Route::get('/reports/balance-sheet', [FinancialReportController::class, 'showBalanceSheet']);
        Route::get('/reports/ar-aging', [FinancialReportController::class, 'showArAging']);
        Route::get('/posting-settings', [PostingSettingsController::class, 'showPostingMappings']);
        Route::put('/posting-settings', [PostingSettingsController::class, 'updatePostingMappings']);
        Route::get('/unposted-events', [UnpostedEventController::class, 'listUnpostedEvents']);
        Route::post('/unposted-events/post', [UnpostedEventController::class, 'postPendingEvents']);
        Route::get('/government-claims/programs', [GovernmentClaimController::class, 'listPrograms']);
        Route::get('/government-claims/eligible-students', [GovernmentClaimController::class, 'listEligibleStudents']);
        Route::get('/government-claims', [GovernmentClaimController::class, 'listClaims']);
        Route::get('/government-claims/{id}', [GovernmentClaimController::class, 'showClaim'])->whereNumber('id');
        Route::post('/government-claims', [GovernmentClaimController::class, 'createClaim']);
        Route::put('/government-claims/{id}/lines', [GovernmentClaimController::class, 'updateClaimLines'])->whereNumber('id');
        Route::put('/government-claims/{id}/submit', [GovernmentClaimController::class, 'submitClaim'])->whereNumber('id');
        Route::put('/government-claims/{id}/cancel', [GovernmentClaimController::class, 'cancelClaim'])->whereNumber('id');
        Route::post('/government-claims/{id}/collections', [GovernmentCollectionController::class, 'createCollection'])->whereNumber('id');
        Route::put('/government-collections/{id}/void', [GovernmentCollectionController::class, 'voidCollection'])->whereNumber('id');
        Route::put('/government-claim-lines/{id}/disallow', [GovernmentClaimLineController::class, 'disallowLine'])->whereNumber('id');
        Route::put('/government-claim-lines/{id}/undo-disallowance', [GovernmentClaimLineController::class, 'undoDisallowance'])->whereNumber('id');
        Route::get('/reports/government-receivables', [FinancialReportController::class, 'showGovernmentReceivables']);
        Route::get('/payees', [PayeeController::class, 'listPayees']);
        Route::get('/payees/{id}', [PayeeController::class, 'showPayee'])->whereNumber('id');
        Route::post('/payees', [PayeeController::class, 'createPayee']);
        Route::put('/payees/{id}', [PayeeController::class, 'updatePayee'])->whereNumber('id');
        Route::put('/payees/{id}/deactivate', [PayeeController::class, 'deactivatePayee'])->whereNumber('id');
        Route::put('/payees/{id}/reactivate', [PayeeController::class, 'reactivatePayee'])->whereNumber('id');
        Route::delete('/payees/{id}', [PayeeController::class, 'deletePayee'])->whereNumber('id');
        Route::get('/disbursement-vouchers', [DisbursementVoucherController::class, 'listVouchers']);
        Route::get('/disbursement-vouchers/{id}', [DisbursementVoucherController::class, 'showVoucher'])->whereNumber('id');
        Route::post('/disbursement-vouchers', [DisbursementVoucherController::class, 'createVoucher']);
        Route::put('/disbursement-vouchers/{id}', [DisbursementVoucherController::class, 'updateVoucher'])->whereNumber('id');
        Route::put('/disbursement-vouchers/{id}/release', [DisbursementVoucherController::class, 'releaseVoucher'])->whereNumber('id');
        Route::put('/disbursement-vouchers/{id}/cancel', [DisbursementVoucherController::class, 'cancelVoucher'])->whereNumber('id');
        Route::put('/disbursement-vouchers/{id}/void', [DisbursementVoucherController::class, 'voidVoucher'])->whereNumber('id');
        Route::get('/reports/check-register', [FinancialReportController::class, 'showCheckRegister']);
        Route::get('/accounting-periods', [AccountingPeriodController::class, 'showYear']);
        Route::post('/accounting-periods/close', [AccountingPeriodController::class, 'closePeriod']);
        Route::post('/year-end-closes/prepare', [YearEndCloseController::class, 'prepareClose']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::PAYMENT_WRITE_ROLES)])->group(function () {
        Route::post('/payments', [PaymentController::class, 'recordPayment']);
        Route::put('/payments/{id}/void', [PaymentController::class, 'voidPayment'])->whereNumber('id');
        Route::post('/promissory-notes', [PromissoryNoteController::class, 'createNote']);
        Route::put('/promissory-notes/{id}/cancel', [PromissoryNoteController::class, 'cancelNote'])->whereNumber('id');
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::CLOSEOUT_ROLES)])->group(function () {
        Route::get('/cashier-closeouts/my-day', [CashierCloseoutController::class, 'showMyDay']);
        Route::put('/cashier-closeouts/my-day/counts', [CashierCloseoutController::class, 'saveMyDayCounts']);
        Route::put('/cashier-closeouts/my-day/submit', [CashierCloseoutController::class, 'submitMyDay']);
        Route::get('/cashier-closeouts/mine', [CashierCloseoutController::class, 'listMyCloseouts']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::CASH_CONTROL_ROLES)])->group(function () {
        Route::get('/cashier-closeouts', [CashierCloseoutController::class, 'listCloseouts']);
        Route::get('/cashier-closeouts/{id}', [CashierCloseoutController::class, 'showCloseout'])->whereNumber('id');
        Route::put('/cashier-closeouts/{id}/verify', [CashierCloseoutController::class, 'verifyCloseout'])->whereNumber('id');
        Route::put('/cashier-closeouts/{id}/reopen', [CashierCloseoutController::class, 'reopenCloseout'])->whereNumber('id');
        Route::get('/bank-deposits', [BankDepositController::class, 'listDeposits']);
        Route::get('/bank-deposits/undeposited', [BankDepositController::class, 'listUndeposited']);
        Route::get('/bank-deposits/{id}', [BankDepositController::class, 'showDeposit'])->whereNumber('id');
        Route::post('/bank-deposits', [BankDepositController::class, 'createDeposit']);
        Route::put('/bank-deposits/{id}/void', [BankDepositController::class, 'voidDeposit'])->whereNumber('id');
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::DASHBOARD_ATTENDANCE_ROLES)])->group(function () {
        Route::get('/dashboard/attendance', [DashboardController::class, 'showAttendance']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::DASHBOARD_ENROLLMENT_ROLES)])->group(function () {
        Route::get('/dashboard/enrollment', [DashboardController::class, 'showEnrollment']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::DASHBOARD_COLLECTIONS_ROLES)])->group(function () {
        Route::get('/dashboard/collections', [DashboardController::class, 'showCollections']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::DASHBOARD_ACCOUNTING_ROLES)])->group(function () {
        Route::get('/dashboard/accounting', [DashboardController::class, 'showAccounting']);
    });

    Route::middleware(['auth:sanctum', 'role:'.Role::ADMIN])->group(function () {
        Route::put('/disbursement-vouchers/{id}/approve', [DisbursementVoucherController::class, 'approveVoucher'])->whereNumber('id');
        Route::post('/accounting-periods/reopen', [AccountingPeriodController::class, 'reopenPeriod']);
        Route::post('/year-end-closes/post', [YearEndCloseController::class, 'postClose']);
        Route::post('/year-end-closes/undo', [YearEndCloseController::class, 'undoClose']);
        Route::put('/school-years/set-active/{id}', [SchoolYearController::class, 'setActiveSchoolYear'])->whereNumber('id');
        Route::post('/school-years', [SchoolYearController::class, 'createSchoolYear']);
        Route::put('/school-years/{id}', [SchoolYearController::class, 'updateSchoolYear'])->whereNumber('id');
        Route::delete('/school-years/{id}', [SchoolYearController::class, 'deleteSchoolYear'])->whereNumber('id');
        Route::get('/employees', [EmployeeController::class, 'listEmployees']);
        Route::post('/employees', [EmployeeController::class, 'createEmployee']);
        Route::put('/employees/{id}', [EmployeeController::class, 'updateEmployee'])->whereNumber('id');
        Route::put('/employees/{id}/password', [EmployeeController::class, 'setEmployeePassword'])->whereNumber('id');
        Route::put('/employees/{id}/deactivate', [EmployeeController::class, 'deactivateEmployee'])->whereNumber('id');
        Route::put('/employees/{id}/reactivate', [EmployeeController::class, 'reactivateEmployee'])->whereNumber('id');
        Route::post('/programs', [ProgramController::class, 'createProgram']);
        Route::put('/programs/{id}', [ProgramController::class, 'updateProgram'])->whereNumber('id');
        Route::put('/programs/{id}/deactivate', [ProgramController::class, 'deactivateProgram'])->whereNumber('id');
        Route::put('/programs/{id}/reactivate', [ProgramController::class, 'reactivateProgram'])->whereNumber('id');
        Route::delete('/programs/{id}', [ProgramController::class, 'deleteProgram'])->whereNumber('id');
        Route::put('/terms/set-active/{id}', [TermController::class, 'setActiveTerm'])->whereNumber('id');
        Route::post('/school-years/{id}/terms', [TermController::class, 'createTerm'])->whereNumber('id');
        Route::put('/terms/{id}', [TermController::class, 'updateTerm'])->whereNumber('id');
        Route::delete('/terms/{id}', [TermController::class, 'deleteTerm'])->whereNumber('id');
        Route::post('/sections', [SectionController::class, 'createSection']);
        Route::put('/sections/{id}', [SectionController::class, 'updateSection'])->whereNumber('id');
        Route::delete('/sections/{id}', [SectionController::class, 'deleteSection'])->whereNumber('id');
        Route::post('/rooms', [RoomController::class, 'createRoom']);
        Route::put('/rooms/{id}', [RoomController::class, 'updateRoom'])->whereNumber('id');
        Route::put('/rooms/{id}/deactivate', [RoomController::class, 'deactivateRoom'])->whereNumber('id');
        Route::put('/rooms/{id}/reactivate', [RoomController::class, 'reactivateRoom'])->whereNumber('id');
        Route::get('/fee-items', [FeeItemController::class, 'listFeeItems']);
        Route::post('/fee-items', [FeeItemController::class, 'createFeeItem']);
        Route::put('/fee-items/{id}', [FeeItemController::class, 'updateFeeItem'])->whereNumber('id');
        Route::put('/fee-items/{id}/deactivate', [FeeItemController::class, 'deactivateFeeItem'])->whereNumber('id');
        Route::put('/fee-items/{id}/reactivate', [FeeItemController::class, 'reactivateFeeItem'])->whereNumber('id');
        Route::get('/fee-schedules/lookup', [FeeScheduleController::class, 'lookupFeeSchedule']);
        Route::post('/fee-schedules/copy', [FeeScheduleCopyController::class, 'copyFeeSchedules']);
        Route::get('/fee-schedules', [FeeScheduleController::class, 'listFeeSchedules']);
        Route::post('/fee-schedules', [FeeScheduleController::class, 'createFeeSchedule']);
        Route::get('/fee-schedules/{id}', [FeeScheduleController::class, 'showFeeSchedule'])->whereNumber('id');
        Route::put('/fee-schedules/{id}', [FeeScheduleController::class, 'updateFeeSchedule'])->whereNumber('id');
        Route::delete('/fee-schedules/{id}', [FeeScheduleController::class, 'deleteFeeSchedule'])->whereNumber('id');
        Route::post('/payment-plans/copy', [PaymentPlanCopyController::class, 'copyPaymentPlans']);
        Route::post('/payment-plans', [PaymentPlanController::class, 'createPaymentPlan']);
        Route::put('/payment-plans/{id}', [PaymentPlanController::class, 'updatePaymentPlan'])->whereNumber('id');
        Route::delete('/payment-plans/{id}', [PaymentPlanController::class, 'deletePaymentPlan'])->whereNumber('id');
        Route::put('/payment-plans/{id}/deactivate', [PaymentPlanController::class, 'deactivatePaymentPlan'])->whereNumber('id');
        Route::put('/payment-plans/{id}/reactivate', [PaymentPlanController::class, 'reactivatePaymentPlan'])->whereNumber('id');
        Route::get('/discount-types', [DiscountTypeController::class, 'listDiscountTypes']);
        Route::post('/discount-types', [DiscountTypeController::class, 'createDiscountType']);
        Route::get('/discount-types/{id}', [DiscountTypeController::class, 'showDiscountType'])->whereNumber('id');
        Route::put('/discount-types/{id}', [DiscountTypeController::class, 'updateDiscountType'])->whereNumber('id');
        Route::delete('/discount-types/{id}', [DiscountTypeController::class, 'deleteDiscountType'])->whereNumber('id');
        Route::put('/discount-types/{id}/deactivate', [DiscountTypeController::class, 'deactivateDiscountType'])->whereNumber('id');
        Route::put('/discount-types/{id}/reactivate', [DiscountTypeController::class, 'reactivateDiscountType'])->whereNumber('id');
        Route::get('/student-discounts', [StudentDiscountController::class, 'listStudentDiscounts']);
        Route::post('/student-discounts', [StudentDiscountController::class, 'createStudentDiscount']);
        Route::put('/student-discounts/{id}', [StudentDiscountController::class, 'updateStudentDiscount'])->whereNumber('id');
        Route::delete('/student-discounts/{id}', [StudentDiscountController::class, 'deleteStudentDiscount'])->whereNumber('id');
    });
});
