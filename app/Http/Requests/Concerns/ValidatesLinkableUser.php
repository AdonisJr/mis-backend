<?php

namespace App\Http\Requests\Concerns;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Validation\Validator;

trait ValidatesLinkableUser
{
    public const USER_LINKED_MESSAGE = 'The user is already linked to another employee.';

    public const USER_NOT_STAFF_MESSAGE = 'Only a staff login can be linked to an employee.';

    protected function rejectUnlinkableUser(Validator $validator, ?int $ownEmployeeId): void
    {
        $userId = $this->input('user_id');

        if ($validator->errors()->has('user_id') || $userId === null) {
            return;
        }

        if (! User::employees()->whereKey($userId)->exists()) {
            $validator->errors()->add('user_id', self::USER_NOT_STAFF_MESSAGE);

            return;
        }

        $isLinkedElsewhere = Employee::where('user_id', $userId)
            ->when($ownEmployeeId !== null, fn ($query) => $query->whereKeyNot($ownEmployeeId))
            ->exists();

        if ($isLinkedElsewhere) {
            $validator->errors()->add('user_id', self::USER_LINKED_MESSAGE);
        }
    }
}
