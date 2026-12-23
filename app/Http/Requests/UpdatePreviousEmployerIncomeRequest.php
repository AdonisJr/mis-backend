<?php

namespace App\Http\Requests;

use App\Models\PreviousEmployerIncome;

class UpdatePreviousEmployerIncomeRequest extends StorePreviousEmployerIncomeRequest
{
    // the route names the income, and the employee is the one it belongs to; an unknown income skips the check and the controller answers 404
    protected function findEmployeeId(): int
    {
        return (int) PreviousEmployerIncome::whereKey($this->findOwnId())->value('employee_id');
    }

    protected function findOwnId(): ?int
    {
        return (int) $this->route('id');
    }
}
