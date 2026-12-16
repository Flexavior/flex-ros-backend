<?php

namespace App\Domain\Crm;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeadReopenService
{
    public const STEWARD_ROLES = [
        Role::SENIOR_STAFF,
        Role::SUPERVISOR,
        Role::SENIOR_MANAGEMENT,
        Role::CEO,
        Role::ADMIN,
    ];

    public function __construct(
        protected LeadPipelineSyncService $pipelineSync,
        protected LeadPicklistService $picklists,
    ) {
    }

    public function userMayReopen(User $user): bool
    {
        return $user->hasAnyRole(self::STEWARD_ROLES);
    }

    public function isReopenable(Lead $lead): bool
    {
        if ($lead->status === Lead::STATUS_CONVERTED || $lead->customer_id) {
            return true;
        }

        return Customer::query()->where('lead_id', $lead->id)->exists();
    }

    public function resolveLinkedCustomer(Lead $lead): ?Customer
    {
        if ($lead->customer_id) {
            return Customer::query()->find($lead->customer_id);
        }

        return Customer::query()->where('lead_id', $lead->id)->first();
    }

    public function customerIsPhantom(Customer $customer): bool
    {
        if ($customer->agreements()->exists()) {
            return false;
        }
        if ($customer->customerProducts()->exists()) {
            return false;
        }
        if ($customer->launchPlans()->exists()) {
            return false;
        }

        return true;
    }

    /**
     * @return array{lead: Lead, customer: ?Customer, customer_soft_deleted: bool}
     */
    public function reopen(
        Lead $lead,
        User $actor,
        string $reason,
        string $currentStage,
        bool $softDeletePhantomCustomer = false,
    ): array {
        abort_unless($this->userMayReopen($actor), 403, 'Your role cannot reopen leads to the pipeline.');

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => ['A reason is required to reopen this lead.']]);
        }

        abort_unless($this->isReopenable($lead), 422, 'This lead is not linked to a customer and is not converted.');

        $allowedStages = $this->picklists->all()['current_stage'] ?? [];
        if (!in_array($currentStage, $allowedStages, true)) {
            throw ValidationException::withMessages([
                'current_stage' => ['Invalid pipeline stage for reopen.'],
            ]);
        }
        if (strcasecmp($currentStage, 'Won') === 0) {
            throw ValidationException::withMessages([
                'current_stage' => ['Cannot reopen a lead to Won. Choose an open pipeline stage or Lost.'],
            ]);
        }

        $customer = $this->resolveLinkedCustomer($lead);
        $priorStatus = (string) $lead->status;
        $priorStage = $lead->current_stage;

        return DB::transaction(function () use (
            $lead,
            $actor,
            $reason,
            $currentStage,
            $softDeletePhantomCustomer,
            $customer,
            $priorStatus,
            $priorStage,
        ) {
            $customerSoftDeleted = false;

            $payload = [
                'current_stage' => $currentStage,
                'customer_id' => null,
            ];
            $this->pipelineSync->syncWritableAttributes($payload);

            $lead->fill($payload);
            $lead->save();

            if ($customer) {
                $customer->lead_id = null;
                $customer->save();

                if ($softDeletePhantomCustomer) {
                    if (!$this->customerIsPhantom($customer)) {
                        throw ValidationException::withMessages([
                            'soft_delete_customer' => [
                                'Customer has products, agreements, or launch plans — retain the customer record and unlink only.',
                            ],
                        ]);
                    }
                    $customer->delete();
                    $customerSoftDeleted = true;
                }
            }

            DB::table('lead_reopen_audits')->insert([
                'lead_id' => $lead->id,
                'user_id' => $actor->id,
                'customer_id' => $customer && !$customerSoftDeleted ? $customer->id : null,
                'customer_client_id' => $customer?->client_id,
                'prior_lead_status' => $priorStatus,
                'prior_lead_stage' => $priorStage,
                'new_lead_status' => $lead->status,
                'new_lead_stage' => $lead->current_stage,
                'customer_soft_deleted' => $customerSoftDeleted,
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [
                'lead' => $lead->fresh(['owner:id,name', 'customer:id,client_id,name']),
                'customer' => $customerSoftDeleted ? null : $customer?->fresh(),
                'customer_soft_deleted' => $customerSoftDeleted,
            ];
        });
    }
}