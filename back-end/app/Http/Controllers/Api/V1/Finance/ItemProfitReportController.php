<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Branch;
use App\Models\User;
use App\Services\Finance\CashierWorkbook;
use App\Services\Finance\FinanceAccess;
use App\Services\Finance\FinancePermissions;
use App\Services\Finance\ItemProfitReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ItemProfitReportController extends Controller
{
    public function __construct(private ItemProfitReports $reports) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'branch_uuid' => ['nullable', 'uuid'], 'status' => ['nullable', 'in:draft,approved,replaced,cancelled'],
            'q' => ['nullable', 'string', 'max:160'], 'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        return ApiResponse::success($this->reports->index($request->user(), $filters));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...$this->period(), 'branch_uuid' => ['required', 'uuid'], 'creation_key' => ['required', 'uuid'],
            'source' => ['required', 'string', 'max:80'], 'external_reference' => ['nullable', 'string', 'max:160'],
        ]);

        return ApiResponse::success($this->reports->detail($request->user(), $this->reports->create($request->user(), $data)), statusCode: 201);
    }

    public function import(Request $request, CashierWorkbook $reader): JsonResponse
    {
        return $this->receiveWorkbook($request, $reader, $request->user());
    }

    public function cashierUpload(Request $request, CashierWorkbook $reader): JsonResponse
    {
        $key = (string) $request->header('X-Cashier-Upload-Key');
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $key), 403);
        $branchId = DB::connection('item_profits')->table('item_profit_upload_links')
            ->where('key_hash', hash('sha256', $key))->value('branch_id');
        $branch = $branchId ? Branch::find($branchId) : null;
        $actor = $this->cashierActor();
        abort_unless($branch && $actor, 403);
        $request->merge(['branch_uuid' => $branch->uuid, 'sales_to' => $request->input('sales_from')]);

        return $this->receiveWorkbook($request, $reader, $actor)->header('Cache-Control', 'no-store');
    }

    public function changeCashierLink(Request $request, FinanceAccess $access): JsonResponse
    {
        $data = $request->validate(['branch_uuid' => ['required', 'uuid'], 'action' => ['required', 'in:rotate,revoke']]);
        $branch = $access->branch($request->user(), $data['branch_uuid']);
        $key = null;
        if ($data['action'] === 'rotate') {
            $actor = $this->cashierActor();
            abort_unless($actor && $access->branches($actor)->whereKey($branch->id)->exists(), 422, 'حساب إسناد الرفع غير مهيأ لهذا الفرع.');
            $key = bin2hex(random_bytes(32));
        }
        DB::connection('item_profits')->table('item_profit_upload_links')->upsert([[
            'branch_id' => $branch->id, 'key_hash' => $key === null ? null : hash('sha256', $key),
            'changed_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]], ['branch_id'], ['key_hash', 'changed_by', 'updated_at']);

        return ApiResponse::success(['key' => $key])->header('Cache-Control', 'no-store');
    }

    private function cashierActor(): ?User
    {
        $email = config('finance.cashier_upload_email');
        $actor = $email ? User::where('email', $email)->where('is_active', true)->first() : null;

        return $actor?->hasRole(FinancePermissions::CASHIER_IMPORT_ROLE) && $actor->can('finance.item_profits.reports.import') ? $actor : null;
    }

    private function receiveWorkbook(Request $request, CashierWorkbook $reader, User $actor): JsonResponse
    {
        $data = $request->validate([
            ...$this->period(), 'branch_uuid' => ['required', 'uuid'], 'creation_key' => ['required', 'uuid'],
            'file' => ['required', 'file', 'extensions:xlsx', 'max:4096'],
        ]);
        $file = $data['file'];
        unset($data['file']);
        $this->reports->importWorkbook($actor, $data, $file, $reader);

        return ApiResponse::success(['status' => 'received'], statusCode: 202);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        return ApiResponse::success($this->reports->detail($request->user(), $uuid));
    }

    public function review(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([...$this->period(), ...$this->lineRules(), 'version' => ['required', 'integer', 'min:1']]);
        $this->reports->review($request->user(), $uuid, $data);

        return $this->show($request, $uuid);
    }

    public function preview(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate($this->lineRules());

        return ApiResponse::success($this->reports->preview($request->user(), $uuid, $data['lines']));
    }

    public function rematch(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $matched = $this->reports->rematch($request->user(), $uuid, (int) $data['version']);

        return ApiResponse::success([...$this->reports->detail($request->user(), $uuid), 'rematched' => $matched]);
    }

    public function approve(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'overlap_reason' => ['nullable', 'string', 'min:5', 'max:2000']]);
        $this->reports->approve($request->user(), $uuid, $data);

        return $this->show($request, $uuid);
    }

    public function correct(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([...$this->reason(), 'creation_key' => ['required', 'uuid']]);

        return $this->show($request, $this->reports->correct($request->user(), $uuid, $data));
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $this->reports->cancel($request->user(), $uuid, $request->validate($this->reason()));

        return $this->show($request, $uuid);
    }

    public function upload(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:8192']]);

        return ApiResponse::success(['uuid' => $this->reports->upload($request->user(), $uuid, $request->file('image'))], statusCode: 201);
    }

    public function image(Request $request, string $uuid, string $image): StreamedResponse
    {
        $record = $this->reports->image($request->user(), $uuid, $image);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($record->storage_path), 404);
        $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($record->storage_path, PATHINFO_EXTENSION)];

        return $disk->response($record->storage_path, 'report-image', ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store']);
    }

    public function excludeImage(Request $request, string $uuid, string $image): JsonResponse
    {
        $this->reports->excludeImage($request->user(), $uuid, $image);

        return ApiResponse::success();
    }

    private function period(): array
    {
        return [
            'sales_from' => ['required', 'date_format:Y-m-d'],
            'sales_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:sales_from', 'before_or_equal:'.now(config('finance.timezone'))->toDateString()],
        ];
    }

    private function lineRules(): array
    {
        return [
            'lines' => ['present', 'array', 'list', 'max:250'],
            'lines.*' => ['array:position,item_uuid,quantity,excluded,extracted_name'],
            'lines.*.position' => ['required', 'integer', 'min:1', 'max:4294967295', 'distinct'],
            'lines.*.item_uuid' => ['nullable', 'uuid'],
            'lines.*.quantity' => ['nullable', 'string', 'regex:/\A\d{1,10}(?:\.\d{1,4})?\z/'],
            'lines.*.excluded' => ['required', 'boolean'],
            'lines.*.extracted_name' => ['nullable', 'string', 'max:240'],
        ];
    }

    private function reason(): array
    {
        return ['version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:5', 'max:2000']];
    }
}
