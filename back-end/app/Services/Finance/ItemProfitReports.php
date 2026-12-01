<?php

namespace App\Services\Finance;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ItemProfitReports
{
    public function __construct(private FinanceAccess $access) {}

    private function db(): ConnectionInterface
    {
        return DB::connection('item_profits');
    }

    private function reports(User $actor): Builder
    {
        return $this->db()->table('item_profit_reports')->whereIn('branch_id', $this->access->branches($actor)->pluck('id'))
            ->when(! $this->financial($actor), fn (Builder $query) => $query->where('created_by', $actor->id));
    }

    public function financial(User $actor): bool
    {
        return $actor->hasAnyPermission(['finance.item_profits.view', 'finance.item_profits.reports.review', 'finance.item_profits.reports.approve', 'finance.item_profits.reports.correct']);
    }

    private function report(User $actor, string $uuid, bool $lock = false): object
    {
        return $this->reports($actor)->where('uuid', $uuid)->when($lock, fn (Builder $query) => $query->lockForUpdate())->firstOrFail();
    }

    private function lockBranch(int $branch): void
    {
        // The duplicate-key update takes the exclusive lock in one statement.
        $this->db()->table('item_profit_report_locks')->upsert([['branch_id' => $branch]], ['branch_id'], ['branch_id']);
    }

    public function index(User $actor, array $filters): mixed
    {
        $query = $this->reports($actor);
        if (! empty($filters['branch_uuid'])) {
            $query->where('branch_id', $this->access->branch($actor, $filters['branch_uuid'])->id);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['from'])) {
            $query->where('sales_to', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->where('sales_from', '<=', $filters['to']);
        }
        if (! empty($filters['q'])) {
            $search = '%'.$filters['q'].'%';
            $query->where(fn (Builder $q) => $q->where('external_reference', 'like', $search)->orWhere('source', 'like', $search));
        }
        $page = $query->orderByDesc('sales_from')->orderByDesc('id')->paginate(25);
        $actors = User::whereIn('id', $page->pluck('approved_by')->filter())->pluck('name', 'id');
        $branches = $this->access->branches($actor)->pluck('name', 'id');

        return $page->through(fn ($report) => [
            ...$this->metadata($report), 'branch' => $branches[$report->branch_id] ?? null,
            'approved_by' => $actors[$report->approved_by] ?? null,
            'totals' => $this->financial($actor) && $report->status === 'approved' ? json_decode($report->totals, true) : null,
        ]);
    }

    public function create(User $actor, array $data): string
    {
        $branch = $this->access->branch($actor, $data['branch_uuid']);
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return $this->db()->transaction(function () use ($actor, $data, $branch, $hash): string {
            $key = $data['creation_key'];
            $uuid = (string) Str::uuid();
            $values = [
                'uuid' => $uuid, 'branch_id' => $branch->id, 'source' => $data['source'],
                'external_reference' => $data['external_reference'] ?? null, 'sales_from' => $data['sales_from'], 'sales_to' => $data['sales_to'],
                'created_by' => $actor->id, 'creation_key' => $key, 'creation_hash' => $hash, 'created_at' => now(), 'updated_at' => now(),
            ];
            $this->db()->table('item_profit_reports')->upsert([$values], ['created_by', 'creation_key'], ['creation_key']);
            $saved = $this->db()->table('item_profit_reports')->where('created_by', $actor->id)->where('creation_key', $key)->firstOrFail();
            abort_unless(hash_equals($saved->creation_hash, $hash), 409, 'مفتاح التسجيل مستخدم لبيانات مختلفة.');

            return $saved->uuid;
        }, 3);
    }

