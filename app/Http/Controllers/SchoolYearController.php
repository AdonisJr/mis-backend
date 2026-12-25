<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSchoolYearRequest;
use App\Http\Requests\UpdateSchoolYearRequest;
use App\Http\Resources\SchoolYearResource;
use App\Models\SchoolYear;
use App\Models\Term;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class SchoolYearController extends Controller
{
    public const ACTIVE_DELETE_MESSAGE = 'The active school year cannot be deleted.';

    public const SECTIONS_DELETE_MESSAGE = 'The school year has sections and cannot be deleted.';

    public const FEE_SCHEDULES_DELETE_MESSAGE = 'The school year has fee schedules and cannot be deleted.';

    public const PAYMENT_PLANS_DELETE_MESSAGE = 'The school year has payment plans and cannot be deleted.';

    public const STUDENT_DISCOUNTS_DELETE_MESSAGE = 'The school year has student discounts and cannot be deleted.';

    public const ASSESSMENTS_DELETE_MESSAGE = 'The school year has assessments and cannot be deleted.';

    public const CURRICULUM_DELETE_MESSAGE = 'The school year has curriculum entries and cannot be deleted.';

    public const REVIEW_CYCLES_DELETE_MESSAGE = 'The school year has review cycles and cannot be deleted.';

    private const TRANSACTION_ATTEMPTS = 3;

    public function listSchoolYears(): JsonResponse
    {
        $schoolYears = SchoolYear::withCount('terms')->orderByDesc('start_date')->orderByDesc('id')->get();

        return response()->json([
            'school_years' => SchoolYearResource::collection($schoolYears),
        ]);
    }

    public function createSchoolYear(StoreSchoolYearRequest $request): JsonResponse
    {
        $schoolYear = SchoolYear::create($request->validated())->loadCount('terms');

        return response()->json([
            'school_year' => SchoolYearResource::make($schoolYear),
        ], Response::HTTP_CREATED);
    }

    public function updateSchoolYear(UpdateSchoolYearRequest $request, int $id): JsonResponse
    {
        $schoolYear = SchoolYear::findOrFail($id);
        $schoolYear->update($request->validated());
        $schoolYear->loadCount('terms');

        return response()->json([
            'school_year' => SchoolYearResource::make($schoolYear),
        ]);
    }

    public function deleteSchoolYear(int $id): Response
    {
        $schoolYear = SchoolYear::findOrFail($id);
        // an active year skips this check so the conditional delete below answers with the active-year message first
        $hasBlockingSections = ! $schoolYear->is_active && $schoolYear->sections()->exists();

        if ($hasBlockingSections) {
            return response()->json(['message' => self::SECTIONS_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $hasBlockingFeeSchedules = ! $schoolYear->is_active && $schoolYear->feeSchedules()->exists();

        if ($hasBlockingFeeSchedules) {
            return response()->json(['message' => self::FEE_SCHEDULES_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $hasBlockingPaymentPlans = ! $schoolYear->is_active && $schoolYear->paymentPlans()->exists();

        if ($hasBlockingPaymentPlans) {
            return response()->json(['message' => self::PAYMENT_PLANS_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $hasBlockingStudentDiscounts = ! $schoolYear->is_active && $schoolYear->studentDiscounts()->exists();

        if ($hasBlockingStudentDiscounts) {
            return response()->json(['message' => self::STUDENT_DISCOUNTS_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $hasBlockingAssessments = ! $schoolYear->is_active && $schoolYear->assessments()->exists();

        if ($hasBlockingAssessments) {
            return response()->json(['message' => self::ASSESSMENTS_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $hasBlockingCurriculum = ! $schoolYear->is_active && $schoolYear->curriculumEntries()->exists();

        if ($hasBlockingCurriculum) {
            return response()->json(['message' => self::CURRICULUM_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $hasBlockingReviewCycles = ! $schoolYear->is_active && $schoolYear->reviewCycles()->exists();

        if ($hasBlockingReviewCycles) {
            return response()->json(['message' => self::REVIEW_CYCLES_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $deletedCount = SchoolYear::whereKey($id)->where('is_active', false)->delete();

        // the conditional delete is the guard, so a concurrent set-active cannot slip in between check and delete
        if ($deletedCount === 0) {
            return response()->json(['message' => self::ACTIVE_DELETE_MESSAGE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->noContent();
    }

    public function setActiveSchoolYear(int $id): JsonResponse
    {
        $activeSchoolYear = DB::transaction(function () use ($id) {
            $schoolYear = SchoolYear::findOrFail($id);
            // unconditional update locks every row, so concurrent set-active calls serialize and cannot leave two active rows
            SchoolYear::query()->update(['is_active' => false]);
            SchoolYear::whereKey($id)->update(['is_active' => true]);
            // clears only an active term outside the year being activated, so re-activating the same year keeps its term
            Term::where('is_active', true)->where('school_year_id', '!=', $id)->update(['is_active' => false]);

            return $schoolYear->refresh()->loadCount('terms');
        }, self::TRANSACTION_ATTEMPTS);

        return response()->json([
            'school_year' => SchoolYearResource::make($activeSchoolYear),
        ]);
    }

    public function fetchActiveSchoolYear(): JsonResponse
    {
        $activeSchoolYear = SchoolYear::withCount('terms')->where('is_active', true)->first();

        if (! $activeSchoolYear) {
            return response()->json(['school_year' => null]);
        }

        return response()->json([
            'school_year' => SchoolYearResource::make($activeSchoolYear),
        ]);
    }
}
