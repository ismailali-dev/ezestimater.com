<?php

namespace App\Services\Takeoff;

use App\Models\Code;
use App\Models\OpenAiLog;
use App\Models\ProductGroup;
use App\Models\TakeoffItem;
use App\Models\TakeoffProject;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Sends a construction drawing PDF to OpenAI and returns a normalized takeoff.
 *
 * The PDF is passed straight to the Responses API as an input_file, so OpenAI
 * reads both the text layer and rendered page images. No local PDF tooling
 * (Ghostscript, pdftotext, Imagick) is required.
 *
 * Method:
 *  - Geometry first: the model extracts areas / perimeters / heights / pitch before
 *    listing items and shows a formula ("derivation") for every quantity.
 *  - Explicit measurement rules (garage included, roof pitch + overhang, stucco net area).
 *  - Completeness checklist; items the drawings never show are allowances flagged
 *    is_assumption = true with confidence capped at 0.4.
 *  - Sheet conflicts (architectural vs energy forms) are recorded in "conflicts".
 *  - Price-book codes are sent with their effective per-unit material cost so
 *    per-roll / per-bundle codes are not matched at the wrong unit price.
 *  - PHP deterministic calculations recalculate unambiguous quantities from drawing-derived
 *    geometry and measurement rows before validation; AI remains responsible for reading the plans.
 *  - PHP sanity checks against the extracted geometry. Failed quantitative checks can
 *    be sent back to the model for one review pass (services.openai.review_passes).
 *  - Exact duplicates are merged; remaining warnings are returned for the reviewer.
 *
 * Returned structure (already normalized, provider field names never leak out):
 * [
 *   'project'   => ['title','owner_name','owner_phone','address','city','state','zip_code',
 *                   'scope_of_work','building_type','stories','total_area_sf','notes'],
 *   'geometry'  => [GEOMETRY_KEYS => float|null],
 *   'conflicts' => [['topic','sources','resolution'], ...],
 *   'items'     => [[ 'trade','category','description','measurement_type','quantity','unit',
 *                     'derivation','is_assumption','page_number','confidence','source_note',
 *                     'matched_code_id','suggested_code_name','suggested_product_group',
 *                     'suggested_labor_cost','suggested_material_cost' ], ...],
 *   'warnings'  => [string, ...],   // checks still failing after the review pass
 *   'usage'     => ['prompt_tokens' => int, 'completion_tokens' => int],
 *   'raw'       => array  // full provider response of the final pass, for audit
 * ]
 */
class OpenAiTakeoffService
{
    const STANDARD_UNITS = ['EA', 'LF', 'SF', 'SY', 'CY', 'CF', 'LS', 'HR', 'DAY', 'GAL', 'LB', 'TON'];

    const MEASUREMENT_TYPES = ['count', 'length', 'area', 'volume', 'lump_sum'];

    /**
     * Fixed trade list. Each trade is a separate category (product group) on the estimate,
     * so related trades such as Windows / Doors or Exterior Finish / Stucco are kept apart.
     */
    const TRADES = [
        'General Conditions',
        'Permits & Fees',
        'Demolition',
        'Site Work',
        'Foundation',
        'Concrete',
        'Framing',
        'Roofing',
        'Exterior Finish',
        'Stucco',
        'Siding',
        'Windows',
        'Doors',
        'Insulation',
        'Drywall',
        'Electrical',
        'Plumbing',
        'HVAC',
        'Flooring',
        'Tile',
        'Finish Carpentry',
        'Cabinets & Countertops',
        'Painting',
        'Fixtures & Appliances',
        'Landscaping',
        'Miscellaneous',
    ];

    /** Building geometry the model must extract before listing items. All numeric, null when unknown. */
    const GEOMETRY_KEYS = [
        'conditioned_area_sf',
        'garage_area_sf',
        'porch_area_sf',
        'footprint_area_sf',
        'house_exterior_perimeter_lf',
        'garage_exterior_wall_lf',
        'shared_house_garage_wall_lf',
        'interior_wall_lf',
        'plate_height_ft',
        'garage_plate_height_ft',
        'gable_wall_sf',
        'continuous_footing_lf',
        'roof_pitch_rise_per_12',
        'eave_overhang_ft',
        'roof_projected_area_sf',
        'roof_area_sf',
        'exterior_wall_gross_sf',
        'exterior_openings_sf',
        'window_glazed_door_area_sf',
        'energy_form_fenestration_sf',
        'bedrooms',
        'bathrooms',
        // Project type. 1 = new construction / full rebuild, 0 = addition or remodel. For an
        // addition the new_* values describe the NEW work only; for new construction they equal
        // the whole-building values. Formulas and checks read them through workGeometry().
        'project_type_new_construction',
        'new_work_area_sf',
        'new_exterior_wall_lf',
        'new_interior_wall_lf',
        'new_exterior_wall_gross_sf',
        'new_ceiling_area_sf',
        'new_roof_projected_area_sf',
        'new_bedrooms',
        'roof_scope_whole_building',
        'building_count',
        'story_count',
    ];

    /**
     * The geometry a formula or check should work with. New construction: the whole-building
     * values. Addition / remodel (project_type_new_construction = 0): the new_* values, no garage
     * or shared wall, the roof per roof_scope_whole_building, and null (= skip the formula, keep
     * the AI quantity) for every new_* value the model left empty. It never falls back to the
     * whole-building value in addition mode. 'addition_mode' and 'ceiling_area_sf' are added.
     */
    public function workGeometry(array $geo): array
    {
        $addition = isset($geo['project_type_new_construction']) && $geo['project_type_new_construction'] !== null
            && (float) $geo['project_type_new_construction'] < 0.5;

        if (!$addition) {
            return $geo + ['addition_mode' => false, 'ceiling_area_sf' => $geo['conditioned_area_sf'] ?? null];
        }

        $wholeRoof = (float) ($geo['roof_scope_whole_building'] ?? 0) >= 0.5;
        $rise = $geo['roof_pitch_rise_per_12'] ?? null;
        $newProjected = $geo['new_roof_projected_area_sf'] ?? null;

        return array_merge($geo, [
            'addition_mode' => true,
            'conditioned_area_sf' => $geo['new_work_area_sf'] ?? null,
            'footprint_area_sf' => $geo['new_work_area_sf'] ?? null,
            'ceiling_area_sf' => $geo['new_ceiling_area_sf'] ?? null,
            'house_exterior_perimeter_lf' => $geo['new_exterior_wall_lf'] ?? null,
            'interior_wall_lf' => $geo['new_interior_wall_lf'] ?? null,
            'exterior_wall_gross_sf' => $geo['new_exterior_wall_gross_sf'] ?? null,
            // No new-work opening area is extracted, so net-wall formulas are skipped on additions.
            'exterior_openings_sf' => null,
            'bedrooms' => $geo['new_bedrooms'] ?? null,
            'garage_area_sf' => 0.0,
            'garage_exterior_wall_lf' => 0.0,
            'shared_house_garage_wall_lf' => 0.0,
            'garage_plate_height_ft' => null,
            'porch_area_sf' => 0.0,
            'roof_projected_area_sf' => $wholeRoof ? ($geo['roof_projected_area_sf'] ?? null) : $newProjected,
            'roof_area_sf' => $wholeRoof
                ? ($geo['roof_area_sf'] ?? null)
                : ($newProjected !== null && $rise !== null ? round($newProjected * sqrt(144 + $rise * $rise) / 12, 2) : null),
        ]);
    }

