<?php

use App\Http\Controllers\PayrollAdjustmentController;
use App\Http\Controllers\PayrollBankFileController;
use App\Http\Controllers\PayrollExclusionController;
use App\Http\Controllers\PayrollPaymentController;
use App\Http\Controllers\PayrollRegisterController;
use App\Http\Controllers\PayrollRunController;
use App\Http\Controllers\PayrollRunDecisionController;
use App\Http\Controllers\PayrollRunLineController;
use App\Http\Controllers\PayslipController;
use App\Http\Controllers\PayslipEmailController;
use App\Models\Role;
use Illuminate\Support\Facades\Route;

Route::get('/payroll-runs', [PayrollRunController::class, 'listRuns']);
Route::post('/payroll-runs', [PayrollRunController::class, 'createRun']);
Route::get('/payroll-runs/{id}', [PayrollRunController::class, 'showRun'])->whereNumber('id');
Route::put('/payroll-runs/{id}/compute', [PayrollRunDecisionController::class, 'computeRun'])->whereNumber('id');
Route::put('/payroll-runs/{id}/approve', [PayrollRunDecisionController::class, 'approveRun'])->whereNumber('id')->middleware('role:'.implode(',', Role::PAYROLL_APPROVER_ROLES));
Route::put('/payroll-runs/{id}/cancel', [PayrollRunDecisionController::class, 'cancelRun'])->whereNumber('id');
Route::post('/payroll-runs/{id}/exclusions', [PayrollExclusionController::class, 'createExclusion'])->whereNumber('id');
Route::delete('/payroll-run-exclusions/{id}', [PayrollExclusionController::class, 'deleteExclusion'])->whereNumber('id');
Route::post('/payroll-runs/{id}/adjustments', [PayrollAdjustmentController::class, 'createAdjustment'])->whereNumber('id');
Route::put('/payroll-run-adjustments/{id}', [PayrollAdjustmentController::class, 'updateAdjustment'])->whereNumber('id');
Route::delete('/payroll-run-adjustments/{id}', [PayrollAdjustmentController::class, 'deleteAdjustment'])->whereNumber('id');
Route::get('/payroll-run-lines/{id}', [PayrollRunLineController::class, 'showLine'])->whereNumber('id');
Route::get('/payroll-runs/{id}/register', [PayrollRegisterController::class, 'showRegister'])->whereNumber('id');
Route::post('/payroll-runs/{id}/payments', [PayrollPaymentController::class, 'recordRunPayment'])->whereNumber('id');
Route::post('/payroll-runs/{id}/line-payments', [PayrollPaymentController::class, 'recordLinePayment'])->whereNumber('id');
Route::get('/payroll-runs/{id}/bank-file', [PayrollBankFileController::class, 'downloadBankFile'])->whereNumber('id');
Route::get('/payroll-runs/{id}/payslips', [PayslipController::class, 'listRunPayslips'])->whereNumber('id');
Route::post('/payroll-runs/{id}/payslips/generate', [PayslipController::class, 'generatePayslips'])->whereNumber('id');
Route::get('/payroll-runs/{id}/payslips/file', [PayslipController::class, 'downloadRunPayslips'])->whereNumber('id');
Route::get('/payslips/{id}/file', [PayslipController::class, 'downloadPayslip'])->whereNumber('id');
Route::get('/employees/{id}/payslips', [PayslipController::class, 'listEmployeePayslips'])->whereNumber('id');
Route::post('/payroll-runs/{id}/payslip-emails', [PayslipEmailController::class, 'sendRunEmails'])->whereNumber('id');
Route::post('/payslips/{id}/resend', [PayslipEmailController::class, 'resendEmail'])->whereNumber('id');
