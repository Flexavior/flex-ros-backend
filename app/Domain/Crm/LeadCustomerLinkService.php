<?php

namespace App\Domain\Crm;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeadCustomerLinkService
{
    public function __construct(
        protected ScopeService $scopeService,
        protected LeadReopenService $reopen,
    ) {
    }

    public function resolveCustomer(?int $customerId, ?string $clientId): Customer
    {
        $clientId = trim((string) $clientId);
        if ($customerId) {
            $customer = Customer::query()->find($customerId);
        } elseif ($clientId !== '') {
            $customer = Customer::query()->where('client_id', $clientId)->first();
        } else {
            $customer = null;
        }

        if (!$customer) {
            throw ValidationException::withMessages([
                'client_id' => ['No customer found for that Client ID.'],
            ]);
        }

        return $customer;
    }

    public function userMayLink(User $user, Lead $lead, Customer $customer): bool
    {
        if (!$this->scopeService->canAccessLead($user, $lead)) {
            return false;
        }

        // Exact Client ID link is allowed for anyone who can work the lead
        // (import rows are often owned by admin). Contract view uses linked-lead scope.
        return true;
    }

    /**
     * Attach an open lead to an existing customer. Does not convert the lead.
     */
    public function link(Lead $lead, Customer $customer, User $actor): Lead
    {
        if ($lead->status === Lead::STATUS_CONVERTED) {
            throw ValidationException::withMessages([
                'lead' => ['This lead is already converted.'],
            ]);
        }

        if ($lead->status === Lead::STATUS_LOST) {
            throw ValidationException::withMessages([
                'lead' => ['A lost lead cannot be linked. Reopen the pipeline first.'],
            ]);
        }

        if (!$lead->convert_eligible) {
            throw ValidationException::withMessages([
                'lead' => ['Link unlocks at Qualified stage or later.'],
            ]);
        }

        abort_unless($this->userMayLink($actor, $lead, $customer), 403, 'You cannot link this customer.');

        $this->assertCustomerAvailable($lead, $customer);

        return DB::transaction(function () use ($lead, $customer) {
            $previous = $this->reopen->resolveLinkedCustomer($lead);
            if ($previous && $previous->id !== $customer->id) {
                $previous->lead_id = null;
                $previous->save();
            }

            $customer->lead_id = $lead->id;
            if (!$customer->owner_id && $lead->owner_id) {
                $customer->owner_id = $lead->owner_id;
            }
            $customer->save();

            $lead->customer_id = $customer->id;
            $lead->save();

            return $lead->fresh(['customer:id,client_id,name']);
        });
    }

    public function assertCustomerAvailable(Lead $lead, Customer $customer): void
    {
        if ($customer->lead_id && (int) $customer->lead_id !== (int) $lead->id) {
            $other = Lead::query()->find($customer->lead_id);
            if ($other && $other->status !== Lead::STATUS_LOST) {
                throw ValidationException::withMessages([
                    'client_id' => ['That customer is already linked to another open lead.'],
                ]);
            }
        }

        $otherLead = Lead::query()
            ->where('customer_id', $customer->id)
            ->where('id', '!=', $lead->id)
            ->where('status', '!=', Lead::STATUS_LOST)
            ->first();

        if ($otherLead) {
            throw ValidationException::withMessages([
                'client_id' => ['That customer is already linked to another open lead.'],
            ]);
        }
    }
}