    public function detail(User $actor, string $uuid): array
    {
        $report = $this->report($actor, $uuid);
        $branch = $this->access->branches($actor)->whereKey($report->branch_id)->firstOrFail();
        $images = $this->images($report)->get(['uuid', 'page', 'width', 'height'])->map(fn ($image) => [...(array) $image,
            'can_exclude' => $report->status === 'draft',
        ]);
        $result = [...$this->metadata($report), 'branch_uuid' => $branch->uuid, 'branch' => $branch->name, 'images' => $images];
        if (! $this->financial($actor)) {
            return $result;
        }
        $lines = $this->lines($report);
        $events = $this->db()->table('item_profit_approval_events')->whereIn('report_id', $this->versions($report))
            ->orderBy('id')->get(['id', 'actor_id', 'action', 'reason', 'created_at', 'old_values', 'new_values']);
        $names = User::whereIn('id', $events->pluck('actor_id'))->pluck('name', 'id');
        $parent = $this->db()->table('item_profit_reports')->where('id', $report->replaces_id)->value('uuid');
        $revisions = $this->db()->table('item_profit_reports')->where('replaces_id', $report->id)->get(['uuid', 'status']);

        return [...$result, 'lines' => $lines, 'totals' => ItemProfitTotals::summarize($lines),
            'warnings' => $report->status === 'draft' ? $this->similar($report, $this->fingerprint($lines))->limit(10)->get(['uuid', 'sales_from', 'sales_to']) : [],
            'replaces' => $parent, 'revisions' => $revisions, 'events' => $events->map(fn ($event) => [
                'id' => $event->id, 'action' => $event->action, 'reason' => $event->reason, 'created_at' => $event->created_at,
                'actor' => $names[$event->actor_id] ?? null, 'before' => json_decode($event->old_values ?? 'null', true), 'after' => json_decode($event->new_values ?? 'null', true),
            ])];
    }

    public function preview(User $actor, string $uuid, array $input): array
    {
        $report = $this->report($actor, $uuid);
        abort_unless($report->status === 'draft', 409);
        $lines = $this->lines($report, $input);

        return ['lines' => $lines, 'totals' => ItemProfitTotals::summarize($lines)];
    }

    private function metadata(object $report): array
    {
        return collect((array) $report)->only(['uuid', 'source', 'external_reference', 'sales_from', 'sales_to', 'status', 'version', 'approved_at', 'cashier_printed_at'])->all();
    }

    public function importWorkbook(User $actor, array $data, UploadedFile $file, CashierWorkbook $reader): void
    {
        $branch = $this->access->branch($actor, $data['branch_uuid']);
        $path = $file->getRealPath();
        $workbook = $reader->read($path);
        $fileHash = hash_file('sha256', $path);
        $rows = array_map(fn ($line) => json_encode(array_values($line), JSON_THROW_ON_ERROR), $workbook['lines']);
        sort($rows);
        $payloadHash = hash('sha256', json_encode([$data['sales_from'], $data['sales_to'], $rows], JSON_THROW_ON_ERROR));
        $this->db()->transaction(function () use ($actor, $data, $branch, $workbook, $fileHash, $payloadHash): void {
            $this->lockBranch($branch->id);
            $reports = $this->db()->table('item_profit_reports');
            $duplicate = (clone $reports)->where('branch_id', $branch->id)
                ->where(fn (Builder $query) => $query->where('import_file_hash', $fileHash)->orWhere('import_payload_hash', $payloadHash))->first();
            if ($duplicate) {
                abort_unless($duplicate->import_file_hash === $fileHash
                    && (int) $duplicate->created_by === (int) $actor->id
                    && $duplicate->creation_key === $data['creation_key']
                    && $duplicate->sales_from === $data['sales_from'] && $duplicate->sales_to === $data['sales_to'], 409, 'سبق استيراد تقرير مطابق لهذا الفرع.');

                return;
            }
            $uuid = $this->create($actor, [...$data, 'source' => 'cashier-xlsx', 'file_hash' => $fileHash]);
            $report = (clone $reports)->where('uuid', $uuid);
            $report->update(['import_file_hash' => $fileHash, 'import_payload_hash' => $payloadHash, 'cashier_printed_at' => $workbook['printed_at']]);
            $id = $report->value('id');
            $match = $this->catalogMatcher($branch->id);
            $lines = [];
            foreach ($workbook['lines'] as $index => $line) {
                $lines[] = ['report_id' => $id, 'position' => $index + 1, 'item_id' => $match($line['name']),
                    'extracted_name' => $line['name'], 'extracted_quantity' => $line['quantity'], 'quantity' => $line['quantity'],
                    'extracted_unit' => $line['unit'], 'created_at' => now(), 'updated_at' => now()];
            }
            $this->db()->table('item_profit_report_lines')->insert($lines);
        }, 3);
    }

