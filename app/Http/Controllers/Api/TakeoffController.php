<?php

namespace App\Http\Controllers\Api;

use App\Jobs\ProcessTakeoffProject;
use App\Models\ApiLog;
use App\Models\OpenAiLog;
use App\Models\Code;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\EstimateType;
use App\Models\TakeoffItem;
use App\Models\TakeoffProject;
use App\Models\User;
use App\Services\EstimateService;
use App\Jobs\GenerateEstimateFromTakeoff;
use App\Services\Takeoff\TakeoffCodeMatcher;
use App\Services\Takeoff\TakeoffEstimateGenerator;
use App\Services\Takeoff\TakeoffTransferService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * AI construction takeoff.
 *
 * Flow:
 *   1. POST /takeoff/upload        -> store PDF, (optionally) analyze immediately with OpenAI
 *   2. GET  /takeoff/{id}          -> status / progress / summary
 *   3. GET  /takeoff/{id}/items    -> extracted items with matched codes
 *   4. POST /takeoff/{id}/items/{item}/approve|reject, /items/bulk, edit items, add manual items
 *   5. POST /takeoff/{id}/transfer -> approved items become estimate sheets, priced with the matched
 *      price-book code. Items with no code are held (transfer.unmatched, back to pending) unless
 *      create_codes=1 / TAKEOFF_CREATE_CODES generates a code from the AI's market prices;
 *      item_ids[] auto-approves the listed pending/rejected rows before transferring them;
 *      items[] = [{id, quantity?, unit?, code_id?}] also saves the reviewed values first
 *
 * Passing auto_apply=1 on upload runs steps 1, 4 (approve everything above the confidence
 * threshold) and 5 in one request, producing a priced estimate automatically.
 */
class TakeoffController extends ResponseController
{
    const PROJECT_STATUSES = [
        TakeoffProject::STATUS_UPLOADED,
        TakeoffProject::STATUS_PROCESSING,
        TakeoffProject::STATUS_REVIEW,
        TakeoffProject::STATUS_GENERATING,
        TakeoffProject::STATUS_COMPLETED,
        TakeoffProject::STATUS_FAILED,
    ];

    protected EstimateService $estimateService;
    protected TakeoffTransferService $transferService;
    protected TakeoffEstimateGenerator $generator;

    public function __construct(EstimateService $estimateService, TakeoffTransferService $transferService, TakeoffEstimateGenerator $generator)
    {
        $this->estimateService = $estimateService;
        $this->transferService = $transferService;
        $this->generator = $generator;
    }

    // ------------------------------------------------------------------
    // Projects
    // ------------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $projects = TakeoffProject::query()
            ->where('company_id', $request->user()->company_id)
            ->when($request->filled('estimate_id'), fn ($q) => $q->where('estimate_id', $request->input('estimate_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->withCount('items')
            ->orderByDesc('id')
            ->paginate((int) $request->input('per_page', 15));

        $this->response_data['status'] = true;
        $this->response_data['data'] = ['takeoffs' => $projects];
        return $this->sendJsonResponse();
    }

    /**
     * Recent AI takeoffs grouped by the estimate they belong to.
     *
     * Each row is one estimate (customer, type, scope, date) with every takeoff project linked
     * to it, newest project first. Takeoffs that were uploaded without an estimate are returned
     * as one extra group with estimate_id = null (hidden with ?with_unlinked=0).
     * Filters: estimate_id, status (applied to the projects), per_page (groups per page).
     */
    public function byEstimate(Request $request): JsonResponse
    {
        $companyId = $request->user()->company_id;
        $withUnlinked = $request->has('with_unlinked') ? $request->boolean('with_unlinked') : true;

        // status: "", "none" and "all" mean no filter; anything else must be a real project status.
        $status = strtolower(trim((string) $request->input('status', '')));
        if (in_array($status, ['', 'none', 'all', 'null'], true)) {
            $status = null;
        } elseif (!in_array($status, self::PROJECT_STATUSES, true)) {
            return $this->fail('Invalid status. Use one of: ' . implode(', ', self::PROJECT_STATUSES) . '.', self::HTTP_UNPROCESSABLE_ENTITY);
        }

        $projects = TakeoffProject::query()
            ->where('company_id', $companyId)
            ->when($request->filled('estimate_id'), fn ($q) => $q->where('estimate_id', (int) $request->input('estimate_id')))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->select(['id', 'estimate_id', 'created_at']);

        // One page of estimates, ordered by their most recent takeoff.
        $groups = DB::query()
            ->fromSub($projects, 'tp')
            ->selectRaw('tp.estimate_id, COUNT(*) as takeoff_count, MAX(tp.id) as latest_id, MAX(tp.created_at) as latest_at')
            ->when(!$withUnlinked, fn ($q) => $q->whereNotNull('tp.estimate_id'))
            ->groupBy('tp.estimate_id')
            ->orderByDesc('latest_id')
            ->paginate((int) $request->input('per_page', 15));

        $estimateIds = collect($groups->items())->pluck('estimate_id')->filter()->values();

        $estimates = Estimate::query()
            ->with(['customer', 'estimateType'])
            ->whereIn('id', $estimateIds)
            ->get()
            ->keyBy('id');

        $takeoffs = TakeoffProject::query()
            ->where('company_id', $companyId)
            ->when($status, fn ($q) => $q->where('status', $status))
            ->where(function ($q) use ($estimateIds, $groups) {
                $q->whereIn('estimate_id', $estimateIds);
                if (collect($groups->items())->contains(fn ($g) => $g->estimate_id === null)) {
                    $q->orWhereNull('estimate_id');
                }
            })
            ->with('user:id,name,email')
            ->withCount([
                'items',
                'items as pending_items_count' => fn ($q) => $q->where('status', TakeoffItem::STATUS_PENDING),
                'items as approved_items_count' => fn ($q) => $q->where('status', TakeoffItem::STATUS_APPROVED),
                'items as rejected_items_count' => fn ($q) => $q->where('status', TakeoffItem::STATUS_REJECTED),
                'items as transferred_items_count' => fn ($q) => $q->where('status', TakeoffItem::STATUS_TRANSFERRED),
            ])
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn (TakeoffProject $p) => (int) ($p->estimate_id ?? 0));

        // Same shape as presentProject() but using the counts loaded above instead of one query per row.
        $present = function (TakeoffProject $p): array {
            $data = $p->toArray();
            $data['item_counts'] = [
                'total' => (int) $p->items_count,
                'pending' => (int) $p->pending_items_count,
                'approved' => (int) $p->approved_items_count,
                'rejected' => (int) $p->rejected_items_count,
                'transferred' => (int) $p->transferred_items_count,
            ];
            unset($data['pending_items_count'], $data['approved_items_count'], $data['rejected_items_count'], $data['transferred_items_count']);
            $data['file_url'] = url('/api/takeoff/' . $p->id . '/file');
            return $data;
        };

        $groups->getCollection()->transform(function ($group) use ($estimates, $takeoffs, $present) {
            $estimate = $group->estimate_id ? $estimates->get($group->estimate_id) : null;

            return [
                'estimate_id' => $group->estimate_id,
                'has_takeoff' => $estimate !== null && (int) $group->takeoff_count > 0,
                'estimate' => $estimate ? [
                    'id' => $estimate->id,
                    'key' => $estimate->key,
                    'type' => $estimate->type,
                    'type_name' => optional($estimate->estimateType)->name,
                    'estimate_scope' => $estimate->estimate_scope,
                    'estimate_date_time' => $estimate->estimate_date_time,
                    'contract_price' => $estimate->contract_price,
                    'is_saved' => $estimate->is_saved,
                    'customer' => $estimate->customer ? [
                        'id' => $estimate->customer->id,
                        'name' => $estimate->customer->name,
                        'email' => $estimate->customer->email,
                        'phone' => $estimate->customer->phone,
                    ] : null,
                    'created_at' => optional($estimate->created_at)->toDateTimeString(),
                ] : null,
                'takeoff_count' => (int) $group->takeoff_count,
                'latest_takeoff_at' => $group->latest_at ? Carbon::parse($group->latest_at)->toDateTimeString() : null,
                'takeoffs' => $takeoffs->get((int) ($group->estimate_id ?? 0), collect())
                    ->map($present)
                    ->values(),
            ];
        });

        $this->response_data['status'] = true;
        $this->response_data['data'] = ['estimates' => $groups];
        return $this->sendJsonResponse();
    }

    /**
     * The caller's own API hit history. Admin users of a company can pass user_id to see a
     * sub-user's log. Filters: method, path (substring), status_code, from, to (dates).
     */
    public function logs(Request $request): JsonResponse
    {
        $user = $request->user();

        $targetUserId = $user->id;
        if ($request->filled('user_id') && (int) $request->input('user_id') !== (int) $user->id) {
            $target = User::withTrashed()->find($request->input('user_id'));
            if (!$user->is_admin || !$target || (int) $target->company_id !== (int) $user->company_id) {
                return $this->fail('You can only view logs of users in your company.', self::HTTP_FORBIDDEN);
            }
            $targetUserId = $target->id;
        }

        $logs = ApiLog::query()
            ->where('user_id', $targetUserId)
            ->when($request->filled('method'), fn ($q) => $q->where('method', strtoupper($request->input('method'))))
            ->when($request->filled('path'), fn ($q) => $q->where('path', 'like', '%' . $request->input('path') . '%'))
            ->when($request->filled('status_code'), fn ($q) => $q->where('status_code', (int) $request->input('status_code')))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', Carbon::parse($request->input('from'))->startOfDay()))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', Carbon::parse($request->input('to'))->endOfDay()))
            ->orderByDesc('id')
            ->paginate((int) $request->input('per_page', 20));

