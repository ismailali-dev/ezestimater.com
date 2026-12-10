<?php

namespace App\Services\Takeoff;

/**
 * Merges N independent AI passes of one drawing set by consensus on FACTS, not on items.
 *
 * Why not a per-item median: passes word the same scope differently, so item matching either
 * double counts ("Roof rafters" 2,092 SF next to "Garage roof rafters" 475 SF) or drops real
 * scope that only one pass phrased its own way. Quantities also stop agreeing with each other
 * when every line is averaged separately. Here:
 *
 *  - geometry      = per-key median of the passes' values, after dropping values that fail a hard
 *                    validation check for that quantity (footing far above the perimeter,
 *                    partitions outside 0.11-0.15 LF/SF); all values when none survive;
 *  - measurements  = the rows of the pass whose group totals are closest to the per-group
 *                    medians (same validation filter), with those totals replaced by the medians
 *                    (sum groups are scaled, named rows such as wall heights and symbol counts
 *                    take the per-name median);
 *  - items         = ONE base pass (fewest hard validation errors, then geometry closest to the
 *                    median), plus gap-fill lines from other passes whose scope overlaps nothing in
 *                    the base (any trade; LS allowances only when two passes list the scope), plus
 *                    the median count for EA lines of the same normalized category; subset
 *                    duplicates (garage-only next to dwelling + garage) are removed;
 *  - conflicts     = base pass conflicts plus other passes' topics on a different subject.
 *
 * The caller (OpenAiTakeoffService) then re-runs the deterministic PHP calculations on the
 * merged facts and recomputes every geometry-derived line, so quantities with a formula come
 * from the median facts rather than from any item median.
 *
 * Input: array of passes, each
 *   ['items' => [...], 'geometry' => [...], 'measurements' => [...], 'conflicts' => [...], 'hard_errors' => int]
 * in the normalized shapes produced by OpenAiTakeoffService.
 *
 * Output: ['base' => int, 'items', 'geometry', 'measurements', 'conflicts', 'notes' => string[]]
 */
class TakeoffConsensus
{
    /** Measurement groups compared by their total. */
    const SUM_GROUPS = ['interior_partition', 'continuous_footing', 'roof_outline'];

    /** Measurement groups compared row by row (by normalized name). */
    const NAMED_GROUPS = ['wall_height', 'symbol_count', 'room'];

    /** Geometry keys that restate a measurement total; aligned to the measurement median. */
    const GEOMETRY_FROM_MEASUREMENTS = [
        'interior_wall_lf' => 'interior_partition',
        'continuous_footing_lf' => 'continuous_footing',
    ];

    /** Geometry values further apart than this (max / min) across passes get a note. */
    const DISAGREEMENT_RATIO = 1.10;

    const STOPWORDS = [
        'and', 'or', 'the', 'a', 'an', 'of', 'at', 'in', 'on', 'for', 'with', 'to', 'per', 'from', 'by',
        'over', 'into', 'as', 'all', 'its', 'own', 'including', 'incl', 'inch', 'inches', 'ft', 'foot',
        'feet', 'mil', 'gauge', 'ga', 'oc', 'o', 'c', 'x', 'allowance', 'provisional', 'budget', 'line',
        'scheduled', 'shown', 'each', 'complete', 'remaining', 'net', 'minimum', 'other', 'symbol',
        'tag', 'total', 'count', 'plan', 'room', 'drawn', 'misc', 'package', 'system', 'assembly',
        'new', 'existing', 'typical', 'per', 'note', 'notes',
    ];

