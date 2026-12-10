<?php

namespace App\Jobs;

use App\Models\TakeoffProject;
use App\Models\User;
use App\Services\Takeoff\OpenAiTakeoffService;
use App\Services\Takeoff\TakeoffEstimateGenerator;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Background version of POST /api/takeoff/generate-estimate:
 *   1. run the OpenAI analysis (ProcessTakeoffProject),
 *   2. approve every item, resolve the customer, create the estimate, transfer the items.
 *
 * Progress is visible through GET /api/takeoff/{id}: status goes
 * uploaded -> processing -> generating -> completed (estimate_id set) or failed (error_message set).
 */
class GenerateEstimateFromTakeoff implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Seconds; TAKEOFF_JOB_TIMEOUT (services.openai.job_timeout), set in the constructor. */
    public int $timeout = 3600;
    public int $tries = 1;

    public TakeoffProject $project;
    public User $user;
    public array $options;

    public function __construct(TakeoffProject $project, User $user, array $options = [])
    {
        $this->project = $project;
        $this->user = $user;
        $this->options = $options;
        $this->timeout = max(60, (int) config('services.openai.job_timeout', 3600));
    }

    public function handle(OpenAiTakeoffService $ai, TakeoffEstimateGenerator $generator): void
    {
        @set_time_limit(0);

        $project = $this->project->fresh();
        if (!$project) {
            return;
        }

        try {
            // Step 1: AI analysis. Marks the project failed itself if OpenAI errors.
            (new ProcessTakeoffProject($project))->handle($ai);
            $project->refresh();

            // Step 2: estimate generation.
            $project->forceFill(['status' => TakeoffProject::STATUS_GENERATING, 'progress' => 90])->save();

            $generator->generate($project, $this->user, $this->options);

            $project->refresh()->forceFill([
                'status' => TakeoffProject::STATUS_COMPLETED,
                'progress' => 100,
                'completed_at' => $project->completed_at ?: Carbon::now(),
            ])->save();
        } catch (Throwable $e) {
            Log::error('Takeoff estimate generation failed', [
                'takeoff_project_id' => $project->id,
                'error' => $e->getMessage(),
            ]);

            $project->refresh()->forceFill([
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

        Log::error('Takeoff estimate generation job failed outside handle()', [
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
