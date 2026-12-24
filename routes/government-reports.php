<?php

use App\Http\Controllers\GovernmentReportController;
use Illuminate\Support\Facades\Route;

// mounted under /reports with the REMITTANCE_ROLES middleware in routes/api.php
Route::get('/sss-contribution-list', [GovernmentReportController::class, 'showSssContributionList']);
Route::get('/philhealth-remittance', [GovernmentReportController::class, 'showPhilHealthRemittance']);
Route::get('/pagibig-contributions', [GovernmentReportController::class, 'showPagIbigContributions']);
Route::get('/loan-remittance', [GovernmentReportController::class, 'showLoanRemittance']);
Route::get('/bir-1601c', [GovernmentReportController::class, 'showBir1601c']);
Route::get('/bir-2316', [GovernmentReportController::class, 'showBir2316']);
Route::get('/alphalist', [GovernmentReportController::class, 'showAlphalist']);