    /** Words different passes use for one thing, applied before and after plural stemming. */
    const SYNONYMS = [
        'dwelling' => 'house',
        'residence' => 'house',
        'residential' => 'house',
        'home' => 'house',
        'gypsum' => 'drywall',
        'gyp' => 'drywall',
        'sheetrock' => 'drywall',
        'lighting' => 'light',
        'luminaire' => 'light',
        'downlight' => 'light',
        'lamp' => 'light',
        'outlet' => 'receptacle',
        'gfi' => 'receptacle',
        'gfci' => 'receptacle',
        'afci' => 'receptacle',
        'dimmer' => 'switch',
        'rebar' => 'reinforcing',
        'reinforcement' => 'reinforcing',
        'reinforced' => 'reinforcing',
        'detector' => 'alarm',
        'lav' => 'lavatory',
        'basin' => 'lavatory',
        'bath' => 'bathroom',
        'bedrm' => 'bedroom',
        'wc' => 'toilet',
        'cabinetry' => 'cabinet',
        'counter' => 'countertop',
        'top' => 'countertop',
        'shelf' => 'shelving',
        'pole' => 'shelving',
        'painting' => 'paint',
        'painted' => 'paint',
        'bibb' => 'bib',
        'wire' => 'wiring',
        'co' => 'monoxide',
        'earthwork' => 'excavation',
        'backfill' => 'excavation',
        'trenching' => 'excavation',
        'trench' => 'excavation',
        'excavate' => 'excavation',
        'excavating' => 'excavation',
        'anchorage' => 'anchor',
        'anchoring' => 'anchor',
        'subbase' => 'subbase',
        'aggregate' => 'subbase',
        'sand' => 'subbase',
        'gravel' => 'subbase',
        'visqueen' => 'vapor',
        'moisture' => 'vapor',
        'plaster' => 'stucco',
        'identification' => 'address',
        'numeral' => 'address',
        'signage' => 'address',
        'demo' => 'demolition',
        'demolish' => 'demolition',
        'cleanup' => 'cleaning',
        'clean' => 'cleaning',
        'hauling' => 'haul',
        'mechanical' => 'hvac',
        'controller' => 'thermostat',
        'control' => 'thermostat',
        'holddown' => 'hold',
        'hdu' => 'hold',
        'texturing' => 'texture',
        'coat' => 'coating',
        'housewrap' => 'paper',
        'wrb' => 'paper',
        'tyvek' => 'paper',
        'bolting' => 'bolt',
        'hardware' => 'hardware',
    ];

    /** The noun that names a scope: two lines sharing one describe overlapping work. */
    const MAIN_NOUNS = [
        'rafter', 'joist', 'truss', 'insulation', 'door', 'window', 'receptacle', 'switch', 'light',
        'fixture', 'drywall', 'stucco', 'lath', 'paint', 'coating', 'texture', 'footing', 'slab',
        'reinforcing', 'sheathing', 'roofing', 'shingle', 'underlayment', 'gutter', 'downspout', 'fascia',
        'eave', 'soffit', 'cabinet', 'countertop', 'vanity', 'tile', 'flooring', 'baseboard', 'casing',
        'shelving', 'sink', 'lavatory', 'toilet', 'shower', 'tub', 'faucet', 'heater', 'thermostat', 'fan',
        'hood', 'permit', 'inspection', 'cleaning', 'demolition', 'excavation', 'grading', 'drainage',
        'sprinkler', 'alarm', 'anchor', 'bolt', 'hold', 'header', 'beam', 'ridge', 'vent', 'screed',
        'flashing', 'sill', 'panel', 'wiring', 'circuit', 'piping', 'gas', 'radiant', 'backer',
        'appliance', 'disposal', 'hardy', 'ductless', 'hvac', 'duct', 'paper', 'wrap', 'subbase', 'vapor',
        'enclosure', 'mirror', 'temporary', 'fencing', 'sanitation', 'hers', 'washer', 'dryer',
        'refrigerator', 'dishwasher', 'exhaust', 'ventilation', 'covering', 'membrane', 'felt', 'wrb',
        'verification', 'compliance', 'dumpster', 'haul', 'debris', 'glazing', 'towel', 'medicine',
        'condenser', 'grille', 'pipe', 'valve', 'sewer', 'drain', 'cleanout', 'hose', 'bib', 'vacancy',
        'sensor', 'smoke', 'monoxide', 'stair', 'railing', 'handrail', 'hatch', 'address',
    ];

    /** Descriptions whose token sets overlap at least this much are the same line, whatever the category. */
    const NEAR_DUPLICATE_JACCARD = 0.6;

    /** ... or whose normalized texts are at least this similar (similar_text percentage). */
    const NEAR_DUPLICATE_SIMILARITY = 70;

    /** Words that tell WHERE a line applies; a subset line names a place the bigger line also covers. */
    const LOCATION_WORDS = [
        'garage', 'house', 'porch', 'exterior', 'interior', 'ceiling', 'wall', 'roof', 'kitchen',
        'bathroom', 'bedroom', 'closet', 'laundry', 'hall', 'attic', 'shower', 'deck', 'living',
        'dining', 'floor', 'master', 'entry', 'shared', 'separation',
    ];

    /** Conflict topics mentioning any of these words are about the same subject. */
    const CONFLICT_SUBJECTS = [
        'slab assembly' => ['vapor', 'subbase', 'slab', 'underslab'],
        'garage height' => ['garage', 'height', 'plate'],
        'door tag' => ['door', 'tag', 'elevation'],
        'energy compliance' => ['energy', 'title', 'cf1r', 'hers', 'fenestration', 'compliance'],
        'window tag' => ['window', 'w1', 'w2', 'w3', 'w4', 'w5'],
    ];

