<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\User;
use App\Services\Finance\CashierWorkbook;
use App\Services\Finance\FinancePermissions;
use Database\Seeders\ItemProfitPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

class CashierWorkbookImportTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/finance/item-profits';

    private array $workbooks = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.item_profits' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('item_profits');
        $this->artisan('migrate', ['--database' => 'item_profits', '--path' => 'database/item-profits'])->assertSuccessful();
        Permission::findOrCreate('finance.access', 'web');
        $this->seed(ItemProfitPermissionsSeeder::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->workbooks as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public function test_cashier_uploads_a_draft_with_original_text_and_cannot_read_finances(): void
    {
        $branch = Branch::factory()->create();
        $other = Branch::factory()->create();
        $actor = User::factory()->create()->assignRole(FinancePermissions::CASHIER_IMPORT_ROLE);
        DB::table('finance_branch_user')->insert(['branch_id' => $branch->id, 'user_id' => $actor->id]);
        $this->withToken($actor->createToken('finance', ['finance'], now()->addHour())->plainTextToken);
        $db = DB::connection('item_profits');
        $db->table('item_profit_items')->insert([
            'id' => 55, 'uuid' => Str::uuid(), 'branch_id' => $branch->id, 'name' => 'شيش طاووق', 'category' => '', 'is_active' => true,
        ]);
        $db->table('item_profit_item_aliases')->insert([
            'item_id' => 55, 'branch_id' => $branch->id, 'name' => 'شيش طأووق', 'match_key' => hash('sha256', 'شيش طأووق'), 'is_active' => true, 'is_primary' => false,
        ]);
        $fields = ['branch_uuid' => $branch->uuid, 'creation_key' => (string) Str::uuid(),
            'sales_from' => '2025-01-01', 'sales_to' => '2025-01-02'];
        $file = $this->workbook();
        $this->getJson('/api/v1/finance/me')->assertOk()->assertJsonPath('data.sources', [])->assertJsonPath('data.categories', []);
        $this->postJson(self::BASE.'/imports', [...$fields, 'branch_uuid' => $other->uuid, 'file' => $file])->assertNotFound();
        $this->postJson(self::BASE.'/imports', [...$fields, 'file' => $file])->assertAccepted()
            ->assertJsonPath('data', ['status' => 'received']);
        $this->postJson(self::BASE.'/imports', [...$fields, 'file' => $file])->assertAccepted();
        $this->postJson(self::BASE.'/imports', [...$fields, 'creation_key' => (string) Str::uuid(), 'file' => $file])->assertConflict();
        $report = $db->table('item_profit_reports')->first();
        $lines = $db->table('item_profit_report_lines')->orderBy('position')->get();
        $this->assertSame(1, $db->table('item_profit_reports')->count());
        $this->assertSame('draft', $report->status);
        $this->assertSame('2025-01-01', $report->sales_from);
        $this->assertSame('11/27/2026 3:33:57 AM', $report->cashier_printed_at);
        $this->assertCount(2, $lines);
        $this->assertSame('شيش طأووق ', $lines[0]->extracted_name);
        $this->assertSame('.', $lines[0]->extracted_unit);
        $this->assertSame('1.2500', bcadd((string) $lines[0]->quantity, '0', 4));
        $this->assertSame(55, (int) $lines[0]->item_id);
        $this->assertNull($lines[1]->item_id);
        foreach (['/reports', '/reports/'.$report->uuid, '/items', '/dashboard', '/analytics'] as $endpoint) {
            $this->getJson(self::BASE.$endpoint)->assertForbidden();
        }
        $this->postJson(self::BASE.'/reports/'.$report->uuid.'/approve', ['version' => 1])->assertForbidden();
        foreach (['revenues', 'expenses', 'purchases', 'reports'] as $endpoint) {
            $this->getJson('/api/v1/finance/'.$endpoint)->assertForbidden();
        }
        foreach (['finance_revenue_days', 'finance_expenses', 'finance_purchases'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }

        $reviewer = User::factory()->create()->givePermissionTo(
            'finance.access', 'finance.item_profits.reports.review', 'finance.item_profits.reports.approve',
        );
        DB::table('finance_branch_user')->insert(['branch_id' => $branch->id, 'user_id' => $reviewer->id]);
        foreach (['item_profit_sale_prices' => '10', 'item_profit_production_costs' => '6'] as $table => $amount) {
            $db->table($table)->insert(['item_id' => 55, 'amount' => $amount, 'effective_from' => now(), 'changed_by' => $reviewer->id]);
        }
        $this->app['auth']->forgetGuards();
        $this->withToken($reviewer->createToken('finance', ['finance'], now()->addHour())->plainTextToken);
        $endpoint = self::BASE.'/reports/'.$report->uuid;
        $this->postJson($endpoint.'/approve', ['version' => 1])->assertUnprocessable();
        $revision = $this->putJson($endpoint, ['version' => 1, 'sales_from' => $report->sales_from,
            'sales_to' => $report->sales_to, 'lines' => [
                ['position' => 1, 'item_uuid' => $db->table('item_profit_items')->value('uuid'), 'quantity' => '1.2500', 'excluded' => false, 'extracted_name' => 'modified'],
                ['position' => 2, 'item_uuid' => null, 'quantity' => '2.7500', 'excluded' => true],
            ]])->assertOk()->assertJsonPath('data.lines.0.extracted_name', 'شيش طأووق ');
        $version = $revision->json('data.version');
        $this->postJson($endpoint.'/approve', ['version' => $version])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson($endpoint.'/approve', ['version' => $version])->assertConflict();
    }

    public function test_catalog_names_match_without_required_aliases_and_are_unique_within_a_branch(): void
    {
        $branch = Branch::factory()->create();
        $other = Branch::factory()->create();
        $actor = User::factory()->create()->givePermissionTo(
            'finance.access', 'finance.item_profits.catalog.manage', 'finance.item_profits.reports.import',
        );
        foreach ([$branch, $other] as $assigned) {
            DB::table('finance_branch_user')->insert(['branch_id' => $assigned->id, 'user_id' => $actor->id]);
        }
        $this->withToken($actor->createToken('finance', ['finance'], now()->addHour())->plainTextToken);
        $endpoint = self::BASE.'/items';
        $item = ['branch_uuid' => $branch->uuid, 'name' => 'شيش طاووق', 'sale_price' => '10.00', 'production_cost' => '6.00', 'is_active' => true];
        $primary = $this->postJson($endpoint, $item)->assertCreated()->assertJsonPath('data.aliases', [])->json('data.uuid');
        $aliasItem = $this->postJson($endpoint, [...$item, 'name' => 'صنف آخر', 'aliases' => ['صنف آخر', 'صنف جديد', 'صِنف   جديد']])
            ->assertCreated()->assertJsonPath('data.aliases', ['صنف جديد'])->json('data.uuid');

        $this->postJson($endpoint, [...$item, 'name' => 'شيش طأووق'])->assertUnprocessable()->assertJsonValidationErrors('aliases');
        $this->postJson($endpoint, [...$item, 'name' => 'صنف ثالث', 'aliases' => ['صِنف جديد']])
            ->assertUnprocessable()->assertJsonValidationErrors('aliases');
        $this->postJson($endpoint, [...$item, 'branch_uuid' => $other->uuid, 'name' => 'شيش طأووق'])->assertCreated();

        unset($item['branch_uuid']);
        $this->putJson($endpoint.'/'.$aliasItem, [...$item, 'name' => 'صنف آخر', 'version' => 1])
            ->assertOk()->assertJsonPath('data.aliases', ['صنف جديد']);

        $this->postJson(self::BASE.'/imports', ['branch_uuid' => $branch->uuid, 'creation_key' => (string) Str::uuid(),
            'sales_from' => '2025-01-01', 'sales_to' => '2025-01-02', 'file' => $this->workbook()])->assertAccepted();
        $db = DB::connection('item_profits');
        $this->assertEquals([$primary, $aliasItem], $db->table('item_profit_report_lines as lines')
            ->join('item_profit_items as items', 'items.id', '=', 'lines.item_id')->orderBy('lines.position')->pluck('items.uuid')->all());
        $this->assertSame(3, $db->table('item_profit_sale_prices')->count());
        $this->assertSame(3, $db->table('item_profit_production_costs')->count());
    }

    public function test_saved_draft_rematches_only_unlinked_rows_using_branch_catalog_and_report_date(): void
    {
        $branch = Branch::factory()->create();
        $other = Branch::factory()->create();
        $actor = User::factory()->create()->givePermissionTo('finance.access', 'finance.item_profits.catalog.manage',
            'finance.item_profits.reports.import', 'finance.item_profits.reports.review', 'finance.item_profits.reports.approve');
        foreach ([$branch, $other] as $assigned) {
            DB::table('finance_branch_user')->insert(['branch_id' => $assigned->id, 'user_id' => $actor->id]);
        }
        $this->withToken($actor->createToken('finance', ['finance'], now()->addHour())->plainTextToken);
        $period = ['sales_from' => '2025-01-01', 'sales_to' => '2025-01-02'];
        $this->postJson(self::BASE.'/imports', [...$period, 'branch_uuid' => $branch->uuid, 'creation_key' => (string) Str::uuid(),
            'file' => $this->workbook()])->assertAccepted();
        $db = DB::connection('item_profits');
        $report = $db->table('item_profit_reports')->first();
        $endpoint = self::BASE.'/reports/'.$report->uuid;
        $catalog = self::BASE.'/items';
        $this->travelTo(now()->setDate(2024, 12, 31)->startOfDay());
        $amounts = ['sale_price' => '10.00', 'production_cost' => '6.00', 'is_active' => true];
        $item = $this->postJson($catalog, [...$amounts, 'branch_uuid' => $branch->uuid, 'name' => 'وجبة الدجاج'])
            ->assertCreated()->json('data.uuid');
        $this->postJson($catalog, [...$amounts, 'branch_uuid' => $other->uuid, 'name' => 'شيش طأووق'])->assertCreated();
        $this->travelTo(now()->setDate(2025, 1, 3)->startOfDay());
        $manual = $this->postJson($catalog, [...$amounts, 'branch_uuid' => $branch->uuid, 'name' => 'صنف يدوي'])
            ->assertCreated()->json('data.uuid');
        $review = $this->putJson($endpoint, [...$period, 'version' => 1, 'lines' => [
            ['position' => 1, 'item_uuid' => null, 'quantity' => '1.2500', 'excluded' => false],
            ['position' => 2, 'item_uuid' => $manual, 'quantity' => '3.5000', 'excluded' => false],
            ['position' => 3, 'item_uuid' => null, 'quantity' => '2', 'extracted_name' => 'شيش طاووق', 'excluded' => true],
        ]])->assertOk();
        $version = $review->json('data.version');
        $this->postJson($endpoint.'/rematch', ['version' => $version])->assertOk()
            ->assertJsonPath('data.rematched', 0)->assertJsonPath('data.version', $version)->assertJsonPath('data.lines.0.item_uuid', null);

        $this->putJson($catalog.'/'.$item, [...$amounts, 'name' => 'وجبة الدجاج', 'aliases' => ['شيش طاووق', 'صنف جديد'],
            'sale_price' => '20.00', 'production_cost' => '7.00', 'version' => 1])->assertOk();
        $matched = $this->postJson($endpoint.'/rematch', ['version' => $version])->assertOk()
            ->assertJsonPath('data.rematched', 1)->assertJsonPath('data.lines.0.item_uuid', $item)
            ->assertJsonPath('data.lines.0.uses_catalog_baseline', false)->assertJsonPath('data.lines.1.uses_catalog_baseline', true)
            ->assertJsonPath('data.lines.0.profit', '5.000000')->assertJsonPath('data.lines.1.item_uuid', $manual)
            ->assertJsonPath('data.lines.2.item_uuid', null)->assertJsonPath('data.lines.2.excluded', true)
            ->assertJsonPath('data.totals.quantity', '4.7500')->assertJsonPath('data.totals.profit', '19.000000');
        $newVersion = $matched->json('data.version');
        $this->postJson($endpoint.'/rematch', ['version' => $version])->assertConflict();
        $this->postJson($endpoint.'/rematch', ['version' => $newVersion])->assertOk()->assertJsonPath('data.rematched', 0);
        $approved = $this->postJson($endpoint.'/approve', ['version' => $newVersion])->assertOk()->assertJsonPath('data.totals.profit', '19.000000');
        $this->postJson($endpoint.'/rematch', ['version' => $approved->json('data.version')])->assertConflict();
        $this->assertSame(1, $db->table('item_profit_reports')->count());

        $this->travelBack();
        $reviewer = User::factory()->create()->givePermissionTo('finance.access', 'finance.item_profits.reports.review');
        DB::table('finance_branch_user')->insert(['branch_id' => $other->id, 'user_id' => $reviewer->id]);
        $this->app['auth']->forgetGuards();
        $this->withToken($reviewer->createToken('finance', ['finance'], now()->addHour())->plainTextToken)
            ->postJson($endpoint.'/rematch', ['version' => $newVersion])->assertNotFound();
        $this->app['auth']->forgetGuards();
        $viewer = User::factory()->create()->givePermissionTo('finance.access', 'finance.item_profits.view');
        DB::table('finance_branch_user')->insert(['branch_id' => $branch->id, 'user_id' => $viewer->id]);
        $this->withToken($viewer->createToken('finance', ['finance'], now()->addHour())->plainTextToken)
            ->postJson($endpoint.'/rematch', ['version' => $newVersion])->assertForbidden();
    }

    public function test_workbook_accepts_exact_decimal_and_scientific_quantities(): void
    {
        $reader = app(CashierWorkbook::class);
        foreach ([
            '0' => '0.0000',
            '.5' => '0.5000', '1.' => '1.0000', '1.25E+02' => '125.0000',
            '12.5000e-3' => '0.0125', '٠٫٠٠٠٠١e١' => '0.0001', '9.999999999e9' => '9999999999.0000',
        ] as $value => $expected) {
            $workbook = $reader->read($this->workbook("<v>$value</v>")->getRealPath());
            $this->assertSame($expected, $workbook['lines'][0]['quantity']);
        }
    }

    public function test_zero_cashier_quantity_is_preserved_for_dashboard_review(): void
    {
        $branch = Branch::factory()->create();
        $actor = User::factory()->create()->givePermissionTo(
            'finance.access', 'finance.item_profits.reports.import', 'finance.item_profits.reports.review',
        );
        DB::table('finance_branch_user')->insert(['branch_id' => $branch->id, 'user_id' => $actor->id]);
        $this->withToken($actor->createToken('finance', ['finance'], now()->addHour())->plainTextToken);

        $this->postJson(self::BASE.'/imports', [
            'branch_uuid' => $branch->uuid,
            'creation_key' => (string) Str::uuid(),
            'sales_from' => '2025-01-01',
            'sales_to' => '2025-01-02',
            'file' => $this->workbook('<v>0</v>', name: 'رز ابيض'),
        ])->assertAccepted();

        $db = DB::connection('item_profits');
        $report = $db->table('item_profit_reports')->first();
        $line = $db->table('item_profit_report_lines')->where('report_id', $report->id)->first();
        $this->assertSame('رز ابيض', $line->extracted_name);
        $this->assertSame('.', $line->extracted_unit);
        $this->assertSame('0.0000', bcadd((string) $line->quantity, '0', 4));
        $this->assertFalse((bool) $line->excluded);

        $this->getJson(self::BASE.'/reports/'.$report->uuid)->assertOk()
            ->assertJsonPath('data.lines.0.extracted_name', 'رز ابيض')
            ->assertJsonPath('data.lines.0.extracted_unit', '.')
            ->assertJsonPath('data.lines.0.quantity', 0)
            ->assertJsonPath('data.lines.0.sales', null)
            ->assertJsonPath('data.lines.0.excluded', false)
            ->assertJsonPath('data.totals.quantity', '2.7500')
            ->assertJsonPath('data.totals.complete', false);
    }

    public function test_workbook_reports_invalid_cells_without_rounding_or_dropping_rows(): void
    {
        $reader = app(CashierWorkbook::class);
        foreach ([
            ['', 'الكمية مطلوبة'], ['-1e2', 'أكبر من صفر'], ['-0', 'أكبر من صفر'],
            ['1,5', 'صيغة رقمية غير مدعومة'], ['1,000', 'صيغة رقمية غير مدعومة'],
            ['1.23456', 'دون تقريب'], ['1e-5', 'دون تقريب'], ['1e10', 'دون تقريب'],
            ['1e999999999999999999999', 'الأس خارج نطاق'],
        ] as [$value, $reason]) {
            try {
                $reader->read($this->workbook("<v>$value</v>")->getRealPath());
                $this->fail('Invalid quantity accepted.');
            } catch (ValidationException $exception) {
                $message = $exception->errors()['file'][0];
                $this->assertStringContainsString('سطر Excel رقم 6، الخلية C6 (الكمية)', $message);
                $this->assertStringContainsString('القيمة "'.$value.'"', $message);
                $this->assertStringContainsString($reason, $message);
            }
        }
    }

    public function test_workbook_distinguishes_blank_rows_from_incomplete_item_rows(): void
    {
        $reader = app(CashierWorkbook::class);
        $blank = $reader->read($this->workbook('', name: '', unit: '')->getRealPath());
        $this->assertCount(1, $blank['lines']);
        $unitless = $reader->read($this->workbook(unit: '')->getRealPath());
        $this->assertSame('', $unitless['lines'][0]['unit']);

        foreach ([
            ['', '.', 'A6 (اسم الصنف)', 'اسم الصنف مطلوب'],
            [str_repeat('a', 241), '.', 'A6 (اسم الصنف)', '240 حرفًا'],
            ['صنف', str_repeat('a', 81), 'B6 (الوحدة)', '80 حرفًا'],
        ] as [$name, $unit, $cell, $reason]) {
            try {
                $reader->read($this->workbook(name: $name, unit: $unit)->getRealPath());
                $this->fail('Invalid cell accepted.');
            } catch (ValidationException $exception) {
                $message = $exception->errors()['file'][0];
                $this->assertStringContainsString($cell, $message);
                $this->assertStringContainsString($reason, $message);
            }
        }
    }

    public function test_workbook_rejects_formulas_and_altered_templates(): void
    {
        $reader = app(CashierWorkbook::class);
        foreach ([$this->workbook('<f>2+2</f><v>4</v>'), $this->workbook('<v>1</v>', 'غير صالح')] as $file) {
            try {
                $reader->read($file->getRealPath());
                $this->fail('Invalid workbook accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('file', $exception->errors());
            }
        }
    }

    public function test_manager_can_provision_a_cashier_account_with_only_import_access(): void
    {
        $branch = Branch::factory()->create();
        $manage = Permission::findOrCreate('finance.users.manage', 'web');
        Role::findOrCreate('finance_entry', 'web');
        Role::findOrCreate('finance_accountant', 'web');
        $managerRole = Role::findOrCreate('finance_manager', 'web');
        $manager = User::factory()->create()->assignRole($managerRole)->givePermissionTo('finance.access', $manage);
        $this->withToken($manager->createToken('finance', ['finance'], now()->addHour())->plainTextToken);
        $data = ['name' => 'Cashier Import Fixture', 'email' => 'cashier-import@example.test',
            'password' => 'CashierFixture42', 'role' => FinancePermissions::CASHIER_IMPORT_ROLE, 'is_active' => true,
            'branch_uuids' => [$branch->uuid]];
        $created = $this->postJson('/api/v1/finance/users', $data)->assertCreated()
            ->assertJsonPath('data.role', FinancePermissions::CASHIER_IMPORT_ROLE);
        $cashier = User::where('uuid', $created->json('data.uuid'))->firstOrFail();
        $this->assertEqualsCanonicalizing(['finance.access', 'finance.item_profits.reports.import'],
            $cashier->getAllPermissions()->pluck('name')->all());
        $cashier->givePermissionTo($manage);
        $this->putJson('/api/v1/finance/users/'.$cashier->uuid, $data)->assertUnprocessable();
    }

    private function workbook(string $quantity = '<v>1.25</v>', string $header = 'الصنف', string $name = 'شيش طأووق ', string $unit = '.'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'cashier-xlsx-');
        $this->assertNotFalse($path);
        $this->workbooks[] = $path;
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::OVERWRITE));
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>');
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Dynamic" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet2.xml', <<<XML
        <worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>
        <row r="1"><c r="A1" t="inlineStr"><is><t>مجموع كميات الأصناف</t></is></c></row>
        <row r="2"><c r="A2" t="inlineStr"><is><t>11/27/2026 3:33:57 AM</t></is></c></row>
        <row r="4"><c r="A4" t="inlineStr"><is><t>{$header}</t></is></c><c r="B4" t="inlineStr"><is><t>الوحدة</t></is></c><c r="C4" t="inlineStr"><is><t>الكمية</t></is></c></row>
        <row r="6"><c r="A6" t="inlineStr"><is><t>{$name}</t></is></c><c r="B6" t="inlineStr"><is><t>{$unit}</t></is></c><c r="C6">{$quantity}</c></row>
        <row r="9"><c r="A9" t="inlineStr"><is><t>صنف جديد</t></is></c><c r="B9" t="inlineStr"><is><t>طبق</t></is></c><c r="C9" t="inlineStr"><is><t>٢٫٧٥</t></is></c></row>
        </sheetData></worksheet>
        XML);
        $zip->close();

        return new UploadedFile($path, 'report.xlsx', test: true);
    }

    public function test_private_link_accepts_anonymous_upload_for_its_configured_branch_only(): void
    {
        $branch = Branch::factory()->create();
        $other = Branch::factory()->create();
        $cashier = User::factory()->create()->assignRole(FinancePermissions::CASHIER_IMPORT_ROLE);
        DB::table('finance_branch_user')->insert(['branch_id' => $branch->id, 'user_id' => $cashier->id]);
        $manage = Permission::findOrCreate('finance.users.manage', 'web');
        $manager = User::factory()->create()->givePermissionTo('finance.access', $manage);
        DB::table('finance_branch_user')->insert(['branch_id' => $branch->id, 'user_id' => $manager->id]);
        $authorization = ['Authorization' => 'Bearer '.$manager->createToken('finance', ['finance'], now()->addHour())->plainTextToken];
        config(['finance.cashier_upload_email' => $cashier->email]);
        $link = self::BASE.'/cashier-link';
        $selection = ['branch_uuid' => $branch->uuid, 'action' => 'rotate'];
        $this->postJson($link, $selection)->assertUnauthorized();
        $key = $this->postJson($link, $selection, $authorization)->assertOk()->json('data.key');
        $this->app['auth']->forgetGuards();
        $this->assertSame(hash('sha256', $key), DB::connection('item_profits')->table('item_profit_upload_links')->value('key_hash'));
        $url = self::BASE.'/cashier-upload';
        $data = ['branch_uuid' => $other->uuid, 'creation_key' => (string) Str::uuid(),
            'sales_from' => '2025-01-01', 'sales_to' => '2025-01-01', 'file' => $this->workbook()];
        $this->postJson($url, $data)->assertForbidden();
        $this->postJson($url, $data, ['X-Cashier-Upload-Key' => 'incorrect'])->assertForbidden();
        $this->postJson($url, $data, ['X-Cashier-Upload-Key' => $key])->assertAccepted()->assertJsonPath('data', ['status' => 'received']);
        $this->assertSame($branch->id, (int) DB::connection('item_profits')->table('item_profit_reports')->value('branch_id'));
        $this->getJson(self::BASE.'/reports', ['X-Cashier-Upload-Key' => $key])->assertUnauthorized();
        $newKey = $this->postJson($link, $selection, $authorization)->assertOk()->json('data.key');
        $this->assertNotSame($newKey, $key);
        $this->postJson($url, $data, ['X-Cashier-Upload-Key' => $key])->assertForbidden();
        $this->postJson($link, [...$selection, 'action' => 'revoke'], $authorization)->assertOk();
        $this->postJson($url, $data, ['X-Cashier-Upload-Key' => $newKey])->assertForbidden();
    }
}