        $logs->getCollection()->transform(function (ApiLog $log) {
            return [
                'id' => $log->id,
                'user_id' => $log->user_id,
                'method' => $log->method,
                'path' => $log->path,
                'status_code' => $log->status_code,
                'duration_ms' => $log->duration_ms,
                'ip' => $log->ip,
                'request' => $log->request,
                'response' => $log->response,
                'created_at' => optional($log->created_at)->toDateTimeString(),
            ];
        });

        $this->response_data['status'] = true;
        $this->response_data['data'] = ['logs' => $logs];
        return $this->sendJsonResponse();
    }

    /**
     * The caller's OpenAI call history: prompt sent, raw answer, tokens, timing, outcome.
     * Filters: takeoff_id, success (1/0), from, to, per_page. Admins may pass user_id for a sub-user.
     */
    public function aiLogs(Request $request): JsonResponse
    {
        $user = $request->user();

        $targetUserId = $user->id;
        if ($request->filled('user_id') && (int) $request->input('user_id') !== (int) $user->id) {
            $target = User::withTrashed()->find($request->input('user_id'));
            if (!$user->is_admin || !$target || (int) $target->company_id !== (int) $user->company_id) {
                return $this->fail('You can only view logs of users in your company.', self::HTTP_FORBIDDEN);
            }
            $targetUserId = $target->id;
        }

        $logs = OpenAiLog::query()
            ->where('user_id', $targetUserId)
            ->when($request->filled('takeoff_id'), fn ($q) => $q->where('takeoff_project_id', (int) $request->input('takeoff_id')))
            ->when($request->has('success'), fn ($q) => $q->where('success', $request->boolean('success')))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', Carbon::parse($request->input('from'))->startOfDay()))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', Carbon::parse($request->input('to'))->endOfDay()))
            ->orderByDesc('id')
            ->paginate((int) $request->input('per_page', 20));

        $full = $request->boolean('full');
        $logs->getCollection()->transform(function (OpenAiLog $log) use ($full) {
            $row = [
                'id' => $log->id,
                'user_id' => $log->user_id,
                'takeoff_id' => $log->takeoff_project_id,
                'endpoint' => $log->endpoint,
                'model' => $log->model,
                'file_name' => $log->file_name,
                'file_size' => $log->file_size,
                'status_code' => $log->status_code,
                'success' => $log->success,
                'error_message' => $log->error_message,
                'prompt_tokens' => $log->prompt_tokens,
                'completion_tokens' => $log->completion_tokens,
                'duration_ms' => $log->duration_ms,
                'created_at' => optional($log->created_at)->toDateTimeString(),
            ];
            if ($full) {
                $row['request'] = $log->request;
                $row['response'] = $log->response;
            }
            return $row;
        });

        $this->response_data['status'] = true;
        $this->response_data['data'] = ['logs' => $logs];
        return $this->sendJsonResponse();
    }

    public function upload(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'file' => ['required', 'file', 'mimes:pdf', 'mimetypes:application/pdf'],
            'name' => ['nullable', 'string', 'max:190'],
            'estimate_id' => ['nullable', 'integer'],
            'process' => ['nullable', 'boolean'],
            'auto_apply' => ['nullable', 'boolean'],
            'min_confidence' => ['nullable', 'numeric', 'min:0', 'max:1'],
            // auto_apply only: 1 = create a code (AI market prices) for every item with no price-book
            // code; default (TAKEOFF_CREATE_CODES) holds those items for review instead.
            'create_codes' => ['nullable', 'boolean'],
            // Only used when auto_apply=1 and no estimate_id is given: a new estimate is created.
            'customer_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'integer'],
            'estimate_scope' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            return $this->validationFail($validator);
        }

        $user = $request->user();
        $estimate = null;
        $createCodes = $request->has('create_codes') ? $request->boolean('create_codes') : null;

        if ($request->filled('estimate_id')) {
            $estimate = $this->ownedEstimate($request, (int) $request->input('estimate_id'));
            if (!$estimate) {
                return $this->fail('Estimate not found.', self::HTTP_NOT_FOUND);
            }
        }

        $autoApply = $request->boolean('auto_apply');
        $process = $request->has('process') ? $request->boolean('process') : true;

        if ($autoApply && !$estimate) {
            // customer_id is optional: without it the customer is found or created from the owner
            // block the AI reads off the drawing (see /generate-estimate), once the analysis is done.
            if ($request->filled('customer_id') && !$this->ownedCustomer($request, (int) $request->input('customer_id'))) {
                return $this->fail('Customer not found. Omit customer_id to use the customer read from the drawing.');
            }
            if (!EstimateType::find($request->input('type'))) {
                return $this->fail('A valid estimate type is required when auto_apply is used without estimate_id.');
            }
        }

        $file = $request->file('file');
        $disk = config('services.openai.takeoff_disk', 'local');
        $path = $file->storeAs(
            'takeoffs/' . $user->company_id,
            Str::uuid() . '.pdf',
            $disk
        );

        $project = TakeoffProject::create([
            'user_id' => $user->id,
            'company_id' => $user->company_id,
            'estimate_id' => $estimate ? $estimate->id : null,
            'name' => $request->input('name') ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            'provider' => 'openai',
            'original_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'mime_type' => $file->getClientMimeType(),
            'file_size' => $file->getSize(),
            'checksum' => hash_file('sha256', $file->getRealPath()),
            'status' => TakeoffProject::STATUS_UPLOADED,
        ]);

        if (!$process) {
            $this->response_data['status'] = true;
            $this->response_data['message'] = 'Drawing uploaded.';
            $this->response_data['data'] = ['takeoff' => $this->presentProject($project)];
            return $this->sendJsonResponse(self::HTTP_CREATED);
        }

        $error = $this->runAnalysis($project);
        $project->refresh();

        if ($error !== null) {
            $this->response_data['data'] = ['takeoff' => $this->presentProject($project)];
            return $this->fail('Drawing uploaded but AI analysis failed: ' . $error, self::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (config('services.openai.use_queue', false)) {
            $this->response_data['status'] = true;
            $this->response_data['message'] = 'Drawing uploaded. AI analysis is running in the background.';
            $this->response_data['data'] = ['takeoff' => $this->presentProject($project)];
            return $this->sendJsonResponse(self::HTTP_ACCEPTED);
        }

        $data = ['takeoff' => $this->presentProject($project)];
        $message = 'AI takeoff completed. Review the extracted items.';

        if ($autoApply) {
            $minConfidence = $request->filled('min_confidence')
                ? (float) $request->input('min_confidence')
                : (float) config('services.openai.auto_apply_min_confidence', 0.5);

            $project->items()
                ->where('status', TakeoffItem::STATUS_PENDING)
                ->where('confidence', '>=', $minConfidence)
                ->update([
                    'status' => TakeoffItem::STATUS_APPROVED,
                    'approved_by' => $user->id,
                    'approved_at' => Carbon::now(),
                ]);

            if (!$estimate) {
                $customer = $request->filled('customer_id')
                    ? $this->ownedCustomer($request, (int) $request->input('customer_id'))
                    : $this->generator->customerFromDrawing($user, $project);
                $estimate = $this->createEstimate(
                    $request,
                    (int) $customer->id,
                    (int) $request->input('type'),
                    $request->input('estimate_scope') ?: ($project->summary ?: $project->name)
                );
            }

            try {
                $transfer = $this->transferService->transfer($project, $estimate, $user, null, $createCodes);
            } catch (Throwable $e) {
                $this->response_data['data'] = $data;
                return $this->fail('AI takeoff completed but transfer to the estimate failed: ' . $e->getMessage(), self::HTTP_UNPROCESSABLE_ENTITY);
            }
            $transfer['min_confidence'] = $minConfidence;
            $transfer['held_for_review'] = $project->items()->where('status', TakeoffItem::STATUS_PENDING)->count();

            $project->refresh();
            $data = [
                'takeoff' => $this->presentProject($project),
                'transfer' => $transfer,
                'estimate' => $estimate->fresh(),
                'estimate_detail' => $this->estimateService->getDetail($estimate->fresh(), $user),
            ];
            $message = 'Estimate generated automatically from the drawing.';
        }

        $this->response_data['status'] = true;
        $this->response_data['message'] = $message;
        $this->response_data['data'] = $data;
        return $this->sendJsonResponse(self::HTTP_CREATED);
    }

    /**
     * One-shot flow: upload a drawing and get a new estimate (with codes) that appears in the
     * estimate list and is edited like any other estimate.
     *
     * The heavy work (OpenAI analysis + estimate generation) runs in the GenerateEstimateFromTakeoff
     * job. By default the request returns 202 right away and the app polls GET /takeoff/{id} until
     * status is "completed" (data.estimate is then present) or "failed" (error_message is set).
     * Pass wait=1 to run the job inline and receive the finished estimate in the same response.
     */
    public function generateEstimate(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'file' => ['required', 'file', 'mimes:pdf', 'mimetypes:application/pdf'],
            'customer_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'integer'],
            'estimate_scope' => ['nullable', 'string'],
            'name' => ['nullable', 'string', 'max:190'],
            'wait' => ['nullable', 'boolean'],
            // Items below this confidence (allowances are capped at 0.4) are held for review, not priced.
            'min_confidence' => ['nullable', 'numeric', 'min:0', 'max:1'],
            // 1 = create a code (AI market prices) for every item with no price-book code; the default
            // (TAKEOFF_CREATE_CODES) holds those items for review instead.
            'create_codes' => ['nullable', 'boolean'],
        ]);
        if ($validator->fails()) {
            return $this->validationFail($validator);
        }

        $user = $request->user();
        $type = (int) ($request->input('type') ?: 1);
        if (!EstimateType::find($type)) {
            return $this->fail('Invalid estimate type.');
        }
        if ($request->filled('customer_id') && !$this->ownedCustomer($request, (int) $request->input('customer_id'))) {
            return $this->fail('Customer not found.', self::HTTP_NOT_FOUND);
        }

        $file = $request->file('file');
        $path = $file->storeAs(
            'takeoffs/' . $user->company_id,
            Str::uuid() . '.pdf',
            config('services.openai.takeoff_disk', 'local')
        );

        $project = TakeoffProject::create([
            'user_id' => $user->id,
            'company_id' => $user->company_id,
            'name' => $request->input('name') ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            'provider' => 'openai',
            'original_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'mime_type' => $file->getClientMimeType(),
            'file_size' => $file->getSize(),
            'checksum' => hash_file('sha256', $file->getRealPath()),
            'status' => TakeoffProject::STATUS_PROCESSING,
            'progress' => 1,
        ]);

        $options = [
            'customer_id' => $request->input('customer_id'),
            'type' => $type,
            'estimate_scope' => $request->input('estimate_scope'),
            'min_confidence' => $request->filled('min_confidence') ? (float) $request->input('min_confidence') : null,
            'create_codes' => $request->has('create_codes') ? $request->boolean('create_codes') : null,
        ];

        if ($request->boolean('wait') || !config('services.openai.use_queue', false)) {
            try {
                GenerateEstimateFromTakeoff::dispatchSync($project, $user, $options);
            } catch (Throwable $e) {
                $this->response_data['data'] = ['takeoff' => $this->presentProject($project->fresh())];
                return $this->fail('Estimate could not be generated: ' . $e->getMessage(), self::HTTP_UNPROCESSABLE_ENTITY);
            }

            $project->refresh();
            $this->response_data['status'] = true;
            $this->response_data['message'] = 'Estimate generated from the drawing.';
            $this->response_data['data'] = $this->generatedEstimatePayload($project, $user);
            return $this->sendJsonResponse(self::HTTP_CREATED);
        }

        GenerateEstimateFromTakeoff::dispatch($project, $user, $options);

        $this->response_data['status'] = true;
        $this->response_data['message'] = 'Drawing received. The estimate is being generated in the background.';
        $this->response_data['data'] = [
            'takeoff' => $this->presentProject($project),
            'poll_url' => url('/api/takeoff/' . $project->id),
        ];
        return $this->sendJsonResponse(self::HTTP_ACCEPTED);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $project = $this->ownedProject($request, $id);
        if (!$project) {
            return $this->fail('Takeoff not found.', self::HTTP_NOT_FOUND);
        }

        $data = ['takeoff' => $this->presentProject($project)];
        if ($project->estimate_id) {
            $data = array_merge($data, $this->generatedEstimatePayload($project, $request->user()));
        }

        // A background job that failed (OpenAI error, no credits, timeout...) is reported as an
        // error response so the polling client can stop and show the message right away.
        if ($project->status === TakeoffProject::STATUS_FAILED) {
            $this->response_data['data'] = $data;
            return $this->fail($project->error_message ?: 'AI analysis failed.', self::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->response_data['status'] = true;
        $this->response_data['data'] = $data;
        return $this->sendJsonResponse();
    }

    public function process(Request $request, $id): JsonResponse
    {
        $project = $this->ownedProject($request, $id);
        if (!$project) {
            return $this->fail('Takeoff not found.', self::HTTP_NOT_FOUND);
        }
        if ($project->status === TakeoffProject::STATUS_PROCESSING) {
            return $this->fail('This takeoff is already being processed.');
        }

        $error = $this->runAnalysis($project);
        $project->refresh();

        $this->response_data['data'] = ['takeoff' => $this->presentProject($project)];
        if ($error !== null) {
            return $this->fail('AI analysis failed: ' . $error, self::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->response_data['status'] = true;
        $this->response_data['message'] = config('services.openai.use_queue', false)
            ? 'AI analysis queued.'
            : 'AI analysis completed.';
        return $this->sendJsonResponse();
    }

    public function destroy(Request $request, $id): JsonResponse
    {
        $project = $this->ownedProject($request, $id);
        if (!$project) {
            return $this->fail('Takeoff not found.', self::HTTP_NOT_FOUND);
        }

        $project->delete();

        $this->response_data['status'] = true;
        $this->response_data['message'] = 'Takeoff deleted.';
        return $this->sendJsonResponse();
    }

    public function file(Request $request, $id)
    {
        $project = $this->ownedProject($request, $id);
        if (!$project) {
            return $this->fail('Takeoff not found.', self::HTTP_NOT_FOUND);
        }

        $disk = Storage::disk(config('services.openai.takeoff_disk', 'local'));
        if (!$disk->exists($project->file_path)) {
            return $this->fail('File not found.', self::HTTP_NOT_FOUND);
        }

        return $disk->response($project->file_path, $project->original_name, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    // ------------------------------------------------------------------
    // Items
    // ------------------------------------------------------------------

    public function items(Request $request, $id): JsonResponse
    {
        $project = $this->ownedProject($request, $id);
        if (!$project) {
            return $this->fail('Takeoff not found.', self::HTTP_NOT_FOUND);
        }

        $items = $project->items()
            ->with(['code.ProductGroup'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('trade'), fn ($q) => $q->where('trade', $request->input('trade')))
            ->orderBy('trade')
            ->orderBy('id')
            ->get();

        // The item list is for the review grid: the geometry, sheet conflicts and consensus notes
        // are left out here (GET /takeoff/{id} still carries them).
        $takeoff = $this->presentProject($project);
        unset($takeoff['geometry'], $takeoff['conflicts'], $takeoff['warnings'] ,$takeoff['consensus_notes']);

        $this->response_data['status'] = true;
        $this->response_data['data'] = [
            'takeoff' => $takeoff,
            'items' => $items,
            'trades' => $items->pluck('trade')->filter()->unique()->values(),
        ];
        return $this->sendJsonResponse();
    }

    public function storeItem(Request $request, $id): JsonResponse
    {
        $project = $this->ownedProject($request, $id);
        if (!$project) {
            return $this->fail('Takeoff not found.', self::HTTP_NOT_FOUND);
        }

        $validator = Validator::make($request->all(), $this->itemRules(true));
        if ($validator->fails()) {
            return $this->validationFail($validator);
        }

        $code = null;
        if ($request->filled('code_id')) {
            $code = $this->ownedCode($request, (int) $request->input('code_id'));
            if (!$code) {
                return $this->fail('Code not found.', self::HTTP_NOT_FOUND);
            }
        }

        $item = $project->items()->create(array_merge($this->itemAttributes($request, $code), [
            'confidence' => 1,
            'status' => TakeoffItem::STATUS_APPROVED,
            'source' => 'manual',
            'match_method' => $code ? 'manual' : null,
            'approved_by' => $request->user()->id,
            'approved_at' => Carbon::now(),
        ]));

        $this->response_data['status'] = true;
        $this->response_data['message'] = 'Item added.';
        $this->response_data['data'] = ['item' => $item->load('code.ProductGroup')];
        return $this->sendJsonResponse(self::HTTP_CREATED);
    }

    public function updateItem(Request $request, $id, $itemId): JsonResponse
    {
        [$project, $item, $error] = $this->ownedItem($request, $id, $itemId);
        if ($error) {
            return $error;
        }
        if ($item->status === TakeoffItem::STATUS_TRANSFERRED) {
            return $this->fail('This item has already been transferred to the estimate. Edit it on the estimate sheet.');
        }

        $validator = Validator::make($request->all(), $this->itemRules(false));
        if ($validator->fails()) {
            return $this->validationFail($validator);
        }

        $code = null;
        if ($request->filled('code_id')) {
            $code = $this->ownedCode($request, (int) $request->input('code_id'));
            if (!$code) {
                return $this->fail('Code not found.', self::HTTP_NOT_FOUND);
            }
        }

        $attributes = $this->itemAttributes($request, $code);
        if ($request->has('code_id')) {
            $attributes['code_id'] = $code ? $code->id : null;
            $attributes['match_method'] = $code ? 'manual' : null;
        }

        $item->fill($attributes)->save();

        $this->response_data['status'] = true;
        $this->response_data['message'] = 'Item updated.';
        $this->response_data['data'] = ['item' => $item->fresh()->load('code.ProductGroup')];
        return $this->sendJsonResponse();
    }

    public function approveItem(Request $request, $id, $itemId): JsonResponse
    {
        return $this->setItemStatus($request, $id, $itemId, TakeoffItem::STATUS_APPROVED);
    }

    public function rejectItem(Request $request, $id, $itemId): JsonResponse
    {
        return $this->setItemStatus($request, $id, $itemId, TakeoffItem::STATUS_REJECTED);
    }

    /**
     * DELETE /takeoff/{id}/items/{item}: removes one row from the review list (the trash icon).
     * A transferred item already lives on the estimate as a sheet row and cannot be deleted here.
     */
    public function destroyItem(Request $request, $id, $itemId): JsonResponse
    {
        [$project, $item, $error] = $this->ownedItem($request, $id, $itemId);
        if ($error) {
            return $error;
        }
        if ($item->status === TakeoffItem::STATUS_TRANSFERRED) {
            return $this->fail('This item has already been transferred to the estimate. Remove it from the estimate instead.');
        }

        $item->delete();

        $this->response_data['status'] = true;
        $this->response_data['message'] = 'Item deleted.';
        $this->response_data['data'] = ['deleted_id' => (int) $itemId, 'counts' => $project->fresh()->item_counts];
        return $this->sendJsonResponse();
    }

    /**
     * DELETE /takeoff/{id}/items with item_ids[]: removes several rows at once. Transferred
     * items are skipped and reported, everything else in the list is deleted.
     */
    public function destroyItems(Request $request, $id): JsonResponse
    {
        $project = $this->ownedProject($request, $id);
        if (!$project) {
            return $this->fail('Takeoff not found.', self::HTTP_NOT_FOUND);
        }

        $validator = Validator::make($request->all(), [
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['integer'],
        ]);
        if ($validator->fails()) {
            return $this->validationFail($validator);
        }

        $ids = array_values(array_unique(array_map('intval', $request->input('item_ids'))));
        $items = $project->items()->whereIn('id', $ids)->get();

        $deleted = [];
        $skippedTransferred = [];
        foreach ($items as $item) {
            if ($item->status === TakeoffItem::STATUS_TRANSFERRED) {
                $skippedTransferred[] = $item->id;
                continue;
            }
            $item->delete();
            $deleted[] = $item->id;
        }
        $notFound = array_values(array_diff($ids, $items->pluck('id')->map(fn ($v) => (int) $v)->all()));

        $this->response_data['status'] = true;
        $this->response_data['message'] = count($deleted) . ' item(s) deleted.';
        $this->response_data['data'] = [
            'deleted_ids' => $deleted,
            'skipped_transferred' => $skippedTransferred,
            'not_found' => $notFound,
            'counts' => $project->fresh()->item_counts,
        ];
        return $this->sendJsonResponse();
    }

    public function bulkItems(Request $request, $id): JsonResponse
    {
        $project = $this->ownedProject($request, $id);
        if (!$project) {
            return $this->fail('Takeoff not found.', self::HTTP_NOT_FOUND);
        }

        $validator = Validator::make($request->all(), [
            'action' => ['required', Rule::in(['approve', 'reject', 'pending'])],
            'item_ids' => ['nullable', 'array'],
            'item_ids.*' => ['integer'],
            'min_confidence' => ['nullable', 'numeric', 'min:0', 'max:1'],
        ]);
        if ($validator->fails()) {
            return $this->validationFail($validator);
        }

        $status = [
            'approve' => TakeoffItem::STATUS_APPROVED,
            'reject' => TakeoffItem::STATUS_REJECTED,
            'pending' => TakeoffItem::STATUS_PENDING,
        ][$request->input('action')];

        $query = $project->items()->where('status', '!=', TakeoffItem::STATUS_TRANSFERRED);
        if ($request->filled('item_ids')) {
            $itemIds = array_values(array_unique(array_map('intval', $request->input('item_ids'))));
            $query->whereIn('id', $itemIds);

            // Every requested id must be an item on this takeoff that has not been transferred yet.
            $editable = (clone $query)->pluck('id');
            $rejected = collect($itemIds)->diff($editable)->values();
            if ($rejected->isNotEmpty()) {
                $message = 'Item(s) not found on this takeoff or already transferred: ' . $rejected->implode(', ');
                $this->response_data['errors'] = ['item_ids' => [$message]];
                return $this->fail($message, self::HTTP_UNPROCESSABLE_ENTITY);
            }
        }
        if ($request->filled('min_confidence')) {
            $query->where('confidence', '>=', (float) $request->input('min_confidence'));
        }

        $matched = (clone $query)->count();
        if ($matched === 0) {
            return $this->fail('No items to update: nothing matches the given filters, or all items are already transferred.', self::HTTP_UNPROCESSABLE_ENTITY);
        }

        $updated = $query->update([
            'status' => $status,
            'approved_by' => $status === TakeoffItem::STATUS_APPROVED ? $request->user()->id : null,
            'approved_at' => $status === TakeoffItem::STATUS_APPROVED ? Carbon::now() : null,
        ]);

        $this->response_data['status'] = true;
        $this->response_data['message'] = $updated . ' item(s) updated.';
        $this->response_data['data'] = ['updated' => $updated, 'matched' => $matched, 'counts' => $project->item_counts];
        return $this->sendJsonResponse();
    }

    /**
     * "Review quantities" screen: save the adjusted quantity (and optionally unit)
     * for many items in one call. Transferred items are skipped, not failed.
     *
     * Body: items[] = [{ id, quantity, unit? }, ...]
     */
    public function updateQuantities(Request $request, $id): JsonResponse
    {
        $project = $this->ownedProject($request, $id);
        if (!$project) {
            return $this->fail('Takeoff not found.', self::HTTP_NOT_FOUND);
        }

        $validator = Validator::make($request->all(), [
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'min:0'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
        ]);
        if ($validator->fails()) {
            return $this->validationFail($validator);
        }

        $payload = collect($request->input('items'))->keyBy('id');
        $items = $project->items()->whereIn('id', $payload->keys())->get()->keyBy('id');

        $missing = $payload->keys()->diff($items->keys())->values();
        if ($missing->isNotEmpty()) {
            return $this->fail('Item(s) not found on this takeoff: ' . $missing->implode(', '), self::HTTP_NOT_FOUND);
        }

        $updated = 0;
        $skipped = [];
        DB::transaction(function () use ($items, $payload, &$updated, &$skipped) {
            foreach ($items as $item) {
                if ($item->status === TakeoffItem::STATUS_TRANSFERRED) {
                    $skipped[] = $item->id;
                    continue;
                }
                $row = $payload->get($item->id);
                $item->quantity = (float) $row['quantity'];
                if (!empty($row['unit'])) {
                    $item->unit = TakeoffCodeMatcher::canonicalUnit($row['unit']) ?? strtoupper(trim($row['unit']));
                }
                if ($item->isDirty()) {
                    $item->save();
                    $updated++;
                }
            }
        });

        $this->response_data['status'] = true;
        $this->response_data['message'] = $updated . ' quantity(ies) updated.';
        $this->response_data['data'] = [
            'updated' => $updated,
            'skipped_transferred' => $skipped,
            'items' => $project->items()->with('code.ProductGroup')->whereIn('id', $payload->keys())->orderBy('id')->get(),
            'counts' => $project->fresh()->item_counts,
        ];
        return $this->sendJsonResponse();
    }

    // ------------------------------------------------------------------
    // Transfer to estimate
    // ------------------------------------------------------------------

    public function transfer(Request $request, $id): JsonResponse
    {
        $project = $this->ownedProject($request, $id);
        if (!$project) {
            return $this->fail('Takeoff not found.', self::HTTP_NOT_FOUND);
        }

        $validator = Validator::make($request->all(), [
            'estimate_id' => ['nullable', 'integer'],
            'item_ids' => ['nullable', 'array'],
            'item_ids.*' => ['integer'],
            // Result screen rows: edited quantity / unit / code sent together with the transfer.
            'items' => ['nullable', 'array'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.code_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'integer'],
            'estimate_scope' => ['nullable', 'string'],
            // 1 = create a code (AI market prices) for every selected item with no price-book code;
            // the default (TAKEOFF_CREATE_CODES) sends those items back to pending (transfer.unmatched).
            'create_codes' => ['nullable', 'boolean'],
        ]);
        if ($validator->fails()) {
            return $this->validationFail($validator);
        }

        $user = $request->user();

        // Check the items before touching the estimate so a failed request never creates an empty estimate.
        $edits = $request->filled('items') ? collect($request->input('items'))->keyBy(fn ($row) => (int) $row['id']) : collect();
        $itemIds = $request->filled('item_ids') ? array_map('intval', $request->input('item_ids')) : [];
        $itemIds = array_values(array_unique(array_merge($itemIds, $edits->keys()->all())));
        $itemIds = $itemIds ? $itemIds : null;
        $selected = collect();
        $codes = [];
        $autoApproved = 0;
        $edited = 0;

        if ($itemIds !== null) {
            // Explicit item_ids / items are treated as the user's selection: any pending/rejected row
            // in the list is approved on the spot so a single call can edit, pick and transfer items.
            $selected = $project->items()->whereIn('id', $itemIds)->get();

            $notFound = collect($itemIds)->diff($selected->pluck('id'))->values();
            if ($notFound->isNotEmpty()) {
                $this->response_data['errors'] = ['item_ids' => ['Item(s) not found on this takeoff: ' . $notFound->implode(', ')]];
                return $this->fail('Item(s) not found on this takeoff: ' . $notFound->implode(', '), self::HTTP_UNPROCESSABLE_ENTITY);
            }

            $alreadyTransferred = $selected->where('status', TakeoffItem::STATUS_TRANSFERRED)->pluck('id')->values();
            if ($alreadyTransferred->isNotEmpty()) {
                $this->response_data['errors'] = ['item_ids' => ['Item(s) already transferred to the estimate: ' . $alreadyTransferred->implode(', ')]];
                return $this->fail('Item(s) already transferred to the estimate: ' . $alreadyTransferred->implode(', '), self::HTTP_UNPROCESSABLE_ENTITY);
            }

            // Resolve the codes picked on the result screen (read-only; nothing is written until
            // the estimate has been resolved too, so a 404 below leaves the items untouched).
            foreach ($edits as $itemId => $row) {
                if (!empty($row['code_id'])) {
                    $code = $this->ownedCode($request, (int) $row['code_id']);
                    if (!$code) {
                        $this->response_data['errors'] = ['items' => ['Code ' . $row['code_id'] . ' not found for item ' . $itemId . '.']];
                        return $this->fail('Code ' . $row['code_id'] . ' not found for item ' . $itemId . '.', self::HTTP_NOT_FOUND);
                    }
                    $codes[$itemId] = $code;
                }
            }
        } elseif (!$project->items()->where('status', TakeoffItem::STATUS_APPROVED)->exists()) {
            return $this->fail('There are no approved items to transfer.', self::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Resolve the target estimate (or what a new one needs) before any write.
        $estimateId = $request->input('estimate_id') ?: $project->estimate_id;
        $estimate = null;
        $customer = null;

        if ($estimateId) {
            $estimate = $this->ownedEstimate($request, (int) $estimateId);
            if (!$estimate) {
                return $this->fail('Estimate not found.', self::HTTP_NOT_FOUND);
            }
        } else {
            // customer_id is optional: without it the customer is found or created from the owner
            // block the AI read off the drawing, exactly as /generate-estimate does.
            if ($request->filled('customer_id')) {
                $customer = $this->ownedCustomer($request, (int) $request->input('customer_id'));
                if (!$customer) {
                    return $this->fail('Customer not found. Omit customer_id to use the customer read from the drawing.');
                }
            }
            if (!EstimateType::find($request->input('type'))) {
                return $this->fail('A valid estimate type is required to create a new estimate.', self::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        // All writes happen together: item edits, auto-approval, estimate creation and the transfer
        // itself either all land or none do.
        try {
            $result = DB::transaction(function () use ($request, $project, $user, $selected, $edits, $codes, $itemIds, &$estimate, $customer, &$autoApproved, &$edited) {
                // Apply the quantity / unit / code edits from the result screen before anything is
                // approved or transferred, so the estimate sheet is built from the reviewed values.
                foreach ($selected as $item) {
                    $row = $edits->get($item->id);
                    if (!$row) {
                        continue;
                    }
                    if (isset($row['quantity']) && $row['quantity'] !== '') {
                        $item->quantity = (float) $row['quantity'];
                    }
                    if (!empty($row['unit'])) {
                        $item->unit = TakeoffCodeMatcher::canonicalUnit($row['unit']) ?? strtoupper(trim($row['unit']));
                    }
                    if (isset($codes[$item->id]) && (int) $item->code_id !== (int) $codes[$item->id]->id) {
                        $item->code_id = $codes[$item->id]->id;
                        $item->code_generated = false;
                        $item->match_method = 'manual';
                    }
                    if ($item->isDirty()) {
                        $item->save();
                        $edited++;
                    }
                }

                $toApprove = $selected->where('status', '!=', TakeoffItem::STATUS_APPROVED);
                if ($toApprove->isNotEmpty()) {
                    $autoApproved = $project->items()->whereIn('id', $toApprove->pluck('id'))->update([
                        'status' => TakeoffItem::STATUS_APPROVED,
                        'approved_by' => $user->id,
                        'approved_at' => Carbon::now(),
                    ]);
                }

                if (!$estimate) {
                    $customer = $customer ?: $this->generator->customerFromDrawing($user, $project);
                    $estimate = $this->createEstimate(
                        $request,
                        (int) $customer->id,
                        (int) $request->input('type'),
                        $request->input('estimate_scope') ?: ($project->summary ?: $project->name)
                    );
                }

                return $this->transferService->transfer(
                    $project,
                    $estimate,
                    $user,
                    $itemIds,
                    $request->has('create_codes') ? $request->boolean('create_codes') : null
                );
            });
        } catch (Throwable $e) {
            return $this->fail('Transfer failed: ' . $e->getMessage());
        }

        $project->refresh();
        $result['auto_approved'] = $autoApproved;
        $result['edited'] = $edited;

        $message = $result['transferred'] . ' item(s) transferred to estimate ' . $estimate->key . '.';
        if (!empty($result['unmatched_count'])) {
            $message .= ' ' . $result['unmatched_count'] . ' item(s) have no price-book code and were held: pick a code for each (items[].code_id) or leave them out.';
        }

        $this->response_data['status'] = true;
        $this->response_data['message'] = $message;
        $this->response_data['data'] = [
            'takeoff' => $this->presentProject($project),
            'transfer' => $result,
            'estimate' => $estimate->fresh(),
            'estimate_detail' => $this->estimateService->getDetail($estimate->fresh(), $user),
        ];
        return $this->sendJsonResponse();
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Runs the analysis job. Returns an error message on failure, null on success.
     */
    protected function runAnalysis(TakeoffProject $project): ?string
    {
        try {
            if (config('services.openai.use_queue', false)) {
                $project->forceFill(['status' => TakeoffProject::STATUS_PROCESSING, 'progress' => 1, 'error_message' => null])->save();
                ProcessTakeoffProject::dispatch($project);
            } else {
                ProcessTakeoffProject::dispatchSync($project);
            }
            return null;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    protected function createEstimate(Request $request, int $customerId, int $type, string $scope): Estimate
    {
        return $this->generator->createEstimate($request->user(), $customerId, $type, $scope);
    }

    /**
     * Estimate + totals + sheets for a takeoff whose estimate has been generated.
     */
    protected function generatedEstimatePayload(TakeoffProject $project, User $user): array
    {
        $estimate = Estimate::with(['customer', 'estimateType'])->find($project->estimate_id);
        if (!$estimate) {
            return ['takeoff' => $this->presentProject($project)];
        }

        return [
            'takeoff' => $this->presentProject($project),
            'estimate' => $estimate,
            'estimate_detail' => $this->estimateService->getDetail($estimate, $user),
            'sheets' => $estimate->sheet()->with('code.ProductGroup')->get(),
            // Lines the generator did NOT price into the estimate: allowances / low-confidence items
            // and items with no price-book code. The contractor adds them through /transfer.
            'held_items' => $project->items()
                ->where('status', TakeoffItem::STATUS_PENDING)
                ->with('code')
                ->orderBy('trade')
                ->orderBy('id')
                ->get(),
        ];
    }

    protected function setItemStatus(Request $request, $id, $itemId, string $status): JsonResponse
    {
        [$project, $item, $error] = $this->ownedItem($request, $id, $itemId);
        if ($error) {
            return $error;
        }
        if ($item->status === TakeoffItem::STATUS_TRANSFERRED) {
            return $this->fail('This item has already been transferred to the estimate.');
        }

        $item->status = $status;
        $item->approved_by = $status === TakeoffItem::STATUS_APPROVED ? $request->user()->id : null;
        $item->approved_at = $status === TakeoffItem::STATUS_APPROVED ? Carbon::now() : null;
        $item->save();

        $this->response_data['status'] = true;
        $this->response_data['message'] = 'Item ' . $status . '.';
        $this->response_data['data'] = ['item' => $item->load('code.ProductGroup'), 'counts' => $project->item_counts];
        return $this->sendJsonResponse();
    }

    protected function itemRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'description' => [$required, 'string', 'max:500'],
            'quantity' => [$required, 'numeric', 'min:0'],
            'unit' => [$required, 'string', 'max:30'],
            'measurement_type' => ['nullable', Rule::in(TakeoffItem::MEASUREMENT_TYPES)],
            'trade' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:150'],
            'page_number' => ['nullable', 'integer', 'min:1'],
            'source_note' => ['nullable', 'string'],
            'derivation' => ['nullable', 'string', 'max:500'],
            'is_assumption' => ['nullable', 'boolean'],
            'code_id' => ['nullable', 'integer'],
            'suggested_code_name' => ['nullable', 'string', 'max:150'],
            'suggested_product_group' => ['nullable', 'string', 'max:150'],
            'suggested_labor_cost' => ['nullable', 'numeric', 'min:0'],
            'suggested_material_cost' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    protected function itemAttributes(Request $request, ?Code $code): array
    {
        $attributes = $request->only([
            'description', 'quantity', 'unit', 'measurement_type', 'trade', 'category',
            'page_number', 'source_note', 'derivation', 'is_assumption',
            'suggested_code_name', 'suggested_product_group',
            'suggested_labor_cost', 'suggested_material_cost',
        ]);

        if (isset($attributes['unit'])) {
            $attributes['unit'] = TakeoffCodeMatcher::canonicalUnit($attributes['unit']) ?? strtoupper(trim($attributes['unit']));
        }
        if ($code) {
            // The estimate sheet will use the code's unit, so keep the item consistent with it.
            $attributes['unit'] = $code->unit_of_measure;
            $attributes['code_id'] = $code->id;
        }

        return $attributes;
    }

    protected function presentProject(TakeoffProject $project): array
    {
        $data = $project->toArray();
        $data['item_counts'] = $project->item_counts;
        $data['file_url'] = url('/api/takeoff/' . $project->id . '/file');
        return $data;
    }

    protected function ownedProject(Request $request, $id): ?TakeoffProject
    {
        return TakeoffProject::where('id', $id)
            ->where('company_id', $request->user()->company_id)
            ->first();
    }

    protected function ownedEstimate(Request $request, int $id): ?Estimate
    {
        return Estimate::where('id', $id)
            ->where('company_id', $request->user()->company_id)
            ->first();
    }

    protected function ownedCustomer(Request $request, int $id): ?Customer
    {
        return $this->generator->ownedCustomer($request->user(), $id);
    }

    protected function ownedCode(Request $request, int $id): ?Code
    {
        return Code::where('id', $id)
            ->where('company_id', $request->user()->company_id)
            ->whereNull('codes.deleted_at')
            ->first();
    }

    /**
     * @return array{0: TakeoffProject|null, 1: TakeoffItem|null, 2: JsonResponse|null}
     */
    protected function ownedItem(Request $request, $id, $itemId): array
    {
        $project = $this->ownedProject($request, $id);
        if (!$project) {
            return [null, null, $this->fail('Takeoff not found.', self::HTTP_NOT_FOUND)];
        }
        $item = $project->items()->where('id', $itemId)->first();
        if (!$item) {
            return [$project, null, $this->fail('Item not found.', self::HTTP_NOT_FOUND)];
        }
        return [$project, $item, null];
    }

    protected function fail(string $message, int $httpCode = self::HTTP_OK): JsonResponse
    {
        $this->response_data['status'] = false;
        $this->response_data['message'] = $message;
        return $this->sendJsonResponse($httpCode);
    }

    protected function validationFail(\Illuminate\Contracts\Validation\Validator $validator): JsonResponse
    {
        $this->response_data['status'] = false;
        $this->response_data['message'] = $validator->errors()->first();
        $this->response_data['errors'] = $validator->errors()->toArray();
        return $this->sendJsonResponse(self::HTTP_UNPROCESSABLE_ENTITY);
    }
}
