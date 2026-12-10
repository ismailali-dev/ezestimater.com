<?php

namespace App\Services\Takeoff;

use App\Models\Code;
use App\Models\TakeoffItem;
use Illuminate\Support\Collection;

/**
 * Matches normalized takeoff items to the company's existing price-book codes.
 *
 * Order: AI-suggested code id (validated) -> exact name match -> fuzzy name match
 * with a compatible unit. Anything else is left unmatched; with
 * services.openai.create_codes a code is generated at transfer time, otherwise
 * the item is held for the contractor to map by hand.
 *
 * Units: the price book uses the contractor's own spellings (sqft, ft, mh, square,
 * step, door...). Aliases map them to the canonical units the model emits, and a few
 * convertible pairs (SF -> roofing SQ, SF -> SY) carry a quantity factor so the
 * estimate line is in the code's unit.
 */
class TakeoffCodeMatcher
{
    const UNIT_ALIASES = [
        'SF' => ['SF', 'SQFT', 'SQ FT', 'SQ.FT', 'SQ.FT.', 'SQUARE FEET', 'SQUARE FOOT', 'FT2', 'SFT', 'SQ. FT.', 'SQ. FT'],
        'LF' => ['LF', 'FT', 'LIN FT', 'LINEAR FEET', 'LINEAR FOOT', 'LNFT', 'FEET', 'FOOT', 'LIN. FT.', 'LIN.FT.', 'L.F.'],
        'EA' => [
            'EA', 'EACH', 'PC', 'PCS', 'PIECE', 'PIECES', 'UNIT', 'UNITS', 'NO', 'NOS', 'QTY', 'ITEM',
            // Per-thing units contractors give their own codes: one door, one fixture, one step, one pair...
            'DOOR', 'DOORS', 'WINDOW', 'WINDOWS', 'FIXTURE', 'FIXTURES', 'STEP', 'STEPS', 'PAIR', 'PAIRS',
            'SET', 'SETS', 'OPENING', 'OPENINGS', 'ROOM', 'ROOMS', 'APPLIANCE', 'APPLIANCES', 'FAN', 'OUTLET',
        ],
        'SY' => ['SY', 'SQ YD', 'SQYD', 'SQUARE YARD', 'SQUARE YARDS'],
        'CY' => ['CY', 'CU YD', 'CUYD', 'CUBIC YARD', 'CUBIC YARDS', 'YD3', 'YARD', 'YARDS'],
        'CF' => ['CF', 'CU FT', 'CUFT', 'CUBIC FEET', 'CUBIC FOOT', 'FT3'],
        'LS' => ['LS', 'LUMP', 'LUMP SUM', 'ALLOWANCE', 'JOB', 'LOT'],
        'HR' => ['HR', 'HRS', 'HOUR', 'HOURS', 'MH', 'MAN HOUR', 'MAN HOURS', 'MANHOUR', 'MANHOURS', 'MAN-HOUR', 'MAN-HOURS', 'LABOR HOUR', 'LABOR HOURS'],
        'DAY' => ['DAY', 'DAYS'],
        'MONTH' => ['MONTH', 'MONTHS', 'MO'],
        'GAL' => ['GAL', 'GALLON', 'GALLONS'],
        'LB' => ['LB', 'LBS', 'POUND', 'POUNDS'],
        'TON' => ['TON', 'TONS'],
        // Roofing square = 100 SF of roof.
        'SQ' => ['SQ', 'SQUARE', 'SQUARES', 'SQS', 'ROOFING SQUARE', 'ROOFING SQUARES'],
    ];

    /**
     * Quantity factors between canonical units: item unit => code unit => multiply the AI quantity by.
     * The model is asked to give roof areas in SF even for codes priced per square; the factor
     * converts the line to the code's unit so the price-book price applies as-is.
     */
    const UNIT_CONVERSIONS = [
        'SF' => ['SQ' => 0.01, 'SY' => 1 / 9],
        'SQ' => ['SF' => 100.0],
        'SY' => ['SF' => 9.0],
        'CF' => ['CY' => 1 / 27],
        'CY' => ['CF' => 27.0],
    ];

    /** @var Collection<int, Code> */
    protected Collection $codes;

    protected float $fuzzyThreshold;

    public function __construct(int $companyId, ?float $fuzzyThreshold = null)
    {
        $this->codes = Code::query()
            ->whereNull('codes.deleted_at')
            ->where('company_id', $companyId)
            // Never match onto a code an earlier AI run invented: its prices are the AI's, not the
            // contractor's (see services.openai.hide_generated_codes).
            ->when(config('services.openai.hide_generated_codes', true), function ($q) use ($companyId) {
                $q->whereNotIn('id', TakeoffItem::generatedCodeIds($companyId));
            })
            ->get();

        $this->fuzzyThreshold = $fuzzyThreshold ?? (float) config('services.openai.fuzzy_match_threshold', 0.86);
    }

