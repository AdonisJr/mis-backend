<?php

use App\Http\Controllers\CertificateOfEmploymentController;
use App\Http\Controllers\FinalPayController;
use App\Http\Controllers\PreviousEmployerIncomeController;
use App\Http\Controllers\TaxAnnualizationController;
use App\Http\Controllers\TaxExemptionCeilingController;
use App\Http\Controllers\ThirteenthMonthController;
use Illuminate\Support\Facades\Route;

Route::get('/thirteenth-month', [ThirteenthMonthController::class, 'listPreview']);
Route::post('/thirteenth-month-runs', [ThirteenthMonthController::class, 'createRun']);
Route::get('/annualization', [TaxAnnualizationController::class, 'listPreview']);
Route::post('/annualization-runs', [TaxAnnualizationController::class, 'createRun']);
Route::get('/tax-annualizations', [TaxAnnualizationController::class, 'listResults']);
Route::get('/employees/{id}/previous-employer-incomes', [PreviousEmployerIncomeController::class, 'listIncomes'])->whereNumber('id');
Route::post('/employees/{id}/previous-employer-incomes', [PreviousEmployerIncomeController::class, 'createIncome'])->whereNumber('id');
Route::put('/previous-employer-incomes/{id}', [PreviousEmployerIncomeController::class, 'updateIncome'])->whereNumber('id');
Route::delete('/previous-employer-incomes/{id}', [PreviousEmployerIncomeController::class, 'deleteIncome'])->whereNumber('id');
Route::get('/employees/{id}/final-pay', [FinalPayController::class, 'showSummary'])->whereNumber('id');
Route::post('/employees/{id}/final-pay', [FinalPayController::class, 'createRun'])->whereNumber('id');
Route::get('/employees/{id}/certificate-of-employment', [CertificateOfEmploymentController::class, 'showCertificate'])->whereNumber('id');
Route::get('/tax-exemption-ceilings', [TaxExemptionCeilingController::class, 'listCeilings']);
Route::post('/tax-exemption-ceilings', [TaxExemptionCeilingController::class, 'createCeiling']);