    private function catalogMatcher(int $branchId): \Closure
    {
        $items = $this->db()->table('item_profit_items')->where('branch_id', $branchId)->where('is_active', true)->pluck('name', 'id');
        $aliases = $this->db()->table('item_profit_item_aliases')->where('branch_id', $branchId)->where('is_active', true)
            ->whereIn('item_id', $items->keys())->get(['item_id', 'name']);
        $primary = $alternate = $normalized = [];
        $normalize = ItemProfitCatalog::normalizeName(...);
        foreach ($items as $item => $name) {
            $primary[$name][$item] = $normalized[$normalize($name)][$item] = true;
        }
        foreach ($aliases as $alias) {
            $alternate[$alias->name][$alias->item_id] = $normalized[$normalize($alias->name)][$alias->item_id] = true;
        }

        return static function (string $name) use ($primary, $alternate, $normalized, $normalize): ?int {
            $name = trim($name);
            $matches = $primary[$name] ?? $alternate[$name] ?? $normalized[$normalize($name)] ?? [];

            return count($matches) === 1 ? array_key_first($matches) : null;
        };
    }

    public function rematch(User $actor, string $uuid, int $version): int
    {
        $branchId = $this->report($actor, $uuid)->branch_id;

        return $this->db()->transaction(function () use ($actor, $uuid, $version, $branchId): int {
            $this->lockBranch($branchId);
            $report = $this->report($actor, $uuid, true);
            $this->draft($report, $version);
            $unmatched = $this->db()->table('item_profit_report_lines')->where('report_id', $report->id)
                ->whereNull('item_id')->where('excluded', false)->whereNotNull('extracted_name');
            $pending = $unmatched->get(['id', 'extracted_name']);
            if ($pending->isEmpty()) {
                return 0;
            }

            $match = $this->catalogMatcher($branchId);
            $matches = $pending->mapWithKeys(fn ($line) => [$line->id => $match($line->extracted_name)])
                ->filter(fn (?int $itemId) => $itemId !== null);
            if ($matches->isEmpty()) {
                return 0;
            }

            $before = $this->lines($report);
            $matched = 0;
            foreach ($matches as $lineId => $itemId) {
                $matched += (clone $unmatched)->where('id', $lineId)->update(['item_id' => $itemId, 'updated_at' => now()]);
            }
            if ($matched > 0) {
                $this->change($report, []);
                $period = ['sales_from' => $report->sales_from, 'sales_to' => $report->sales_to];
                $this->event($report, $actor, 'review', 'إعادة مطابقة الأصناف',
                    [...$period, 'lines' => $before], [...$period, 'lines' => $this->lines($report)]);
            }

            return $matched;
        }, 3);
    }

    private function draftAmounts(string $table, array $itemIds, string $salesTo): array
    {
        if ($itemIds === []) {
            return [];
        }
        $end = CarbonImmutable::parse($salesTo, config('finance.timezone'))->endOfDay()->utc()->format('Y-m-d H:i:s.u');
        // The first recorded amount is the baseline for reports predating the item's registration.
        $effective = $this->db()->table($table)->whereIn('item_id', $itemIds)->groupBy('item_id')->select('item_id')
            ->selectRaw('COALESCE(MAX(CASE WHEN effective_from <= ? THEN effective_from END), MIN(effective_from)) AS selected_from', [$end]);

        return $this->db()->table("$table as amounts")->joinSub($effective, 'effective', fn ($join) => $join
            ->on('amounts.item_id', '=', 'effective.item_id')->on('amounts.effective_from', '=', 'effective.selected_from'))
            ->select('amounts.item_id', 'amounts.amount')
            ->selectRaw('CASE WHEN amounts.effective_from > ? THEN 1 ELSE 0 END AS is_baseline', [$end])
            ->get()->keyBy('item_id')->all();
    }

