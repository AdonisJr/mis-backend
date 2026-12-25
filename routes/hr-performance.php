<?php

use App\Http\Controllers\PerformanceReviewController;
use App\Http\Controllers\ReviewCycleController;
use App\Http\Controllers\ReviewObservationController;
use App\Http\Controllers\ReviewTemplateController;
use App\Http\Controllers\ReviewTemplateCopyController;
use Illuminate\Support\Facades\Route;

Route::get('/review-templates', [ReviewTemplateController::class, 'listTemplates']);
Route::post('/review-templates', [ReviewTemplateController::class, 'createTemplate']);
Route::get('/review-templates/{id}', [ReviewTemplateController::class, 'showTemplate'])->whereNumber('id');
Route::put('/review-templates/{id}', [ReviewTemplateController::class, 'updateTemplate'])->whereNumber('id');
Route::delete('/review-templates/{id}', [ReviewTemplateController::class, 'deleteTemplate'])->whereNumber('id');
Route::put('/review-templates/{id}/deactivate', [ReviewTemplateController::class, 'deactivateTemplate'])->whereNumber('id');
Route::put('/review-templates/{id}/reactivate', [ReviewTemplateController::class, 'reactivateTemplate'])->whereNumber('id');
Route::post('/review-templates/{id}/copy', [ReviewTemplateCopyController::class, 'copyTemplate'])->whereNumber('id');
Route::get('/review-cycles', [ReviewCycleController::class, 'listCycles']);
Route::post('/review-cycles', [ReviewCycleController::class, 'createCycle']);
Route::get('/review-cycles/{id}', [ReviewCycleController::class, 'showCycle'])->whereNumber('id');
Route::put('/review-cycles/{id}', [ReviewCycleController::class, 'updateCycle'])->whereNumber('id');
Route::delete('/review-cycles/{id}', [ReviewCycleController::class, 'deleteCycle'])->whereNumber('id');
Route::put('/review-cycles/{id}/open', [ReviewCycleController::class, 'openCycle'])->whereNumber('id');
Route::put('/review-cycles/{id}/close', [ReviewCycleController::class, 'closeCycle'])->whereNumber('id');
Route::get('/performance-reviews', [PerformanceReviewController::class, 'listReviews']);
Route::get('/performance-reviews/{id}', [PerformanceReviewController::class, 'showReview'])->whereNumber('id');
Route::put('/performance-reviews/{id}/scores', [PerformanceReviewController::class, 'saveScores'])->whereNumber('id');
Route::put('/performance-reviews/{id}/goals', [PerformanceReviewController::class, 'replaceGoals'])->whereNumber('id');
Route::put('/performance-reviews/{id}/submit', [PerformanceReviewController::class, 'submitReview'])->whereNumber('id');
Route::put('/performance-reviews/{id}/reopen', [PerformanceReviewController::class, 'reopenReview'])->whereNumber('id');
Route::put('/performance-reviews/{id}/acknowledge', [PerformanceReviewController::class, 'acknowledgeReview'])->whereNumber('id');
Route::put('/performance-reviews/{id}/reviewer', [PerformanceReviewController::class, 'assignReviewer'])->whereNumber('id');
Route::get('/employees/{id}/performance-reviews', [PerformanceReviewController::class, 'listEmployeeReviews'])->whereNumber('id');
Route::post('/performance-reviews/{id}/observations', [ReviewObservationController::class, 'createObservation'])->whereNumber('id');
Route::put('/review-observations/{id}', [ReviewObservationController::class, 'updateObservation'])->whereNumber('id');
Route::delete('/review-observations/{id}', [ReviewObservationController::class, 'deleteObservation'])->whereNumber('id');
