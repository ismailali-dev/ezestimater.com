<?php

namespace App\Services\Takeoff;

use App\Models\Customer;
use App\Models\Estimate;
use App\Models\EstimateType;
use App\Models\TakeoffItem;
use App\Models\TakeoffProject;
use App\Models\User;
use Carbon\Carbon;
use RuntimeException;

/**
 * Turns an analyzed takeoff into a brand-new estimate in one go:
 * approve the extracted items that reach the confidence threshold, resolve/create the customer,
 * create the estimate, then transfer the items.
 *
 * Allowances and budget lines (is_assumption, confidence capped at 0.4) stay below the default
 * threshold and are held for review instead of being priced into the bid; so are lines with no
 * price-book code unless code creation is on. Both are reported in the transfer result.
 */
class TakeoffEstimateGenerator
{
    protected TakeoffTransferService $transferService;

    public function __construct(TakeoffTransferService $transferService)
    {
        $this->transferService = $transferService;
    }

    /**
     * @param array{customer_id?: int|null, type?: int|null, estimate_scope?: string|null, min_confidence?: float|null, create_codes?: bool|null} $options
     * @return array{estimate: Estimate, transfer: array}
     */
    public function generate(TakeoffProject $project, User $user, array $options = []): array
    {
        $total = $project->items()->count();
        if ($total === 0) {
            throw new RuntimeException('No work items could be extracted from this drawing.');
        }

        $type = (int) ($options['type'] ?? 1) ?: 1;
        if (!EstimateType::find($type)) {
            throw new RuntimeException('Invalid estimate type.');
        }

        $minConfidence = $this->minConfidence($options);

        $project->items()
            ->where('status', TakeoffItem::STATUS_PENDING)
            ->where('confidence', '>=', $minConfidence)
            ->update([
                'status' => TakeoffItem::STATUS_APPROVED,
                'approved_by' => $user->id,
                'approved_at' => Carbon::now(),
            ]);

        if ($project->items()->where('status', TakeoffItem::STATUS_APPROVED)->doesntExist()) {
            throw new RuntimeException(sprintf(
                'None of the %d extracted items reached the confidence threshold of %s. Review the takeoff items and transfer them by hand.',
                $total,
                rtrim(rtrim(number_format($minConfidence, 2, '.', ''), '0'), '.')
            ));
        }

        $customer = null;
        if (!empty($options['customer_id'])) {
            $customer = $this->ownedCustomer($user, (int) $options['customer_id']);
            if (!$customer) {
                throw new RuntimeException('Customer not found.');
            }
        }
        $customer = $customer ?: $this->customerFromDrawing($user, $project);

        $estimate = $this->createEstimate(
            $user,
            (int) $customer->id,
            $type,
            trim((string) ($options['estimate_scope'] ?? '')) ?: ($project->summary ?: $project->name)
        );

        $createCodes = array_key_exists('create_codes', $options) && $options['create_codes'] !== null
            ? (bool) $options['create_codes']
            : null;

        $transfer = $this->transferService->transfer($project, $estimate, $user, null, $createCodes);
        $transfer['min_confidence'] = $minConfidence;
        $transfer['held_for_review'] = $project->items()->where('status', TakeoffItem::STATUS_PENDING)->count();

        return ['estimate' => $estimate->fresh(), 'transfer' => $transfer];
    }

    /** options.min_confidence, else services.openai.auto_apply_min_confidence, clamped to 0..1. */
    public function minConfidence(array $options = []): float
    {
        $value = $options['min_confidence'] ?? null;
        if ($value === null || $value === '' || !is_numeric($value)) {
            $value = config('services.openai.auto_apply_min_confidence', 0.5);
        }

        return max(0.0, min(1.0, (float) $value));
    }

    /**
     * Mirrors EstimateController::create so keys are generated the same way.
     */
    public function createEstimate(User $user, int $customerId, int $type, string $scope): Estimate
    {
        $estimateType = EstimateType::findOrFail($type);

        $estimateCount = Estimate::where('company_id', $user->company_id)
            ->where('key', 'NOT LIKE', '%-%')
            ->count();

        $estimate = new Estimate();
        $estimate->customer_id = $customerId;
        $estimate->user_id = $user->id;
        $estimate->company_id = $user->company_id;
        $estimate->type = $type;
        $estimate->estimate_scope = $scope;
        $estimate->estimate_date_time = Carbon::now();
        $estimate->key = $estimateType->initials . ($estimateCount + 1);
        $estimate->save();

        return $estimate;
    }

    /**
     * Customers are scoped per user, so accept any customer owned by a user of the caller's company.
     */
    public function ownedCustomer(User $user, int $id): ?Customer
    {
        if ($id <= 0) {
            return null;
        }

        return Customer::where('id', $id)
            ->whereIn('user_id', User::withTrashed()->where('company_id', $user->company_id)->select('id'))
            ->first();
    }

    /**
     * Finds or creates a customer for this user from the owner block the AI read off the drawing.
     * Falls back to a placeholder named after the drawing so the estimate can always be created.
     */
    public function customerFromDrawing(User $user, TakeoffProject $project): Customer
    {
        $info = $project->project_info ?: [];

        $ownerName = trim((string) ($info['owner_name'] ?? ''));
        if ($ownerName === '') {
            $ownerName = trim((string) ($info['title'] ?? '')) ?: $project->name;
        }
        $parts = preg_split('/\s+/', $ownerName, 2);
        $firstName = mb_substr($parts[0] ?? $ownerName, 0, 100);
        $lastName = mb_substr($parts[1] ?? '', 0, 100);

        $address = trim((string) ($info['address'] ?? ''));

        $existing = Customer::where('user_id', $user->id)
            ->where('first_name', $firstName)
            ->where('last_name', $lastName)
            ->when($address !== '', fn ($q) => $q->where('address', $address))
            ->first();
        if ($existing) {
            return $existing;
        }

        return Customer::query()->forceCreate([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'phone' => mb_substr(trim((string) ($info['owner_phone'] ?? '')), 0, 30),
            'email' => '',
            'address' => mb_substr($address, 0, 255),
            'city' => mb_substr(trim((string) ($info['city'] ?? '')), 0, 100) ?: '0',
            'state' => mb_substr(trim((string) ($info['state'] ?? '')), 0, 100) ?: null,
            'zip_code' => mb_substr(trim((string) ($info['zip_code'] ?? '')), 0, 20) ?: null,
            'status' => 1,
            'user_id' => $user->id,
            'note' => 'Created automatically from AI takeoff #' . $project->id,
        ]);
    }
}
