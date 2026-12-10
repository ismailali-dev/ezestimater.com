<?php

namespace App\Services\Takeoff;

use App\Models\Code;
use App\Models\Estimate;
use App\Models\EstimateSheet;
use App\Models\ProductGroup;
use App\Models\TakeoffItem;
use App\Models\TakeoffProject;
use App\Models\User;
use App\Services\EstimateService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Moves approved takeoff items into an estimate.
 *
 * For each approved item:
 *  1. Use the matched code. An item with no code is held (back to pending, reported in
 *     `unmatched`) unless code creation is on (services.openai.create_codes or the request's
 *     create_codes=1), in which case a new Code (and ProductGroup) is generated for the company
 *     from the AI's suggested name and market prices.
 *  2. Create an EstimateSheet row exactly like EstimateService::addCodesOrTemplateCodes does.
 *  3. Run EstimateService::updateQuantity so labor/material/misc/row_total are computed by the
 *     existing pricing logic.
 *  4. Mark the item transferred and remember the estimate_sheet_id (idempotent on retry).
 * Finally EstimateService::getDetail is run so the estimate's contract_price is refreshed.
 */
class TakeoffTransferService
{
    const DEFAULT_PRODUCT_GROUP = 'AI Takeoff';

    protected EstimateService $estimateService;

    public function __construct(EstimateService $estimateService)
    {
        $this->estimateService = $estimateService;
    }

    /**
     * @param  int[]|null  $itemIds  Restrict to these approved items; null = all approved items.
     * @param  bool|null  $createCodes  Create codes for unmatched items; null = services.openai.create_codes.
     * @return array{transferred: int, skipped: int, codes_created: int, unmatched_count: int, unmatched: array, sheet_ids: int[]}
     */
    public function transfer(TakeoffProject $project, Estimate $estimate, User $user, ?array $itemIds = null, ?bool $createCodes = null): array
    {
        if ((int) $estimate->company_id !== (int) $project->company_id) {
            throw new RuntimeException('Estimate does not belong to the same company as the takeoff.');
        }

        $createCodes = $createCodes ?? (bool) config('services.openai.create_codes', false);

        $query = $project->items()->where('status', TakeoffItem::STATUS_APPROVED);
        if ($itemIds !== null) {
            $query->whereIn('id', $itemIds);
        }
        $items = $query->orderBy('trade')->orderBy('id')->get();

        $result = [
            'transferred' => 0,
            'skipped' => 0,
            'codes_created' => 0,
            'unmatched_count' => 0,
            'unmatched' => [],
            'sheet_ids' => [],
        ];

        DB::transaction(function () use ($project, $estimate, $user, $items, $createCodes, &$result) {
            $groupCache = [];

            foreach ($items as $item) {
                // Idempotency guard: already transferred (e.g. a retried request).
                if ($item->estimate_sheet_id) {
                    $result['skipped']++;
                    continue;
                }

                $code = $item->code_id ? Code::find($item->code_id) : null;
                if ($code && (int) $code->company_id !== (int) $project->company_id) {
                    $code = null;
                }

                if (!$code && !$createCodes) {
                    // No price-book code for this work. Pricing it with the AI's market numbers is
                    // what double-charged bundled codes, so the line is held for the contractor to
                    // map to one of their codes (transfer items[].code_id) or leave out.
                    $this->hold($item, $user);
                    $result['unmatched_count']++;
                    $result['unmatched'][] = [
                        'id' => $item->id,
                        'trade' => $item->trade,
                        'description' => $item->description,
                        'quantity' => (float) $item->quantity,
                        'unit' => $item->unit,
                        'suggested_code_name' => $item->suggested_code_name,
                        'is_assumption' => (bool) $item->is_assumption,
                        'confidence' => (float) $item->confidence,
                    ];
                    continue;
                }

                if (!$code) {
                    $code = $this->generateCode($item, $project, $user, $groupCache);
                    $item->code_id = $code->id;
                    $item->code_generated = true;
                    $item->match_method = 'generated';
                    $result['codes_created']++;
                }

                $sheet = $this->createSheet($estimate, $code, $user);
                $this->estimateService->updateQuantity($sheet, $this->sheetQuantity($item));

                $item->estimate_sheet_id = $sheet->id;
                $item->status = TakeoffItem::STATUS_TRANSFERRED;
                $item->transferred_at = Carbon::now();
                $item->save();

                $result['transferred']++;
                $result['sheet_ids'][] = $sheet->id;
            }

            if ($result['transferred'] > 0) {
                $project->estimate_id = $estimate->id;
                $project->transferred_at = Carbon::now();
                if ($project->items()->whereIn('status', [TakeoffItem::STATUS_PENDING, TakeoffItem::STATUS_APPROVED])->doesntExist()) {
                    $project->status = TakeoffProject::STATUS_COMPLETED;
                }
                $project->save();
            }
        });

        if ($result['transferred'] > 0) {
            // Recomputes markup/tax/grand total and persists estimate.contract_price.
            $this->estimateService->getDetail($estimate->fresh(), $user);
        }

        return $result;
    }