    /**
     * @param array<int, array> $passes
     */
    public function merge(array $passes): array
    {
        $passes = array_values($passes);
        $n = count($passes);
        if ($n === 0) {
            return ['base' => 0, 'items' => [], 'geometry' => [], 'measurements' => [], 'conflicts' => [], 'notes' => []];
        }
        if ($n === 1) {
            return [
                'base' => 0,
                'items' => array_values($passes[0]['items'] ?? []),
                'geometry' => $passes[0]['geometry'] ?? [],
                'measurements' => array_values($passes[0]['measurements'] ?? []),
                'conflicts' => array_values($passes[0]['conflicts'] ?? []),
                'notes' => [],
            ];
        }

        $notes = [];

        // Project type first (majority vote; an unanswered pass counts as new construction), so the
        // validation filters and the measurement medians use the mode-specific rules.
        $votes = array_map(fn ($p) => (($p['geometry']['project_type_new_construction'] ?? null) === null || (float) $p['geometry']['project_type_new_construction'] >= 0.5) ? 1.0 : 0.0, $passes);
        $projectType = $this->median($votes);
        if (count(array_unique($votes)) > 1) {
            $notes[] = sprintf('Project type: passes voted %s; %s used.', implode(' / ', array_map(fn ($v) => $v >= 0.5 ? 'new construction' : 'addition', $votes)), $projectType >= 0.5 ? 'new construction' : 'addition / remodel');
        }

        $geometry = $this->mergeGeometry($passes, $projectType, $notes);
        $base = $this->chooseBase($passes, $geometry);
        $measurements = $this->mergeMeasurements($passes, $base, $geometry, $notes);
        $items = $this->mergeItems($passes, $base, $notes);
        $conflicts = $this->mergeConflicts($passes, $base, $notes);

        return [
            'base' => $base,
            'items' => $items,
            'geometry' => $geometry,
            'measurements' => $measurements,
            'conflicts' => $conflicts,
            'notes' => $notes,
        ];
    }

    // ---------------------------------------------------------------------
    // Geometry
    // ---------------------------------------------------------------------

    protected function mergeGeometry(array $passes, float $projectType, array &$notes): array
    {
        $keys = [];
        foreach ($passes as $pass) {
            foreach (array_keys($pass['geometry'] ?? []) as $key) {
                $keys[$key] = true;
            }
        }

        // Plain medians first: they give the context (perimeter, conditioned area) the checks need.
        // The new_* values of a pass that voted for the other project type describe something else
        // (whole building vs new work) and are left out.
        $plain = [];
        $allValues = [];
        foreach (array_keys($keys) as $key) {
            $values = [];
            foreach ($passes as $pass) {
                $value = $pass['geometry'][$key] ?? null;
                if (!is_numeric($value)) {
                    continue;
                }
                if (str_starts_with($key, 'new_') || $key === 'roof_scope_whole_building') {
                    $vote = ($pass['geometry']['project_type_new_construction'] ?? null) === null || (float) $pass['geometry']['project_type_new_construction'] >= 0.5 ? 1.0 : 0.0;
                    if ($vote !== $projectType) {
                        continue;
                    }
                }
                $values[] = (float) $value;
            }
            $allValues[$key] = $values;
            $plain[$key] = $values ? round($this->median($values), 2) : null;
        }
        $plain['project_type_new_construction'] = $projectType;
        $allValues['project_type_new_construction'] = [$projectType];

        $out = [];
        foreach ($allValues as $key => $values) {
            if (!$values) {
                $out[$key] = null;
                continue;
            }

            // Drop values that fail the hard validation check for this quantity, keep the rest.
            $valid = array_values(array_filter($values, fn ($v) => !$this->valueFailsHardCheck($key, $v, $plain)));
            $median = round($this->median($valid ?: $values), 2);
            $out[$key] = $median;

            $min = min($values);
            $max = max($values);
            if (count($values) > 1 && $max > 0 && ($min <= 0 || $max / $min > self::DISAGREEMENT_RATIO)) {
                $notes[] = sprintf(
                    'Geometry %s: passes gave %s; median %s used%s.',
                    $key,
                    implode(' / ', array_map([$this, 'n'], $values)),
                    $this->n($median),
                    $valid && count($valid) < count($values)
                        ? sprintf(' (%d value%s failing the validation check ignored)', count($values) - count($valid), count($values) - count($valid) === 1 ? '' : 's')
                        : ''
                );
            }
        }

        return $out;
    }