    private function lines(object $report, ?array $preview = null): array
    {
        $stored = $this->db()->table('item_profit_report_lines as l')->leftJoin('item_profit_items as i', 'i.id', '=', 'l.item_id')
            ->where('l.report_id', $report->id)->orderBy('l.position')->get(['l.*', 'i.uuid as item_uuid', 'i.name'])->keyBy('position');
        $input = $preview ?? $stored->map(fn ($line) => [
            'position' => $line->position, 'item_uuid' => $line->item_uuid, 'quantity' => $line->quantity,
            'excluded' => (bool) $line->excluded, 'extracted_name' => $line->extracted_name,
        ])->values()->all();
        $items = $this->db()->table('item_profit_items')->where('branch_id', $report->branch_id)
            ->whereIn('uuid', array_filter(array_column($input, 'item_uuid')))->get()->keyBy('uuid');
        $itemIds = $report->status === 'draft' ? $items->pluck('id')->all() : [];
        $prices = $this->draftAmounts('item_profit_sale_prices', $itemIds, $report->sales_to);
        $costs = $this->draftAmounts('item_profit_production_costs', $itemIds, $report->sales_to);

        return array_map(function (array $line) use ($report, $stored, $items, $prices, $costs, $preview): array {
            $prior = $stored[$line['position']] ?? null;
            $item = $items[$line['item_uuid'] ?? ''] ?? null;
            abort_if($preview !== null && ! empty($line['item_uuid']) && ! $item, 422, 'الصنف غير متاح لهذا الفرع.');
            $retained = $prior && $prior->item_uuid === ($line['item_uuid'] ?? null);
            abort_if($preview !== null && $item && ! $item->is_active && ! $retained && ! $line['excluded'], 422, 'الصنف معطّل.');
            $price = $retained ? $prior->sale_price_snapshot : null;
            $cost = $retained ? $prior->production_cost_snapshot : null;
            $baseline = [];
            if ($report->status === 'draft' && $item) {
                $selectedPrice = $prices[$item->id] ?? null;
                $selectedCost = $costs[$item->id] ?? null;
                $baseline = ['uses_catalog_baseline' => ($price === null && (bool) $selectedPrice?->is_baseline)
                    || ($cost === null && (bool) $selectedCost?->is_baseline)];
                $price ??= $selectedPrice?->amount;
                $cost ??= $selectedCost?->amount;
            }
            $quantity = $line['quantity'] ?? null;
            $calculated = $price !== null && $cost !== null && $quantity !== null && bccomp($quantity, '0', 4) > 0 && $item
                ? ItemProfitTotals::line($quantity, $price, $cost) : ['sales' => null, 'cost' => null, 'profit' => null];

            return [...$line, 'extracted_name' => $prior?->extracted_unit !== null ? $prior->extracted_name : ($line['extracted_name'] ?? null),
                'item_uuid' => $item?->uuid, 'name' => ($retained ? $prior->item_name_snapshot : null) ?? $item?->name,
                'category' => ($retained ? $prior->category_snapshot : null) ?? $item?->category,
                'sale_price' => $price, 'production_cost' => $cost, 'extracted_quantity' => $prior?->extracted_quantity,
                'extracted_unit' => $prior?->extracted_unit ?? null, 'confidence' => $prior?->confidence, ...$baseline, ...$calculated];
        }, $input);
    }

    public function review(User $actor, string $uuid, array $data): void
    {
        $this->db()->transaction(function () use ($actor, $uuid, $data): void {
            $report = $this->report($actor, $uuid, true);
            $this->draft($report, $data['version']);
            $before = $this->lines($report);
            $after = $this->lines((object) [...(array) $report, 'sales_to' => $data['sales_to']], $data['lines']);
            $items = $this->db()->table('item_profit_items')->where('branch_id', $report->branch_id)->pluck('id', 'uuid');
            $query = $this->db()->table('item_profit_report_lines');
            $old = $query->where('report_id', $report->id)->get()->keyBy('position');
            $this->db()->table('item_profit_report_lines')->where('report_id', $report->id)
                ->whereNotIn('position', array_column($data['lines'], 'position'))->update(['excluded' => true]);
            foreach ($data['lines'] as $line) {
                $prior = $old[$line['position']] ?? null;
                $itemId = $items[$line['item_uuid'] ?? ''] ?? null;
                $values = ['item_id' => $itemId, 'quantity' => $line['quantity'] ?? null, 'excluded' => $line['excluded'],
                    'extracted_name' => $report->source === 'cashier-xlsx' && $prior?->extracted_quantity !== null
                        ? $prior->extracted_name : ($line['extracted_name'] ?? $prior?->extracted_name), 'updated_at' => now()];
                if ($prior && $prior->item_id !== $itemId) {
                    $values += ['item_name_snapshot' => null, 'category_snapshot' => null, 'sale_price_snapshot' => null, 'production_cost_snapshot' => null];
                }
                $this->db()->table('item_profit_report_lines')->updateOrInsert(['report_id' => $report->id, 'position' => $line['position']], $values);
            }
            $this->change($report, ['sales_from' => $data['sales_from'], 'sales_to' => $data['sales_to']]);
            $this->event($report, $actor, 'review', null,
                ['lines' => $before, 'sales_from' => $report->sales_from, 'sales_to' => $report->sales_to],
                ['lines' => $after, 'sales_from' => $data['sales_from'], 'sales_to' => $data['sales_to']]);
        }, 3);
    }

