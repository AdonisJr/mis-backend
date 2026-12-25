<?php

namespace App\Http\Requests;

use App\Models\ClassroomObservation;
use App\Models\PerformanceReview;

class UpdateClassroomObservationRequest extends StoreClassroomObservationRequest
{
    // the route id is the observation id; its review is the one the own-review check is about
    protected function findPerformanceReview(): PerformanceReview
    {
        $observation = ClassroomObservation::findOrFail($this->route('id'));

        return PerformanceReview::with('employee')->findOrFail($observation->performance_review_id);
    }
}
