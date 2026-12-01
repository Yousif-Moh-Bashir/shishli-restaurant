<?php

namespace App\Http\Requests\Finance;

use App\Services\Finance\Money;

class ItemProfitItemRequest extends FinanceRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('finance.item_profits.catalog.manage');
    }

    public function rules(): array
    {
        $editing = $this->route('uuid') !== null;

        return [
            'branch_uuid' => [$editing ? 'prohibited' : 'required', 'uuid'],
            'name' => ['required', 'string', 'max:160'],
            'category' => ['nullable', 'string', 'max:150'],
            'aliases' => ['sometimes', 'array', 'list', 'max:30'],
            'aliases.*' => ['required', 'string', 'max:160'],
            'sale_price' => ['required', Money::RULE],
            'production_cost' => ['required', Money::RULE],
            'is_active' => ['required', 'boolean'],
            'version' => [$editing ? 'required' : 'prohibited', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