    /**
     * @return array{code_id: int|null, match_method: string|null, unit: string, quantity_factor: float}
     *   unit is the code's unit when matched; quantity_factor converts the item quantity into it (1 = same unit).
     */
    public function match(array $item): array
    {
        $unit = static::canonicalUnit($item['unit'] ?? null) ?? strtoupper((string) ($item['unit'] ?? 'EA'));

        // 1. AI-provided id, only if it belongs to this company. The model saw the code's unit and was
        //    asked to quantify in it, so the match is kept when the units are the same, convertible
        //    (SF -> roofing SQ), or when the code's unit is a spelling nothing can canonicalize
        //    ("123", "totak", "6ft"): the model's choice is then the only unit information there is.
        if (!empty($item['matched_code_id'])) {
            $code = $this->codes->firstWhere('id', (int) $item['matched_code_id']);
            if ($code) {
                $factor = $this->quantityFactor($unit, $code->unit_of_measure);
                if ($factor === null && static::canonicalUnit($code->unit_of_measure) === null) {
                    $factor = 1.0;
                }
                if ($factor !== null) {
                    return $this->matched($code, 'ai', $factor);
                }
            }
        }

        $candidates = array_filter([
            $item['suggested_code_name'] ?? null,
            $item['description'] ?? null,
        ]);

        // 2. Exact (normalized) name match on code_name or product_name.
        foreach ($candidates as $candidate) {
            $needle = static::normalize($candidate);
            if ($needle === '') {
                continue;
            }
            foreach ($this->codes as $code) {
                $factor = $this->quantityFactor($unit, $code->unit_of_measure);
                if ($factor === null) {
                    continue;
                }
                if (static::normalize($code->code_name) === $needle || static::normalize($code->product_name) === $needle) {
                    return $this->matched($code, 'exact', $factor);
                }
            }
        }

        // 3. Fuzzy match.
        $best = null;
        $bestFactor = 1.0;
        $bestScore = 0.0;
        foreach ($candidates as $candidate) {
            $needle = static::normalize($candidate);
            if ($needle === '') {
                continue;
            }
            foreach ($this->codes as $code) {
                $factor = $this->quantityFactor($unit, $code->unit_of_measure);
                if ($factor === null) {
                    continue;
                }
                foreach ([$code->code_name, $code->product_name] as $name) {
                    $haystack = static::normalize($name);
                    if ($haystack === '') {
                        continue;
                    }
                    similar_text($needle, $haystack, $percent);
                    $score = $percent / 100;
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $best = $code;
                        $bestFactor = $factor;
                    }
                }
            }
        }

        if ($best && $bestScore >= $this->fuzzyThreshold) {
            return $this->matched($best, 'fuzzy', $bestFactor);
        }

        return ['code_id' => null, 'match_method' => null, 'unit' => $unit, 'quantity_factor' => 1.0];
    }

    protected function matched(Code $code, string $method, float $factor): array
    {
        return [
            'code_id' => $code->id,
            'match_method' => $method,
            'unit' => $code->unit_of_measure,
            'quantity_factor' => $factor,
        ];
    }

    /**
     * 1.0 when the units are the same, the conversion factor when the item unit converts into the
     * code unit (SF -> SQ), null when the units are incompatible.
     */
    public function quantityFactor(?string $itemUnit, ?string $codeUnit): ?float
    {
        if ($this->unitsCompatible($codeUnit, $itemUnit)) {
            return 1.0;
        }

        $a = static::canonicalUnit($itemUnit);
        $b = static::canonicalUnit($codeUnit);
        if ($a !== null && $b !== null && isset(self::UNIT_CONVERSIONS[$a][$b])) {
            return (float) self::UNIT_CONVERSIONS[$a][$b];
        }

        return null;
    }

    public function unitsCompatible(?string $codeUnit, ?string $itemUnit): bool
    {
        $a = static::canonicalUnit($codeUnit);
        $b = static::canonicalUnit($itemUnit);

        if ($a === null || $b === null) {
            // Unknown unit on either side: fall back to a plain string compare.
            return static::normalize($codeUnit) === static::normalize($itemUnit);
        }

        return $a === $b;
    }

    public static function canonicalUnit(?string $unit): ?string
    {
        $needle = strtoupper(trim((string) $unit));
        $needle = preg_replace('/\s+/', ' ', $needle);
        $needle = rtrim($needle, '.');
        if ($needle === '') {
            return null;
        }
        foreach (self::UNIT_ALIASES as $canonical => $aliases) {
            if (in_array($needle, $aliases, true)) {
                return $canonical;
            }
        }
        return null;
    }

    public static function normalize(?string $value): string
    {
        $value = strtolower(trim((string) $value));
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value);
        return trim(preg_replace('/\s+/', ' ', $value));
    }
}
