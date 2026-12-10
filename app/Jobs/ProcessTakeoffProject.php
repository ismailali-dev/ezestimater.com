<?php

namespace App\Jobs;

use App\Models\TakeoffItem;
use App\Models\TakeoffProject;
use App\Services\Takeoff\OpenAiTakeoffService;
use App\Services\Takeoff\TakeoffCodeMatcher;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs the AI analysis for one takeoff project and stores the extracted items.
 *
 * Dispatched with dispatchSync() by default (see TakeoffController) so it works
 * without a queue worker; set TAKEOFF_USE_QUEUE=true to push it on the queue.
 */
class ProcessTakeoffProject implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Seconds; TAKEOFF_JOB_TIMEOUT (services.openai.job_timeout), set in the constructor. */
    public int $timeout = 3600;
    public int $tries = 1;

    public TakeoffProject $project;

    public function __construct(TakeoffProject $project)
    {
        $this->project = $project;
        $this->timeout = max(60, (int) config('services.openai.job_timeout', 3600));
    }

    public function handle(OpenAiTakeoffService $ai): void
    {
        @set_time_limit(0);

        $project = $this->project->fresh();
        if (!$project) {
            return;
        }

        $project->forceFill([
            'status' => TakeoffProject::STATUS_PROCESSING,
            'progress' => 10,
            'error_message' => null,
            'submitted_at' => Carbon::now(),
            'model' => config('services.openai.takeoff_model', 'gpt-4o'),
        ])->save();

        try {
            $analysis = $ai->analyze($project);

            $project->forceFill(['progress' => 70])->save();

            $matcher = new TakeoffCodeMatcher((int) $project->company_id);

            DB::transaction(function () use ($project, $analysis, $matcher) {
                // Re-running replaces any previous AI items that were not yet transferred.
                $project->items()
                    ->where('source', 'ai')
                    ->where('status', '!=', TakeoffItem::STATUS_TRANSFERRED)
                    ->delete();

                foreach ($analysis['items'] as $item) {
                    if ($item['description'] === '') {
                        continue;
                    }

                    $match = $matcher->match($item);

                    // A matched code priced in another unit (roofing SQ for an SF area) gets the
                    // quantity converted into the code's unit so the price-book price applies as-is.
                    $factor = (float) ($match['quantity_factor'] ?? 1.0);
                    $quantity = (float) $item['quantity'];
                    $derivation = (string) ($item['derivation'] ?? '');
                    if ($factor > 0 && abs($factor - 1.0) > 1e-9) {
                        $converted = round($quantity * $factor, 2);
                        $derivation = mb_substr(trim($derivation . sprintf(
                            ' | %s %s converted to %s %s for the matched code',
                            rtrim(rtrim(number_format($quantity, 2, '.', ','), '0'), '.'),
                            $item['unit'],
                            rtrim(rtrim(number_format($converted, 2, '.', ','), '0'), '.'),
                            strtoupper((string) $match['unit'])
                        ), ' |'), 0, 500);
                        $quantity = $converted;
                    }

                    $project->items()->create([
                        'trade' => $item['trade'] ?: null,
                        'category' => $item['category'] ?: null,
                        'description' => $item['description'],
                        'measurement_type' => $item['measurement_type'],
                        'quantity' => $quantity,
                        'unit' => $match['unit'],
                        'derivation' => $derivation !== '' ? $derivation : null,
                        'is_assumption' => (bool) ($item['is_assumption'] ?? false),
                        'confidence' => $item['confidence'],
                        'page_number' => $item['page_number'],
                        'source_note' => $item['source_note'] ?: null,
                        'suggested_labor_cost' => $item['suggested_labor_cost'],
                        'suggested_material_cost' => $item['suggested_material_cost'],
                        'suggested_product_group' => $item['suggested_product_group'] ?: null,
                        'suggested_code_name' => $item['suggested_code_name'] ?: null,
                        'code_id' => $match['code_id'],
                        'match_method' => $match['match_method'],
                        'status' => TakeoffItem::STATUS_PENDING,
                        'source' => 'ai',
                    ]);
                }

                $info = $analysis['project'];
                $project->forceFill([
                    'status' => TakeoffProject::STATUS_REVIEW,
                    'progress' => 100,
                    'summary' => $info['scope_of_work'] ?? null,
                    'project_info' => $info,
                    'geometry' => $analysis['geometry'] ?? null,
                    'conflicts' => $analysis['conflicts'] ?? [],
                    'warnings' => $analysis['warnings'] ?? [],
                    'consensus_notes' => $analysis['consensus_notes'] ?? [],
                    'provider_response' => config('services.openai.store_raw_response', true) ? $analysis['raw'] : null,
                    'prompt_tokens' => $analysis['usage']['prompt_tokens'],
                    'completion_tokens' => $analysis['usage']['completion_tokens'],
                    'completed_at' => Carbon::now(),
                    'failed_at' => null,
                ])->save();
            });
        } catch (Throwable $e) {
            Log::error('Takeoff processing failed', [
                'takeoff_project_id' => $project->id,
                'error' => $e->getMessage(),
            ]);

            $project->forceFill([
                'status' => TakeoffProject::STATUS_FAILED,
                'progress' => 0,
                'error_message' => mb_substr($e->getMessage(), 0, 2000),
                'failed_at' => Carbon::now(),
            ])->save();

            throw $e;
        }
    }

    /**
     * Called by the queue worker when the job is killed outside handle() (e.g. the
     * worker timed out or the job was retried too many times), so the project does
     * not stay stuck in "processing" forever.
     */
    public function failed(Throwable $e): void
    {
        $project = TakeoffProject::find($this->project->id);
        if (!$project || $project->status === TakeoffProject::STATUS_FAILED) {
            return;
        }

        Log::error('Takeoff processing job failed outside handle()', [
            'takeoff_project_id' => $project->id,
            'error' => $e->getMessage(),
        ]);

        $project->forceFill([
            'status' => TakeoffProject::STATUS_FAILED,
            'progress' => 0,
            'error_message' => mb_substr($e->getMessage(), 0, 2000),
            'failed_at' => Carbon::now(),
        ])->save();
    }
}