    /**
     * The hard validation checks that bear on one geometry key / measurement group, evaluated
     * against the plain-median context: continuous footing above 1.25 x the exterior perimeter,
     * interior partitions outside 0.11-0.15 LF per SF of conditioned area.
     */
    public function valueFailsHardCheck(string $key, float $value, array $context): bool
    {
        $addition = ($context['project_type_new_construction'] ?? null) !== null && (float) $context['project_type_new_construction'] < 0.5;

        switch ($key) {
            case 'continuous_footing_lf':
            case 'continuous_footing':
                if ($addition) {
                    // New footing runs along the new exterior walls plus the connection edges (+30%).
                    $extPerim = (float) ($context['new_exterior_wall_lf'] ?? 0);
                    return $extPerim > 0 && $value > $extPerim * 1.55;
                }
                $housePerim = (float) ($context['house_exterior_perimeter_lf'] ?? 0);
                $extPerim = $housePerim > 0 ? $housePerim + (float) ($context['garage_exterior_wall_lf'] ?? 0) : 0.0;
                return $extPerim > 0 && $value > $extPerim * 1.25;

            case 'interior_wall_lf':
            case 'new_interior_wall_lf':
            case 'interior_partition':
                if ($addition !== ($key === 'new_interior_wall_lf') && $key !== 'interior_partition') {
                    return false; // the key of the other mode is not checked
                }
                $conditioned = (float) ($context[$addition ? 'new_work_area_sf' : 'conditioned_area_sf'] ?? 0);
                $bedrooms = (float) ($context[$addition ? 'new_bedrooms' : 'bedrooms'] ?? 0);
                if ($conditioned <= 0 || $value <= 0) {
                    return false;
                }
                if ($bedrooms >= 2 && $value < $conditioned * ($addition ? 0.08 : 0.11)) {
                    return true;
                }
                return $value > $conditioned * ($addition ? 0.25 : 0.15);
        }

        return false;
    }

    /** Fewest hard validation errors, then the geometry closest to the median geometry, then the first pass. */
    protected function chooseBase(array $passes, array $geometry): int
    {
        $best = 0;
        $bestKey = null;
        foreach ($passes as $index => $pass) {
            $key = [(int) ($pass['hard_errors'] ?? 0), round($this->geometryDistance($pass['geometry'] ?? [], $geometry), 6), $index];
            if ($bestKey === null || $key < $bestKey) {
                $bestKey = $key;
                $best = $index;
            }
        }
        return $best;
    }

    protected function geometryDistance(array $own, array $median): float
    {
        $distance = 0.0;
        foreach ($median as $key => $value) {
            $mine = $own[$key] ?? null;
            if ($value === null || !is_numeric($mine)) {
                continue;
            }
            $distance += abs((float) $mine - (float) $value) / max(1.0, abs((float) $value));
        }
        return $distance;
    }

    /** Lower-middle median: always a value one of the passes produced. */
    public function median(array $values): float
    {
        sort($values);
        $n = count($values);
        return $values[(int) floor(($n - 1) / 2)];
    }

    // ---------------------------------------------------------------------
    // Measurements
    // ---------------------------------------------------------------------

