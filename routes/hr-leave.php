<?php

use App\Http\Controllers\LeaveBalanceAdjustmentController;
use App\Http\Controllers\LeaveBalanceController;
use App\Http\Controllers\LeaveCalendarController;
use App\Http\Controllers\LeaveCarryOverController;
use App\Http\Controllers\LeaveRequestController;
use App\Http\Controllers\LeaveRequestDecisionController;
use App\Http\Controllers\LeaveTypeController;
use Illuminate\Support\Facades\Route;

Route::get('/leave-types', [LeaveTypeController::class, 'listTypes']);
Route::post('/leave-types', [LeaveTypeController::class, 'createType']);
Route::get('/leave-types/{id}', [LeaveTypeController::class, 'showType'])->whereNumber('id');
Route::put('/leave-types/{id}', [LeaveTypeController::class, 'updateType'])->whereNumber('id');
Route::put('/leave-types/{id}/deactivate', [LeaveTypeController::class, 'deactivateType'])->whereNumber('id');
Route::put('/leave-types/{id}/reactivate', [LeaveTypeController::class, 'reactivateType'])->whereNumber('id');
Route::delete('/leave-types/{id}', [LeaveTypeController::class, 'deleteType'])->whereNumber('id');
Route::get('/leave-balances', [LeaveBalanceController::class, 'listBalances']);
Route::get('/employees/{id}/leave-balances', [LeaveBalanceController::class, 'listEmployeeBalances'])->whereNumber('id');
Route::get('/leave-balances/{id}', [LeaveBalanceController::class, 'showBalance'])->whereNumber('id');
Route::post('/leave-balances/adjustments', [LeaveBalanceAdjustmentController::class, 'adjustBalance']);
Route::post('/leave-balances/carry-over', [LeaveCarryOverController::class, 'carryOverYear']);
Route::get('/leave-requests', [LeaveRequestController::class, 'listRequests']);
Route::get('/leave-requests/day-count', [LeaveRequestController::class, 'previewDayCount']);
Route::post('/leave-requests', [LeaveRequestController::class, 'createRequest']);
Route::get('/leave-requests/{id}', [LeaveRequestController::class, 'showRequest'])->whereNumber('id');
Route::put('/leave-requests/{id}/approve', [LeaveRequestDecisionController::class, 'approveRequest'])->whereNumber('id');
Route::put('/leave-requests/{id}/reject', [LeaveRequestDecisionController::class, 'rejectRequest'])->whereNumber('id');
Route::put('/leave-requests/{id}/cancel', [LeaveRequestDecisionController::class, 'cancelRequest'])->whereNumber('id');
Route::get('/leave-calendar', [LeaveCalendarController::class, 'showCalendar']);