    public function analyze(TakeoffProject $project): array
    {
        $apiKey = (string) config('services.openai.key');
        if ($apiKey === '') {
            throw new RuntimeException('OPENAI_API_KEY is not configured.');
        }

        $disk = Storage::disk(config('services.openai.takeoff_disk', 'local'));
        if (!$disk->exists($project->file_path)) {
            throw new RuntimeException('Takeoff PDF file is missing from storage.');
        }

        $model = (string) config('services.openai.takeoff_model', 'gpt-4o');
        $pdfBase64 = base64_encode($disk->get($project->file_path));

        // Price-book scope: the contractor's codes (with what each includes) ARE the takeoff. A company
        // without codes gets the full checklist takeoff instead.
        $codes = $this->companyCodes((int) $project->company_id);
        $priceBook = $this->priceBookScope() && $codes !== '';
        Log::info('Takeoff prompt scope.', [
            'takeoff_project_id' => $project->id,
            'scope' => $priceBook ? 'price_book' : 'full',
            'codes_in_prompt' => $codes === '' ? 0 : substr_count($codes, "\n") + 1,
        ]);

        $payload = $this->basePayload($model) + [
            'input' => [
                [
                    'role' => 'system',
                    'content' => [
                        ['type' => 'input_text', 'text' => $this->systemPrompt($priceBook)],
                    ],
                ],
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'input_file',
                            'filename' => $this->safeFilename($project->original_name),
                            'file_data' => 'data:application/pdf;base64,' . $pdfBase64,
                        ],
                        ['type' => 'input_text', 'text' => $this->userPrompt($project, $codes, $priceBook)],
                    ],
                ],
            ],
        ];

        // ---- Pass 1: one takeoff, or N independent takeoffs merged by consensus on facts ----
        // One model pass is noisy (the same PDF gave 229 / 362 / 341 LF of footing on three runs).
        // With consensus_runs = 3 the passes run concurrently and TakeoffConsensus merges their
        // FACTS (median geometry and traced totals, one base item list, gap-fill, EA medians).
        $runs = $this->consensusRuns();
        $bodies = $this->callOpenAiPasses($project, $payload, strlen($pdfBase64), $runs);

        $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0];
        $passes = [];
        $decodeErrors = [];
        foreach ($bodies as $body) {
            $this->addUsage($usage, $this->usageOf($body));
            try {
                $passes[] = $this->processPass($body);
            } catch (RuntimeException $e) {
                $decodeErrors[] = $e->getMessage();
            }
        }
        if (!$passes) {
            throw new RuntimeException($decodeErrors[0] ?? 'OpenAI returned malformed takeoff JSON.');
        }
        foreach ($decodeErrors as $error) {
            Log::warning('Takeoff pass discarded: ' . $error, ['takeoff_project_id' => $project->id]);
        }

        $result = $this->consolidate($passes);
        $checks = $result['checks'];

        // ---- Pass 2 (optional): send failed quantitative checks back for correction --
        // Only "hard" checks (quantities that disagree with the geometry) trigger a review.
        // Soft hints (missing optional items, possible duplicates) are returned as warnings
        // but never cost a second OpenAI call, because they fire on many valid takeoffs.
        // The review continues the base pass's conversation; its answer replaces that pass
        // and the consensus is rebuilt from the same facts logic.
        $maxReviews = (int) config('services.openai.review_passes', 1);
        for ($pass = 0; $pass < $maxReviews && !empty($checks['hard']) && !empty($result['body']['id']); $pass++) {
            $reviewPayload = $this->basePayload($model) + [
                'previous_response_id' => $result['body']['id'],
                'input' => [
                    [
                        'role' => 'user',
                        'content' => [
                            ['type' => 'input_text', 'text' => $this->reviewPrompt($checks['hard'])],
                        ],
                    ],
                ],
            ];

            try {
                $reviewBody = $this->callOpenAi($project, $reviewPayload, 0);
                $reviewPass = $this->processPass($reviewBody);
            } catch (Throwable $e) {
                Log::warning('Takeoff review pass failed, keeping pass 1 result: ' . $e->getMessage());
                break;
            }

            $this->addUsage($usage, $this->usageOf($reviewBody));

            $base = $result['base'];
            $items = $passes[$base]['items'];
            $reviewItems = $reviewPass['items'];

            // Never replace a complete pass-1 takeoff with a materially smaller review response.
            // The review model is asked for the complete takeoff, but this guard protects against
            // a response that accidentally contains only the corrected lines.
            $minimumReviewItems = max(1, (int) ceil(count($items) * 0.85));
            if (count($reviewItems) < $minimumReviewItems) {
                Log::warning('Takeoff review pass returned a partial takeoff, keeping pass 1 result.', [
                    'takeoff_project_id' => $project->id,
                    'pass1_items' => count($items),
                    'review_items' => count($reviewItems),
                    'minimum_review_items' => $minimumReviewItems,
                ]);
                break;
            }

            // A review should not silently remove entire trades. This is a safety check for
            // large drawing sets where the model may omit unrelated items while correcting one issue.
            $pass1Trades = array_values(array_unique(array_filter(array_column($items, 'trade'))));
            $reviewTrades = array_values(array_unique(array_filter(array_column($reviewItems, 'trade'))));
            $missingTrades = array_values(array_diff($pass1Trades, $reviewTrades));
            if (!empty($missingTrades) && count($missingTrades) >= max(2, (int) ceil(count($pass1Trades) * 0.25))) {
                Log::warning('Takeoff review pass dropped too many trades, keeping pass 1 result.', [
                    'takeoff_project_id' => $project->id,
                    'missing_trades' => $missingTrades,
                ]);
                break;
            }

            $candidatePasses = $passes;
            $candidatePasses[$base] = $reviewPass;
            $candidate = $this->consolidate($candidatePasses, $base);

            // A review that fails more hard checks than the takeoff it was meant to fix is worse; keep pass 1.
            if (count($candidate['checks']['hard']) > count($checks['hard'])) {
                Log::warning('Takeoff review pass failed more checks than pass 1, keeping pass 1 result.', [
                    'takeoff_project_id' => $project->id,
                    'pass1_hard' => $checks['hard'],
                    'review_hard' => $candidate['checks']['hard'],
                ]);
                break;
            }

            $passes = $candidatePasses;
            $result = $candidate;
            $checks = $result['checks'];
        }

        if (count($passes) > 1) {
            Log::info('Takeoff consensus built.', [
                'takeoff_project_id' => $project->id,
                'runs' => count($passes),
                'base_pass' => $result['base'],
                'notes' => count($result['consensus_notes']),
            ]);
        }

        return $this->output($result, $usage);
    }

    /**
     * Merges already-decoded model answers (the JSON each pass returned) without any HTTP call.
     * Used by the tests; analyze() goes through the same consolidate() / output() path.
     *
     * @param array<int, array> $decodedPasses
     */
    public function mergeDecodedPasses(array $decodedPasses): array
    {
        $passes = [];
        foreach (array_values($decodedPasses) as $index => $decoded) {
            $passes[] = $this->processDecoded($decoded, ['id' => 'decoded_' . ($index + 1)]);
        }
        if (!$passes) {
            throw new RuntimeException('No passes to merge.');
        }

        return $this->output($this->consolidate($passes), ['prompt_tokens' => 0, 'completion_tokens' => 0]);
    }

    // ---------------------------------------------------------------------
    // Passes and consensus
    // ---------------------------------------------------------------------

    /** 1 or 3 passes per takeoff (services.openai.consensus_runs). */
    protected function consensusRuns(): int
    {
        $runs = (int) config('services.openai.consensus_runs', 1);
        return $runs <= 1 ? 1 : 3;
    }

    protected function processPass(array $body): array
    {
        return $this->processDecoded($this->decodeTakeoff($body), $body);
    }

    /**
     * Normalizes one model answer: deduped items, geometry, measurements, conflicts,
     * PHP-recalculated quantities and the sanity checks for that pass alone.
     */
    protected function processDecoded(array $decoded, array $body): array
    {
        if (!isset($decoded['items']) || !is_array($decoded['items'])) {
            throw new RuntimeException('OpenAI returned malformed takeoff JSON.');
        }

        $items = $this->dedupeItems(array_map([$this, 'normalizeItem'], $decoded['items']));
        $geometry = $this->normalizeGeometry($decoded['geometry'] ?? []);
        $measurements = $this->normalizeMeasurements($decoded['measurements'] ?? []);

        // Deterministic pass: when the AI has supplied enough drawing-derived geometry,
        // PHP recalculates quantities that have an unambiguous formula. This reduces
        // arithmetic drift and makes the final takeoff auditable.
        [$items, $adjustments] = $this->applyDeterministicCalculations($items, $geometry, $measurements);

        return [
            'body' => $body,
            'decoded' => $decoded,
            'items' => $items,
            'geometry' => $geometry,
            'measurements' => $measurements,
            'conflicts' => $this->normalizeConflicts($decoded['conflicts'] ?? []),
            'calculation_adjustments' => $adjustments,
            'checks' => $this->validateTakeoff($geometry, $items, $measurements),
        ];
    }

    /**
     * One pass: used as is (exactly the single-pass flow). Several passes: merged on facts by
     * TakeoffConsensus, then the deterministic calculations and the validation run again on the
     * median geometry and measurements so formula quantities come from the merged facts.
     */
    protected function consolidate(array $passes, ?int $forcedBase = null): array
    {
        $passes = array_values($passes);

        if (count($passes) === 1) {
            return $passes[0] + ['base' => 0, 'consensus_notes' => []];
        }

        $merged = (new TakeoffConsensus())->merge(array_map(fn ($p) => [
            'items' => $p['items'],
            'geometry' => $p['geometry'],
            'measurements' => $p['measurements'],
            'conflicts' => $p['conflicts'],
            'hard_errors' => count($p['checks']['hard']),
        ], $passes));

        $base = $forcedBase ?? $merged['base'];
        $basePass = $passes[$base];
        $notes = array_values($merged['notes']);

        [$items, $adjustments] = $this->applyDeterministicCalculations(
            $merged['items'],
            $merged['geometry'],
            $merged['measurements']
        );

        // Every geometry-derived line follows the median geometry, not the base pass's own reading.
        $items = $this->recomputeFromMedianGeometry($items, $merged['geometry'], $basePass['geometry'], $adjustments, $notes);
        $items = $this->alignItemsWithConflicts($items, $merged['conflicts'], $notes);
        $items = $this->reconcileDerivations($items, $notes);

        return [
            'body' => $basePass['body'],
            'decoded' => $basePass['decoded'],
            'base' => $base,
            'items' => $items,
            'geometry' => $merged['geometry'],
            'measurements' => $merged['measurements'],
            'conflicts' => $merged['conflicts'],
            'calculation_adjustments' => $adjustments,
            'checks' => $this->validateTakeoff($merged['geometry'], $items, $merged['measurements']),
            'consensus_notes' => $notes,
        ];
    }

    // ---------------------------------------------------------------------
    // Merged-takeoff follow-ups (consensus mode only)
    // ---------------------------------------------------------------------

    /**
     * Recomputes the lines whose quantity is a function of the geometry from the MEDIAN geometry:
     * wall sheathing (gross wall), stucco / lath / building paper / exterior paint (net wall, all
     * lines of that scope), wall insulation that equals the net wall, house drywall (median
     * partitions, the line's own opening deduction), baseboard (median partitions), and the lines
     * tied to the footing length (rebar, footing concrete, excavation derivations).
     */
    protected function recomputeFromMedianGeometry(array $items, array $geo, array $baseGeo, array &$adjustments, array &$notes): array
    {
        $geo = $this->workGeometry($geo);
        $baseGeo = $this->workGeometry($baseGeo);
        $openingsKnown = ($geo['exterior_openings_sf'] ?? null) !== null;
        $gross = (float) ($geo['exterior_wall_gross_sf'] ?? 0);
        $openings = (float) ($geo['exterior_openings_sf'] ?? 0);
        $baseGross = (float) ($baseGeo['exterior_wall_gross_sf'] ?? 0);
        $baseOpenings = (float) ($baseGeo['exterior_openings_sf'] ?? 0);

        // Wall sheathing = gross exterior wall area.
        if ($gross > 0) {
            foreach ($items as $i => $item) {
                $text = mb_strtolower($item['category'] . ' ' . $item['description']);
                if ($item['trade'] === 'Framing' && $item['unit'] === 'SF'
                    && str_contains($text, 'sheathing') && !str_contains($text, 'roof')
                    && abs((float) $item['quantity'] - $gross) >= 0.005) {
                    $this->setConsensusQuantity($items, $i, $gross, sprintf('%s SF gross exterior wall area (median geometry) = %s SF wall sheathing', $this->n($gross), $this->n($gross)), 'wall_sheathing', $adjustments, $notes);
                }
            }
        }

        // Stucco system, building paper and exterior coating = gross - openings - other cladding, on every line.
        if ($gross > 0 && $openingsKnown) {
            $otherCladding = 0.0;
            foreach ($items as $item) {
                $t = mb_strtolower($item['category'] . ' ' . $item['description']);
                if ($item['unit'] === 'SF' && in_array($item['trade'], ['Exterior Finish', 'Siding', 'Stucco'], true)
                    && $this->containsAny($t, ['veneer', 'siding', 'stone', 'brick', 'wainscot', 'hardie', 'fiber-cement', 'fiber cement'])
                    && !$this->containsAny($t, ['stucco', 'lath', 'paint', 'paper', 'barrier'])) {
                    $otherCladding += (float) $item['quantity'];
                }
            }
            $netWall = max(0, round($gross - $openings - $otherCladding, 2));
            $formula = sprintf(
                '%s SF gross exterior wall - %s SF exterior openings%s = %s SF (median geometry)',
                $this->n($gross),
                $this->n($openings),
                $otherCladding > 0 ? ' - ' . $this->n($otherCladding) . ' SF other cladding' : '',
                $this->n($netWall)
            );
            if ($netWall > 0) {
                foreach ($items as $i => $item) {
                    if ($item['unit'] !== 'SF') {
                        continue;
                    }
                    $text = mb_strtolower($item['category'] . ' ' . $item['description']);
                    $isStucco = $item['trade'] === 'Stucco' && $this->containsAny($text, ['stucco', 'plaster', 'lath', 'paper', 'barrier']) && !$this->containsAny($text, ['paint', 'screed', 'trim']);
                    $isPaper = $item['trade'] === 'Exterior Finish' && $this->containsAny($text, ['building paper', 'weather-resistive', 'weather resistive', 'wrb', 'house wrap', 'housewrap']);
                    $isCoating = $item['trade'] === 'Painting' && str_contains($text, 'exterior') && $this->containsAny($text, ['stucco', 'coating', 'paint']);
                    if (!($isStucco || $isPaper || $isCoating)) {
                        continue;
                    }
                    // A line far below the net wall covers a different scope (e.g. a stucco base strip).
                    if ((float) $item['quantity'] < $netWall * 0.6 || abs((float) $item['quantity'] - $netWall) < 0.005) {
                        continue;
                    }
                    $this->setConsensusQuantity($items, $i, $netWall, $formula, 'net_exterior_wall', $adjustments, $notes);
                }
            }

            // Wall insulation that the base pass set equal to its own net wall follows the median net wall.
            $baseNet = $baseGross - $baseOpenings;
            if ($baseNet > 0 && $netWall > 0) {
                foreach ($items as $i => $item) {
                    $text = mb_strtolower($item['category'] . ' ' . $item['description']);
                    if ($item['trade'] === 'Insulation' && $item['unit'] === 'SF' && str_contains($text, 'wall')
                        && abs((float) $item['quantity'] - $baseNet) <= $baseNet * 0.02
                        && abs((float) $item['quantity'] - $netWall) >= 0.005) {
                        $this->setConsensusQuantity($items, $i, $netWall, $formula . ' wall insulation', 'wall_insulation', $adjustments, $notes);
                    }
                }
            }
        }

        // House drywall and baseboard follow the median partition length and perimeter.
        $interior = (float) ($geo['interior_wall_lf'] ?? 0);
        $perim = (float) ($geo['house_exterior_perimeter_lf'] ?? 0);
        $height = (float) ($geo['plate_height_ft'] ?? 0);
        $conditioned = (float) ($geo['ceiling_area_sf'] ?? 0);
        $baseInterior = (float) ($baseGeo['interior_wall_lf'] ?? 0);
        $basePerim = (float) ($baseGeo['house_exterior_perimeter_lf'] ?? 0);
        $baseHeight = (float) ($baseGeo['plate_height_ft'] ?? 0);
        $baseConditioned = (float) ($baseGeo['ceiling_area_sf'] ?? 0);
        $alreadyDrywall = in_array('house_drywall', array_column($adjustments, 'scope'), true);

        if (!$alreadyDrywall && $interior > 0 && $perim > 0 && $height > 0 && $conditioned > 0
            && $baseInterior > 0 && $basePerim > 0 && $baseHeight > 0 && $baseConditioned > 0
            && (abs($interior - $baseInterior) > 0.01 || abs($perim - $basePerim) > 0.01)) {
            $indexes = $this->matchingItemIndexes($items, ['Drywall'], ['drywall', 'board', 'gypsum'], 'SF', ['garage', 'separation', 'fire', 'texture', 'backer']);
            if (count($indexes) === 1) {
                $i = $indexes[0];
                $baseGrossDrywall = ($baseInterior * 2 + $basePerim) * $baseHeight + $baseConditioned;
                $ownDeduction = max(0, round($baseGrossDrywall - (float) $items[$i]['quantity'], 2));
                $quantity = max(0, round(($interior * 2 + $perim) * $height + $conditioned - $ownDeduction, 2));
                $this->applyCalculatedQuantity(
                    $items,
                    $i,
                    $quantity,
                    sprintf(
                        '((2 x %s LF partitions) + %s LF house exterior) x %s ft + %s SF conditioned ceiling - %s SF openings (deduction kept from the AI line) = %s SF',
                        $this->n($interior),
                        $this->n($perim),
                        $this->n($height),
                        $this->n($conditioned),
                        $this->n($ownDeduction),
                        $this->n($quantity)
                    ),
                    'House drywall recomputed from the median partition length and perimeter.'
                );
                $adjustments[] = ['scope' => 'house_drywall', 'quantity' => $quantity, 'unit' => 'SF', 'formula' => '((2 x median interior partitions) + median exterior perimeter) x height + conditioned ceiling - own opening deduction'];
                $notes[] = sprintf('House drywall recomputed from the median geometry: %s SF.', $this->n($quantity));
            }
        }

        if ($interior > 0 && $perim > 0 && $baseInterior > 0 && $basePerim > 0
            && (abs($interior - $baseInterior) > 0.01 || abs($perim - $basePerim) > 0.01)) {
            foreach ($items as $i => $item) {
                $text = mb_strtolower($item['category'] . ' ' . $item['description']);
                if ($item['trade'] === 'Finish Carpentry' && $item['unit'] === 'LF' && str_contains($text, 'baseboard')) {
                    $delta = round(2 * ($interior - $baseInterior) + ($perim - $basePerim), 2);
                    $quantity = max(0, round((float) $item['quantity'] + $delta, 2));
                    $this->setConsensusQuantity(
                        $items,
                        $i,
                        $quantity,
                        sprintf('%s LF per the AI line %s %s LF for the median partitions (%s LF) and perimeter (%s LF) = %s LF', $this->n((float) $item['quantity']), $delta >= 0 ? '+' : '-', $this->n(abs($delta)), $this->n($interior), $this->n($perim), $this->n($quantity)),
                        'baseboard',
                        $adjustments,
                        $notes
                    );
                }
            }
        }

        // Lines tied to the footing length: rebar, footing concrete, excavation derivations.
        $footingIndexes = $this->matchingItemIndexesByCategory($items, ['Foundation', 'Concrete'], 'LF', ['footing'], ['reinforc', 'rebar', 'pad']);
        $baseFooting = (float) ($baseGeo['continuous_footing_lf'] ?? 0);
        if (count($footingIndexes) === 1 && $baseFooting > 0) {
            $footing = (float) $items[$footingIndexes[0]]['quantity'];
            if ($footing > 0 && abs($footing - $baseFooting) >= 0.005) {
                $factor = $footing / $baseFooting;
                foreach ($items as $i => $item) {
                    if ($i === $footingIndexes[0]) {
                        continue;
                    }
                    $text = mb_strtolower($item['category'] . ' ' . $item['description']);
                    if (!str_contains($text, 'footing') || str_contains($text, 'pad')) {
                        continue;
                    }
                    if ($item['unit'] === 'LF' && $this->containsAny($text, ['bar', 'rebar', 'reinforc'])) {
                        $bars = round((float) $item['quantity'] / $footing);
                        if ($bars >= 1 && abs((float) $item['quantity'] / $footing - $bars) < 0.001) {
                            continue; // already linked by the deterministic pass
                        }
                        $perLf = (float) $item['quantity'] / $baseFooting;
                        $bars = round($perLf);
                        $quantity = round($footing * (abs($perLf - $bars) < 0.001 ? $bars : $perLf), 2);
                        $this->setConsensusQuantity($items, $i, $quantity, sprintf('%s LF footing x %s longitudinal bars = %s LF', $this->n($footing), $this->n($perLf), $this->n($quantity)), 'footing_rebar', $adjustments, $notes);
                    } elseif ($item['unit'] === 'CY') {
                        $quantity = round((float) $item['quantity'] * $factor, 2);
                        $this->setConsensusQuantity($items, $i, $quantity, sprintf('%s LF footing x %s CY per LF = %s CY', $this->n($footing), rtrim(rtrim(number_format((float) $item['quantity'] / $baseFooting, 4, '.', ''), '0'), '.'), $this->n($quantity)), 'footing_concrete', $adjustments, $notes);
                    } elseif ($item['unit'] === 'LS' && $this->containsAny($text, ['excavat', 'earthwork', 'trench', 'backfill'])) {
                        $derivation = $this->replaceNumber((string) $item['derivation'], $baseFooting, $footing);
                        if ($derivation !== $item['derivation']) {
                            $items[$i]['derivation'] = mb_substr($derivation, 0, 500);
                            $notes[] = sprintf('Derivation of "%s" now refers to the final footing length %s LF.', $item['description'], $this->n($footing));
                        }
                    }
                }
            }
        }

        return $items;
    }

    /** Sets a merged line's quantity with a derivation that shows the new value and its source. */
    protected function setConsensusQuantity(array &$items, int $index, float $quantity, string $derivation, string $scope, array &$adjustments, array &$notes): void
    {
        $old = (float) $items[$index]['quantity'];
        $quantity = round($quantity, 2);
        if (abs($old - $quantity) < 0.005) {
            return;
        }
        $items[$index]['quantity'] = $quantity;
        $items[$index]['derivation'] = mb_substr($derivation, 0, 500);
        $items[$index]['source_note'] = mb_substr(trim(($items[$index]['source_note'] ?? '') . ' | Recomputed from the consensus (median) geometry.', ' |'), 0, 1000);
        $adjustments[] = ['scope' => $scope, 'quantity' => $quantity, 'unit' => $items[$index]['unit'], 'formula' => $derivation];
        $notes[] = sprintf('"%s": %s -> %s %s from the median geometry.', $items[$index]['description'], $this->n($old), $this->n($quantity), $items[$index]['unit']);
    }

    /** Replaces every spelling of $old (245.83, 245.833, 245.8, 246) in a derivation with $new. */
    protected function replaceNumber(string $text, float $old, float $new): string
    {
        return (string) preg_replace_callback('/\d[\d,]*(?:\.\d+)?/', function ($m) use ($old, $new) {
            $value = (float) str_replace(',', '', $m[0]);
            return abs($value - $old) <= max(0.06, $old * 0.002) ? $this->n($new) : $m[0];
        }, $text);
    }

    /**
     * Makes the slab base / vapor barrier lines agree with the single slab-assembly conflict
     * resolution kept from the base pass (barrier thickness, sand layers vs aggregate base).
     */
    protected function alignItemsWithConflicts(array $items, array $conflicts, array &$notes): array
    {
        $consensus = new TakeoffConsensus();
        $resolution = null;
        foreach ($conflicts as $conflict) {
            if ($consensus->conflictSubject($consensus->tokens($conflict['topic'] ?? '')) === 'slab assembly') {
                $resolution = mb_strtolower((string) ($conflict['resolution'] ?? ''));
                break;
            }
        }
        if ($resolution === null || $resolution === '') {
            return $items;
        }

        $mil = preg_match('/(\d+)\s*-?\s*mil\b/', $resolution, $m) ? (int) $m[1] : null;
        $saysSand = str_contains($resolution, 'sand');
        $saysAggregate = $this->containsAny($resolution, ['aggregate', 'crushed', 'gravel']);

        $kept = [];
        foreach ($items as $item) {
            $text = mb_strtolower($item['category'] . ' ' . $item['description']);
            if ($mil !== null && $this->containsAny($text, ['vapor', 'moisture', 'visqueen'])
                && preg_match('/(\d+)\s*-?\s*mil\b/i', $item['description'], $im) && (int) $im[1] !== $mil) {
                $old = $item['description'];
                $item['description'] = preg_replace('/\d+\s*-?\s*mil\b/i', $mil . '-mil', $item['description'], 1);
                $item['source_note'] = mb_substr(trim(($item['source_note'] ?? '') . ' | Thickness aligned with the slab-assembly conflict resolution.', ' |'), 0, 1000);
                $notes[] = sprintf('"%s" renamed "%s" to agree with the conflict resolution.', $old, $item['description']);
            }
            if ($item['unit'] === 'SF' && in_array($item['trade'], ['Concrete', 'Foundation'], true) && !str_contains($text, 'slab on grade')) {
                $isAggregate = $this->containsAny($text, ['aggregate', 'crushed', 'gravel']) && str_contains($text, 'base');
                $isSand = str_contains($text, 'sand');
                if (($isAggregate && $saysSand && !$saysAggregate) || ($isSand && $saysAggregate && !$saysSand)) {
                    $notes[] = sprintf('Dropped "%s" (%s SF): the slab-assembly conflict resolution calls for %s.', $item['description'], $this->n((float) $item['quantity']), $saysSand ? 'sand layers' : 'an aggregate base');
                    continue;
                }
            }
            $kept[] = $item;
        }
        return $kept;
    }

    /**
     * No merged line keeps a derivation whose final number differs from its quantity: the
     * derivation then states the final quantity and that the consensus merge set it.
     */
    protected function reconcileDerivations(array $items, array &$notes): array
    {
        foreach ($items as $i => $item) {
            $derivation = trim((string) ($item['derivation'] ?? ''));
            if ($derivation === '' || !preg_match('/=\s*\$?([\d,]+(?:\.\d+)?)\s*[A-Za-z\/ ]{0,12}\.?$/', $derivation, $m)) {
                continue;
            }
            $stated = (float) str_replace(',', '', $m[1]);
            $quantity = (float) $item['quantity'];
            if (abs($stated - $quantity) <= max(0.06, abs($quantity) * 0.005)) {
                continue;
            }
            $items[$i]['derivation'] = mb_substr(sprintf('%s; final quantity after the consensus merge = %s %s', rtrim($derivation, '.'), $this->n($quantity), $item['unit']), 0, 500);
            $notes[] = sprintf('Derivation of "%s" updated to its final quantity %s %s.', $item['description'], $this->n($quantity), $item['unit']);
        }
        return $items;
    }

    /** The public result shape; `warnings` carries validation checks only. */
    protected function output(array $result, array $usage): array
    {
        return [
            'project' => is_array($result['decoded']['project'] ?? null) ? $result['decoded']['project'] : [],
            'geometry' => $result['geometry'],
            'measurements' => $result['measurements'],
            'conflicts' => $result['conflicts'],
            'items' => $result['items'],
            'warnings' => array_values(array_merge($result['checks']['hard'], $result['checks']['soft'])),
            'calculation_adjustments' => $result['calculation_adjustments'],
            'consensus_notes' => array_values($result['consensus_notes'] ?? []),
            'usage' => $usage,
            'raw' => $result['body'],
        ];
    }

    protected function addUsage(array &$usage, array $more): void
    {
        $usage['prompt_tokens'] += (int) ($more['prompt_tokens'] ?? 0);
        $usage['completion_tokens'] += (int) ($more['completion_tokens'] ?? 0);
    }

    // ---------------------------------------------------------------------
    // HTTP
    // ---------------------------------------------------------------------

    protected function basePayload(string $model): array
    {
        $payload = [
            'model' => $model,
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => 'construction_takeoff',
                    'strict' => true,
                    'schema' => $this->schema(),
                ],
            ],
            'max_output_tokens' => $this->maxOutputTokens($model),
        ];

        // Background mode: OpenAI returns the response object at once (status "queued") and the
        // takeoff is generated server-side while callOpenAi() polls GET /responses/{id}. No single
        // HTTP connection has to stay open for the whole generation, which on reasoning models with
        // a large drawing set runs past any sane cURL timeout ("cURL error 28 ... 600000 ms").
        if ($this->background()) {
            $payload['background'] = true;
            $payload['store'] = true;
        }

        // Reasoning models (o-series / gpt-5) derive quantities from dimensions much better, and
        // noticeably better again at high effort (every scaled length and symbol count is checked).
        // Empty OPENAI_REASONING_EFFORT = reasoning_effort_default on those models, nothing on gpt-4o.
        $effort = trim((string) config('services.openai.reasoning_effort', ''));
        if ($effort === '' && $this->isReasoningModel($model)) {
            $effort = trim((string) config('services.openai.reasoning_effort_default', 'high'));
        }
        if ($effort !== '' && $this->isReasoningModel($model)) {
            $payload['reasoning'] = ['effort' => $effort];
        }

        // Sampling models (gpt-4o, gpt-4.1): temperature 0 makes repeated takeoffs of the same PDF
        // far more repeatable. Reasoning models reject the parameter, so it is only sent to the others.
        $temperature = trim((string) config('services.openai.temperature', '0'));
        if ($temperature !== '' && is_numeric($temperature) && !$this->isReasoningModel($model)) {
            $payload['temperature'] = (float) $temperature;
        }

        return $payload;
    }

    /** o1 / o3 / o4-mini / gpt-5 and later families take `reasoning` and reject `temperature`. */
    protected function isReasoningModel(string $model): bool
    {
        return (bool) preg_match('/^(o\d|gpt-(?:[5-9]|\d{2}))/i', trim($model));
    }

    /**
     * Output budget for one call: OPENAI_MAX_OUTPUT_TOKENS when set, otherwise the entry in
     * services.openai.output_token_limits whose key is a prefix of the model name, then 'default'.
     */
    protected function maxOutputTokens(string $model): int
    {
        $configured = (int) config('services.openai.max_output_tokens', 0);
        if ($configured > 0) {
            return $configured;
        }

        $limits = (array) config('services.openai.output_token_limits', []);
        foreach ($limits as $prefix => $limit) {
            if ($prefix !== 'default' && str_starts_with($model, (string) $prefix) && (int) $limit > 0) {
                return (int) $limit;
            }
        }

        return (int) ($limits['default'] ?? 16000);
    }

    protected function callOpenAi(TakeoffProject $project, array $payload, int $pdfBytes): array
    {
        $log = $this->startLog($project, $this->endpoint(), (string) $payload['model'], $payload, $pdfBytes);
        $startedAt = microtime(true);

        try {
            $response = $this->awaitResponse($this->createResponse($payload));
        } catch (Throwable $e) {
            $response = $e;
        }

        return $this->handleResponse($log, $response, $payload, $startedAt);
    }

    /**
     * Sends the same takeoff request $count times and returns the successful bodies, in order.
     * Passes run concurrently (background mode: each POST returns in seconds and OpenAI generates
     * all of them at once; otherwise Http::pool) so N passes take about as long as one; a pass
     * that fails is logged and skipped as long as at least one pass succeeded.
     *
     * @return array<int, array>
     */
    protected function callOpenAiPasses(TakeoffProject $project, array $payload, int $pdfBytes, int $count): array
    {
        $count = max(1, $count);
        if ($count === 1) {
            return [$this->callOpenAi($project, $payload, $pdfBytes)];
        }

        $bodies = [];
        $errors = [];

        if (!config('services.openai.consensus_parallel', true)) {
            for ($i = 0; $i < $count; $i++) {
                try {
                    $bodies[] = $this->callOpenAi($project, $payload, $pdfBytes);
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        } elseif ($this->background()) {
            // Create every pass first (fast: OpenAI only queues it), then wait for all of them.
            $logs = [];
            $started = [];
            $responses = [];
            for ($i = 0; $i < $count; $i++) {
                $logs[$i] = $this->startLog($project, $this->endpoint(), (string) $payload['model'], $payload, $pdfBytes);
                $started[$i] = microtime(true);
                try {
                    $responses[$i] = $this->createResponse($payload);
                } catch (Throwable $e) {
                    $responses[$i] = $e;
                }
            }

            for ($i = 0; $i < $count; $i++) {
                try {
                    $response = $responses[$i];
                    if ($response instanceof Response) {
                        $response = $this->awaitResponse($response);
                    }
                    $bodies[] = $this->handleResponse($logs[$i], $response, $payload, $started[$i]);
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        } else {
            $logs = [];
            for ($i = 0; $i < $count; $i++) {
                $logs[$i] = $this->startLog($project, $this->endpoint(), (string) $payload['model'], $payload, $pdfBytes);
            }
            $startedAt = microtime(true);

            $responses = Http::pool(function (Pool $pool) use ($count, $payload) {
                for ($i = 0; $i < $count; $i++) {
                    $this->pendingRequest($pool->as('pass' . $i)->timeout((int) config('services.openai.timeout', 300)))->post($this->endpoint(), $payload);
                }
            });

            for ($i = 0; $i < $count; $i++) {
                try {
                    $bodies[] = $this->handleResponse($logs[$i], $responses['pass' . $i] ?? null, $payload, $startedAt);
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }

        if (!$bodies) {
            throw new RuntimeException($errors[0] ?? 'OpenAI request failed.');
        }

        foreach ($errors as $error) {
            Log::warning('Takeoff pass failed, continuing with the remaining passes: ' . $error, [
                'takeoff_project_id' => $project->id,
                'succeeded' => count($bodies),
                'requested' => $count,
            ]);
        }

        return $bodies;
    }

    protected function endpoint(): string
    {
        return rtrim((string) config('services.openai.base_url', 'https://api.openai.com/v1'), '/') . '/responses';
    }

    protected function background(): bool
    {
        return filter_var(config('services.openai.background', true), FILTER_VALIDATE_BOOLEAN);
    }

    /** POST /responses, retried on connection errors, 429 and 5xx (services.openai.retries). */
    protected function createResponse(array $payload): Response
    {
        return $this->sendWithRetries(function () use ($payload) {
            return $this->pendingRequest()->post($this->endpoint(), $payload);
        });
    }

    /**
     * Background mode: a successful POST only carries status "queued" / "in_progress". Polls
     * GET /responses/{id} every services.openai.background_poll_interval seconds until the response
     * reaches a terminal status (completed, failed, cancelled, incomplete) and returns that final
     * response. Gives up after services.openai.background_max_wait seconds and cancels the
     * generation so it is not billed any further. Synchronous responses are returned untouched.
     */
    protected function awaitResponse(Response $response): Response
    {
        if (!$response->successful()) {
            return $response;
        }

        $body = $response->json();
        $id = is_array($body) ? (string) ($body['id'] ?? '') : '';
        if ($id === '' || !$this->isPending($body)) {
            return $response;
        }

        $interval = max(1, (int) config('services.openai.background_poll_interval', 10));
        $maxWait = max($interval, (int) config('services.openai.background_max_wait', 1800));
        $deadline = microtime(true) + $maxWait;
        $url = $this->endpoint() . '/' . rawurlencode($id);
        $pollTimeout = max(10, min((int) config('services.openai.timeout', 300), 60));

        while (true) {
            if (microtime(true) >= $deadline) {
                $this->cancelResponse($id);
                throw new RuntimeException(sprintf(
                    'OpenAI response %s did not finish within %d seconds (last status: %s). Raise OPENAI_BACKGROUND_MAX_WAIT or use a smaller drawing set.',
                    $id,
                    $maxWait,
                    (string) ($body['status'] ?? 'unknown')
                ));
            }

            sleep((int) min($interval, max(1, (int) ceil($deadline - microtime(true)))));

            $response = $this->sendWithRetries(function () use ($url, $pollTimeout) {
                return $this->pendingRequest(Http::asJson()->timeout($pollTimeout))->get($url);
            });

            if (!$response->successful()) {
                return $response;
            }

            $body = $response->json();
            if (!is_array($body) || !$this->isPending($body)) {
                return $response;
            }
        }
    }

    protected function isPending(?array $body): bool
    {
        return in_array($body['status'] ?? null, ['queued', 'in_progress'], true);
    }

    /** Best effort: stop a background generation the job is no longer waiting for. */
    protected function cancelResponse(string $id): void
    {
        try {
            $this->pendingRequest(Http::asJson()->timeout(30))
                ->post($this->endpoint() . '/' . rawurlencode($id) . '/cancel');
        } catch (Throwable $e) {
            Log::warning('OpenAI response cancel failed: ' . $e->getMessage(), ['response_id' => $id]);
        }
    }

    /**
     * Runs one HTTP call up to services.openai.retries times. Retries connection failures
     * (except a plain timeout of a synchronous call, which would only double the wait), HTTP 429
     * and 5xx, sleeping retry_delay x attempt seconds in between. The last attempt's outcome is
     * returned / thrown as-is.
     *
     * @param callable(): Response $send
     */
    protected function sendWithRetries(callable $send): Response
    {
        $attempts = max(1, (int) config('services.openai.retries', 3));
        $delay = max(0, (int) config('services.openai.retry_delay', 5));

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $send();
            } catch (ConnectionException $e) {
                $timedOut = stripos($e->getMessage(), 'timed out') !== false || strpos($e->getMessage(), 'cURL error 28') !== false;
                if ($attempt >= $attempts || ($timedOut && !$this->background())) {
                    throw $e;
                }
                Log::warning('OpenAI request failed, retrying: ' . $e->getMessage(), ['attempt' => $attempt]);
                sleep($delay * $attempt);
                continue;
            }

            // 429 for an exhausted credit balance is not transient; only rate limits are worth a retry.
            $exhausted = $response->status() === 429 && $response->json('error.type') === 'insufficient_quota';
            if ($attempt < $attempts && !$exhausted && in_array($response->status(), [429, 500, 502, 503, 504], true)) {
                Log::warning('OpenAI returned HTTP ' . $response->status() . ', retrying.', ['attempt' => $attempt]);
                sleep($delay * $attempt);
                continue;
            }

            return $response;
        }
    }

    /** @param \Illuminate\Http\Client\PendingRequest|null $request */
    protected function pendingRequest($request = null)
    {
        $request = $request ?: Http::asJson()->timeout((int) config('services.openai.timeout', 300));

        return $request
            ->withToken((string) config('services.openai.key'))
            ->acceptJson();
    }

    /**
     * Turns one HTTP outcome (Response, or the Throwable a failed connection produced) into the
     * decoded OpenAI body, recording the call in openai_logs. Throws RuntimeException on any failure.
     */
    protected function handleResponse(?OpenAiLog $log, $response, array $payload, float $startedAt): array
    {
        if ($response instanceof Throwable) {
            $this->finishLog($log, null, null, $startedAt, $response->getMessage());
            throw new RuntimeException('OpenAI request failed: ' . $response->getMessage());
        }

        if (!$response instanceof Response) {
            $this->finishLog($log, null, null, $startedAt, 'No response.');
            throw new RuntimeException('OpenAI request failed: no response.');
        }

        if (!$response->successful()) {
            $message = $response->json('error.message') ?: ('HTTP ' . $response->status());
            $this->finishLog($log, $response->status(), $response->body(), $startedAt, $message);
            throw new RuntimeException('OpenAI request failed: ' . $message);
        }

        $body = $response->json();
        if (!is_array($body)) {
            $this->finishLog($log, $response->status(), $response->body(), $startedAt, 'OpenAI returned a non-JSON response.');
            throw new RuntimeException('OpenAI returned a non-JSON response.');
        }

        // A background generation that errored server-side comes back HTTP 200 with status "failed".
        if (in_array($body['status'] ?? null, ['failed', 'cancelled'], true)) {
            $message = ($body['status'] === 'failed')
                ? 'OpenAI generation failed: ' . ($body['error']['message'] ?? 'unknown error')
                : 'OpenAI generation was cancelled.';
            $this->finishLog($log, $response->status(), $response->body(), $startedAt, $message);
            throw new RuntimeException($message);
        }

        try {
            $text = $this->extractOutputText($body);
        } catch (RuntimeException $e) {
            $this->finishLog($log, $response->status(), $response->body(), $startedAt, $e->getMessage());
            throw $e;
        }

        if ($text === null) {
            $message = 'OpenAI returned no takeoff content' . $this->incompleteReason($body);
            $this->finishLog($log, $response->status(), $response->body(), $startedAt, $message);
            throw new RuntimeException($message);
        }

        // A truncated answer is never valid JSON. Say why instead of "malformed JSON".
        if (($body['status'] ?? null) === 'incomplete') {
            $reason = $body['incomplete_details']['reason'] ?? 'unknown';
            $message = $reason === 'max_output_tokens'
                ? sprintf(
                    'OpenAI output was cut off at %d output tokens (%d characters of JSON). Raise OPENAI_MAX_OUTPUT_TOKENS or use a smaller drawing set.',
                    (int) ($payload['max_output_tokens'] ?? 0),
                    strlen($text)
                )
                : 'OpenAI returned an incomplete takeoff (' . $reason . ').';
            $this->finishLog($log, $response->status(), $response->body(), $startedAt, $message);
            throw new RuntimeException($message);
        }

        $this->finishLog($log, $response->status(), $response->body(), $startedAt, null);

        return $body;
    }

    protected function decodeTakeoff(array $body): array
    {
        $decoded = json_decode((string) $this->extractOutputText($body), true);
        if (!is_array($decoded) || !isset($decoded['items']) || !is_array($decoded['items'])) {
            throw new RuntimeException('OpenAI returned malformed takeoff JSON.');
        }

        return $decoded;
    }

    protected function usageOf(array $body): array
    {
        return [
            'prompt_tokens' => (int) ($body['usage']['input_tokens'] ?? 0),
            'completion_tokens' => (int) ($body['usage']['output_tokens'] ?? 0),
        ];
    }

    // ---------------------------------------------------------------------
    // OpenAI call logging (openai_logs table)
    // ---------------------------------------------------------------------

    protected function startLog(TakeoffProject $project, string $endpoint, string $model, array $payload, int $pdfBytes): ?OpenAiLog
    {
        if (!config('services.openai.log_calls', true)) {
            return null;
        }

        try {
            // Store the exact payload, minus the base64 PDF (kept on disk with the takeoff).
            $loggable = $payload;
            foreach ($loggable['input'] ?? [] as $i => $message) {
                foreach ($message['content'] ?? [] as $j => $part) {
                    if (($part['type'] ?? null) === 'input_file') {
                        $loggable['input'][$i]['content'][$j]['file_data'] = '[pdf base64, ' . $pdfBytes . ' bytes]';
                    }
                }
            }

            return OpenAiLog::create([
                'user_id' => $project->user_id,
                'company_id' => $project->company_id,
                'takeoff_project_id' => $project->id,
                'endpoint' => $endpoint,
                'model' => $model,
                'file_name' => $project->original_name,
                'file_size' => $project->file_size,
                'request_body' => json_encode($loggable, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'success' => false,
                'created_at' => Carbon::now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('OpenAI log write failed: ' . $e->getMessage());
            return null;
        }
    }

    protected function finishLog(?OpenAiLog $log, ?int $status, ?string $body, float $startedAt, ?string $error): void
    {
        if (!$log) {
            return;
        }

        try {
            $decoded = $body !== null ? json_decode($body, true) : null;
            $max = (int) config('services.openai.log_max_body', 1048576);
            if ($max > 0 && $body !== null && strlen($body) > $max) {
                $body = substr($body, 0, $max) . '...[truncated]';
            }

            $log->forceFill([
                'status_code' => $status,
                'response_body' => $body,
                'prompt_tokens' => (int) ($decoded['usage']['input_tokens'] ?? 0),
                'completion_tokens' => (int) ($decoded['usage']['output_tokens'] ?? 0),
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'success' => $error === null,
                'error_message' => $error !== null ? mb_substr($error, 0, 2000) : null,
            ])->save();
        } catch (Throwable $e) {
            Log::warning('OpenAI log update failed: ' . $e->getMessage());
        }
    }

    // ---------------------------------------------------------------------
    // Prompt building
    // ---------------------------------------------------------------------

    /**
     * price_book scope (services.openai.takeoff_scope, default): the contractor's price book is the
     * scope of the takeoff. The model walks the codes, outputs one line per code the drawings need,
     * in the code's unit, and never adds what a matched code's description says it already includes.
     * full scope: the exhaustive checklist takeoff (every scope, allowances, budgets) used before 2026-10-20.
     * The user prompt / project decide the mode (a company without codes always runs the full scope).
     */
    protected function systemPrompt(bool $priceBook = false): string
    {
        return implode("\n", array_merge(
            $this->promptMethod(),
            [''],
            $this->promptQuantityRules($priceBook),
            [''],
            $priceBook ? $this->promptPriceBookRules() : $this->promptFullScopeRules(),
            [''],
            $this->promptCountingRules($priceBook),
            [''],
            $this->promptConflictRules($priceBook),
            [''],
            $this->promptFormatRules($priceBook)
        ));
    }

    /** Role + the fixed order of work: project type, measurements, geometry, derivations. */
    protected function promptMethod(): array
    {
        return [
            'You are a senior construction estimator doing a quantity takeoff from a drawing set. Read every page: title sheet, scope, notes, schedules, area tables, floor plans, elevations, sections, roof and foundation plans, structural details, energy forms (Title 24).',
            '',
            'METHOD, in this order:',
            '0. PROJECT TYPE from the scope text, area tables, EXISTING/NEW legend and (E)/(N) labels: geometry.project_type_new_construction = 1 for a new building or full rebuild, 0 for an addition or remodel. Addition/remodel: measure the NEW work only (new walls, floor, roof, openings, finishes) and existing work only where the plans show it (re-roof, remodelled room, new opening), as its own lines. Measure each building and storey separately; set building_count and story_count.',
            '1. "measurements" FIRST, one row per traced segment, before any total:',
            '   a. interior_partition: every partition segment on the floor plan, gross length incl. door openings, once per wall (not both faces; no exterior walls, house-to-garage wall or cabinet runs). Walk room by room; closets, baths and halls are easy to miss.',
            '   b. continuous_footing: every footing band on the FOUNDATION plan per its legend symbol (wide dotted/hatched band): house perimeter, garage walls not shared with the house, porch sides and EVERY interior band under bearing walls. Thin single lines are walls, not footings. Never invent a band, never skip one.',
            '   c. roof_outline: every edge of the proposed roof incl. overhangs, porch roof and extensions, scaled and calibrated against a dimensioned length on the same sheet; state the calibration.',
            '   d. wall_height: one row per building section with the section name and the space it cuts ("Section B-B garage plate height"). House and garage often differ; read each dimension string, never assume.',
            '   e. symbol_count: when an ELECTRICAL/LIGHTING plan sheet exists, one row per legend symbol type for the whole building incl. garage and exterior (recessed light, light/fan combo, exterior fixture, receptacle AFCI/GFI/WP, 240V outlet, switch, dimmer, 3-way, vacancy sensor, smoke alarm, CO alarm, bath fan), counted symbol by symbol. Always one row per plumbing fixture symbol type on the floor plan ("Lavatory basin", "Water closet", ...).',
            '   f. the house-to-garage shared wall length from plan dimensions; garage exterior wall LF = garage perimeter minus it.',
            '   g. room: one row per room label on the floor plan, value 1; bedrooms = labels that name a bedroom.',
            '   Use group "other" only for an input no other group covers. method = dimension | stated | scaled | calculated. Keep names short (under 40 characters).',
            '2. "geometry" from those rows: conditioned, garage, porch and footprint areas; house exterior perimeter; garage exterior wall LF; shared wall LF; interior partition LF (sum of 1a); house and garage plate heights; gable wall SF; continuous footing LF (sum of 1b); roof pitch; eave overhang; roof projected area (1c); roof area = projected x pitch factor; gross exterior wall SF incl. garage and gables; exterior opening SF; window + glazed door SF from YOUR counts x schedule sizes; energy-form fenestration SF (null if none); bedrooms; bathrooms. Prefer stated numbers (area tables, energy forms) over scaled ones; null only when unknown.',
            '   Then new_work_area_sf, new_exterior_wall_lf, new_interior_wall_lf, new_exterior_wall_gross_sf, new_ceiling_area_sf, new_roof_projected_area_sf, new_bedrooms, roof_scope_whole_building (1 when the whole roof is re-roofed/re-framed), building_count, story_count. New construction: every new_* value equals the whole-building value. Addition: whole-building keys = finished building, new_* keys = the new work, and the traced measurements, footings, slab and framing are the new work only.',
            '3. Derive every item quantity from geometry, measurements, schedules and counts; put the formula in "derivation" ("(138 + 60) LF x 8 ft = 1,584 SF", "schedule D3 x 2").',
            '4. Geometry and measurements are drawing facts: never invent one to make a quantity look plausible, never substitute a typical value for a missing input (keep the drawing-supported value and say what is missing in source_note). PHP recalculates roof area, net stucco area, wall framing SF, footing LF, weep screed LF, slab SF and house drywall from your geometry, so it must be internally consistent.',
        ];
    }

    /** How each quantity is computed. Same in both scopes; the line-structure rules differ per scope. */
    protected function promptQuantityRules(bool $priceBook): array
    {
        $lines = [
            'QUANTITY RULES:',
            '- Garage and porch are part of the building: include them in slab, footings, framing, sheathing, stucco/lath/paper, weep screed, exterior paint, roofing, roof framing and gutters unless the drawings exclude them.',
            '- Roof area = roof projected area (incl. overhangs, porch roof, extensions) x pitch factor sqrt(144 + rise^2)/12. Always larger than the footprint; never report plan-view area as roof area. Roofing, underlayment and roof sheathing use the same sloped area; no waste.',
            '- Eave overhang = (roof outline dimension - wall dimension) / 2 from the roof plan or an eave detail; never assume.',
            '- Windows: count each schedule mark tag by tag, then confirm windows + glazed doors SF matches the energy-form fenestration total; recount if not.',
            '- Exterior openings = windows + exterior doors + garage vehicle door only (never interior or house-to-garage doors).',
            '- Stucco, lath and paper = gross exterior wall SF (house + garage + gables) - exterior openings.',
            '- Wall framing SF = (house exterior LF + partition LF) x house plate height + garage exterior LF x garage plate height + gable SF.',
            '- Continuous footing LF = sum of the hatched footing segments only. Footing rebar LF = footing LF x number of longitudinal bars.',
            '- Ceiling joist SF = house ceiling + garage ceiling (+ framed porch ceiling) when joists are shown over the garage.',
            '- Weep screed and sill plate LF = full exterior perimeter incl. garage.',
            '- Insulation per assembly in the sections / energy forms (walls, ceiling, roof deck, garage-to-house wall), area as stated on the energy form for that assembly (roof-deck R-19 and radiant barrier = the conditioned attic area listed there), not the whole roof.',
            '- House drywall and interior paint = (2 x partition LF + house exterior LF) x plate height + conditioned ceiling SF - door and window openings. Attic gables are not drywalled. Show the deduction.',
            '- A schedule mark\'s total = its number of plan tags; split lines (interior/exterior) must add up to it, never an extra door on top.',
        ];

        $lines[] = $priceBook
            ? '- Roof framing: use separate price-book codes for joists, rafters, ridge or trusses when they exist (member size and spacing in the description), otherwise the framing code the contractor prices it with.'
            : '- Ceiling joists and rafters are separate items when stick-framed (member size and spacing in the description); trusses instead when trussed.';

        $lines[] = $priceBook
            ? '- Garage drywall (fire-separation board on the shared wall = shared LF x garage height, plus other garage walls/ceiling the drawings finish) is its OWN line of the drywall code, separate from the house drywall line.'
            : '- Garage drywall: the fire-separation board on the shared wall (shared LF x garage height) is its own line; other garage walls and ceiling are a separate provisional line, is_assumption = true.';

        $lines[] = $priceBook
            ? '- Doors and windows: one line per price-book door / window code, quantity = plan tags of all schedule marks that code covers, marks and sizes in the derivation. Include the garage door and the house-to-garage door.'
            : '- Doors and windows: one line per schedule mark with size and type, incl. the garage door and the house-to-garage door.';

        return $lines;
    }

    /** price_book scope: the item list is the contractor's price book, nothing else. */
    protected function promptPriceBookRules(): array
    {
        return [
            'THE PRICE BOOK IS THE SCOPE:',
            '- The contractor\'s price book in the user message is the complete list of work they bid and the ONLY items you output. Walk it code by code; for every code the drawings require output ONE item with matched_code_id and the quantity in that code\'s unit. Skip codes the drawings do not require.',
            '- Each code\'s last column says what it INCLUDES, and everything named there is already paid for by that code (slab incl. base, vapor barrier, mesh or rebar; roofing incl. underlayment, drip edge, flashing; HVAC incl. ducting, registers, HERS; footing incl. hold-downs; window incl. installation). NEVER add a second line, under any trade or name, for work a matched code includes. Unsure whether a component is included: it is.',
            '- One line per code (all windows on the window code, all 2x4 walls on the wall-framing code, all outlets on the outlet code); split only where these rules say so (house vs garage drywall).',
            '- Quantity in the code\'s unit: SF/SQFT square feet, LF/FT linear feet, EA counts, CY cubic yards, HR/MH labor hours, TON tons of cooling, STEP steps. For a code priced per roofing SQUARE give the sloped roof area in SF (the system converts, 100 SF = 1 SQ). Never pick a code whose unit does not fit what you measured.',
            '- No lines without a price-book code: no allowances, no "1 LS" lump sums, no typical or code-required extras, no budgets for scopes the contractor has no code for. Sole exception: work the drawings EXPLICITLY call out (note, schedule row, detail, keynote) that no code covers and no matched code includes: matched_code_id = null, is_assumption = false, confidence <= 0.6, sheet reference in source_note. Those lines are shown to the contractor unpriced, so keep them few and real.',
            '- Man-hour codes and groups like "Extra Work Order", "Miscellaneous" or "Business" only when the drawings explicitly require that work; never to pad the bid.',
            '- Scopes the price book has but the drawings do not show (no electrical plan, finishes not scheduled): quantify the code from the floor plan room by room, is_assumption = true, per-room count in the derivation. Held for the contractor\'s review.',
            '- Goal: a short, exact takeoff. Fewer lines, each on the contractor\'s own code with the right quantity.',
        ];
    }

    /** full scope: the exhaustive checklist takeoff (allowances and budgets included). */
    protected function promptFullScopeRules(): array
    {
        return [
            'COMPLETENESS CHECKLIST (include each when it applies to the project):',
            'demolition/haul-off, temporary facilities, permits and inspections, excavation/backfill, continuous footings, pad footings, slab with base/vapor barrier/reinforcing, hold-downs and anchors, special lateral frames, wall framing, headers and beams, ceiling joists, rafters and ridge (or trusses), roof sheathing, wall sheathing/shear walls, eaves and fascia, roofing, attic vents, gutters and downspouts, windows, doors, insulation, drywall, stucco or siding system, weep screed, exterior paint/coatings, interior paint, base and casing, cabinets and countertops, tile, flooring, plumbing rough and each fixture type, water heater, gas piping and shutoff, HVAC equipment and controls, exhaust/ventilation fans, electrical service, receptacles, switches, lighting, smoke and CO alarms, fire sprinklers, energy/HERS testing, grading and drainage, final clean.',
            '- Flooring: when finishes are not scheduled, take net floor area (conditioned area minus wall footprints) in SF, split into a wet-area tile line and a remaining-floor line, both is_assumption = true. Do not use a lump sum.',
            '- Every window and door schedule mark that has at least one plan or elevation tag gets its own line; do not drop a mark. Small fixtures shown on the plans (hose bibs, gas outlets, utility sinks) get their own lines.',
            '- Exterior finishes: read the elevation material notes / keynotes. Stone or brick veneer, siding, wainscot and trim are their own lines and are deducted from the stucco area. Eave / soffit / porch-ceiling materials required by wildfire or rated notes (e.g. Type X under eaves) are their own line.',
            '- Wet areas: tub and shower walls get cement / tile backer board as its own line, separate from drywall and from the tile.',
            '- Exterior lighting: one wall light at every exterior door (entry, side door, each sliding door) plus garage-door lights, as its own line.',
            '- Other items the drawings do not show must not receive invented quantities. When an identifiable scope is appropriate as an allowance, use quantity 1 LS, set is_assumption = true, confidence <= 0.4, and clearly explain the assumption in source_note.',
        ];
    }

    /** How symbols, fixtures and devices are counted. Same in both scopes. */
    protected function promptCountingRules(bool $priceBook): array
    {
        return [
            'COUNTING RULES:',
            '- Plumbing fixtures: every fixture symbol on the floor plan, room by room, incl. garage/utility/laundry sinks, hose bibs and the washer box. Every basin is one lavatory (a double vanity = 2). Exhaust fans: every fan symbol incl. toilet rooms and laundry, plus any whole-house IAQ fan.',
            '- Plumbing rough-in connections = fixtures without their own rough-in line; if the washer box or hose bibs are separate lines, leave them out and say so in the derivation.',
            '- Smoke and CO alarms: the plan symbols as one line; missing code-required alarms (a bedroom or hall without a symbol) as a separate is_assumption line naming the room.',
            '- Switches: every "$" symbol is ONE switch; D / 3 / VS letters describe that switch, they are not extra. Standard + dimmer + 3-way + vacancy lines add up to the "$" count.',
            '- Reinforcing: bar size and spacing from the slab / footing note (e.g. "#4 @ 18 in O.C. E.W."), shown in the derivation; never assume 16 in.',
            '- Hose bibs, gas outlets and similar small symbols: only the symbols drawn.',
            '- An ELECTRICAL PLAN exists only as a sheet titled electrical / lighting / power plan with a device legend; a few device symbols on the floor plan are not one.',
            '- With an electrical plan: device quantities = that plan\'s symbol counts (is_assumption = false); lighting, receptacle and switch lines must add up to the symbol_count rows.',
            '- Without one: receptacles, switches and lights are room-by-room budget counts in EA, is_assumption = true, with the few drawn symbols inside the budget. Living/dining and kitchen get recessed downlights at about one per 25-30 SF; bedrooms, closets, hall, baths, garage and exterior entries get their own fixtures; per-room count in the derivation.'
                . ($priceBook ? ' LS only for a code that is itself priced as a lump sum.' : ' LS only for items with no countable unit (branch wire, conduit).'),
            '- Room counts follow the DRAWN plan; a different title-sheet count is a conflict, use the drawn count.',
        ];
    }

    protected function promptConflictRules(bool $priceBook): array
    {
        return [
            'CONFLICTS: when sheets disagree (plan vs energy form), add a "conflicts" entry and use one option in the items, never both. For HVAC, water heating, insulation and glazing follow the energy compliance documents. HVAC size from the load summary / equipment selection (Btu/h and tons); in CF1R heat-pump tables "Cap 47" / "Cap 17" are heating capacities, not cooling.',
            '',
            'NO DUPLICATES: each scope appears once; never the same door, fixture or material under two codes or trades. Separate lines only for different sizes, types or locations.'
                . ($priceBook
                    ? ' The same price-book code appears on one line (plus the house / garage drywall split). Before answering, re-read every line and delete any whose work another line\'s code already includes.'
                    : ' Before answering, re-read every line and merge any two that describe the same work.'),
        ];
    }

    protected function promptFormatRules(bool $priceBook): array
    {
        return [
            'FORMAT:',
            '- measurement_type: ' . implode(', ', self::MEASUREMENT_TYPES) . '. unit: ' . implode(', ', self::STANDARD_UNITS) . ' (areas SF, lengths LF, counts EA, concrete CY, labor HR, lump sums LS). trade: ' . implode(', ', self::TRADES) . '. Windows and Doors are different trades; Stucco (lath and coats) and Exterior Finish (trim, fascia, soffit, flashing) are different trades.',
            '- Never invent a quantity the drawing cannot support; when you must estimate, lower confidence and say why in source_note. Never bend a drawing-supported quantity to fit a typical formula.',
            $priceBook
                ? '- matched_code_id on every line that corresponds to a price-book code (nearly every line), only when work AND unit fit; null only under the explicit-call-out exception.'
                : '- matched_code_id: only when work AND unit match (prices are per the listed unit); otherwise null, and propose suggested_code_name + suggested_product_group for a new code.',
            '- suggested_code_name: your own 3-8 word name for the work as the drawings label it, never a copy of a price-book name.',
            '- confidence 0 to 1. page_number: 1-based PDF page of the quantity, null when derived from several pages. No price lines, only work with quantities.',
            '- "project": owner_name, owner_phone, address, city, state, zip_code from the title block (empty string when unknown); scope_of_work one sentence; notes two sentences at most.',
            '',
            'BE BRIEF (the answer is long, every character costs time):',
            '- description: under 60 characters. category: one or two words. derivation: the formula only, under 90 characters.',
            '- source_note: empty string on an ordinary matched line. Write one short sentence only when the line is an assumption, is unmatched, resolves a conflict, or a required input was missing.',
            $priceBook
                ? '- On a line with matched_code_id: suggested_product_group = "" and suggested_labor_cost_per_unit = suggested_material_cost_per_unit = null (the code already carries them). Give suggested_product_group and rough US unit prices only on unmatched lines.'
                : '- suggested_product_group should normally equal the trade name; suggested_labor_cost_per_unit and suggested_material_cost_per_unit are rough US unit prices for every line.',
            '- No prose outside the JSON fields, no repeated explanations.',
        ];
    }

    /** True when the price-book scope is configured. The caller also needs a non-empty price book. */
    public function priceBookScope(): bool
    {
        return strtolower(trim((string) config('services.openai.takeoff_scope', 'price_book'))) !== 'full';
    }

    /**
     * @param  string|null  $codes  The price-book listing from companyCodes(); built here when null.
     */
    protected function userPrompt(TakeoffProject $project, ?string $codes = null, ?bool $priceBook = null): string
    {
        $codes = $codes ?? $this->companyCodes($project->company_id);
        $priceBook = $priceBook ?? ($this->priceBookScope() && $codes !== '');

        $lines = [];
        $lines[] = 'Perform the quantity takeoff for the attached drawing set "' . $project->original_name . '".';

        if ($codes !== '') {
            $lines[] = '';
            $lines[] = $priceBook
                ? 'PRICE BOOK of this contractor, the complete list of work they bid and the only items you may output. Columns: id | code_name | product_name | unit | product_group | labor_per_unit | material_per_unit | what the code includes (every code supplies labor and material unless it says otherwise). Prices are per the listed unit:'
                : 'Existing price-book codes for this contractor (id | code_name | product_name | unit | product_group | labor_per_unit | material_per_unit | what the code includes). Prices are per the listed unit. Match only when the work and the unit are equivalent:';
            $lines[] = $codes;
        }

        $groups = $this->companyProductGroups($project->company_id);
        if ($groups !== '') {
            $lines[] = '';
            $lines[] = 'Existing product groups (use one of these for suggested_product_group whenever suitable): ' . $groups;
        }

        $lines[] = '';
        $lines[] = $priceBook
            ? 'Return the takeoff as JSON matching the provided schema. Fill measurements and geometry first, then one line per price-book code the drawings require.'
            : 'Return the takeoff as JSON matching the provided schema. Fill geometry first.';

        return implode("\n", $lines);
    }

    protected function reviewPrompt(array $warnings): string
    {
        return implode("\n", array_merge(
            ['Your takeoff failed these automatic checks:'],
            array_map(fn ($w) => '- ' . $w, $warnings),
            [
                '',
                'Re-examine the drawings for each point. Fix the quantities that are wrong; if a quantity is actually correct, keep it and explain why in its source_note.',
                'Return the COMPLETE corrected takeoff (all items, not only the changed ones) in the same schema.',
            ]
        ));
    }

    /**
     * The company's whole price book, one code per line, grouped by product group, each with the
     * part of its description that says what the code includes. Sending every code matters: a code
     * the model cannot see is re-invented as an unmatched line (and, with create_codes, re-priced).
     * services.openai.max_codes_in_prompt caps the list (0 = send none).
     */
    public function companyCodes(int $companyId): string
    {
        $limit = (int) config('services.openai.max_codes_in_prompt', 2000);
        if ($limit <= 0) {
            return '';
        }
        $descriptionChars = max(0, (int) config('services.openai.code_description_chars', 200));

        $codes = Code::query()
            ->whereNull('codes.deleted_at')
            ->where('company_id', $companyId)
            // Codes an earlier AI run invented carry AI prices; showing them would let the next run
            // "match" them as the contractor's own (services.openai.hide_generated_codes).
            ->when(config('services.openai.hide_generated_codes', true), function ($q) use ($companyId) {
                $q->whereNotIn('codes.id', TakeoffItem::generatedCodeIds($companyId));
            })
            ->with('ProductGroup')
            ->orderBy('product_group_id')
            ->orderBy('code_name')
            ->limit($limit)
            ->get()
            ->sortBy(fn (Code $code) => sprintf(
                '%010d|%s|%s',
                (int) (optional($code->ProductGroup)->group_order ?? 9999999999),
                mb_strtolower($this->clean(optional($code->ProductGroup)->group_name)),
                mb_strtolower($this->clean($code->code_name))
            ))
            ->values();

        return $codes->map(function (Code $code) use ($descriptionChars) {
            $codeName = $this->clean($code->code_name);
            $productName = $this->clean($code->product_name);
            // A product name that repeats the code name is noise in a 300-line listing.
            if (TakeoffCodeMatcher::normalize($productName) === TakeoffCodeMatcher::normalize($codeName)) {
                $productName = '';
            }
            $columns = [
                $code->id,
                $codeName,
                $productName,
                strtoupper($this->clean($code->unit_of_measure)),
                $this->clean(optional($code->ProductGroup)->group_name),
                (float) $code->labor_cost,
                round($this->effectiveMaterialCost($code), 4),
            ];
            if ($descriptionChars > 0) {
                $columns[] = mb_substr($this->codeIncludes($code), 0, $descriptionChars);
            }
            return implode(' | ', $columns);
        })->implode("\n");
    }

    /**
     * The description without the "Supply labor and material to install ..." preamble nearly every
     * code starts with: the prompt header already says every code is labor + material, and the
     * preamble costs ~30 characters x every code on every run.
     */
    protected function codeIncludes(Code $code): string
    {
        $text = $this->clean($code->description);
        $text = (string) preg_replace('/^(supply|provide|furnish)\s+(labor|labour)(\s+(and|&)\s+materials?)?\s+(to|for)\s+/i', '', $text);
        return trim($text, ' .');
    }

    /**
     * Codes priced per roll / bundle carry the per-unit price in adjusted_cost (operator + adjust_num).
     * Sending the raw material_cost made the model match e.g. a $127 roll as $127/SF.
     */
    protected function effectiveMaterialCost(Code $code): float
    {
        $adjusted = $code->adjusted_cost;
        if ($adjusted !== null && $adjusted !== '' && is_numeric($adjusted) && (float) $adjusted > 0) {
            return (float) $adjusted;
        }

        return (float) $code->material_cost;
    }

    protected function companyProductGroups(int $companyId): string
    {
        return ProductGroup::query()
            ->where('company_id', $companyId)
            ->orderBy('group_order')
            ->orderBy('group_name')
            ->limit(100)
            ->pluck('group_name')
            ->map(fn ($name) => $this->clean($name))
            ->filter()
            ->implode(', ');
    }

    protected function clean($value): string
    {
        return trim(preg_replace('/\s+/', ' ', (string) $value));
    }

    protected function safeFilename(string $name): string
    {
        $base = preg_replace('/[^A-Za-z0-9._-]/', '_', pathinfo($name, PATHINFO_FILENAME)) ?: 'drawing';
        return substr($base, 0, 80) . '.pdf';
    }

    // ---------------------------------------------------------------------
    // Structured output schema
    // ---------------------------------------------------------------------

    protected function schema(): array
    {
        $string = ['type' => 'string'];
        $nullableNumber = ['type' => ['number', 'null']];
        $nullableInteger = ['type' => ['integer', 'null']];

        $geometryProps = [];
        foreach (self::GEOMETRY_KEYS as $key) {
            $geometryProps[$key] = $nullableNumber;
        }

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['project', 'measurements', 'geometry', 'conflicts', 'items'],
            'properties' => [
                'measurements' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['group', 'name', 'value', 'unit', 'method', 'page_number'],
                        'properties' => [
                            'group' => ['type' => 'string', 'enum' => ['interior_partition', 'continuous_footing', 'roof_outline', 'wall_height', 'symbol_count', 'room', 'other']],
                            'name' => $string,
                            'value' => ['type' => 'number'],
                            'unit' => $string,
                            'method' => ['type' => 'string', 'enum' => ['dimension', 'stated', 'scaled', 'calculated']],
                            'page_number' => $nullableInteger,
                        ],
                    ],
                ],
                'project' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['title', 'owner_name', 'owner_phone', 'address', 'city', 'state', 'zip_code', 'scope_of_work', 'building_type', 'stories', 'total_area_sf', 'notes'],
                    'properties' => [
                        'title' => $string,
                        'owner_name' => $string,
                        'owner_phone' => $string,
                        'address' => $string,
                        'city' => $string,
                        'state' => $string,
                        'zip_code' => $string,
                        'scope_of_work' => $string,
                        'building_type' => $string,
                        'stories' => $nullableInteger,
                        'total_area_sf' => $nullableNumber,
                        'notes' => $string,
                    ],
                ],
                'geometry' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => self::GEOMETRY_KEYS,
                    'properties' => $geometryProps,
                ],
                'conflicts' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['topic', 'sources', 'resolution'],
                        'properties' => [
                            'topic' => $string,
                            'sources' => $string,
                            'resolution' => $string,
                        ],
                    ],
                ],
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => [
                            'trade', 'category', 'description', 'measurement_type', 'quantity', 'unit',
                            'derivation', 'is_assumption',
                            'page_number', 'confidence', 'source_note', 'matched_code_id',
                            'suggested_code_name', 'suggested_product_group',
                            'suggested_labor_cost_per_unit', 'suggested_material_cost_per_unit',
                        ],
                        'properties' => [
                            'trade' => ['type' => 'string', 'enum' => self::TRADES],
                            'category' => $string,
                            'description' => $string,
                            'measurement_type' => ['type' => 'string', 'enum' => self::MEASUREMENT_TYPES],
                            'quantity' => ['type' => 'number'],
                            'unit' => ['type' => 'string', 'enum' => self::STANDARD_UNITS],
                            'derivation' => $string,
                            'is_assumption' => ['type' => 'boolean'],
                            'page_number' => $nullableInteger,
                            'confidence' => ['type' => 'number'],
                            'source_note' => $string,
                            'matched_code_id' => $nullableInteger,
                            'suggested_code_name' => $string,
                            'suggested_product_group' => $string,
                            'suggested_labor_cost_per_unit' => $nullableNumber,
                            'suggested_material_cost_per_unit' => $nullableNumber,
                        ],
                    ],
                ],
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // Response handling
    // ---------------------------------------------------------------------

    protected function extractOutputText(array $body): ?string
    {
        if (isset($body['output_text']) && is_string($body['output_text']) && $body['output_text'] !== '') {
            return $body['output_text'];
        }

        foreach ($body['output'] ?? [] as $output) {
            if (($output['type'] ?? null) !== 'message') {
                continue;
            }
            foreach ($output['content'] ?? [] as $content) {
                if (($content['type'] ?? null) === 'output_text' && !empty($content['text'])) {
                    return $content['text'];
                }
                if (($content['type'] ?? null) === 'refusal') {
                    throw new RuntimeException('OpenAI refused the request: ' . ($content['refusal'] ?? ''));
                }
            }
        }

        return null;
    }

    protected function incompleteReason(array $body): string
    {
        $reason = $body['incomplete_details']['reason'] ?? null;
        return $reason ? ' (' . $reason . ')' : '.';
    }

    protected function normalizeGeometry($geometry): array
        {
            $geometry = is_array($geometry) ? $geometry : [];
            $out = [];

            foreach (self::GEOMETRY_KEYS as $key) {
                $value = $geometry[$key] ?? null;

                $out[$key] = is_numeric($value) && (float) $value >= 0
                    ? round((float) $value, 2)
                    : null;
            }

            return $out;
        }

    protected function normalizeMeasurements($measurements): array
    {
        if (!is_array($measurements)) {
            return [];
        }

        $out = [];
        foreach ($measurements as $m) {
            if (!is_array($m) || !is_numeric($m['value'] ?? null) || (float) $m['value'] < 0) {
                continue;
            }
            $out[] = [
                'group' => $this->clean($m['group'] ?? 'other'),
                'name' => mb_substr($this->clean($m['name'] ?? ''), 0, 200),
                'value' => round((float) $m['value'], 2),
                'unit' => mb_substr($this->clean($m['unit'] ?? ''), 0, 20),
                'method' => $this->clean($m['method'] ?? ''),
                'page_number' => isset($m['page_number']) && (int) $m['page_number'] > 0 ? (int) $m['page_number'] : null,
            ];
        }
        return $out;
    }

    /** Sum of measurement values in one group, or null when the group is empty. */
    protected function measurementSum(array $measurements, string $group): ?float
    {
        $values = array_column(array_filter($measurements, fn ($m) => $m['group'] === $group), 'value');
        return $values ? (float) array_sum($values) : null;
    }

    protected function normalizeConflicts($conflicts): array
    {
        if (!is_array($conflicts)) {
            return [];
        }

        $out = [];
        foreach ($conflicts as $conflict) {
            if (!is_array($conflict)) {
                continue;
            }
            $entry = [
                'topic' => mb_substr($this->clean($conflict['topic'] ?? ''), 0, 200),
                'sources' => mb_substr($this->clean($conflict['sources'] ?? ''), 0, 500),
                'resolution' => mb_substr($this->clean($conflict['resolution'] ?? ''), 0, 500),
            ];
            if ($entry['topic'] !== '' || $entry['resolution'] !== '') {
                $out[] = $entry;
            }
        }
        return $out;
    }

    protected function normalizeItem(array $item): array
    {
        $confidence = max(0, min(1, (float) ($item['confidence'] ?? 0)));
        $isAssumption = (bool) ($item['is_assumption'] ?? false);
        if ($isAssumption) {
            $confidence = min($confidence, 0.4);
        }

        return [
            'trade' => $this->clean($item['trade'] ?? ''),
            'category' => $this->clean($item['category'] ?? ''),
            'description' => mb_substr($this->clean($item['description'] ?? ''), 0, 500),
            'measurement_type' => in_array($item['measurement_type'] ?? '', self::MEASUREMENT_TYPES, true)
                ? $item['measurement_type'] : 'count',
            'quantity' => round(max(0, (float) ($item['quantity'] ?? 0)), 2),
            'unit' => in_array(strtoupper($this->clean($item['unit'] ?? 'EA')), self::STANDARD_UNITS, true)
                ? strtoupper($this->clean($item['unit'] ?? 'EA'))
                : 'EA',
            'derivation' => mb_substr($this->clean($item['derivation'] ?? ''), 0, 500),
            'is_assumption' => $isAssumption,
            'page_number' => isset($item['page_number']) && $item['page_number'] !== null && (int) $item['page_number'] > 0
                ? (int) $item['page_number']
                : null,
            'confidence' => round($confidence, 3),
            'source_note' => $this->clean($item['source_note'] ?? ''),
            'matched_code_id' => isset($item['matched_code_id']) && $item['matched_code_id'] !== null ? (int) $item['matched_code_id'] : null,
            'suggested_code_name' => mb_substr($this->clean($item['suggested_code_name'] ?? ''), 0, 150),
            'suggested_product_group' => mb_substr($this->clean($item['suggested_product_group'] ?? ''), 0, 150),
            'suggested_labor_cost' => isset($item['suggested_labor_cost_per_unit']) && $item['suggested_labor_cost_per_unit'] !== null
                ? round((float) $item['suggested_labor_cost_per_unit'], 2) : null,
            'suggested_material_cost' => isset($item['suggested_material_cost_per_unit']) && $item['suggested_material_cost_per_unit'] !== null
                ? round((float) $item['suggested_material_cost_per_unit'], 2) : null,
        ];
    }

    // ---------------------------------------------------------------------
    // Duplicates
    // ---------------------------------------------------------------------

    /**
     * Merges items that are exact duplicates (same code or suggested name, same unit, same description).
     * Different sizes / locations keep separate lines.
     */
    protected function dedupeItems(array $items): array
    {
        $merged = [];
        foreach ($items as $item) {
            $key = implode('|', [
                $item['matched_code_id'] !== null ? 'code:' . $item['matched_code_id'] : 'new:' . mb_strtolower($item['suggested_code_name']),
                $item['unit'],
                mb_strtolower($item['description']),
            ]);

            if (!isset($merged[$key])) {
                $merged[$key] = $item;
                continue;
            }

            $merged[$key]['quantity'] = round($merged[$key]['quantity'] + $item['quantity'], 2);
            $merged[$key]['confidence'] = min($merged[$key]['confidence'], $item['confidence']);
            $merged[$key]['is_assumption'] = $merged[$key]['is_assumption'] || $item['is_assumption'];
            $merged[$key]['derivation'] = mb_substr(trim($merged[$key]['derivation'] . ' + ' . $item['derivation'], ' +'), 0, 500);
            if (!str_contains($merged[$key]['source_note'], 'merged duplicate line')) {
                $merged[$key]['source_note'] = trim($merged[$key]['source_note'] . ' | merged duplicate line', ' |');
            }
        }

        return array_values($merged);
    }

    // ---------------------------------------------------------------------
    // Deterministic quantity calculations
    // ---------------------------------------------------------------------

    /**
     * Recalculate only quantities for which the drawing-derived inputs are present and
     * the target scope is unambiguous. We deliberately do NOT manufacture missing
     * lines and we do NOT proportionally rewrite multiple different scope lines.
     *
     * The AI remains responsible for reading the drawing. PHP is responsible for
     * arithmetic whenever the formula and inputs are explicit.
     *
     * @return array{0: array, 1: array}
     */
    protected function applyDeterministicCalculations(
        array $items,
        array $geo,
        array $measurements
    ): array {
        $adjustments = [];
        $geo = $this->workGeometry($geo);

        $housePerim = $geo['house_exterior_perimeter_lf'] ?? null;
        $garageWall = $geo['garage_exterior_wall_lf'] ?? 0;
        $sharedWall = $geo['shared_house_garage_wall_lf'] ?? 0;
        $interiorWall = $geo['interior_wall_lf'] ?? null;
        $houseHeight = ($geo['plate_height_ft'] ?? 0) > 0 ? $geo['plate_height_ft'] : null;
        $garageHeight = ($geo['garage_plate_height_ft'] ?? 0) > 0 ? $geo['garage_plate_height_ft'] : $houseHeight;
        $housePerim = ($housePerim ?? 0) > 0 ? $housePerim : null;
        $footprint = ($footprint ?? 0) > 0 ? $footprint : null;
        $roofProjected = ($roofProjected ?? 0) > 0 ? $roofProjected : null;
        $footprint = $geo['footprint_area_sf'] ?? null;
        $conditioned = $geo['conditioned_area_sf'] ?? null;
        $garageArea = $geo['garage_area_sf'] ?? null;
        $gables = $geo['gable_wall_sf'] ?? 0;
        $openings = $geo['exterior_openings_sf'] ?? 0;
        $rise = $geo['roof_pitch_rise_per_12'] ?? null;
        $roofProjected = $geo['roof_projected_area_sf'] ?? null;

        // Roof covering: only override when there is exactly one unambiguous roof-covering line.
        if ($roofProjected !== null && $rise !== null && $rise >= 0) {
            $pitchFactor = sqrt(144 + ($rise * $rise)) / 12;
            $expectedRoofArea = round($roofProjected * $pitchFactor, 2);

            $indexes = $this->matchingItemIndexes(
                $items,
                ['Roofing'],
                ['shingle', 'roofing', 'roof covering', 'roof tile', 'metal roof'],
                'SF',
                ['sheathing', 'vent', 'gutter']
            );
            // "Shingles with underlayment" is still the roof covering; only a separate
            // underlayment / felt LINE is excluded (by its category).
            $indexes = array_values(array_filter($indexes, fn ($i) => !$this->containsAny(
                mb_strtolower($items[$i]['category'] ?? ''), ['underlayment', 'felt']
            )));

            if (count($indexes) === 1) {
                $this->applyCalculatedQuantity(
                    $items,
                    $indexes[0],
                    $expectedRoofArea,
                    sprintf(
                        '%s SF projected roof area x %.3f pitch factor = %s SF',
                        $this->n($roofProjected),
                        $pitchFactor,
                        $this->n($expectedRoofArea)
                    ),
                    'Roof covering recalculated by PHP from traced roof projected area and pitch.'
                );
                $adjustments[] = [
                    'scope' => 'roof_covering',
                    'quantity' => $expectedRoofArea,
                    'unit' => 'SF',
                    'formula' => sprintf('%.2f x %.4f', $roofProjected, $pitchFactor),
                ];
            }
        }

        // Net stucco/lath area (needs the opening area, which additions do not extract).
        if ($geo['exterior_wall_gross_sf'] !== null && $geo['exterior_openings_sf'] !== null) {
            // Other claddings (stone / brick veneer, siding, wainscot) occupy part of the wall.
            $otherCladding = 0.0;
            foreach ($items as $item) {
                $t = mb_strtolower(($item['category'] ?? '') . ' ' . ($item['description'] ?? ''));
                if ($item['unit'] === 'SF'
                    && in_array($item['trade'], ['Exterior Finish', 'Siding', 'Stucco'], true)
                    && $this->containsAny($t, ['veneer', 'siding', 'stone', 'brick', 'wainscot', 'hardie', 'fiber-cement', 'fiber cement'])
                    && !$this->containsAny($t, ['stucco', 'lath', 'paint'])) {
                    $otherCladding += (float) $item['quantity'];
                }
            }
            $netWall = max(
                0,
                round(
                    (float) $geo['exterior_wall_gross_sf'] - (float) $openings - $otherCladding,
                    2
                )
            );

            $indexes = $this->matchingItemIndexes(
                $items,
                ['Stucco'],
                ['stucco', 'plaster', 'lath'],
                'SF',
                ['paint', 'screed', 'trim']
            );

            // Only correct arithmetic drift. When the AI quantity is far below the net wall
            // (e.g. stucco is only a base strip under siding), the scope differs and the
            // drawing-supported AI value is kept; the validator reports it instead.
            if (count($indexes) === 1 && $netWall > 0
                && (float) $items[$indexes[0]]['quantity'] >= $netWall * 0.6) {
                $this->applyCalculatedQuantity(
                    $items,
                    $indexes[0],
                    $netWall,
                    sprintf(
                        '%s SF gross exterior wall - %s SF exterior openings = %s SF net stucco/lath',
                        $this->n((float) $geo['exterior_wall_gross_sf']),
                        $this->n((float) $openings),
                        $this->n($netWall)
                    ),
                    'Stucco/lath area recalculated by PHP from gross exterior wall area minus exterior openings.'
                );
                $adjustments[] = [
                    'scope' => 'stucco_lath',
                    'quantity' => $netWall,
                    'unit' => 'SF',
                    'formula' => sprintf('%.2f - %.2f', $geo['exterior_wall_gross_sf'], $openings),
                ];
            }
        }

        // Wall framing SF.
        if ($housePerim !== null && $interiorWall !== null && $houseHeight !== null) {
            $garagePart = ($garageWall > 0 && $garageHeight !== null)
                ? ($garageWall * $garageHeight)
                : 0;

            $expectedWallFraming = round(
                (($housePerim + $interiorWall) * $houseHeight)
                + $garagePart
                + $gables,
                2
            );

            $indexes = $this->matchingItemIndexes(
                $items,
                ['Framing'],
                ['stud wall', 'wall framing', 'frame wall', 'walls'],
                'SF',
                ['shear', 'sheath', 'header', 'beam']
            );

            if (count($indexes) === 1) {
                $this->applyCalculatedQuantity(
                    $items,
                    $indexes[0],
                    $expectedWallFraming,
                    sprintf(
                        '(%s LF house exterior + %s LF interior) x %s ft + %s LF garage x %s ft + %s SF gables = %s SF',
                        $this->n($housePerim),
                        $this->n($interiorWall),
                        $this->n($houseHeight),
                        $this->n($garageWall),
                        $this->n($garageHeight ?? 0),
                        $this->n($gables),
                        $this->n($expectedWallFraming)
                    ),
                    'Wall framing area recalculated by PHP from traced wall lengths, plate heights, and gables.'
                );
                $adjustments[] = [
                    'scope' => 'wall_framing',
                    'quantity' => $expectedWallFraming,
                    'unit' => 'SF',
                    'formula' => sprintf(
                        '(%s + %s) x %s + %s x %s + %s',
                        $housePerim,
                        $interiorWall,
                        $houseHeight,
                        $garageWall,
                        $garageHeight ?? 0,
                        $gables
                    ),
                ];
            }
        }

        // Continuous footing LF must come from the traced foundation segments.
        $tracedFooting = $this->measurementSum($measurements, 'continuous_footing');
        if ($tracedFooting !== null) {
            $indexes = $this->matchingItemIndexesByCategory(
                $items,
                ['Foundation', 'Concrete'],
                'LF',
                ['footing'],
                ['reinforc', 'rebar', 'pad']
            );

            if (count($indexes) === 1) {
                $tracedFooting = round($tracedFooting, 2);

                $this->applyCalculatedQuantity(
                    $items,
                    $indexes[0],
                    $tracedFooting,
                    sprintf(
                        'sum of traced continuous-footing segments = %s LF',
                        $this->n($tracedFooting)
                    ),
                    'Continuous footing LF recalculated by PHP from foundation-plan measurement rows.'
                );
                $adjustments[] = [
                    'scope' => 'continuous_footing',
                    'quantity' => $tracedFooting,
                    'unit' => 'LF',
                    'formula' => 'sum(measurements.group=continuous_footing)',
                ];
            }
        }

        // Weep screed follows the complete exterior perimeter.
        if ($housePerim !== null) {
            $exteriorPerimeter = round($housePerim - (float) $sharedWall + (float) $garageWall, 2);

            $indexes = $this->matchingItemIndexes(
                $items,
                ['Stucco', 'Exterior Finish'],
                ['weep screed', 'screed'],
                'LF'
            );

            if (count($indexes) === 1) {
                $this->applyCalculatedQuantity(
                    $items,
                    $indexes[0],
                    $exteriorPerimeter,
                    sprintf(
                        '%s LF house exterior perimeter - %s LF shared garage wall + %s LF garage exterior wall = %s LF',
                        $this->n($housePerim),
                        $this->n((float) $sharedWall),
                        $this->n((float) $garageWall),
                        $this->n($exteriorPerimeter)
                    ),
                    'Weep screed LF recalculated by PHP from the exterior perimeter.'
                );
                $adjustments[] = [
                    'scope' => 'weep_screed',
                    'quantity' => $exteriorPerimeter,
                    'unit' => 'LF',
                    'formula' => sprintf('%.2f - %.2f + %.2f', $housePerim, $sharedWall, $garageWall),
                ];
            }
        }

        // Slab SF: only recalculate when footprint is explicitly available and exactly one
        // slab line exists. We intentionally do not force a slab to equal footprint when
        // the plan may contain separately measured slab areas.
        if ($footprint !== null) {
            $indexes = $this->matchingItemIndexes(
                $items,
                ['Concrete', 'Foundation'],
                ['slab'],
                'SF',
                ['base', 'vapor', 'rebar', 'sand', 'demo', 'mesh', 'stem']
            );

            $raisedFloor = $this->matchingItemIndexes(
                $items,
                ['Framing'],
                ['raised floor', 'floor joist', 'floor framing', 'girder'],
                'SF'
            );
            $slabAi = count($indexes) === 1 ? (float) $items[$indexes[0]]['quantity'] : 0.0;

            if (count($indexes) === 1 && !$raisedFloor
                && abs($slabAi - (float) $footprint) <= (float) $footprint * 0.15) {
                $slabQuantity = round((float) $footprint, 2);

                $this->applyCalculatedQuantity(
                    $items,
                    $indexes[0],
                    $slabQuantity,
                    sprintf(
                        '%s SF traced building footprint = %s SF slab',
                        $this->n((float) $footprint),
                        $this->n($slabQuantity)
                    ),
                    'Slab area recalculated by PHP from the traced building footprint.'
                );
                $adjustments[] = [
                    'scope' => 'slab',
                    'quantity' => $slabQuantity,
                    'unit' => 'SF',
                    'formula' => sprintf('%.2f', $footprint),
                ];
            }
        }

        // House drywall: only when the necessary geometry is present and there is exactly
        // one house drywall line. Openings are deducted; garage/fire separation lines are excluded.
        $ceilingArea = $geo['ceiling_area_sf'] ?? $conditioned;
        if ($housePerim !== null && $interiorWall !== null && $houseHeight !== null && $ceilingArea !== null) {
            $conditioned = $ceilingArea;
            $drywallGross = (($interiorWall * 2) + $housePerim) * $houseHeight + $conditioned;
            $drywallQuantity = max(0, round($drywallGross - $this->interiorOpeningArea($items), 2));
            $drywallIndexes = $this->matchingItemIndexes(
                $items, ['Drywall'], ['drywall', 'board', 'gypsum'], 'SF', ['garage', 'separation', 'fire', 'texture', 'backer']
            );
            // Window / door items are counted in EA, so the opening deduction is usually not
            // available here. Then the formula is only an upper bound: keep the AI net value
            // (which deducts openings) unless it exceeds the gross maximum.
            if ($this->interiorOpeningArea($items) <= 0 && count($drywallIndexes) === 1
                && (float) $items[$drywallIndexes[0]]['quantity'] <= $drywallQuantity) {
                $drywallQuantity = 0.0;
            }

            $indexes = $this->matchingItemIndexes(
                $items,
                ['Drywall'],
                ['drywall', 'board', 'gypsum'],
                'SF',
                ['garage', 'separation', 'fire', 'texture', 'backer']
            );

            if (count($indexes) === 1 && $drywallQuantity > 0) {
                $this->applyCalculatedQuantity(
                    $items,
                    $indexes[0],
                    $drywallQuantity,
                    sprintf(
                        '((2 x %s LF partitions) + %s LF house exterior) x %s ft + %s SF conditioned ceiling - openings = %s SF',
                        $this->n($interiorWall),
                        $this->n($housePerim),
                        $this->n($houseHeight),
                        $this->n($conditioned),
                        $this->n($drywallQuantity)
                    ),
                    'House drywall area recalculated by PHP from wall lengths, height, ceiling area, and opening deduction.'
                );
                $adjustments[] = [
                    'scope' => 'house_drywall',
                    'quantity' => $drywallQuantity,
                    'unit' => 'SF',
                    'formula' => '((2 x interior partitions) + exterior perimeter) x height + conditioned ceiling - openings',
                ];
            }
        }

        return [$items, $adjustments];
    }

    protected function matchingItemIndexes(
        array $items,
        array $trades,
        array $keywords,
        ?string $unit,
        array $exclude = []
    ): array {
        $matches = [];

        foreach ($items as $index => $item) {
            if (!in_array($item['trade'], $trades, true)) {
                continue;
            }

            if ($unit !== null && $item['unit'] !== $unit) {
                continue;
            }

            $text = mb_strtolower(($item['description'] ?? '') . ' ' . ($item['category'] ?? ''));

            $excluded = false;
            foreach ($exclude as $word) {
                if (str_contains($text, mb_strtolower($word))) {
                    $excluded = true;
                    break;
                }
            }
            if ($excluded) {
                continue;
            }

            foreach ($keywords as $keyword) {
                if (str_contains($text, mb_strtolower($keyword))) {
                    $matches[] = $index;
                    break;
                }
            }
        }

        return array_values(array_unique($matches));
    }

    protected function matchingItemIndexesByCategory(
        array $items,
        array $trades,
        ?string $unit,
        array $categoryKeywords,
        array $excludeCategoryKeywords = []
    ): array {
        $matches = [];

        foreach ($items as $index => $item) {
            if (!in_array($item['trade'], $trades, true)) {
                continue;
            }

            if ($unit !== null && $item['unit'] !== $unit) {
                continue;
            }

            $category = mb_strtolower($item['category'] ?? '');

            foreach ($excludeCategoryKeywords as $keyword) {
                if (str_contains($category, mb_strtolower($keyword))) {
                    continue 2;
                }
            }

            foreach ($categoryKeywords as $keyword) {
                if (str_contains($category, mb_strtolower($keyword))) {
                    $matches[] = $index;
                    break;
                }
            }
        }

        return array_values(array_unique($matches));
    }

    protected function applyCalculatedQuantity(
        array &$items,
        int $index,
        float $quantity,
        string $derivation,
        string $sourceNote
    ): void {
        $oldQuantity = (float) ($items[$index]['quantity'] ?? 0);
        $newQuantity = round(max(0, $quantity), 2);

        if ($oldQuantity > 0 && abs($oldQuantity - $newQuantity) >= 0.005) {
            foreach ($items as $j => $other) {
                if ($j === $index || $other['unit'] !== $items[$index]['unit']) {
                    continue;
                }
                $q = (float) $other['quantity'];
                $ratio = $q / $oldQuantity;
                $sameArea = abs($q - $oldQuantity) <= 0.5;
                $barMultiple = $items[$index]['unit'] === 'LF'
                    && in_array(round($ratio), [2.0, 3.0, 4.0, 5.0, 6.0], true)
                    && abs($ratio - round($ratio)) < 0.001
                    && $this->containsAny(mb_strtolower($other['category'] . ' ' . $other['description']), ['bar', 'rebar', 'reinforc']);
                if ($sameArea || $barMultiple) {
                    $linked = round($barMultiple ? $newQuantity * round($ratio) : $newQuantity, 2);
                    $items[$j]['quantity'] = $linked;
                    // The linked line's derivation must end with its new quantity, not the old one.
                    $items[$j]['derivation'] = mb_substr(
                        $barMultiple
                            ? sprintf('%s LF (PHP recalculation) x %d longitudinal bars = %s LF', $this->n($newQuantity), (int) round($ratio), $this->n($linked))
                            : sprintf('same as the recalculated line: %s = %s %s', rtrim($derivation, '.'), $this->n($linked), $items[$index]['unit']),
                        0,
                        500
                    );
                    $items[$j]['source_note'] = mb_substr(trim(($other['source_note'] ?? '') . ' | Updated with the PHP recalculation of a linked line.'), 0, 1000);
                }
            }
        }

        $items[$index]['quantity'] = $newQuantity;
        $items[$index]['derivation'] = mb_substr($derivation, 0, 500);

        $existingNote = trim((string) ($items[$index]['source_note'] ?? ''));
        $items[$index]['source_note'] = mb_substr(
            trim($existingNote . ($existingNote !== '' ? ' | ' : '') . $sourceNote),
            0,
            1000
        );

        // A deterministic recalculation based on traced drawing facts is more reliable than
        // the model's arithmetic, but the confidence should not become artificially perfect:
        // geometry itself is still extracted from the drawing by AI.
        $items[$index]['confidence'] = round(min(0.98, max(
            (float) ($items[$index]['confidence'] ?? 0),
            0.85
        )), 3);

        $items[$index]['is_assumption'] = false;

        if (abs($oldQuantity - $items[$index]['quantity']) < 0.005) {
            $items[$index]['source_note'] = mb_substr(
                $items[$index]['source_note'] . ' | PHP deterministic calculation confirmed the AI quantity.',
                0,
                1000
            );
        }
    }

    protected function interiorOpeningArea(array $items): float
    {
        $area = 0.0;

        foreach ($items as $item) {
            if ($item['unit'] !== 'SF') {
                continue;
            }

            if (!in_array($item['trade'], ['Windows', 'Doors'], true)) {
                continue;
            }

            $text = mb_strtolower(($item['description'] ?? '') . ' ' . ($item['category'] ?? ''));

            // Only openings in the house exterior should be deducted from house drywall.
            // Interior doors and house-to-garage doors are intentionally excluded.
            if (str_contains($text, 'interior') || str_contains($text, 'garage-to-house') || str_contains($text, 'house-to-garage')) {
                continue;
            }

            if (str_contains($text, 'garage door') || str_contains($text, 'vehicle door')) {
                continue;
            }

            $area += (float) $item['quantity'];
        }

        return round($area, 2);
    }

    // ---------------------------------------------------------------------
    // Sanity checks against the extracted geometry
    // ---------------------------------------------------------------------

    /**
     * @return array{hard: string[], soft: string[]}  hard = quantity disagrees with geometry (worth a
     *         review pass); soft = hints for the human reviewer only.
     */
    protected function validateTakeoff(array $geo, array $items, array $measurements = []): array
    {
        $hard = [];
        $soft = [];

        // Addition / remodel: new-work geometry, whole-building-only checks skipped, wider tolerances.
        $geo = $this->workGeometry($geo);
        $addition = (bool) $geo['addition_mode'];
        $ceilingArea = $geo['ceiling_area_sf'] ?? null;

        $footprint = $geo['footprint_area_sf'];
        $height = $geo['plate_height_ft'] ?: 8.0;
        $rise = $geo['roof_pitch_rise_per_12'];
        $overhang = $geo['eave_overhang_ft'] ?? 0;
        $housePerim = $geo['house_exterior_perimeter_lf'];
        $garageWall = $geo['garage_exterior_wall_lf'] ?? 0;
        $interiorWall = $geo['interior_wall_lf'] ?? 0;
        $extPerim = $housePerim ? $housePerim + $garageWall : null;

        // Slab vs footprint (+/-5%)
        $slab = $this->sumQty($items, ['Concrete', 'Foundation'], ['slab'], 'SF', ['base', 'vapor', 'rebar', 'sand', 'demo', 'mesh']);
        if ($footprint && $slab !== null && abs($slab - $footprint) > $footprint * 0.05) {
            $hard[] = sprintf('Slab total is %s SF but footprint is %s SF (house + garage + porch). Check each slab area.', $this->n($slab), $this->n($footprint));
        }

        // Roof covering. maxQty (not sumQty) so a separate underlayment line is not double counted,
        // and no "underlayment" exclusion: a shingle line that mentions underlayment is still roofing.
        $roof = $this->maxQty($items, ['Roofing'], ['shingle', 'roofing', 'roof covering', 'roof tile', 'metal roof'], 'SF', ['sheathing', 'vent', 'gutter']);
        $factor = $rise ? sqrt(144 + $rise * $rise) / 12 : null;
        $projected = $geo['roof_projected_area_sf'];
        if ($roof === null) {
            $soft[] = 'No roof covering item found.';
        } elseif ($projected && $factor) {
            // Projected area traced from the roof plan is authoritative; the slope factor must be applied.
            $expected = $projected * $factor;
            if (abs($roof - $expected) > $expected * 0.03) {
                $hard[] = sprintf('Roof covering is %s SF but traced roof projected area %s SF x pitch factor %s = %s SF. Apply the pitch factor to the full traced roof outline.', $this->n($roof), $this->n($projected), number_format($factor, 3), $this->n($expected));
            }
        } elseif (!$addition && $footprint && $factor && $extPerim !== null) {
            $expected = ($footprint + $extPerim * $overhang) * $factor;
            if ($roof < $expected * 0.95) {
                $hard[] = sprintf('Roof covering is %s SF, below the minimum footprint + overhang x pitch estimate of %s SF. Trace the roof plan outline and apply the pitch factor.', $this->n($roof), $this->n($expected));
            }
        }
        if (!$addition && $projected && $footprint && $extPerim !== null && $projected < $footprint + $extPerim * $overhang * 0.9) {
            // Soft: the overhang itself comes from the model and can be wrong. Making this hard once pushed
            // a correct roof trace upward to match a misread 2 ft overhang.
            $soft[] = sprintf('Roof projected area %s SF is smaller than footprint + eave overhang (%s SF). Re-trace the roof plan including overhangs, porch roof and extensions.', $this->n($projected), $this->n($footprint + $extPerim * $overhang));
        }

        // Stucco vs net exterior wall area (whole building incl. garage: not for additions)
        $gross = $geo['exterior_wall_gross_sf'];
        if ($gross && !$addition) {
            $net = $gross - ($geo['exterior_openings_sf'] ?? 0);
            // Lath and finish coats are often separate lines; compare the largest single line.
            $largest = $this->maxQty($items, ['Stucco'], ['stucco', 'plaster', 'lath'], 'SF', ['paint', 'screed']);
            if ($largest === null) {
                $soft[] = 'No stucco/lath item found.';
            } elseif ($largest < $net * 0.9) {
                $hard[] = sprintf('Stucco/lath is %s SF but net exterior wall area is about %s SF. Include garage walls and gables.', $this->n($largest), $this->n($net));
            }
        }

        // Interior partition length must agree with the traced segments, and is rarely below
        // ~0.11 LF per SF of conditioned area in a multi-bedroom house (closets, baths, hall).
        $tracedPartitions = $this->measurementSum($measurements, 'interior_partition');
        if ($tracedPartitions === null) {
            $hard[] = 'No interior partition segments were listed in "measurements". Trace every partition on the floor plan, room by room, including closet sides and returns.';
        } elseif ($interiorWall && abs($tracedPartitions - $interiorWall) > max(2, $interiorWall * 0.03)) {
            $hard[] = sprintf('geometry.interior_wall_lf is %s LF but the traced partition segments add up to %s LF. Use the traced total.', $this->n($interiorWall), $this->n($tracedPartitions));
        }
        $conditioned = $geo['conditioned_area_sf'];
        // Partition density: 0.11-0.15 LF/SF for a whole house, 0.08-0.25 for an addition (a few large rooms or many small ones).
        $densityLow = $addition ? 0.08 : 0.11;
        $densityHigh = $addition ? 0.25 : 0.15;
        if ($conditioned && ($geo['bedrooms'] ?? 0) >= 2 && $interiorWall && $interiorWall < $conditioned * $densityLow) {
            $hard[] = sprintf('Interior partitions total only %s LF for %s SF conditioned area (%s LF/SF). Closet sides, closet returns, bath and hall walls are probably missing.', $this->n($interiorWall), $this->n($conditioned), number_format($interiorWall / $conditioned, 3));
        }
        if ($conditioned && $interiorWall && $interiorWall > $conditioned * $densityHigh) {
            $hard[] = sprintf('Interior partitions total %s LF for %s SF conditioned area (%s LF/SF), which is high. Check for walls listed twice (once per room), exterior walls, the garage wall or cabinet runs counted as partitions, and re-check the scale calibration.', $this->n($interiorWall), $this->n($conditioned), number_format($interiorWall / $conditioned, 3));
        }

        // Garage plate height must come from a section that cuts the garage.
        $garageHeights = array_values(array_filter($measurements, fn ($m) => $m['group'] === 'wall_height' && str_contains(mb_strtolower($m['name']), 'garage')));
        if (($geo['garage_area_sf'] ?? 0) > 0) {
            if (!$garageHeights) {
                $hard[] = 'No garage wall height was listed in "measurements". Read the plate height dimension on the building section that cuts through the garage.';
            } elseif (($geo['garage_plate_height_ft'] ?? null) !== null && abs($garageHeights[0]['value'] - $geo['garage_plate_height_ft']) > 0.05) {
                $hard[] = sprintf('geometry.garage_plate_height_ft is %s ft but the garage section measurement says %s ft. Use the section value.', $this->n($geo['garage_plate_height_ft']), $this->n($garageHeights[0]['value']));
            }
        }

        // Garage exterior walls + shared wall should close the garage perimeter (square / rectangular garage).
        $shared = $geo['shared_house_garage_wall_lf'] ?? null;
        $garageArea = $geo['garage_area_sf'] ?? null;
        if ($shared && $garageArea && $garageWall) {
            $side = sqrt($garageArea);
            $perimeter = $garageWall + $shared;
            if ($perimeter < 4 * $side * 0.97) {
                $soft[] = sprintf('Garage exterior walls (%s LF) + shared wall (%s LF) = %s LF, less than the ~%s LF perimeter of a %s SF garage. Check the shared wall length against the plan dimensions.', $this->n($garageWall), $this->n($shared), $this->n($perimeter), $this->n(4 * $side), $this->n($garageArea));
            }
        }

        // Continuous footing must equal the traced foundation-plan segments.
        $tracedFooting = $this->measurementSum($measurements, 'continuous_footing');
        // Filter on category, not description: footing descriptions usually mention their bars.
        $footingValues = [];
        foreach ($items as $item) {
            $cat = mb_strtolower($item['category']);
            if (in_array($item['trade'], ['Foundation', 'Concrete'], true) && $item['unit'] === 'LF'
                && str_contains($cat, 'footing') && !str_contains($cat, 'reinforc') && !str_contains($cat, 'rebar') && !str_contains($cat, 'pad')) {
                $footingValues[] = (float) $item['quantity'];
            }
        }
        $footing = $footingValues ? max($footingValues) : null;
        if ($tracedFooting !== null && $footing !== null && abs($footing - $tracedFooting) > $tracedFooting * 0.03) {
            $hard[] = sprintf('Continuous footing is %s LF but the traced foundation-plan segments add up to %s LF. Count only hatched footing lines.', $this->n($footing), $this->n($tracedFooting));
        }

        // Wall framing vs wall lengths x heights (+ gables)
        if ($extPerim) {
            $garageHeight = $geo['garage_plate_height_ft'] ?: $height;
            $gables = $geo['gable_wall_sf'] ?? 0;
            $expectedWalls = (($housePerim ?? 0) + $interiorWall) * $height + $garageWall * $garageHeight + $gables;
            $walls = $this->sumQty($items, ['Framing'], ['stud wall', 'wall framing', 'frame wall', 'walls'], 'SF', ['shear', 'sheath']);
            if ($walls !== null && $walls < $expectedWalls * 0.95) {
                $hard[] = sprintf('Wall framing is %s SF; expected about %s SF from (%s LF house + %s LF interior) x %s ft + %s LF garage x %s ft + %s SF gables.', $this->n($walls), $this->n($expectedWalls), $this->n($housePerim ?? 0), $this->n($interiorWall), $this->n($height), $this->n($garageWall), $this->n($garageHeight), $this->n($gables));
            }

            $screed = $this->sumQty($items, ['Stucco', 'Exterior Finish'], ['weep screed', 'screed'], 'LF');
            if (!$addition && $screed !== null && $screed < $extPerim * 0.85) {
                $hard[] = sprintf('Weep screed is %s LF but exterior perimeter incl. garage is %s LF.', $this->n($screed), $this->n($extPerim));
            }
        }

        // Roof structure present (stick frame or trusses)
        $hasJoists = $this->sumQty($items, ['Framing'], ['ceiling joist'], null) !== null;
        $hasRafters = $this->sumQty($items, ['Framing'], ['rafter'], null) !== null;
        $hasTrusses = $this->sumQty($items, ['Framing'], ['truss'], null) !== null;
        if (!$hasTrusses && !$hasJoists) {
            $soft[] = 'No ceiling joist or truss item found. Check the roof framing plan.';
        }
        if (!$hasTrusses && !$hasRafters) {
            $soft[] = 'No rafter or truss item found. Check the roof framing plan.';
        }

        // Ceiling joists should cover the garage too when the garage has a framed ceiling.
        $joists = $this->maxQty($items, ['Framing'], ['ceiling joist'], 'SF');
        $garageArea = $geo['garage_area_sf'] ?? null;
        if ($joists !== null && $conditioned && $garageArea && $joists < ($conditioned + $garageArea) * 0.95) {
            $hard[] = sprintf('Ceiling joists cover %s SF but house + garage ceiling is %s SF. Include the garage ceiling joists shown on the sections / framing plan (or explain in source_note why the garage has none).', $this->n($joists), $this->n($conditioned + $garageArea));
        }

        // Interior doors vs room count
        $bedrooms = $geo['bedrooms'];
        $baths = $geo['bathrooms'] ?: 0;
        $intDoors = $this->sumQty($items, ['Doors', 'Finish Carpentry'], ['interior'], 'EA', ['closet']);
        if ($bedrooms && $intDoors !== null && $intDoors > ($bedrooms + $baths) * 2) {
            $hard[] = sprintf('%s interior doors for %s bedrooms / %s baths looks high. Check for the same doors listed under two codes.', $this->n($intDoors), $this->n($bedrooms), $this->n($baths));
        }

        // House drywall should not exceed both faces of partitions + exterior walls + ceiling (no gables).
        if ($housePerim && $ceilingArea) {
            $maxBoard = (2 * $interiorWall + $housePerim) * $height + $ceilingArea;
            $board = $this->maxByCategory($items, ['Drywall'], 'SF', ['garage', 'separation', 'fire']);
            if ($board !== null && $board > $maxBoard * 1.02) {
                $hard[] = sprintf('House drywall is %s SF, more than the gross maximum (2 x %s LF partitions + %s LF exterior) x %s ft + %s SF ceiling = %s SF. Do not include attic gables, and deduct door and window openings.', $this->n($board), $this->n($interiorWall), $this->n($housePerim), $this->n($height), $this->n($ceilingArea), $this->n($maxBoard));
            }
        }

        // Plumbing rough-in must not also count fixtures that have their own rough-in lines.
        $roughLines = array_filter($items, function ($item) {
            $cat = mb_strtolower($item['category']);
            return $item['trade'] === 'Plumbing'
                && (str_contains($cat, 'rough') || str_contains($cat, 'fixture connection'))
                && !str_contains($cat, 'laundry') && !str_contains($cat, 'washer') && !str_contains($cat, 'gas');
        });
        $hasLaundryLine = $this->sumQty($items, ['Plumbing'], ['laundry', 'washer box', 'washing machine', 'clothes washer'], null) !== null;
        $hasHoseLine = $this->sumQty($items, ['Plumbing'], ['hose bib'], null) !== null;
        foreach ($roughLines as $line) {
            $text = mb_strtolower($line['derivation'] . ' ' . $line['description']);
            // A derivation that says the washer box / hose bibs are excluded is correct, not a double count.
            if (str_contains($text, 'exclud') || str_contains($text, 'listed separately') || str_contains($text, 'not included')) {
                continue;
            }
            if (($hasLaundryLine && (preg_match('/(?<!dish)washer|washing machine|laundry/', $text) === 1))
                || ($hasHoseLine && str_contains($text, 'hose'))) {
                $hard[] = sprintf('Plumbing rough-in (%s %s) includes the washer box or hose bibs, which also have their own lines. Remove them from the rough-in count.', $this->n($line['quantity']), $line['unit']);
            }
        }

        // Window + glazed door area must match the energy-form fenestration total (catches miscounted windows).
        $glazing = $geo['window_glazed_door_area_sf'] ?? null;
        $energyFen = $geo['energy_form_fenestration_sf'] ?? null;
        if ($glazing && $energyFen && abs($glazing - $energyFen) > $energyFen * 0.05) {
            $hard[] = sprintf('Window + glazed door area from your counts is %s SF but the energy form fenestration total is %s SF. Recount each window mark tag by tag on the floor plan.', $this->n($glazing), $this->n($energyFen));
        }

        // Garage height must not silently fall back to the house height when the sections show two heights.
        $heights = array_values(array_unique(array_map(fn ($m) => round($m['value'], 2), array_filter($measurements, fn ($m) => $m['group'] === 'wall_height'))));
        if (!$addition && count($heights) > 1 && ($geo['garage_area_sf'] ?? 0) > 0
            && ($geo['garage_plate_height_ft'] ?? null) !== null && abs($geo['garage_plate_height_ft'] - $height) < 0.05) {
            $hard[] = sprintf('The sections show wall heights of %s ft, but the garage plate height equals the house height (%s ft). Read the section that cuts through the garage.', implode(' / ', array_map(fn ($h) => $this->n($h), $heights)), $this->n($height));
        }

        // Continuous footing far above the exterior perimeter usually means invented interior footings.
        // An addition also needs footing along its connection edges to the existing house (+30%).
        $footingFactor = $addition ? 1.55 : 1.25;
        if ($extPerim && $footing !== null && $footing > $extPerim * $footingFactor) {
            $hard[] = sprintf('Continuous footing is %s LF, %s%% more than the %s LF exterior perimeter (house + garage). Re-check that every interior line you counted shows the footing hatch on the foundation plan.', $this->n($footing), $this->n(round(($footing / $extPerim - 1) * 100)), $this->n($extPerim));
        }

        // When the electrical plan was counted, the item quantities must add up to the symbol counts.
        $symbolRows = array_filter($measurements, fn ($m) => $m['group'] === 'symbol_count');
        if ($symbolRows) {
            $families = [
                'light fixtures' => [['light', 'luminaire', 'led', 'fixture', 'pendant', 'downlight'], ['switch', 'smoke', 'receptacle', 'outlet']],
                'receptacles' => [['receptacle', 'outlet', 'gfi', 'afci'], ['240', 'light', 'switch']],
                'switches' => [['switch', 'dimmer', '3-way', 'three-way', 'vacancy'], ['receptacle', 'light fixture']],
            ];
            foreach ($families as $label => [$include, $exclude]) {
                $counted = 0.0;
                foreach ($symbolRows as $m) {
                    $name = mb_strtolower($m['name']);
                    if ($this->containsAny($name, $include) && !$this->containsAny($name, $exclude)) {
                        $counted += $m['value'];
                    }
                }
                if ($counted <= 0) {
                    continue;
                }
                $listed = 0.0;
                $listedAssumed = 0.0;
                foreach ($items as $item) {
                    $text = mb_strtolower($item['category'] . ' ' . $item['description']);
                    if ($item['trade'] === 'Electrical' && $item['unit'] === 'EA'
                        && $this->containsAny($text, $include) && !$this->containsAny($text, $exclude)) {
                        $listed += $item['quantity'];
                        if (!empty($item['is_assumption'])) {
                            $listedAssumed += $item['quantity'];
                        }
                    }
                }
                // A handful of floor-plan symbols next to room-by-room budget lines (is_assumption)
                // means the set has no electrical plan: the budget is right, the symbols are not a count.
                if ($listed > 0 && $counted < $listed * 0.25 && $listedAssumed >= $listed) {
                    continue;
                }
                if (abs($listed - $counted) > max(2, $counted * 0.05)) {
                    $hard[] = sprintf('Electrical %s: the items total %s EA but the electrical-plan symbol counts total %s EA. Use the plan counts, including garage and exterior symbols.', $label, $this->n($listed), $this->n($counted));
                }
            }

            $basins = 0.0;
            foreach ($symbolRows as $m) {
                if ($this->containsAny(mb_strtolower($m['name']), ['lavatory', 'basin'])) {
                    $basins += $m['value'];
                }
            }
            $lavs = $this->sumQty($items, ['Plumbing', 'Fixtures & Appliances'], ['lavatory', 'basin'], 'EA', ['rough', 'connection']);
            if ($basins > 0 && $lavs !== null && abs($lavs - $basins) >= 1) {
                $hard[] = sprintf('Lavatory items total %s EA but %s basin symbols were counted. A double vanity is two lavatories.', $this->n($lavs), $this->n($basins));
            }
        }

        // Bedroom count must match the bedroom labels the model listed from the floor plan.
        $roomRows = array_filter($measurements, fn ($m) => $m['group'] === 'room');
        if ($roomRows && ($geo['bedrooms'] ?? null)) {
            // Unique room labels that name a bedroom (not its closet or bath).
            $bedNames = [];
            foreach ($roomRows as $m) {
                $name = mb_strtolower(trim($m['name']));
                if ($this->containsAny($name, ['bed', 'bdrm', 'bedrm'])
                    && !$this->containsAny($name, ['clo', 'closet', 'bath', 'wic', 'w.i.c', 'toilet'])) {
                    $bedNames[$name] = true;
                }
            }
            $bedLabels = count($bedNames);
            // Only flag when the plan draws FEWER bedrooms than claimed (scope text over-count).
            if ($bedLabels > 0 && $bedLabels < $geo['bedrooms']) {
                $hard[] = sprintf('geometry.bedrooms is %s but only %s bedroom labels were listed from the floor plan. Use the drawn count and record the scope-text difference as a conflict.', $this->n($geo['bedrooms']), $bedLabels);
            }
        }

        // Receptacles: a dwelling always has many. A tiny count means a few floor-plan symbols
        // were taken as the full device count although no electrical plan exists.
        if ($conditioned && $conditioned > 300) {
            $receptacles = $this->sumQty($items, ['Electrical'], ['receptacle', 'outlet', 'gfci', 'gfi', 'afci'], 'EA', ['240', 'circuit', 'gas']);
            $minimum = max(8, (int) floor($conditioned / 100));
            if ($receptacles !== null && $receptacles < $minimum) {
                $hard[] = sprintf('Only %s receptacles for %s SF of living area (expected at least ~%s). If the set has no electrical plan sheet, use room-by-room budget counts and include the few symbols shown inside that budget.', $this->n($receptacles), $this->n($conditioned), $minimum);
            }
        }

        // Smoke alarms: code requires one in each bedroom plus outside sleeping areas.
        $smoke = $this->sumQty($items, ['Electrical'], ['smoke'], 'EA', ['carbon monoxide only']);
        if ($bedrooms && $smoke !== null && $smoke < $bedrooms + 1) {
            $soft[] = sprintf('%s smoke alarms for %s bedrooms. Code requires one per bedroom plus the hallway outside sleeping areas; add the missing ones as an assumption line if the plan omits them.', $this->n($smoke), $this->n($bedrooms));
        }

        // Near-duplicate lines (same trade + unit, very similar description)
        $count = count($items);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $a = $items[$i];
                $b = $items[$j];
                if ($a['trade'] !== $b['trade'] || $a['unit'] !== $b['unit']) {
                    continue;
                }
                // Different numbers (sizes, schedule marks like W1 / W2) mean different items, not duplicates.
                preg_match_all('/\d+(?:\.\d+)?/', $a['description'], $na);
                preg_match_all('/\d+(?:\.\d+)?/', $b['description'], $nb);
                if ($na[0] !== $nb[0]) {
                    continue;
                }
                similar_text(mb_strtolower($a['description']), mb_strtolower($b['description']), $pct);
                if ($pct >= 90) {
                    $soft[] = sprintf('Possible duplicate: "%s" (%s %s) and "%s" (%s %s). Keep both only if they are different sizes or locations.', $a['description'], $this->n($a['quantity']), $a['unit'], $b['description'], $this->n($b['quantity']), $b['unit']);
                }
            }
        }

        return [
            'hard' => array_values(array_unique($hard)),
            'soft' => array_values(array_unique($soft)),
        ];
    }

    /** Sum of quantities for items in $trades whose description contains any keyword. Null when none match. */
    protected function sumQty(array $items, array $trades, array $keywords, ?string $unit, array $exclude = []): ?float
    {
        $matches = $this->filterItems($items, $trades, $keywords, $unit, $exclude);
        return $matches ? (float) array_sum(array_column($matches, 'quantity')) : null;
    }

    protected function maxQty(array $items, array $trades, array $keywords, ?string $unit, array $exclude = []): ?float
    {
        $matches = $this->filterItems($items, $trades, $keywords, $unit, $exclude);
        return $matches ? (float) max(array_column($matches, 'quantity')) : null;
    }

    protected function filterItems(array $items, array $trades, array $keywords, ?string $unit, array $exclude): array
    {
        return array_filter($items, function ($item) use ($trades, $keywords, $unit, $exclude) {
            if (!in_array($item['trade'], $trades, true)) {
                return false;
            }
            if ($unit !== null && $item['unit'] !== $unit) {
                return false;
            }
            $text = mb_strtolower($item['description'] . ' ' . $item['category']);
            foreach ($exclude as $word) {
                if (str_contains($text, $word)) {
                    return false;
                }
            }
            foreach ($keywords as $word) {
                if (str_contains($text, $word)) {
                    return true;
                }
            }
            return false;
        });
    }

    /** Largest quantity among items of the trades whose CATEGORY does not contain any excluded word. */
    protected function maxByCategory(array $items, array $trades, ?string $unit, array $excludeCategory): ?float
    {
        $values = [];
        foreach ($items as $item) {
            if (!in_array($item['trade'], $trades, true) || ($unit !== null && $item['unit'] !== $unit)) {
                continue;
            }
            $cat = mb_strtolower($item['category']);
            foreach ($excludeCategory as $word) {
                if (str_contains($cat, $word)) {
                    continue 2;
                }
            }
            $values[] = (float) $item['quantity'];
        }
        return $values ? max($values) : null;
    }

    protected function containsAny(string $text, array $words): bool
    {
        foreach ($words as $word) {
            if (str_contains($text, $word)) {
                return true;
            }
        }
        return false;
    }

    protected function n(float $value): string
    {
        return number_format($value, $value == floor($value) ? 0 : 1);
    }
}