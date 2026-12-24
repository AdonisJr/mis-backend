<?php

use App\Http\Controllers\EmployeeChangeRequestController;
use App\Http\Controllers\HrEmployeeLinkController;
use Illuminate\Support\Facades\Route;

Route::post('/employees/{id}/login', [HrEmployeeLinkController::class, 'createLogin'])->whereNumber('id');
Route::get('/change-requests', [EmployeeChangeRequestController::class, 'listRequests']);
Route::get('/change-requests/{id}', [EmployeeChangeRequestController::class, 'showRequest'])->whereNumber('id');
Route::put('/change-requests/{id}/approve', [EmployeeChangeRequestController::class, 'approveRequest'])->whereNumber('id');
Route::put('/change-requests/{id}/reject', [EmployeeChangeRequestController::class, 'rejectRequest'])->whereNumber('id');