    public function approve(User $actor, string $uuid, array $data): void
    {
        $branchId = $this->report($actor, $uuid)->branch_id;
        $this->db()->transaction(function () use ($actor, $uuid, $data, $branchId): void {
            $this->lockBranch($branchId);
            $report = $this->report($actor, $uuid, true);
            $this->draft($report, $data['version']);
            $parent = $report->replaces_id ? $this->reports($actor)->where('id', $report->replaces_id)->lockForUpdate()->firstOrFail() : null;
            abort_if($parent && $parent->status !== 'approved', 409, 'النسخة الأصلية لم تعد معتمدة.');
            if ($report->external_reference !== null && $this->approvedNeighbors($report)->where('external_reference', $report->external_reference)->where('source', $report->source)->exists()) {
                abort(409, 'رقم الكاشير معتمد بالفعل لهذا المصدر والفرع.');
            }
            $lines = $this->lines($report);
            $fingerprint = $this->fingerprint($lines);
            if ($this->similar($report, $fingerprint)->exists() && empty($data['overlap_reason'])) {
                throw ValidationException::withMessages(['overlap_reason' => 'توجد تقارير معتمدة متداخلة أو متشابهة. أدخل سبب اعتماد هذا التقرير المستقل.']);
            }
            $totals = ItemProfitTotals::summarize($lines);
            abort_unless($totals['complete'], 422, 'أكمل مطابقة الأصناف والكميات والأسعار والتكاليف قبل الاعتماد.');
            foreach ($lines as $line) {
                $this->db()->table('item_profit_report_lines')->where('report_id', $report->id)->where('position', $line['position'])->update([
                    'item_name_snapshot' => $line['name'], 'category_snapshot' => $line['category'],
                    'sale_price_snapshot' => $line['sale_price'], 'production_cost_snapshot' => $line['production_cost'],
                ]);
            }
            $snapshot = ['status' => 'approved', 'totals' => $totals, 'lines' => $lines, 'sales_from' => $report->sales_from, 'sales_to' => $report->sales_to];
            $this->change($report, ['status' => 'approved', 'totals' => json_encode($totals, JSON_THROW_ON_ERROR),
                'approved_at' => now(), 'approved_by' => $actor->id, 'content_hash' => $fingerprint]);
            $this->event($report, $actor, 'approve', $data['overlap_reason'] ?? null, ['status' => 'draft'], $snapshot);
            if ($parent) {
                $this->change($parent, ['status' => 'replaced']);
                $this->event($parent, $actor, 'replace', null, ['status' => 'approved', 'totals' => json_decode($parent->totals, true)], ['status' => 'replaced', 'replacement' => $uuid]);
            }
        }, 3);
    }

