<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountingPeriodController;
use App\Http\Controllers\AccountOptionController;
use App\Http\Controllers\AssessmentCandidateController;
use App\Http\Controllers\AssessmentController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BankDepositController;
use App\Http\Controllers\CashierCloseoutController;
use App\Http\Controllers\ClassListController;
use App\Http\Controllers\ClassQuarterController;
use App\Http\Controllers\ClassRecordController;
use App\Http\Controllers\ContributionTimingController;
use App\Http\Controllers\CurriculumCopyController;
use App\Http\Controllers\CurriculumEntryController;
use App\Http\Controllers\DailyRecordController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\DisbursementVoucherController;
use App\Http\Controllers\DiscountTypeController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EmployeeDocumentController;
use App\Http\Controllers\EmployeeLoanAdjustmentController;
use App\Http\Controllers\EmployeeLoanController;
use App\Http\Controllers\EmployeePayScheduleController;
use App\Http\Controllers\EmployeeRateChangeController;
use App\Http\Controllers\EmployeeRecurringItemController;
use App\Http\Controllers\EmployeeWorkScheduleController;
use App\Http\Controllers\EmployerProfileController;
use App\Http\Controllers\EmploymentContractController;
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
use App\Http\Controllers\HolidayController;
use App\Http\Controllers\HrDocumentTypeController;
use App\Http\Controllers\HrEmployeeAuditController;
use App\Http\Controllers\HrEmployeeController;
use App\Http\Controllers\HrEmployeeLinkController;
use App\Http\Controllers\HrEmployeeRfidController;
use App\Http\Controllers\JournalEntryController;
use App\Http\Controllers\MobileAttendanceController;
use App\Http\Controllers\MobileAuthController;
use App\Http\Controllers\MobileGradeController;
use App\Http\Controllers\MobileNotificationController;
use App\Http\Controllers\OvertimeRequestController;
use App\Http\Controllers\ParentAccountController;
use App\Http\Controllers\PayeeController;
use App\Http\Controllers\PayItemTypeController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentHoldController;
use App\Http\Controllers\PaymentPlanController;
use App\Http\Controllers\PaymentPlanCopyController;
use App\Http\Controllers\PayPeriodController;
use App\Http\Controllers\PayScheduleController;
use App\Http\Controllers\PositionController;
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
use App\Http\Controllers\StatutoryTableController;
use App\Http\Controllers\StatutoryTablePreviewController;
use App\Http\Controllers\StudentAccountController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\StudentDiscountController;
use App\Http\Controllers\StudentParentController;
use App\Http\Controllers\StudentRequirementController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\TeacherController;
use App\Http\Controllers\TermController;
use App\Http\Controllers\TimeCorrectionController;
use App\Http\Controllers\TimekeepingSummaryController;
use App\Http\Controllers\TimetableController;
use App\Http\Controllers\UnpostedEventController;
use App\Http\Controllers\WorkScheduleController;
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
        Route::put('/password', [AuthController::class, 'changePassword']);
        Route::get('/school-years/get-active', [SchoolYearController::class, 'fetchActiveSchoolYear']);
        Route::get('/school-years', [SchoolYearController::class, 'listSchoolYears']);
        Route::get('/school-years/{id}/terms', [TermController::class, 'listTerms'])->whereNumber('id');
        Route::get('/terms/get-active', [TermController::class, 'fetchActiveTerm']);
        Route::get('/grade-levels', [GradeLevelController::class, 'listGradeLevels']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::CLASS_LIST_ROLES), 'password.changed'])->group(function () {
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

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::STAFF_ROLES), 'password.changed'])->group(function () {
        Route::get('/programs', [ProgramController::class, 'listPrograms']);
        Route::get('/subjects', [SubjectController::class, 'listSubjects']);
        Route::get('/subjects/active', [SubjectController::class, 'listActiveSubjects']);
        Route::get('/curriculum-entries', [CurriculumEntryController::class, 'listEntries']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::REGISTRY_ROLES), 'password.changed'])->group(function () {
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

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::RFID_ASSIGN_ROLES), 'password.changed'])->group(function () {
        Route::post('/rfid/open', [RfidController::class, 'openRfidChannel']);
        Route::post('/rfid/close', [RfidController::class, 'closeRfidChannel']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::BILLING_READ_ROLES), 'password.changed'])->group(function () {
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

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::ACCOUNTING_ROLES), 'password.changed'])->group(function () {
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

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::PAYMENT_WRITE_ROLES), 'password.changed'])->group(function () {
        Route::post('/payments', [PaymentController::class, 'recordPayment']);
        Route::put('/payments/{id}/void', [PaymentController::class, 'voidPayment'])->whereNumber('id');
        Route::post('/promissory-notes', [PromissoryNoteController::class, 'createNote']);
        Route::put('/promissory-notes/{id}/cancel', [PromissoryNoteController::class, 'cancelNote'])->whereNumber('id');
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::CLOSEOUT_ROLES), 'password.changed'])->group(function () {
        Route::get('/cashier-closeouts/my-day', [CashierCloseoutController::class, 'showMyDay']);
        Route::put('/cashier-closeouts/my-day/counts', [CashierCloseoutController::class, 'saveMyDayCounts']);
        Route::put('/cashier-closeouts/my-day/submit', [CashierCloseoutController::class, 'submitMyDay']);
        Route::get('/cashier-closeouts/mine', [CashierCloseoutController::class, 'listMyCloseouts']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::CASH_CONTROL_ROLES), 'password.changed'])->group(function () {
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

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::DASHBOARD_ATTENDANCE_ROLES), 'password.changed'])->group(function () {
        Route::get('/dashboard/attendance', [DashboardController::class, 'showAttendance']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::DASHBOARD_ENROLLMENT_ROLES), 'password.changed'])->group(function () {
        Route::get('/dashboard/enrollment', [DashboardController::class, 'showEnrollment']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::DASHBOARD_COLLECTIONS_ROLES), 'password.changed'])->group(function () {
        Route::get('/dashboard/collections', [DashboardController::class, 'showCollections']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::DASHBOARD_ACCOUNTING_ROLES), 'password.changed'])->group(function () {
        Route::get('/dashboard/accounting', [DashboardController::class, 'showAccounting']);
    });

    Route::middleware(['auth:sanctum', 'role:'.implode(',', Role::REMITTANCE_ROLES), 'password.changed'])->group(function () {
        Route::get('/reports/remittance-due', [FinancialReportController::class, 'showRemittanceDue']);
    });

    // the government remittance and BIR report routes; employee rows are for the hr roles only
    Route::prefix('reports')->middleware(['auth:sanctum', 'role:'.implode(',', Role::REMITTANCE_ROLES), 'password.changed'])->group(base_path('routes/government-reports.php'));

    Route::prefix('hr')->middleware(['auth:sanctum', 'role:'.implode(',', Role::HR_ROLES), 'password.changed'])->group(function () {
        Route::get('/departments', [DepartmentController::class, 'listDepartments']);
        Route::post('/departments', [DepartmentController::class, 'createDepartment']);
        Route::get('/departments/{id}', [DepartmentController::class, 'showDepartment'])->whereNumber('id');
        Route::put('/departments/{id}', [DepartmentController::class, 'updateDepartment'])->whereNumber('id');
        Route::put('/departments/{id}/deactivate', [DepartmentController::class, 'deactivateDepartment'])->whereNumber('id');
        Route::put('/departments/{id}/reactivate', [DepartmentController::class, 'reactivateDepartment'])->whereNumber('id');
        Route::delete('/departments/{id}', [DepartmentController::class, 'deleteDepartment'])->whereNumber('id');
        Route::get('/positions', [PositionController::class, 'listPositions']);
        Route::post('/positions', [PositionController::class, 'createPosition']);
        Route::get('/positions/{id}', [PositionController::class, 'showPosition'])->whereNumber('id');
        Route::put('/positions/{id}', [PositionController::class, 'updatePosition'])->whereNumber('id');
        Route::put('/positions/{id}/deactivate', [PositionController::class, 'deactivatePosition'])->whereNumber('id');
        Route::put('/positions/{id}/reactivate', [PositionController::class, 'reactivatePosition'])->whereNumber('id');
        Route::delete('/positions/{id}', [PositionController::class, 'deletePosition'])->whereNumber('id');
        Route::get('/document-types', [HrDocumentTypeController::class, 'listDocumentTypes']);
        Route::post('/document-types', [HrDocumentTypeController::class, 'createDocumentType']);
        Route::get('/document-types/{id}', [HrDocumentTypeController::class, 'showDocumentType'])->whereNumber('id');
        Route::put('/document-types/{id}', [HrDocumentTypeController::class, 'updateDocumentType'])->whereNumber('id');
        Route::put('/document-types/{id}/deactivate', [HrDocumentTypeController::class, 'deactivateDocumentType'])->whereNumber('id');
        Route::put('/document-types/{id}/reactivate', [HrDocumentTypeController::class, 'reactivateDocumentType'])->whereNumber('id');
        Route::delete('/document-types/{id}', [HrDocumentTypeController::class, 'deleteDocumentType'])->whereNumber('id');
        Route::get('/employees', [HrEmployeeController::class, 'listEmployees']);
        Route::post('/employees', [HrEmployeeController::class, 'createEmployee']);
        Route::get('/employees/{id}', [HrEmployeeController::class, 'showEmployee'])->whereNumber('id');
        Route::put('/employees/{id}', [HrEmployeeController::class, 'updateEmployee'])->whereNumber('id');
        Route::delete('/employees/{id}', [HrEmployeeController::class, 'deleteEmployee'])->whereNumber('id');
        Route::put('/employees/{id}/separate', [HrEmployeeController::class, 'separateEmployee'])->whereNumber('id');
        Route::put('/employees/{id}/user', [HrEmployeeLinkController::class, 'linkUser'])->whereNumber('id');
        Route::delete('/employees/{id}/user', [HrEmployeeLinkController::class, 'unlinkUser'])->whereNumber('id');
        Route::get('/linkable-users', [HrEmployeeLinkController::class, 'listLinkableUsers']);
        Route::post('/employees/{id}/reveal', [HrEmployeeAuditController::class, 'revealField'])->whereNumber('id');
        Route::get('/employees/{id}/audit-logs', [HrEmployeeAuditController::class, 'listEmployeeAuditLogs'])->whereNumber('id');
        Route::get('/employees/{id}/rate-changes', [EmployeeRateChangeController::class, 'listRateChanges'])->whereNumber('id');
        Route::post('/employees/{id}/rate-changes', [EmployeeRateChangeController::class, 'createRateChange'])->whereNumber('id');
        Route::get('/employees/{id}/documents', [EmployeeDocumentController::class, 'listDocuments'])->whereNumber('id');
        Route::post('/employees/{id}/documents', [EmployeeDocumentController::class, 'uploadDocument'])->whereNumber('id');
        Route::post('/documents/{id}', [EmployeeDocumentController::class, 'updateDocument'])->whereNumber('id');
        Route::delete('/documents/{id}', [EmployeeDocumentController::class, 'deleteDocument'])->whereNumber('id');
        Route::get('/documents/{id}/file', [EmployeeDocumentController::class, 'downloadDocument'])->whereNumber('id');
        Route::get('/employees/{id}/contracts', [EmploymentContractController::class, 'listContracts'])->whereNumber('id');
        Route::post('/employees/{id}/contracts', [EmploymentContractController::class, 'createContract'])->whereNumber('id');
        Route::get('/contracts/expiring', [EmploymentContractController::class, 'listExpiringContracts']);
        Route::post('/contracts/{id}', [EmploymentContractController::class, 'updateContract'])->whereNumber('id');
        Route::delete('/contracts/{id}', [EmploymentContractController::class, 'deleteContract'])->whereNumber('id');
        Route::get('/contracts/{id}/file', [EmploymentContractController::class, 'downloadContract'])->whereNumber('id');
        Route::get('/statutory-tables', [StatutoryTableController::class, 'listVersions']);
        Route::post('/statutory-tables', [StatutoryTableController::class, 'createVersion']);
        Route::post('/statutory-tables/preview', [StatutoryTablePreviewController::class, 'previewContributions']);
        Route::get('/statutory-tables/{id}', [StatutoryTableController::class, 'showVersion'])->whereNumber('id');
        Route::put('/statutory-tables/{id}', [StatutoryTableController::class, 'updateVersion'])->whereNumber('id');
        Route::delete('/statutory-tables/{id}', [StatutoryTableController::class, 'deleteVersion'])->whereNumber('id');
        Route::put('/statutory-tables/{id}/activate', [StatutoryTableController::class, 'activateVersion'])->whereNumber('id')->middleware('role:'.Role::ADMIN);
        Route::get('/contribution-timings', [ContributionTimingController::class, 'listTimings']);
        Route::put('/contribution-timings', [ContributionTimingController::class, 'updateTimings']);
        Route::get('/pay-schedules', [PayScheduleController::class, 'listSchedules']);
        Route::post('/pay-schedules', [PayScheduleController::class, 'createSchedule']);
        Route::get('/pay-schedules/{id}', [PayScheduleController::class, 'showSchedule'])->whereNumber('id');
        Route::put('/pay-schedules/{id}', [PayScheduleController::class, 'updateSchedule'])->whereNumber('id');
        Route::put('/pay-schedules/{id}/deactivate', [PayScheduleController::class, 'deactivateSchedule'])->whereNumber('id');
        Route::put('/pay-schedules/{id}/reactivate', [PayScheduleController::class, 'reactivateSchedule'])->whereNumber('id');
        Route::delete('/pay-schedules/{id}', [PayScheduleController::class, 'deleteSchedule'])->whereNumber('id');
        Route::get('/pay-schedules/{id}/periods', [PayPeriodController::class, 'listPeriods'])->whereNumber('id');
        Route::post('/pay-schedules/{id}/periods', [PayPeriodController::class, 'generatePeriods'])->whereNumber('id');
        Route::delete('/pay-periods/{id}', [PayPeriodController::class, 'deletePeriod'])->whereNumber('id');
        Route::get('/employees/{id}/pay-schedules', [EmployeePayScheduleController::class, 'listAssignments'])->whereNumber('id');
        Route::post('/employees/{id}/pay-schedules', [EmployeePayScheduleController::class, 'assignSchedule'])->whereNumber('id');
        Route::get('/pay-item-types', [PayItemTypeController::class, 'listTypes']);
        Route::post('/pay-item-types', [PayItemTypeController::class, 'createType']);
        Route::get('/pay-item-types/{id}', [PayItemTypeController::class, 'showType'])->whereNumber('id');
        Route::put('/pay-item-types/{id}', [PayItemTypeController::class, 'updateType'])->whereNumber('id');
        Route::delete('/pay-item-types/{id}', [PayItemTypeController::class, 'deleteType'])->whereNumber('id');
        Route::get('/account-options', [AccountOptionController::class, 'listAccountOptions']);
        Route::get('/employees/{id}/recurring-items', [EmployeeRecurringItemController::class, 'listItems'])->whereNumber('id');
        Route::post('/employees/{id}/recurring-items', [EmployeeRecurringItemController::class, 'createItem'])->whereNumber('id');
        Route::put('/recurring-items/{id}', [EmployeeRecurringItemController::class, 'updateItem'])->whereNumber('id');
        Route::delete('/recurring-items/{id}', [EmployeeRecurringItemController::class, 'deleteItem'])->whereNumber('id');
        Route::get('/employees/{id}/loans', [EmployeeLoanController::class, 'listLoans'])->whereNumber('id');
        Route::post('/employees/{id}/loans', [EmployeeLoanController::class, 'createLoan'])->whereNumber('id');
        Route::get('/loans/{id}', [EmployeeLoanController::class, 'showLoan'])->whereNumber('id');
        Route::put('/loans/{id}', [EmployeeLoanController::class, 'updateLoan'])->whereNumber('id');
        Route::put('/loans/{id}/cancel', [EmployeeLoanController::class, 'cancelLoan'])->whereNumber('id');
        Route::post('/loans/{id}/adjustments', [EmployeeLoanAdjustmentController::class, 'adjustLoan'])->whereNumber('id');
        Route::put('/employees/{id}/rfid', [HrEmployeeRfidController::class, 'updateEmployeeRfid'])->whereNumber('id');
        Route::delete('/employees/{id}/rfid', [HrEmployeeRfidController::class, 'deleteEmployeeRfid'])->whereNumber('id');
        Route::get('/work-schedules', [WorkScheduleController::class, 'listSchedules']);
        Route::post('/work-schedules', [WorkScheduleController::class, 'createSchedule']);
        Route::get('/work-schedules/{id}', [WorkScheduleController::class, 'showSchedule'])->whereNumber('id');
        Route::put('/work-schedules/{id}', [WorkScheduleController::class, 'updateSchedule'])->whereNumber('id');
        Route::put('/work-schedules/{id}/deactivate', [WorkScheduleController::class, 'deactivateSchedule'])->whereNumber('id');
        Route::put('/work-schedules/{id}/reactivate', [WorkScheduleController::class, 'reactivateSchedule'])->whereNumber('id');
        Route::delete('/work-schedules/{id}', [WorkScheduleController::class, 'deleteSchedule'])->whereNumber('id');
        Route::get('/employees/{id}/work-schedules', [EmployeeWorkScheduleController::class, 'listAssignments'])->whereNumber('id');
        Route::post('/employees/{id}/work-schedules', [EmployeeWorkScheduleController::class, 'assignSchedule'])->whereNumber('id');
        Route::get('/holidays', [HolidayController::class, 'listHolidays']);
        Route::post('/holidays', [HolidayController::class, 'createHoliday']);
        Route::put('/holidays/{id}', [HolidayController::class, 'updateHoliday'])->whereNumber('id');
        Route::delete('/holidays/{id}', [HolidayController::class, 'deleteHoliday'])->whereNumber('id');
        Route::get('/daily-records', [DailyRecordController::class, 'listDailyRecords']);
        Route::get('/time-corrections', [TimeCorrectionController::class, 'listCorrections']);
        Route::post('/time-corrections', [TimeCorrectionController::class, 'createCorrection']);
        Route::get('/time-corrections/{id}', [TimeCorrectionController::class, 'showCorrection'])->whereNumber('id');
        Route::put('/time-corrections/{id}/approve', [TimeCorrectionController::class, 'approveCorrection'])->whereNumber('id');
        Route::put('/time-corrections/{id}/reject', [TimeCorrectionController::class, 'rejectCorrection'])->whereNumber('id');
        Route::get('/overtime-requests', [OvertimeRequestController::class, 'listRequests']);
        Route::post('/overtime-requests', [OvertimeRequestController::class, 'createRequest']);
        Route::get('/overtime-requests/{id}', [OvertimeRequestController::class, 'showRequest'])->whereNumber('id');
        Route::put('/overtime-requests/{id}/approve', [OvertimeRequestController::class, 'approveRequest'])->whereNumber('id');
        Route::put('/overtime-requests/{id}/reject', [OvertimeRequestController::class, 'rejectRequest'])->whereNumber('id');
        Route::get('/pay-periods/{id}/timekeeping-summary', [TimekeepingSummaryController::class, 'showSummary'])->whereNumber('id');
    });

    // the leave routes have their own file so this one stays within the file-size limit
    Route::prefix('hr')->middleware(['auth:sanctum', 'role:'.implode(',', Role::HR_ROLES), 'password.changed'])->group(base_path('routes/hr-leave.php'));

    // the payroll run routes; the approve route adds the admin-only role inside the file
    Route::prefix('hr')->middleware(['auth:sanctum', 'role:'.implode(',', Role::HR_ROLES), 'password.changed'])->group(base_path('routes/hr-payroll.php'));

    // the year-end payroll routes (13th month, annualization, final pay, certificate of employment, exemption ceilings)
    Route::prefix('hr')->middleware(['auth:sanctum', 'role:'.implode(',', Role::HR_ROLES), 'password.changed'])->group(base_path('routes/hr-year-end.php'));

    // self-service routes for every staff role; the employee comes from the token, never from input
    Route::prefix('me')->middleware(['auth:sanctum', 'role:'.implode(',', Role::EMPLOYEE_ROLES), 'password.changed'])->group(base_path('routes/me.php'));

    // HR login creation and change-request review
    Route::prefix('hr')->middleware(['auth:sanctum', 'role:'.implode(',', Role::HR_ROLES), 'password.changed'])->group(base_path('routes/hr-self-service.php'));

    Route::middleware(['auth:sanctum', 'role:'.Role::ADMIN, 'password.changed'])->group(function () {
        Route::put('/disbursement-vouchers/{id}/approve', [DisbursementVoucherController::class, 'approveVoucher'])->whereNumber('id');
        Route::post('/accounting-periods/reopen', [AccountingPeriodController::class, 'reopenPeriod']);
        Route::get('/hr/audit-logs', [HrEmployeeAuditController::class, 'listAuditLogs']);
        Route::get('/employer-profile', [EmployerProfileController::class, 'showProfile']);
        Route::put('/employer-profile', [EmployerProfileController::class, 'updateProfile']);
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