    protected function mergeMeasurements(array $passes, int $base, array &$geometry, array &$notes): array
    {
        // Per-pass totals (sum groups) and per-name values (named groups).
        $totals = [];   // group => [passIndex => total]
        $named = [];    // group => normalizedName => [passIndex => value]
        foreach ($passes as $index => $pass) {
            foreach ($pass['measurements'] ?? [] as $row) {
                $group = $row['group'] ?? 'other';
                if (in_array($group, self::SUM_GROUPS, true)) {
                    $totals[$group][$index] = ($totals[$group][$index] ?? 0.0) + (float) $row['value'];
                } elseif (in_array($group, self::NAMED_GROUPS, true)) {
                    $name = $this->normalizeName($row['name'] ?? '');
                    if ($name === '') {
                        continue;
                    }
                    $named[$group][$name][$index] = ($named[$group][$name][$index] ?? 0.0) + (float) $row['value'];
                }
            }
        }

        $medianTotals = [];
        foreach ($totals as $group => $perPass) {
            $values = array_values($perPass);
            $valid = array_values(array_filter($values, fn ($v) => !$this->valueFailsHardCheck($group, $v, $geometry)));
            $medianTotals[$group] = $this->median($valid ?: $values);
        }
        $medianNamed = [];
        foreach ($named as $group => $names) {
            foreach ($names as $name => $perPass) {
                $medianNamed[$group][$name] = $this->median(array_values($perPass));
            }
        }

        // The pass whose totals sit closest to the medians supplies the rows (ties -> base pass).
        $chosen = $base;
        $bestDistance = null;
        foreach ($passes as $index => $pass) {
            $distance = 0.0;
            foreach ($medianTotals as $group => $median) {
                $distance += abs(($totals[$group][$index] ?? 0.0) - $median) / max(1.0, abs($median));
            }
            foreach ($medianNamed as $group => $names) {
                foreach ($names as $name => $median) {
                    if (isset($named[$group][$name][$index])) {
                        $distance += abs($named[$group][$name][$index] - $median) / max(1.0, abs($median));
                    } else {
                        $distance += 1.0; // row the other passes agree exists is missing here
                    }
                }
            }
            if ($bestDistance === null || $distance < $bestDistance - 1e-9 || (abs($distance - $bestDistance) <= 1e-9 && $index === $base)) {
                $bestDistance = $distance;
                $chosen = $index;
            }
        }

        $rows = array_values($passes[$chosen]['measurements'] ?? []);

        // Replace the chosen pass's totals with the medians where they differ.
        foreach ($medianTotals as $group => $median) {
            $own = $totals[$group][$chosen] ?? 0.0;
            if ($own <= 0 || abs($own - $median) <= max(0.01, abs($median) * 0.005)) {
                continue;
            }
            $factor = $median / $own;
            foreach ($rows as $i => $row) {
                if (($row['group'] ?? '') === $group) {
                    $rows[$i]['value'] = round((float) $row['value'] * $factor, 2);
                }
            }
            $notes[] = sprintf(
                'Measurements %s: passes traced %s; the chosen pass was scaled from %s to the median %s.',
                $group,
                implode(' / ', array_map([$this, 'n'], array_values($totals[$group]))),
                $this->n($own),
                $this->n($median)
            );
        }
        foreach ($medianNamed as $group => $names) {
            foreach ($rows as $i => $row) {
                if (($row['group'] ?? '') !== $group) {
                    continue;
                }
                $name = $this->normalizeName($row['name'] ?? '');
                if ($name === '' || !isset($names[$name])) {
                    continue;
                }
                $median = $names[$name];
                if (abs((float) $row['value'] - $median) > 1e-9) {
                    $notes[] = sprintf('Measurement "%s": passes gave %s; median %s used instead of %s.', $row['name'], implode(' / ', array_map([$this, 'n'], array_values($named[$group][$name]))), $this->n($median), $this->n((float) $row['value']));
                    $rows[$i]['value'] = round($median, 2);
                }
            }
        }

        // Geometry restating a measurement total follows the measurement median, so the
        // deterministic formulas and the validation see one number. On an addition the traced
        // partitions are the new work, so they feed new_interior_wall_lf.
        $addition = ($geometry['project_type_new_construction'] ?? null) !== null && (float) $geometry['project_type_new_construction'] < 0.5;
        $links = self::GEOMETRY_FROM_MEASUREMENTS;
        if ($addition) {
            unset($links['interior_wall_lf']);
            $links['new_interior_wall_lf'] = 'interior_partition';
        }
        foreach ($links as $key => $group) {
            if (isset($medianTotals[$group]) && $medianTotals[$group] > 0 && array_key_exists($key, $geometry)) {
                $median = round($medianTotals[$group], 2);
                if ($geometry[$key] === null || abs((float) $geometry[$key] - $median) > max(0.01, $median * 0.005)) {
                    $notes[] = sprintf('Geometry %s set to the traced %s median %s (was %s).', $key, $group, $this->n($median), $geometry[$key] === null ? 'null' : $this->n((float) $geometry[$key]));
                    $geometry[$key] = $median;
                }
            }
        }

        return $rows;
    }

    // ---------------------------------------------------------------------
    // Items
    // ---------------------------------------------------------------------

