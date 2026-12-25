<?php

use App\Http\Controllers\BenefitEnrollmentController;
use App\Http\Controllers\BenefitPlanController;
use App\Http\Controllers\BenefitPlanRateController;
use App\Http\Controllers\BenefitReportController;
use App\Http\Controllers\EmployeeDependentController;
use Illuminate\Support\Facades\Route;

Route::get('/employees/{id}/dependents', [EmployeeDependentController::class, 'listDependents'])->whereNumber('id');
Route::post('/employees/{id}/dependents', [EmployeeDependentController::class, 'createDependent'])->whereNumber('id');
Route::put('/employee-dependents/{id}', [EmployeeDependentController::class, 'updateDependent'])->whereNumber('id');
Route::delete('/employee-dependents/{id}', [EmployeeDependentController::class, 'deleteDependent'])->whereNumber('id');
Route::get('/benefit-plans', [BenefitPlanController::class, 'listPlans']);
Route::post('/benefit-plans', [BenefitPlanController::class, 'createPlan']);
Route::get('/benefit-plans/{id}', [BenefitPlanController::class, 'showPlan'])->whereNumber('id');
Route::put('/benefit-plans/{id}', [BenefitPlanController::class, 'updatePlan'])->whereNumber('id');
Route::delete('/benefit-plans/{id}', [BenefitPlanController::class, 'deletePlan'])->whereNumber('id');
Route::put('/benefit-plans/{id}/deactivate', [BenefitPlanController::class, 'deactivatePlan'])->whereNumber('id');
Route::put('/benefit-plans/{id}/reactivate', [BenefitPlanController::class, 'reactivatePlan'])->whereNumber('id');
Route::post('/benefit-plans/{id}/rates', [BenefitPlanRateController::class, 'createRate'])->whereNumber('id');
Route::get('/benefit-plans/{id}/enrollments', [BenefitEnrollmentController::class, 'listPlanEnrollments'])->whereNumber('id');
Route::get('/employees/{id}/benefit-enrollments', [BenefitEnrollmentController::class, 'listEmployeeEnrollments'])->whereNumber('id');
Route::post('/employees/{id}/benefit-enrollments', [BenefitEnrollmentController::class, 'createEnrollment'])->whereNumber('id');
Route::put('/benefit-enrollments/{id}/end', [BenefitEnrollmentController::class, 'endEnrollment'])->whereNumber('id');
Route::delete('/benefit-enrollments/{id}', [BenefitEnrollmentController::class, 'deleteEnrollment'])->whereNumber('id');
Route::get('/benefit-reports/enrollments', [BenefitReportController::class, 'showEnrollmentReport']);
Route::get('/benefit-reports/premium-summary', [BenefitReportController::class, 'showPremiumSummary']);
Route::get('/benefit-reports/coverage-gaps', [BenefitReportController::class, 'showCoverageGaps']);
