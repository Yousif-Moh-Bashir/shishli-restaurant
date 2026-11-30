<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ItemProfitItemRequest;
use App\Http\Responses\ApiResponse;
use App\Services\Finance\ItemProfitCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ItemProfitCatalogController extends Controller
{
    public function __construct(private ItemProfitCatalog $catalog) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'branch_uuid' => ['required', 'uuid'],
            'q' => ['nullable', 'string', 'max:160'],
            'category' => ['nullable', 'string', 'max:150'],
            'uncategorized' => ['sometimes', 'boolean'],
            'status' => ['nullable', 'in:active,inactive'],
            'sort' => ['nullable', 'in:name,updated_at,sale_price,production_cost'],
            'direction' => ['nullable', 'in:asc,desc'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        return ApiResponse::success($this->catalog->index($request, $filters));
    }

    public function categories(Request $request): JsonResponse
    {
        $filters = $request->validate(['branch_uuid' => ['required', 'uuid']]);

        return ApiResponse::success($this->catalog->categories($request->user(), $filters['branch_uuid']));
    }

    public function store(ItemProfitItemRequest $request): JsonResponse
    {
        return ApiResponse::success($this->catalog->save($request->user(), $request->validated()), statusCode: 201);
    }

    public function update(ItemProfitItemRequest $request, string $uuid): JsonResponse
    {
        return ApiResponse::success($this->catalog->save($request->user(), $request->validated(), $uuid));
    }

    public function history(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['sale_price_page' => ['sometimes', 'integer', 'min:1'], 'production_cost_page' => ['sometimes', 'integer', 'min:1']]);

        return ApiResponse::success($this->catalog->history($request->user(), $uuid));
    }
}