    protected function mergeItems(array $passes, int $base, array &$notes): array
    {
        $n = count($passes);
        $items = array_values($passes[$base]['items'] ?? []);

        // 1. Median count for EA lines: the same normalized category in the base (exactly one line)
        //    and in every other pass that has it; passes without that category are left out.
        foreach ($items as $i => $item) {
            if (($item['unit'] ?? '') !== 'EA') {
                continue;
            }
            if (count($this->sameCategoryItems($items, $item)) !== 1) {
                continue; // the base itself has several lines of this category
            }
            $quantities = [(float) $item['quantity']];
            foreach ($passes as $index => $pass) {
                if ($index === $base) {
                    continue;
                }
                $matches = $this->sameCategoryItems($pass['items'] ?? [], $item);
                if (count($matches) === 1) {
                    $quantities[] = (float) $matches[0]['quantity'];
                }
            }
            if (count($quantities) < 2) {
                continue;
            }
            $median = $this->median($quantities);
            if (abs($median - (float) $item['quantity']) > 1e-9) {
                $notes[] = sprintf('Count "%s": passes gave %s EA; median %s used instead of the base pass %s.', $item['description'], implode(' / ', array_map([$this, 'n'], $quantities)), $this->n($median), $this->n((float) $item['quantity']));
                $items[$i]['quantity'] = round($median, 2);
                $items[$i]['derivation'] = mb_substr(sprintf('median of %s = %s EA (AI passes)', implode(' / ', array_map([$this, 'n'], $quantities)), $this->n($median)), 0, 500);
                $items[$i]['source_note'] = $this->appendNote($item['source_note'] ?? '', sprintf('Median of %d AI passes (%s).', count($quantities), implode(' / ', array_map([$this, 'n'], $quantities))));
            }
        }

        // 2. Gap-fill: a line from another pass whose scope overlaps nothing already listed (any
        //    trade). An LS allowance is added only when at least two passes carry that scope.
        $gapFilledAllowances = [];
        foreach ($passes as $index => $pass) {
            if ($index === $base) {
                continue;
            }
            foreach ($pass['items'] ?? [] as $candidate) {
                $overlaps = false;
                foreach ($items as $existing) {
                    if ($this->scopeOverlaps($candidate, $existing)) {
                        $overlaps = true;
                        break;
                    }
                }
                if ($overlaps) {
                    continue;
                }

                if (($candidate['unit'] ?? '') === 'LS') {
                    $support = 1;
                    foreach ($passes as $otherIndex => $other) {
                        if ($otherIndex === $index || $otherIndex === $base) {
                            continue;
                        }
                        foreach ($other['items'] ?? [] as $otherItem) {
                            if ($this->scopeOverlaps($candidate, $otherItem)) {
                                $support++;
                                break;
                            }
                        }
                    }
                    if ($support < 2) {
                        $notes[] = sprintf('Not added: "%s" (1 LS) is listed by pass %d only; an allowance needs at least 2 of %d passes.', $candidate['description'], $index + 1, $n);
                        continue;
                    }
                    $gapFilledAllowances[] = $candidate;
                }

                $candidate['source_note'] = $this->appendNote($candidate['source_note'] ?? '', sprintf('Added from AI pass %d: no matching line in the base pass.', $index + 1));
                $items[] = $candidate;
                $notes[] = sprintf('Added "%s" (%s %s) from pass %d: no line with a matching category or scope in the base pass.', $candidate['description'], $this->n((float) $candidate['quantity']), $candidate['unit'], $index + 1);
            }
        }
        if ($gapFilledAllowances) {
            $cost = 0.0;
            foreach ($gapFilledAllowances as $allowance) {
                $cost += (float) $allowance['quantity'] * ((float) ($allowance['suggested_labor_cost'] ?? 0) + (float) ($allowance['suggested_material_cost'] ?? 0));
            }
            $notes[] = sprintf('Gap-filled LS allowances: %d line%s, total suggested cost $%s.', count($gapFilledAllowances), count($gapFilledAllowances) === 1 ? '' : 's', number_format($cost, 2));
        }

        // 3. Subset duplicates: a garage-only line next to a dwelling + garage line of the same scope.
        $items = $this->dropSubsetLines($items, $notes);

        return array_values($items);
    }

    /** Items of the same trade and unit with exactly the same normalized category. */
    protected function sameCategoryItems(array $items, array $item): array
    {
        $category = $this->normalizeCategory($item['category'] ?? '');
        if ($category === '') {
            return [];
        }
        $matches = [];
        foreach ($items as $other) {
            if (($other['trade'] ?? '') === ($item['trade'] ?? '')
                && ($other['unit'] ?? '') === ($item['unit'] ?? '')
                && $this->normalizeCategory($other['category'] ?? '') === $category) {
                $matches[] = $other;
            }
        }
        return $matches;
    }

