<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Finance\ItemProfitAnalytics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ItemProfitAnalyticsController extends Controller
{
    private const PRESETS = ['today', 'yesterday', 'week', 'last_week', 'month', 'last_month', 'custom', 'all'];

    public function __construct(private ItemProfitAnalytics $analytics) {}

    private function filters(Request $request): array
    {
        return $request->validate([
            'branch_uuid' => ['required', 'uuid'], 'preset' => ['sometimes', Rule::in(self::PRESETS)],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'compare' => ['nullable', Rule::in(['previous', 'custom'])],
            'compare_from' => ['nullable', 'date_format:Y-m-d'], 'compare_to' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:160'], 'category' => ['nullable', 'string', 'max:150'],
            'uncategorized' => ['sometimes', 'boolean'],
            'kind' => ['sometimes', Rule::in(['all', 'sold', 'unsold', 'loss'])],
            'sort' => ['sometimes', Rule::in(['name', 'category', 'quantity', 'sales', 'cost', 'profit', 'margin', 'average_profit', 'contribution'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'sale_price_page' => ['sometimes', 'integer', 'min:1'], 'production_cost_page' => ['sometimes', 'integer', 'min:1'],
        ]);
    }

    private function scope(Request $request): array
    {
        $filters = $this->filters($request);
        if ($filters['uncategorized'] ?? false) {
            $filters['category'] = '';
        }

        return [$this->analytics->branch($request->user(), $filters['branch_uuid']),
            $this->analytics->period($filters['preset'] ?? 'all', $filters['from'] ?? null, $filters['to'] ?? null), $filters];
    }

    public function dashboard(Request $request): JsonResponse
    {
        [$branch, $period, $filters] = $this->scope($request);
        $previousPreset = ['today' => 'yesterday', 'week' => 'last_week', 'month' => 'last_month'][$filters['preset'] ?? 'all'] ?? null;
        $previous = match ($filters['compare'] ?? null) {
            'previous' => $previousPreset ? $this->analytics->period($previousPreset) : null,
            'custom' => $this->analytics->period('custom', $filters['compare_from'] ?? null, $filters['compare_to'] ?? null),
            default => null,
        };

        return ApiResponse::success($this->analytics->dashboard($branch, $period, $previous));
    }

    public function index(Request $request): JsonResponse
    {
        [$branch, $period, $filters] = $this->scope($request);

        return ApiResponse::success($this->analytics->analysis($branch, $period, $filters));
    }

    public function detail(Request $request, string $uuid): JsonResponse
    {
        [$branch, $period] = $this->scope($request);

        return ApiResponse::success($this->analytics->detail($request->user(), $branch, $uuid, $period));
    }

    private function csvText(?string $value): string
    {
        $value ??= '';

        return preg_match('/\A(?:[\x00-\x20\p{Z}\p{Cf}]*[=+\-@＝＋－＠]|[\t\r\n])/u', $value) ? "'".$value : $value;
    }

    public function export(Request $request): StreamedResponse
    {
        [$branch, $period, $filters] = $this->scope($request);
        $filters += $request->validate(['export' => ['required', Rule::in(['reports', 'items'])]]);
        $reports = $filters['export'] === 'reports';
        $rows = $this->analytics->exportRows($branch, $period, $filters);
        $profit = $reports ? '0' : $this->analytics->totals($branch, $period)['profit'];

        return response()->streamDownload(function () use ($rows, $reports, $profit): void {
            $file = fopen('php://output', 'wb');
            fwrite($file, "\xEF\xBB\xBF");
            $head = $reports ? ['مرجع التقرير', 'من', 'إلى'] : ['الصنف', 'التصنيف'];
            $extra = $reports ? [] : ['متوسط الربح', 'المساهمة %'];
            fputcsv($file, [...$head, 'الكمية', 'المبيعات', 'التكلفة', 'ربح الأصناف', 'الهامش %', ...$extra], ',', '"', '', "\r\n");
            $totals = array_fill_keys(['quantity', 'sales', 'cost', 'profit'], '0');
            foreach ($rows->cursor() as $row) {
                $labels = $reports ? [$row->external_reference ?: $row->source, $row->sales_from, $row->sales_to] : [$row->name, $row->category ?: 'غير مصنف'];
                $values = [];
                foreach ($totals as $key => $current) {
                    $values[] = (string) $row->{$key};
                    $totals[$key] = bcadd($current, (string) $row->{$key}, $key === 'quantity' ? 4 : 6);
                }
                fputcsv($file, [...array_map($this->csvText(...), $labels), ...$values,
                    $this->margin((string) $row->profit, (string) $row->sales),
                    ...($reports ? [] : $this->itemRatios((string) $row->profit, (string) $row->quantity, $profit))], ',', '"', '', "\r\n");
            }
            $tail = array_pad(['الإجمالي'], count($head), '');
            fputcsv($file, [...$tail, ...array_values($totals), $this->margin($totals['profit'], $totals['sales']),
                ...($reports ? [] : $this->itemRatios($totals['profit'], $totals['quantity'], $profit))], ',', '"', '', "\r\n");
            fclose($file);
        }, 'item-profits-'.$filters['export'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private function margin(string $profit, string $sales): string
    {
        return bccomp($sales, '0', 6) === 0 ? '' : bcdiv(bcmul($profit, '100', 6), $sales, 4);
    }

    private function itemRatios(string $profit, string $quantity, string $totalProfit): array
    {
        return [bccomp($quantity, '0', 4) === 0 ? '' : bcdiv($profit, $quantity, 4),
            bccomp($totalProfit, '0', 6) > 0 ? $this->margin($profit, $totalProfit) : ''];
    }
}