    public function correct(User $actor, string $uuid, array $data): string
    {
        $branchId = $this->report($actor, $uuid)->branch_id;

        return $this->db()->transaction(function () use ($actor, $uuid, $data, $branchId): string {
            $this->lockBranch($branchId);
            $parent = $this->report($actor, $uuid, true);
            $hash = hash('sha256', json_encode([$uuid, $data], JSON_THROW_ON_ERROR));
            $retry = $this->db()->table('item_profit_reports')->where('created_by', $actor->id)->where('creation_key', $data['creation_key'])->first();
            if ($retry) {
                abort_unless(hash_equals($retry->creation_hash, $hash), 409);

                return $retry->uuid;
            }
            abort_unless($parent->status === 'approved' && $parent->version === (int) $data['version'], 409);
            abort_if($this->db()->table('item_profit_reports')->where('replaces_id', $parent->id)->where('status', 'draft')->exists(), 409, 'توجد مسودة تصحيح لهذا التقرير.');
            $child = (string) Str::uuid();
            $this->db()->table('item_profit_reports')->upsert([[
                'uuid' => $child, 'branch_id' => $branchId, 'source' => $parent->source, 'external_reference' => $parent->external_reference,
                'sales_from' => $parent->sales_from, 'sales_to' => $parent->sales_to, 'replaces_id' => $parent->id,
                'cashier_printed_at' => $parent->cashier_printed_at ?? null,
                'created_by' => $actor->id, 'creation_key' => $data['creation_key'], 'creation_hash' => $hash, 'created_at' => now(), 'updated_at' => now(),
            ]], ['created_by', 'creation_key'], ['creation_key']);
            $saved = $this->db()->table('item_profit_reports')->where('created_by', $actor->id)->where('creation_key', $data['creation_key'])->firstOrFail();
            abort_unless(hash_equals($saved->creation_hash, $hash), 409);
            if ($saved->uuid !== $child) {
                return $saved->uuid;
            }
            $id = $saved->id;
            foreach ($this->db()->table('item_profit_report_lines')->where('report_id', $parent->id)->get() as $line) {
                $values = (array) $line;
                unset($values['id']);
                $this->db()->table('item_profit_report_lines')->insert([...$values, 'report_id' => $id]);
            }
            $this->event((object) ['id' => $id, 'version' => 0], $actor, 'correct', $data['reason'],
                ['report' => $uuid, 'totals' => json_decode($parent->totals, true)], ['report' => $child, 'status' => 'draft']);

            return $child;
        }, 3);
    }

    public function cancel(User $actor, string $uuid, array $data): void
    {
        $branch = $this->report($actor, $uuid)->branch_id;
        $this->db()->transaction(function () use ($actor, $uuid, $data, $branch): void {
            $this->lockBranch($branch);
            $report = $this->report($actor, $uuid, true);
            if ($report->status === 'cancelled') {
                return;
            }
            abort_unless(in_array($report->status, ['approved', 'draft'], true) && $report->version === (int) $data['version'], 409);
            $this->change($report, ['status' => 'cancelled']);
            $this->event($report, $actor, 'cancel', $data['reason'], ['status' => $report->status, 'totals' => json_decode($report->totals ?? 'null', true)], ['status' => 'cancelled']);
        }, 3);
    }

    private function approvedNeighbors(object $report): Builder
    {
        return $this->db()->table('item_profit_reports')->where('branch_id', $report->branch_id)->where('status', 'approved')
            ->where('id', '!=', $report->replaces_id ?? 0);
    }

    private function similar(object $report, ?string $fingerprint): Builder
    {
        return $this->approvedNeighbors($report)->where(function (Builder $query) use ($report, $fingerprint): void {
            $query->where(fn (Builder $period) => $period->where('sales_from', '<=', $report->sales_to)->where('sales_to', '>=', $report->sales_from));
            if ($fingerprint !== null) {
                $query->orWhere(fn (Builder $nearby) => $nearby->where('content_hash', $fingerprint)
                    ->where('sales_from', '<=', CarbonImmutable::parse($report->sales_to)->addDay()->toDateString())
                    ->where('sales_to', '>=', CarbonImmutable::parse($report->sales_from)->subDay()->toDateString()));
            }
        });
    }

    private function fingerprint(array $lines): ?string
    {
        $quantities = [];
        foreach ($lines as $line) {
            if ($line['excluded']) {
                continue;
            }
            if (! $line['item_uuid'] || $line['quantity'] === null || bccomp($line['quantity'], '0', 4) <= 0) {
                return null;
            }
            $uuid = $line['item_uuid'];
            $quantities[$uuid] = bcadd($quantities[$uuid] ?? '0', $line['quantity'], 4);
        }
        ksort($quantities);

        return $quantities ? hash('sha256', json_encode($quantities, JSON_THROW_ON_ERROR)) : null;
    }

    private function draft(object $report, int $version): void
    {
        abort_unless($report->status === 'draft' && $report->version === $version, 409, 'تغيّرت المسودة. أعد تحميل التقرير.');
    }