    /**
     * Whether a candidate line's scope overlaps an existing line (gap-fill is refused then),
     * whatever the trade: a near-duplicate description ("Exterior building address numbers"
     * under "Building identification" and under "Address identification"), matching categories,
     * or the category + description texts share a main noun (excavation, anchor, insulation,
     * sheathing, paint, ...). Different schedule marks (W1 vs W2, D1 vs D4) never overlap.
     */
    public function scopeOverlaps(array $candidate, array $existing): bool
    {
        $textA = $this->tokens(($candidate['category'] ?? '') . ' ' . ($candidate['description'] ?? ''));
        $textB = $this->tokens(($existing['category'] ?? '') . ' ' . ($existing['description'] ?? ''));
        if (!$textA || !$textB) {
            return false;
        }

        $marksA = $this->scheduleMarks($textA);
        $marksB = $this->scheduleMarks($textB);
        if ($marksA !== [] && $marksB !== [] && $marksA !== $marksB) {
            return false;
        }

        if ($this->nearDuplicateDescriptions($candidate['description'] ?? '', $existing['description'] ?? '')) {
            return true;
        }

        if ($this->categoriesMatch($candidate['category'] ?? '', $existing['category'] ?? '')) {
            return true;
        }
        foreach (array_unique($textA) as $token) {
            if (in_array($token, self::MAIN_NOUNS, true) && in_array($token, $textB, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Categories match when, normalized (lowercase, no punctuation, singular, synonyms), they are
     * equal, one contains the other, or they share a main noun (rafter, insulation, door, ...).
     * Different schedule marks (W1 vs W2, D1 vs D4) never match.
     */
    public function categoriesMatch(string $a, string $b): bool
    {
        $ta = $this->tokens($a);
        $tb = $this->tokens($b);
        if (!$ta || !$tb) {
            return false;
        }

        $marksA = $this->scheduleMarks($ta);
        $marksB = $this->scheduleMarks($tb);
        if ($marksA !== [] && $marksB !== [] && $marksA !== $marksB) {
            return false;
        }

        $na = implode(' ', $ta);
        $nb = implode(' ', $tb);
        if ($na === $nb || str_contains(' ' . $na . ' ', ' ' . $nb . ' ') || str_contains(' ' . $nb . ' ', ' ' . $na . ' ')) {
            return true;
        }

        foreach ($ta as $token) {
            if (in_array($token, self::MAIN_NOUNS, true) && in_array($token, $tb, true)) {
                return true;
            }
        }
        return false;
    }

    public function normalizeCategory(string $text): string
    {
        return implode(' ', $this->tokens($text));
    }

    /**
     * Two descriptions are the same line when, normalized, they are equal, their token sets
     * overlap by NEAR_DUPLICATE_JACCARD or more, or the texts are at least 85 % similar.
     */
    public function nearDuplicateDescriptions(string $a, string $b): bool
    {
        $ta = array_values(array_unique($this->tokens($a)));
        $tb = array_values(array_unique($this->tokens($b)));
        if (!$ta || !$tb) {
            return false;
        }
        // "W1 4 ft x 4 ft compliant window" and "W2 6 ft x 4 ft compliant window" are different lines.
        $marksA = $this->scheduleMarks($ta);
        $marksB = $this->scheduleMarks($tb);
        if ($marksA !== [] && $marksB !== [] && $marksA !== $marksB) {
            return false;
        }
        if ($ta === $tb) {
            return true;
        }
        // "Paint dwelling walls" and "Paint garage walls" name different places: different lines.
        $locA = array_values(array_filter($ta, fn ($t) => in_array($t, self::LOCATION_WORDS, true)));
        $locB = array_values(array_filter($tb, fn ($t) => in_array($t, self::LOCATION_WORDS, true)));
        if ($locA && $locB && array_diff($locA, $locB) && array_diff($locB, $locA)) {
            return false;
        }
        $common = count(array_intersect($ta, $tb));
        if ($common / count(array_unique(array_merge($ta, $tb))) >= self::NEAR_DUPLICATE_JACCARD) {
            return true;
        }
        similar_text(implode(' ', $ta), implode(' ', $tb), $percent);
        return $percent >= self::NEAR_DUPLICATE_SIMILARITY;
    }

    /**
     * Drops a line whose scope is contained in a bigger line of the same trade, unit and category:
     * smaller quantity, and every location word it names (garage, ceiling, roof, ...) also appears
     * in the bigger line.
     */
    protected function dropSubsetLines(array $items, array &$notes): array
    {
        $dropped = [];
        $count = count($items);
        for ($i = 0; $i < $count; $i++) {
            for ($j = 0; $j < $count; $j++) {
                if ($i === $j || isset($dropped[$i]) || isset($dropped[$j])) {
                    continue;
                }
                $small = $items[$i];
                $big = $items[$j];
                if (($small['trade'] ?? '') !== ($big['trade'] ?? '') || ($small['unit'] ?? '') !== ($big['unit'] ?? '')) {
                    continue;
                }
                if ((float) $small['quantity'] >= (float) $big['quantity']) {
                    continue;
                }
                if (!$this->categoriesMatch($small['category'] ?? '', $big['category'] ?? '')) {
                    continue;
                }
                $smallWords = $this->locationWords(($small['description'] ?? '') . ' ' . ($small['category'] ?? ''));
                if (!$smallWords) {
                    continue;
                }
                $bigWords = $this->locationWords(($big['description'] ?? '') . ' ' . ($big['category'] ?? ''));
                if (array_diff($smallWords, $bigWords)) {
                    continue;
                }
                $dropped[$i] = true;
                $notes[] = sprintf('Dropped "%s" (%s %s): its scope is already inside "%s" (%s %s).', $small['description'], $this->n((float) $small['quantity']), $small['unit'], $big['description'], $this->n((float) $big['quantity']), $big['unit']);
                break;
            }
        }
        return array_values(array_diff_key($items, $dropped));
    }

    protected function locationWords(string $text): array
    {
        return array_values(array_unique(array_filter($this->tokens($text), fn ($t) => in_array($t, self::LOCATION_WORDS, true))));
    }

    // ---------------------------------------------------------------------
    // Conflicts
    // ---------------------------------------------------------------------

    protected function mergeConflicts(array $passes, int $base, array &$notes): array
    {
        $conflicts = array_values($passes[$base]['conflicts'] ?? []);
        foreach ($passes as $index => $pass) {
            if ($index === $base) {
                continue;
            }
            foreach ($pass['conflicts'] ?? [] as $conflict) {
                $duplicate = false;
                foreach ($conflicts as $existing) {
                    if ($this->topicsMatch($existing['topic'] ?? '', $conflict['topic'] ?? '')) {
                        $duplicate = true;
                        break;
                    }
                }
                if ($duplicate) {
                    continue;
                }
                $conflicts[] = $conflict;
                $notes[] = sprintf('Conflict "%s" added from pass %d.', $conflict['topic'] ?? '', $index + 1);
            }
        }
        return $conflicts;
    }

    /**
     * Same topic when the normalized texts are equal, one contains the other, they share most
     * key nouns, or both belong to one subject (vapor barrier / slab base / sand / aggregate ...).
     */
    public function topicsMatch(string $a, string $b): bool
    {
        $ta = array_values(array_unique($this->tokens($a)));
        $tb = array_values(array_unique($this->tokens($b)));
        if (!$ta || !$tb) {
            return false;
        }
        $subjectA = $this->conflictSubject($ta);
        if ($subjectA !== null && $subjectA === $this->conflictSubject($tb)) {
            return true;
        }
        $common = count(array_intersect($ta, $tb));
        if ($common === count($ta) || $common === count($tb)) {
            return true;
        }
        return $common / count(array_unique(array_merge($ta, $tb))) >= 0.5;
    }

    public function conflictSubject(array $tokens): ?string
    {
        foreach (self::CONFLICT_SUBJECTS as $subject => $words) {
            if (array_intersect($tokens, $words)) {
                return $subject;
            }
        }
        return null;
    }

    // ---------------------------------------------------------------------
    // Text helpers
    // ---------------------------------------------------------------------

    /** @return string[] normalized tokens in order */
    public function tokens(string $text): array
    {
        $text = strtolower($text);
        $text = str_replace(['/', '-', '_', ',', '.', '(', ')', '"', "'", '#', ':', ';', '+', '&'], ' ', $text);
        $out = [];
        foreach (preg_split('/\s+/', trim($text)) ?: [] as $word) {
            if ($word === '' || in_array($word, self::STOPWORDS, true)) {
                continue;
            }
            $word = self::SYNONYMS[$word] ?? $word;
            $word = $this->stem($word);
            $word = self::SYNONYMS[$word] ?? $word;
            if ($word === '' || in_array($word, self::STOPWORDS, true)) {
                continue;
            }
            $out[] = $word;
        }
        return $out;
    }

    protected function stem(string $word): string
    {
        if (ctype_digit($word) || strlen($word) <= 3) {
            return $word;
        }
        if (str_ends_with($word, 'ies')) {
            return substr($word, 0, -3) . 'y';
        }
        if (str_ends_with($word, 'ches') || str_ends_with($word, 'shes') || str_ends_with($word, 'xes') || str_ends_with($word, 'sses')) {
            return substr($word, 0, -2);
        }
        if (str_ends_with($word, 's') && !str_ends_with($word, 'ss') && !str_ends_with($word, 'us')) {
            return substr($word, 0, -1);
        }
        return $word;
    }

    /** @return string[] sorted schedule marks such as w1, d3 */
    protected function scheduleMarks(array $tokens): array
    {
        $marks = array_values(array_filter($tokens, fn ($t) => (bool) preg_match('/^[a-z]{1,2}\d{1,2}$/', $t) && !preg_match('/^(x|r)\d+$/', $t)));
        sort($marks);
        return array_values(array_unique($marks));
    }

    protected function normalizeName(string $name): string
    {
        return implode(' ', $this->tokens($name));
    }

    protected function appendNote(string $note, string $extra): string
    {
        $note = trim($note);
        if ($note !== '' && str_contains($note, $extra)) {
            return $note;
        }
        return mb_substr(trim($note === '' ? $extra : $note . ' | ' . $extra), 0, 1000);
    }

    protected function n(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');
    }
}
