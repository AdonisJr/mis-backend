<?php

namespace App\Http\Requests;

use App\Models\PayItemType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Validator;

class UpdatePayItemTypeRequest extends StorePayItemTypeRequest
{
    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            ...parent::after(),
            fn (Validator $validator) => $this->rejectSystemChange($validator),
            fn (Validator $validator) => $this->rejectUsedKindChange($validator),
        ];
    }

    protected function buildSameNameQuery(): Builder
    {
        return parent::buildSameNameQuery()->whereKeyNot($this->route('id'));
    }

    protected function buildSameCodeQuery(): Builder
    {
        return parent::buildSameCodeQuery()->whereKeyNot($this->route('id'));
    }

    // the current account stays accepted even when it breaks the rule or is inactive, so a seeded type keeps its account on a rename
    protected function isCurrentAccount(): bool
    {
        return (int) $this->input('account_id') === PayItemType::find($this->route('id'))?->account_id;
    }

    // resolved here, not in rules(), so an id that does not exist still validates first and answers 404 afterwards
    private function rejectSystemChange(Validator $validator): void
    {
        $payItemType = PayItemType::find($this->route('id'));

        if ($payItemType === null || ! $payItemType->is_system) {
            return;
        }

        foreach (['code', 'kind'] as $fixedField) {
            if (! $validator->errors()->has($fixedField) && $this->input($fixedField) !== $payItemType->{$fixedField}) {
                $validator->errors()->add($fixedField, self::SYSTEM_FIXED_MESSAGE);
            }
        }
    }

    private function rejectUsedKindChange(Validator $validator): void
    {
        $payItemType = PayItemType::find($this->route('id'));

        if ($payItemType === null || $validator->errors()->has('kind') || $this->input('kind') === $payItemType->kind) {
            return;
        }

        if ($payItemType->isUsed()) {
            $validator->errors()->add('kind', self::KIND_USED_MESSAGE);
        }
    }
}
