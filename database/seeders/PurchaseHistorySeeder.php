<?php

namespace Database\Seeders;

use App\Actions\RecordStockMovement;
use App\ExpenseCategory;
use App\Models\CatalogueItem;
use App\Models\Expense;
use App\Models\ExpenseItem;
use App\Models\LegalEntity;
use App\Models\Supplier;
use App\Models\SupplyItem;
use App\StockMovementType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Optional fictional data for the local Kianda demo. No remote or customer companies. */
class PurchaseHistorySeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Este exemplo está disponível apenas em desenvolvimento.');
        }

        DB::transaction(function (): void {
            $company = LegalEntity::query()->where('tax_identification_number', '5499000017')
                ->whereHas('workspace', fn ($query) => $query->where('slug', 'kianda-comercial-demo'))->lockForUpdate()->sole();
            if ($company->supplyItems()->exists() || $company->expenses()->exists()) {
                return;
            }

            $product = CatalogueItem::factory()->tracked(10000)->create([
                'legal_entity_id' => $company->id, 'name' => 'Rolo térmico 80 mm', 'code' => 'CON-080', 'unit_of_measure' => 'UN', 'unit_price_minor' => 130000,
            ]);
            $paper = SupplyItem::factory()->create(['legal_entity_id' => $company->id, 'catalogue_item_id' => $product->id, 'name' => $product->name]);
            $support = SupplyItem::factory()->create(['legal_entity_id' => $company->id, 'name' => 'Manutenção de equipamento', 'type' => 'service', 'unit' => 'H']);
            $vendors = collect(['Papelaria da Ilha', 'Oficina Central', 'Ponto de Venda'])->map(fn (string $name, int $i): Supplier => Supplier::factory()->create(['legal_entity_id' => $company->id, 'name' => $name, 'tax_identification_number' => '500000001'.$i]));
            foreach ([
                [0, $paper, 65, 3, 10, 30500], [1, $paper, 36, 4, 5, 21000], [2, $paper, 120, 1, 50, 45000],
                [1, $support, 16, 5, 1, 62500], [0, $paper, 12, 4, 10, 40000], [1, $paper, 4, 4, 5, 21600],
            ] as $i => [$vendor, $item, $daysAgo, $quantity, $pack, $cost]) {
                $reference = 'FT DEMO/'.($i + 1);
                $expense = Expense::factory()->create([
                    'supplier_id' => $vendors[$vendor]->id, 'document_no' => $reference, 'document_key' => $reference,
                    'document_date' => now('Africa/Luanda')->subDays($daysAgo)->toDateString(),
                    'net_total_minor' => $cost * 100, 'tax_payable_minor' => $cost * 14, 'gross_total_minor' => $cost * 114,
                    'category' => $item->is($paper) ? ExpenseCategory::Supplies : ExpenseCategory::Services,
                ]);
                ExpenseItem::factory()->create([
                    'expense_id' => $expense->id, 'supply_item_id' => $item->id, 'quantity_milli' => $quantity * 1000, 'pack_milli' => $pack * 1000,
                    'base_milli' => $pack * $quantity * 1000, 'net_minor' => $cost * 100,
                ]);
            }
            $office = $company->establishments()->where('is_head_office', true)->firstOrFail();
            app(RecordStockMovement::class)->execute($product, $office, StockMovementType::Opening, 7000, unitCostMicros: 100000000000);
        });
    }
}