    private function change(object $report, array $values): void
    {
        $this->db()->table('item_profit_reports')->where('id', $report->id)->update([...$values, 'version' => $report->version + 1, 'updated_at' => now()]);
    }

    private function event(object $report, User $actor, string $action, ?string $reason, array $before, array $after): void
    {
        $this->db()->table('item_profit_approval_events')->insert([
            'report_id' => $report->id, 'actor_id' => $actor->id, 'action' => $action, 'report_version' => $report->version + 1,
            'reason' => $reason, 'old_values' => json_encode($before, JSON_THROW_ON_ERROR), 'new_values' => json_encode($after, JSON_THROW_ON_ERROR),
        ]);
    }

    private function versions(object $report): array
    {
        $ids = [$report->id];
        while ($report->replaces_id) {
            $report = $this->db()->table('item_profit_reports')->where('id', $report->replaces_id)->firstOrFail();
            $ids[] = $report->id;
        }

        return $ids;
    }

    private function images(object $report): Builder
    {
        $versions = $this->versions($report);

        return $this->db()->table('item_profit_report_images')->whereIn('report_id', $versions)
            ->whereNotIn('id', $this->db()->table('item_profit_report_image_exclusions')->whereIn('report_id', $versions)->select('image_id'))->orderBy('id');
    }

    public function image(User $actor, string $report, string $uuid): object
    {
        return $this->images($this->report($actor, $report))->where('uuid', $uuid)->firstOrFail();
    }

    public function upload(User $actor, string $uuid, UploadedFile $file): string
    {
        $path = $file->getPathname();
        $size = @getimagesize($path);
        $mime = $size['mime'] ?? null;
        $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
        abort_unless($extension && $size[0] * $size[1] <= 16_000_000 && @imagecreatefromstring(file_get_contents($path)), 422, 'الصورة غير صالحة أو أبعادها كبيرة.');
        $hash = hash_file('sha256', $path);
        $branch = $this->report($actor, $uuid)->branch_id;
        $id = (string) Str::uuid();
        $stored = null;
        try {
            $result = $this->db()->transaction(function () use ($actor, $uuid, $file, $size, $extension, $hash, $branch, $id, &$stored): string {
                $this->lockBranch($branch);
                $report = $this->report($actor, $uuid, true);
                $existing = $this->db()->table('item_profit_report_images')->where('branch_id', $branch)->where('sha256', $hash)->first();
                if ($existing && $this->images($report)->where('id', $existing->id)->exists()) {
                    return $existing->uuid;
                }
                abort_unless($report->status === 'draft', 409);
                abort_if($existing, 409, 'هذه الصورة مسجلة سابقًا في الفرع.');
                abort_if($this->images($report)->count() >= 20, 422, 'الحد الأقصى 20 صورة.');
                $stored ??= $file->storeAs('item-profit-reports', "$id.$extension", 'local');
                abort_unless($stored, 500);
                $this->db()->table('item_profit_report_images')->insert([
                    'uuid' => $id, 'report_id' => $report->id, 'branch_id' => $branch, 'storage_path' => $stored, 'sha256' => $hash,
                    'page' => ((int) $this->db()->table('item_profit_report_images')->where('report_id', $report->id)->max('page')) + 1,
                    'width' => $size[0], 'height' => $size[1], 'size_bytes' => $file->getSize(), 'created_at' => now(), 'updated_at' => now(),
                ]);

                return $id;
            }, 3);
        } catch (\Throwable $error) {
            if ($stored) {
                Storage::disk('local')->delete($stored);
            }
            throw $error;
        }

        if ($stored && $result !== $id) {
            Storage::disk('local')->delete($stored);
        }

        return $result;
    }

    public function excludeImage(User $actor, string $uuid, string $image): void
    {
        $this->db()->transaction(function () use ($actor, $uuid, $image): void {
            $report = $this->report($actor, $uuid, true);
            abort_unless($report->status === 'draft', 409);
            $file = $this->db()->table('item_profit_report_images')->whereIn('report_id', $this->versions($report))->where('uuid', $image)->firstOrFail();
            $this->db()->table('item_profit_report_image_exclusions')->insertOrIgnore(['report_id' => $report->id, 'image_id' => $file->id]);
        }, 3);
    }
}
