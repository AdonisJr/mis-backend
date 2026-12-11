<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListAccountOptionsRequest;
use App\Http\Resources\AccountOptionResource;
use App\Models\Account;
use App\Models\PayItemType;
use Illuminate\Http\JsonResponse;

class AccountOptionController extends Controller
{
    public function listAccountOptions(ListAccountOptionsRequest $request): JsonResponse
    {
        $accounts = Account::query()
            ->where('is_active', true)
            ->when($request->filled('kind'), fn ($query) => $query->whereIn('type', PayItemType::ACCOUNT_TYPES_BY_KIND[$request->validated('kind')]))
            ->orderBy('code')
            ->orderBy('id')
            ->get();

        return response()->json(['account_options' => AccountOptionResource::collection($accounts)]);
    }
}
