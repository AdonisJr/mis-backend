<?php

namespace App\Http\Requests\Concerns;

use App\Models\PerformanceReview;

trait AuthorizesPerformanceReviewWrite
{
    use RefusesWithMessage;

    abstract protected function findPerformanceReview(): PerformanceReview;

    // the lookup runs in authorize(), which runs before the rules, so a missing row is a 404 before the own-review check
    public function authorize(): bool
    {
        return ! $this->findPerformanceReview()->isAboutUser($this->user());
    }

    protected function resolveNotPermittedMessage(): string
    {
        return PerformanceReview::OWN_REVIEW_MESSAGE;
    }
}