    /**
     * An approved item that cannot be priced from the price book goes back to pending so the
     * review screen lists it as "needs a code" instead of silently dropping it.
     */
    protected function hold(TakeoffItem $item, User $user): void
    {
        if ($item->status !== TakeoffItem::STATUS_PENDING) {
            $item->status = TakeoffItem::STATUS_PENDING;
            $item->approved_by = null;
            $item->approved_at = null;
        }
        $note = 'Held: no price-book code matched, pick a code or skip this line.';
        if (!str_contains((string) $item->source_note, $note)) {
            $item->source_note = mb_substr(trim((string) $item->source_note . ' | ' . $note, ' |'), 0, 1000);
        }
        $item->save();
    }

    /**
     * Estimate sheets store quantity as an integer, so fractional quantities are rounded up.
     */
    protected function sheetQuantity(TakeoffItem $item): int
    {
        return (int) max(0, ceil((float) $item->quantity));
    }

    protected function createSheet(Estimate $estimate, Code $code, User $user): EstimateSheet
    {
        return $estimate->sheet()->create([
            'estimate_id' => $estimate->id,
            'user_id' => $user->id,
            'code_id' => $code->id,
            'quantity' => 0,
            'unit' => $code->unit_of_measure,
            'labor_cost' => $code->labor_cost,
            'template_id' => null,
            'material_cost' => $code->material_cost,
            'misc_cost' => $code->misc_cost,
            'row_total' => 0,
        ]);
    }

    protected function generateCode(TakeoffItem $item, TakeoffProject $project, User $user, array &$groupCache): Code
    {
        $groupName = trim((string) $item->suggested_product_group) ?: (trim((string) $item->trade) ?: self::DEFAULT_PRODUCT_GROUP);
        $group = $this->findOrCreateProductGroup($groupName, $project, $user, $groupCache);

        $codeName = trim((string) $item->suggested_code_name) ?: mb_substr(trim((string) $item->description), 0, 150);
        $unit = TakeoffCodeMatcher::canonicalUnit($item->unit) ?? strtoupper(trim((string) $item->unit)) ?: 'EA';

        $laborCost = round((float) ($item->suggested_labor_cost ?? 0), 2);
        $materialCost = round((float) ($item->suggested_material_cost ?? 0), 2);

        $code = new Code();
        $code->code_name = $codeName;
        $code->code_date = Carbon::now()->toDateString();
        $code->sort_order = 1;
        $code->supplier_id = null;
        $code->product_group_id = $group->id;
        $code->product_name = $materialCost > 0 ? $codeName : null;
        $code->unit_of_measure = $unit;
        $code->labor_cost = $laborCost;
        $code->material_cost = $materialCost;
        $code->misc_cost = 0;
        // $code->description = mb_substr('AI takeoff #' . $project->id . ': ' . $item->description, 0, 255);
        $code->description = mb_substr($item->description, 0, 255);
        $code->type = $materialCost > 0 ? 'both' : null;
        $code->user_id = $user->id;
        $code->company_id = $project->company_id;
        $code->save();

        return $code;
    }

    protected function findOrCreateProductGroup(string $name, TakeoffProject $project, User $user, array &$cache): ProductGroup
    {
        $key = TakeoffCodeMatcher::normalize($name);
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        $group = ProductGroup::query()
            ->where('company_id', $project->company_id)
            ->get()
            ->first(fn (ProductGroup $g) => TakeoffCodeMatcher::normalize($g->group_name) === $key);

        if (!$group) {
            $maxOrder = (int) ProductGroup::where('company_id', $project->company_id)->max('group_order');
            $group = ProductGroup::create([
                'group_name' => mb_substr($name, 0, 150),
                'status' => 1,
                'user_id' => $user->id,
                'company_id' => $project->company_id,
                'group_order' => $maxOrder + 1,
            ]);
        }

        return $cache[$key] = $group;
    }
}
