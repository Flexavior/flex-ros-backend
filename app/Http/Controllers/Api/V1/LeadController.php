<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Domain\Crm\CrmConfigLimits;
use App\Domain\Crm\CrmListSearch;
use App\Domain\Crm\LeadPipelineSyncService;
use App\Domain\Crm\LeadPicklistService;
use App\Domain\Crm\LeadFormRequirements;
use App\Domain\Crm\LeadReopenService;
use App\Domain\Crm\ScopeService;
use App\Models\CrmFieldDefinition;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class LeadController extends Controller
{
    public function __construct(
        protected ScopeService $scopeService,
        protected LeadPicklistService $picklists,
        protected LeadPipelineSyncService $pipelineSync,
    ) {
    }

    public function index(Request $request)
    {
        $query = Lead::with(['owner:id,name', 'customer:id,client_id,name'])
            ->withQualifyIdleMetrics()
            ->orderByDesc('created_at');

        $query = $this->scopeService->applyLeadScope($query, $request->user());

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($currentStage = $request->query('current_stage')) {
            $query->where('current_stage', $currentStage);
        }
        if ($leadSource = $request->query('lead_source')) {
            $this->picklists->assertFilterValue('lead_source', (string) $leadSource);
            $query->where('lead_source', $leadSource);
        }
        if ($segment = $request->query('customer_segment')) {
            $this->picklists->assertFilterValue('customer_segment', (string) $segment);
            $query->where('customer_segment', $segment);
        }
        if ($orgType = $request->query('organization_type')) {
            $this->picklists->assertFilterValue('organization_type', (string) $orgType);
            $query->where('organization_type', $orgType);
        }
        if ($industry = $request->query('industry')) {
            $this->picklists->assertFilterValue('industry', (string) $industry);
            $query->where('industry', $industry);
        }
        if ($geo = $request->query('geo_location')) {
            $this->picklists->assertFilterValue('geo_location', (string) $geo);
            $query->where('geo_location', $geo);
        }
        if ($request->boolean('stale')) {
            $days = (int) (\App\Models\Setting::get('crm.stale_task_days', 5));
            $query->stale($days);
        }

        $query = CrmListSearch::applyLeadSearch($query, $request->query('q'));

        $perPage = min(
            max($request->integer('per_page', CrmConfigLimits::LIST_PER_PAGE_DEFAULT), 1),
            CrmConfigLimits::LIST_PER_PAGE_MAX
        );
        $page = max(1, min($request->integer('page', 1), CrmConfigLimits::LIST_PAGE_MAX));

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json($paginator->through(fn (Lead $lead) => $this->leadApiResource($lead)));
    }

    public function schema()
    {
        return response()->json([
            'picklists' => $this->picklists->all(),
            'required_fields' => LeadFormRequirements::schemaPayload(),
            'custom_fields' => [
                'lead' => CrmFieldDefinition::where('entity', 'lead')->where('is_active', true)->orderBy('sort_order')->get(),
                'engagement' => CrmFieldDefinition::where('entity', 'engagement')->where('is_active', true)->orderBy('sort_order')->get(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'company' => 'nullable|string|max:255',
            'email' => 'nullable|email',
            'phone' => 'nullable|string|max:50',
            // `source` accepted for SQL reimport/API compat; persisted mirror — prefer lead_source (see LeadFieldCanonical).
            'source' => 'nullable|string|max:50',
            'lead_source' => $this->picklists->requiredRule('lead_source'),
            'product_interest' => $this->picklists->requiredRule('product_interest'),
            'organization_type' => $this->picklists->requiredRule('organization_type'),
            'customer_segment' => $this->picklists->rule('customer_segment'),
            'geo_location' => $this->picklists->rule('geo_location'),
            'industry' => $this->picklists->rule('industry'),
            'contact_role' => $this->picklists->rule('contact_role'),
            'current_stage' => $this->picklists->requiredRule('current_stage'),
            'interest_level' => $this->picklists->rule('interest_level'),
            'buying_timeline' => $this->picklists->rule('buying_timeline'),
            'primary_contact_method' => $this->picklists->rule('contact_method'),
            'last_activity_outcome' => $this->picklists->rule('activity_outcome'),
            'custom_fields' => 'nullable|array',
            'notes' => 'nullable|string|max:'.CrmConfigLimits::NOTES_MAX,
            'owner_id' => 'nullable|exists:users,id',
            'status' => 'nullable|in:new,contacted,qualified,appointment,converted,lost',
            'contacts' => 'nullable|array|max:50',
            'contacts.*.name' => 'nullable|string|max:'.CrmConfigLimits::LEAD_CONTACT_NAME_MAX,
            'contacts.*.role' => 'nullable|string|max:'.CrmConfigLimits::LEAD_CONTACT_ROLE_MAX,
            'contacts.*.email' => 'nullable|email|max:255',
            'contacts.*.phone' => 'nullable|string|max:'.CrmConfigLimits::LEAD_CONTACT_PHONE_MAX,
            'contacts.*.viber_id' => 'nullable|string|max:'.CrmConfigLimits::LEAD_CONTACT_VIBER_ID_MAX,
            'contacts.*.is_primary' => 'nullable|boolean',
        ]);
        $this->validateCustomFieldValues($data['custom_fields'] ?? null, 'lead');
        $data = $this->normalizeLeadWritePayload($data);
        $this->pipelineSync->syncWritableAttributes($data);
        $this->pipelineSync->backfillCustomerSegmentLabels($data);
        $this->pipelineSync->backfillOrganizationType($data);
        $this->applyNewLeadPipelineDefaults($data);
        $this->assertLeadNotWonWithoutCustomer(null, $data);

        // Only supervisors+ can assign to someone else; sales always own their leads
        $user = $request->user();
        if (isset($data['owner_id']) && $data['owner_id'] != $user->id && !$user->canApprove()) {
            unset($data['owner_id']);
        }

        // Default ownership to the creator when no owner was supplied (or assignment was denied)
        $data['owner_id'] ??= $user->id;

        $data['created_by'] = $user->id;

        $contactsPayload = $data['contacts'] ?? null;
        unset($data['contacts']);

        $lead = Lead::create($data);
        $this->syncContacts($lead, $contactsPayload);
        $this->mirrorPrimaryContactToLead($lead);

        $lead = $lead->load(['owner:id,name', 'customer:id,client_id', 'contacts'])->loadCount([
            'engagements as idle_touch_count' => function ($q) {
                $progress = Lead::qualifyProgressOutcomes();
                $q->where(function ($w) use ($progress) {
                    $w->whereNull('activity_outcome')->orWhereNotIn('activity_outcome', $progress);
                });
            },
        ]);
        return response()->json($this->leadApiResource($lead), 201);
    }

    public function show(Request $request, Lead $lead)
    {
        abort_unless($this->scopeService->canAccessLead($request->user(), $lead), 403);

        $lead->load([
            'owner:id,name', 'customer:id,client_id,name',
            'engagements.user:id,name', 'engagements.assignedOwner:id,name', 'appointments.user:id,name', 'contacts',
        ])->loadCount([
            'engagements as idle_touch_count' => function ($q) {
                $progress = Lead::qualifyProgressOutcomes();
                $q->where(function ($w) use ($progress) {
                    $w->whereNull('activity_outcome')->orWhereNotIn('activity_outcome', $progress);
                });
            },
        ]);

        $reopen = app(LeadReopenService::class);
        $linkedForShow = $reopen->resolveLinkedCustomer($lead);
        if ($linkedForShow && !$lead->customer) {
            $lead->setRelation('customer', $linkedForShow);
        }

        $payload = $this->leadApiResource($lead, detail: true);
        $payload['legacy_picklist_warnings'] = $this->picklists->legacyWarningsForLead($lead);

        $payload['can_reopen_steward'] = $reopen->userMayReopen($request->user())
            && $reopen->isReopenable($lead);
        $linked = $reopen->resolveLinkedCustomer($lead);
        $payload['reopen_linked_customer'] = $linked ? [
            'id' => $linked->id,
            'client_id' => $linked->client_id,
            'status' => $linked->status,
            'is_phantom' => $reopen->customerIsPhantom($linked),
        ] : null;

        return response()->json($payload);
    }

    /** Steward: return converted / linked lead to open pipeline (retain customer unless phantom soft-delete). */
    public function reopen(Request $request, Lead $lead, LeadReopenService $reopen)
    {
        abort_unless($this->scopeService->canAccessLead($request->user(), $lead), 403);

        $data = $request->validate([
            'reason' => 'required|string|min:3|max:2000',
            'current_stage' => 'required|string|max:120',
            'soft_delete_customer' => 'sometimes|boolean',
        ]);

        try {
            $result = $reopen->reopen(
                $lead,
                $request->user(),
                $data['reason'],
                $data['current_stage'],
                (bool) ($data['soft_delete_customer'] ?? false),
            );
        } catch (ValidationException $e) {
            throw $e;
        }

        return response()->json([
            'lead' => $this->leadApiResource($result['lead'], detail: true),
            'customer' => $result['customer'],
            'customer_soft_deleted' => $result['customer_soft_deleted'],
            'message' => 'Lead returned to pipeline. Customer record retained unless removed as import-only phantom.',
        ]);
    }

    public function update(Request $request, Lead $lead)
    {
        abort_unless($this->scopeService->canAccessLead($request->user(), $lead), 403);

        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'company' => 'nullable|string|max:255',
            'email' => 'nullable|email',
            'phone' => 'nullable|string|max:50',
            'source' => 'nullable|string|max:50',
            'lead_source' => $this->picklists->rule('lead_source', true),
            'product_interest' => $this->picklists->rule('product_interest', true),
            'organization_type' => $this->picklists->rule('organization_type', true),
            'customer_segment' => $this->picklists->rule('customer_segment', true),
            'geo_location' => $this->picklists->rule('geo_location', true),
            'industry' => $this->picklists->rule('industry', true),
            'contact_role' => $this->picklists->rule('contact_role', true),
            'current_stage' => $this->picklists->rule('current_stage', true),
            'interest_level' => $this->picklists->rule('interest_level', true),
            'buying_timeline' => $this->picklists->rule('buying_timeline', true),
            'primary_contact_method' => $this->picklists->rule('contact_method', true),
            'last_activity_outcome' => $this->picklists->rule('activity_outcome', true),
            'custom_fields' => 'nullable|array',
            'notes' => 'nullable|string|max:'.CrmConfigLimits::NOTES_MAX,
            'status' => 'sometimes|in:new,contacted,qualified,appointment,converted,lost',
            'owner_id' => 'sometimes|exists:users,id',
            'contacts' => 'sometimes|array|max:50',
            'contacts.*.id' => 'sometimes|integer',
            'contacts.*.name' => 'nullable|string|max:'.CrmConfigLimits::LEAD_CONTACT_NAME_MAX,
            'contacts.*.role' => 'nullable|string|max:'.CrmConfigLimits::LEAD_CONTACT_ROLE_MAX,
            'contacts.*.email' => 'nullable|email|max:255',
            'contacts.*.phone' => 'nullable|string|max:'.CrmConfigLimits::LEAD_CONTACT_PHONE_MAX,
            'contacts.*.viber_id' => 'nullable|string|max:'.CrmConfigLimits::LEAD_CONTACT_VIBER_ID_MAX,
            'contacts.*.is_primary' => 'nullable|boolean',
        ]);
        $this->validateCustomFieldValues($data['custom_fields'] ?? null, 'lead');
        $data = $this->normalizeLeadWritePayload($data);
        $this->validateCaptureRequired($data);
        $this->pipelineSync->syncWritableAttributes($data);
        $this->pipelineSync->backfillCustomerSegmentLabels($data);
        $this->pipelineSync->backfillOrganizationType($data);
        $this->keepWonStageOpenUntilConvert($lead, $data);
        $this->assertLeadNotWonWithoutCustomer($lead, $data);

        $user = $request->user();
        if (isset($data['owner_id']) && $data['owner_id'] != $user->id && !$user->canApprove()) {
            unset($data['owner_id']);
        }

        $contactsPayload = null;
        if (array_key_exists('contacts', $data)) {
            $contactsPayload = $data['contacts'];
            unset($data['contacts']);
        }

        if ($data !== []) {
            $lead->update($data);
        }
        if ($contactsPayload !== null) {
            $this->syncContacts($lead, $contactsPayload);
            $this->mirrorPrimaryContactToLead($lead);
        }

        $fresh = $lead->fresh(['owner:id,name', 'contacts'])->loadCount([
            'engagements as idle_touch_count' => function ($q) {
                $progress = Lead::qualifyProgressOutcomes();
                $q->where(function ($w) use ($progress) {
                    $w->whereNull('activity_outcome')->orWhereNotIn('activity_outcome', $progress);
                });
            },
        ]);
        return response()->json($this->leadApiResource($fresh));
    }

    public function destroy(Request $request, Lead $lead)
    {
        abort_unless($this->scopeService->canAccessLead($request->user(), $lead), 403);

        $lead->delete();

        return response()->json(['message' => 'Lead deleted.'], 200);
    }

    /** Log a follow-up engagement; refreshes stale timer on the lead. */
    public function storeEngagement(Request $request, Lead $lead)
    {
        abort_unless($this->scopeService->canAccessLead($request->user(), $lead), 403);

        $data = $request->validate([
            'channel' => $this->picklists->rule('engagement_channel', true),
            'summary' => 'nullable|string|max:'.CrmConfigLimits::ENGAGEMENT_SUMMARY_MAX,
            'occurred_at' => 'nullable|date',
            'contact_method' => $this->picklists->rule('contact_method'),
            'contact_person' => 'nullable|string|max:150',
            'purpose' => 'nullable|string|max:150',
            'activity_outcome' => $this->picklists->rule('activity_outcome'),
            'customer_response' => 'nullable|string|max:'.CrmConfigLimits::NOTES_MAX,
            'next_action' => 'nullable|string|max:500',
            'next_action_at' => 'nullable|date',
            'next_follow_up_at' => 'nullable|date',
            'assigned_owner_id' => 'nullable|exists:users,id',
            'completed' => 'nullable|boolean',
            'notes' => 'nullable|string|max:'.CrmConfigLimits::NOTES_MAX,
            'custom_fields' => 'nullable|array',
        ]);
        $this->validateCustomFieldValues($data['custom_fields'] ?? null, 'engagement');

        $summary = $data['summary'] ?? $data['purpose'] ?? null;
        if (!$summary) {
            throw ValidationException::withMessages([
                'summary' => ['Provide a summary or purpose for this follow-up entry.'],
            ]);
        }

        $engagement = $lead->engagements()->create([
            'user_id' => $request->user()->id,
            'channel' => $data['channel'] ?? null,
            'summary' => $summary,
            'occurred_at' => $data['occurred_at'] ?? now(),
            'contact_method' => $data['contact_method'] ?? null,
            'contact_person' => $data['contact_person'] ?? null,
            'purpose' => $data['purpose'] ?? null,
            'activity_outcome' => $data['activity_outcome'] ?? null,
            'customer_response' => $data['customer_response'] ?? null,
            'next_action' => $data['next_action'] ?? null,
            'next_action_at' => $data['next_action_at'] ?? null,
            'next_follow_up_at' => $data['next_follow_up_at'] ?? null,
            'assigned_owner_id' => $data['assigned_owner_id'] ?? null,
            'completed' => $data['completed'] ?? false,
            'notes' => $data['notes'] ?? null,
            'custom_fields' => $data['custom_fields'] ?? null,
            'status_updated_at' => now(),
        ]);

        $lead->forceFill([
            'status_updated_at' => now(),
            'last_activity_outcome' => $data['activity_outcome'] ?? $lead->last_activity_outcome,
        ])->save();

        return response()->json($engagement, 201);
    }

    /** Convert lead -> customer (generates Client ID + maps products + checklists). */
    public function convert(Request $request, Lead $lead)
    {
        abort_unless($this->scopeService->canAccessLead($request->user(), $lead), 403);

        $data = $request->validate([
            'product_service_ids' => 'nullable|array',
            'product_service_ids.*' => 'integer|exists:products_services,id',
            'agreed_prices' => 'nullable|array',
            'agreed_prices.*' => 'nullable|numeric|min:0',
            'agreed_units' => 'nullable|array',
            'agreed_units.*' => 'nullable|numeric|min:0.0001',
            'client_id' => 'nullable|string|max:30',
        ]);

        $this->authorizeConvert($request->user());
        $this->assertConvertStageEligible($lead);

        $service = app(\App\Domain\Crm\LeadConversionService::class);

        try {
            $customer = $service->convert(
                $lead,
                $data['product_service_ids'] ?? [],
                $request->user()->id,
                $data['client_id'] ?? null,
                $data['agreed_prices'] ?? [],
                $data['agreed_units'] ?? [],
            );
        } catch (\InvalidArgumentException $e) {
            Log::warning('Lead convert rejected', ['lead_id' => $lead->id, 'message' => $e->getMessage()]);
            abort(422, $e->getMessage());
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Lead convert failed', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
            abort(500, 'Conversion failed. Please try again or contact support.');
        }

        return response()->json($customer, 201);
    }

    /** Link this lead to an existing customer (same lead ID; does not convert). */
    public function linkCustomer(Request $request, Lead $lead, \App\Domain\Crm\LeadCustomerLinkService $link)
    {
        abort_unless($this->scopeService->canAccessLead($request->user(), $lead), 403);
        $this->authorizeConvert($request->user());

        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'client_id' => 'nullable|string|max:30',
        ]);

        if (empty($data['customer_id']) && empty($data['client_id'])) {
            throw ValidationException::withMessages([
                'client_id' => ['Provide the existing Client ID or customer ID.'],
            ]);
        }

        $customer = $link->resolveCustomer(
            isset($data['customer_id']) ? (int) $data['customer_id'] : null,
            $data['client_id'] ?? null,
        );

        $linked = $link->link($lead, $customer, $request->user());

        return response()->json([
            'lead' => $this->leadApiResource($linked->load(['owner:id,name', 'customer:id,client_id,name']), detail: true),
            'customer' => [
                'id' => $customer->id,
                'client_id' => $customer->client_id,
                'name' => $customer->name,
            ],
            'message' => 'Lead linked to existing customer. Upload contracts if needed, then Convert.',
        ]);
    }

    protected function authorizeConvert(User $user): void
    {
        // Staff role may not convert; sales/senior staff/supervisor+ can
        if ($user->hasRole(\App\Models\Role::STAFF) || $user->hasRole(\App\Models\Role::MARKETING)) {
            abort(403, 'Your role cannot convert leads.');
        }
    }

    protected function assertConvertStageEligible(Lead $lead): void
    {
        abort_unless($lead->convert_eligible, 422, 'Lead stage is not eligible for conversion yet.');
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $contacts
     */
    private function syncContacts(Lead $lead, ?array $contacts): void
    {
        if ($contacts === null) {
            return;
        }

        $existing = $lead->contacts()->get()->keyBy('id');
        $normalized = [];
        $primaryCount = 0;

        foreach ($contacts as $item) {
            $name = isset($item['name']) ? trim((string) $item['name']) : null;
            $role = isset($item['role']) ? trim((string) $item['role']) : null;
            $email = isset($item['email']) ? trim((string) $item['email']) : null;
            $phone = isset($item['phone']) ? trim((string) $item['phone']) : null;
            $viberId = isset($item['viber_id']) ? trim((string) $item['viber_id']) : null;
            $isPrimary = (bool) ($item['is_primary'] ?? false);

            $payload = [
                'name' => $name !== '' ? $name : null,
                'role' => $role !== '' ? $role : null,
                'email' => $email !== '' ? $email : null,
                'phone' => $phone !== '' ? $phone : null,
                'viber_id' => $viberId !== '' ? $viberId : null,
                'is_primary' => $isPrimary,
            ];

            // Ignore completely blank rows to keep the API tolerant to FE add/remove UX.
            $hasSignal = collect($payload)->except('is_primary')->filter(fn ($v) => $v !== null)->isNotEmpty();
            if (!$hasSignal) {
                continue;
            }

            if ($isPrimary) {
                $primaryCount++;
            }

            $normalized[] = [
                'id' => isset($item['id']) ? (int) $item['id'] : null,
                'payload' => $payload,
            ];
        }

        if ($primaryCount > 1) {
            throw ValidationException::withMessages([
                'contacts' => ['Only one primary contact is allowed.'],
            ]);
        }

        $kept = [];
        foreach ($normalized as $item) {
            if ($item['id']) {
                /** @var LeadContact|null $contact */
                $contact = $existing->get($item['id']);
                if (!$contact) {
                    throw ValidationException::withMessages([
                        'contacts' => ['Contact id is invalid for this lead.'],
                    ]);
                }
                $contact->fill($item['payload'])->save();
                $kept[] = $contact->id;
                continue;
            }

            $created = $lead->contacts()->create($item['payload']);
            $kept[] = $created->id;
        }

        if ($kept === []) {
            $lead->contacts()->delete();
            return;
        }

        $lead->contacts()->whereNotIn('id', $kept)->delete();
    }

    /** Copy primary contact email/phone onto the lead when lead fields are empty (Reach rail + email). */
    private function mirrorPrimaryContactToLead(Lead $lead): void
    {
        $lead->loadMissing('contacts');
        $primary = $lead->contacts->firstWhere('is_primary', true) ?? $lead->contacts->first();
        if (!$primary) {
            return;
        }

        $updates = [];
        if ($primary->email && !trim((string) $lead->email)) {
            $updates['email'] = $primary->email;
        }
        if ($primary->phone && !trim((string) $lead->phone)) {
            $updates['phone'] = $primary->phone;
        }
        if ($updates === []) {
            return;
        }

        $lead->update($updates);
    }

    private function validateCustomFieldValues(?array $values, string $entity): void
    {
        if ($values === null) {
            return;
        }

        $defs = CrmFieldDefinition::where('entity', $entity)->where('is_active', true)->get()->keyBy('field_key');
        foreach ($values as $fieldKey => $value) {
            $def = $defs->get($fieldKey);
            if (!$def) {
                throw ValidationException::withMessages([
                    "custom_fields.{$fieldKey}" => ['Unknown custom field key.'],
                ]);
            }

            if ($value === null || $value === '') {
                continue;
            }

            if ($def->field_type === 'boolean' && !is_bool($value)) {
                throw ValidationException::withMessages(["custom_fields.{$fieldKey}" => ['Expected boolean value.']]);
            }
            if ($def->field_type === 'date' && !strtotime((string) $value)) {
                throw ValidationException::withMessages(["custom_fields.{$fieldKey}" => ['Expected a valid date value.']]);
            }
            if ($def->field_type === 'select') {
                $options = collect($def->options ?? [])->map(fn ($v) => (string) $v)->all();
                if (!in_array((string) $value, $options, true)) {
                    throw ValidationException::withMessages(["custom_fields.{$fieldKey}" => ['Value is not in allowed options.']]);
                }
            }
        }
    }

    /**
     * One lead row per opportunity — Won/converted requires a linked customer from Convert.
     *
     * @param  array<string, mixed>  $data
     */
    /** @param  array<string, mixed>  $data */
    private function normalizeLeadWritePayload(array $data): array
    {
        $picklistKeys = [
            'lead_source', 'product_interest', 'organization_type', 'customer_segment',
            'geo_location', 'industry', 'contact_role', 'current_stage', 'interest_level',
            'buying_timeline', 'primary_contact_method', 'last_activity_outcome',
        ];

        foreach ($data as $key => $value) {
            if (in_array($key, $picklistKeys, true)) {
                if ($value === null || $value === '') {
                    $data[$key] = null;
                } elseif (!is_string($value)) {
                    $data[$key] = is_scalar($value) ? trim((string) $value) : null;
                }
                continue;
            }
            if (is_string($value) && trim($value) === '') {
                $data[$key] = null;
            }
        }

        unset($data['stage_id']);

        return $data;
    }

    /** @param  array<string, mixed>  $data */
    private function validateCaptureRequired(array $data): void
    {
        $touched = array_intersect(array_keys($data), LeadFormRequirements::CAPTURE_FIELDS);
        if ($touched === []) {
            return;
        }

        $rules = [];
        foreach (LeadFormRequirements::CAPTURE as $field) {
            $rules[$field] = $this->picklists->requiredRule($field);
        }

        validator($data, $rules)->validate();
    }

    /**
     * Open pipeline defaults when client sends name-only create.
     *
     * @param  array<string, mixed>  $data
     */
    private function applyNewLeadPipelineDefaults(array &$data): void
    {
        if (empty($data['current_stage'])) {
            $stages = $this->picklists->all()['current_stage'] ?? [];
            $preferred = collect($stages)->first(fn (string $s) => strcasecmp($s, 'New') === 0);
            $data['current_stage'] = $preferred ?? $stages[0] ?? 'New';
        }

        if (empty($data['status'])) {
            $this->pipelineSync->syncWritableAttributes($data);
        }
    }

    /** Won is a pipeline stage; Convert is the only close action. */
    private function keepWonStageOpenUntilConvert(Lead $lead, array &$data): void
    {
        $stage = trim((string) ($data['current_stage'] ?? ''));
        if (strcasecmp($stage, 'Won') !== 0) {
            return;
        }

        if ($lead->status === Lead::STATUS_CONVERTED) {
            $data['status'] = Lead::STATUS_CONVERTED;

            return;
        }

        if (($data['status'] ?? null) === Lead::STATUS_CONVERTED) {
            $data['status'] = in_array($lead->status, Lead::OPEN_STATUSES, true)
                ? $lead->status
                : Lead::STATUS_QUALIFIED;
        }
    }

    private function assertLeadNotWonWithoutCustomer(?Lead $lead, array $data): void
    {
        $nextStatus = $data['status'] ?? $lead?->status;
        if ($nextStatus !== Lead::STATUS_CONVERTED) {
            return;
        }

        $customerId = $data['customer_id'] ?? $lead?->customer_id;
        if ($customerId) {
            return;
        }

        throw ValidationException::withMessages([
            'current_stage' => ['Use Convert to customer to close this lead. One lead ID is kept from Qualified through Convert.'],
        ]);
    }

    /** Canonical JSON shape for leads (strips legacy `source`, normalizes stage/source). */
    private function leadApiResource(Lead $lead, bool $detail = false): array
    {
        $this->pipelineSync->enrichLead($lead);
        $payload = $lead->toArray();
        if ($detail) {
            $payload = $this->normalizeLeadShowPayload($payload);
        }

        return $this->pipelineSync->enrichApiPayload($payload);
    }

    /** @param  array<string, mixed>  $payload */
    private function normalizeLeadShowPayload(array $payload): array
    {
        foreach (['contacts', 'engagements', 'appointments'] as $key) {
            if (!isset($payload[$key]) || !is_array($payload[$key])) {
                $payload[$key] = [];
            }
        }

        $cf = $payload['custom_fields'] ?? null;
        if (is_string($cf)) {
            $decoded = json_decode($cf, true);
            $payload['custom_fields'] = is_array($decoded) ? $decoded : [];
        } elseif (!is_array($cf)) {
            $payload['custom_fields'] = [];
        }

        if (!is_array($payload['legacy_picklist_warnings'] ?? null)) {
            $payload['legacy_picklist_warnings'] = [];
        }

        return $payload;
    }
}
