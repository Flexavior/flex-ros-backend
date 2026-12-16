<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Crm\AgreementDocumentService;
use App\Domain\Crm\CrmConfigLimits;
use App\Domain\Crm\ScopeService;
use App\Http\Controllers\Controller;
use App\Models\Agreement;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AgreementController extends Controller
{
    public function __construct(
        protected ScopeService $scopeService,
        protected AgreementDocumentService $documents,
    ) {
    }

    public function index(Request $request)
    {
        $query = Agreement::with(['customer:id,client_id,name', 'createdBy:id,name'])
            ->orderByDesc('created_at');

        if ($customerId = $request->query('customer_id')) {
            $query->where('customer_id', $customerId);
        }
        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $user = $request->user();
        if (!$user->isOrgLevel()) {
            $customerScope = Customer::query()->select('id');
            $this->scopeService->applyCustomerScope($customerScope, $user);
            $query->whereIn('customer_id', $customerScope);
        }

        return response()->json($query->get());
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'required|exists:customers,id',
            'type' => ['required', Rule::in(Agreement::TYPES)],
            'title' => 'required|string|max:255',
            'document_url' => 'nullable|string',
            'signatory_name' => 'nullable|string|max:255',
            'signatory_title' => 'nullable|string|max:255',
            'value' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'file' => 'nullable|file|max:'.CrmConfigLimits::DOCUMENT_UPLOAD_MAX_KB,
            'mark_executed' => 'nullable|boolean',
        ]);

        $customer = Customer::query()->findOrFail($data['customer_id']);
        abort_unless($this->scopeService->canAccessCustomer($request->user(), $customer), 403);

        $file = $request->file('file');
        $markExecuted = $request->boolean('mark_executed');

        $agreement = Agreement::create([
            'customer_id' => $customer->id,
            'type' => $data['type'],
            'title' => $data['title'],
            'document_url' => $data['document_url'] ?? null,
            'signatory_name' => $data['signatory_name'] ?? null,
            'signatory_title' => $data['signatory_title'] ?? null,
            'value' => $data['value'] ?? null,
            'notes' => $data['notes'] ?? null,
            'status' => 'draft',
            'created_by' => $request->user()->id,
        ]);

        if ($file) {
            $this->documents->storeFile($agreement, $file);
            $this->applyExecutedStatus($agreement, $request, $markExecuted || $this->typeExpectsExecutedUpload($data['type']));
        }

        return response()->json($agreement->fresh(), 201);
    }

    public function update(Request $request, Agreement $agreement)
    {
        $this->assertAgreementAccess($request, $agreement);

        $data = $request->validate([
            'title' => 'sometimes|string|max:255',
            'document_url' => 'nullable|string',
            'status' => 'sometimes|in:draft,sent,in_review,pending_signature,signed,rejected,expired',
            'signatory_name' => 'nullable|string|max:255',
            'signatory_title' => 'nullable|string|max:255',
            'value' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
        ]);

        $status = $data['status'] ?? null;
        if ($status === 'signed') {
            $this->assertMayMarkSigned($request, $agreement);
            $data['signed_at'] = now();
        }
        if ($status === 'sent' && $agreement->status === 'draft') {
            $data['sent_at'] = now();
        }

        $agreement->update($data);

        return response()->json($agreement->fresh());
    }

    public function uploadDocument(Request $request, Agreement $agreement)
    {
        $this->assertAgreementAccess($request, $agreement);

        $data = $request->validate([
            'file' => 'required|file|max:'.CrmConfigLimits::DOCUMENT_UPLOAD_MAX_KB,
            'mark_executed' => 'nullable|boolean',
        ]);

        $this->documents->storeFile($agreement, $data['file']);

        $markExecuted = $request->boolean('mark_executed');
        if ($markExecuted || $this->typeExpectsExecutedUpload($agreement->type)) {
            $this->applyExecutedStatus($agreement, $request, true);
        }

        return response()->json($agreement->fresh());
    }

    public function downloadDocument(Request $request, Agreement $agreement): StreamedResponse
    {
        $this->assertAgreementAccess($request, $agreement);

        $path = $agreement->storage_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404, 'No signed document on file.');

        $filename = $agreement->original_filename
            ?: Str::slug($agreement->title).'.'.pathinfo($path, PATHINFO_EXTENSION);

        return Storage::disk('local')->download($path, $filename);
    }

    public function destroy(Request $request, Agreement $agreement)
    {
        $this->assertAgreementAccess($request, $agreement);

        $this->documents->deleteFile($agreement);
        $agreement->delete();

        return response()->json(['message' => 'Agreement deleted.']);
    }

    protected function assertAgreementAccess(Request $request, Agreement $agreement): void
    {
        $customer = $agreement->customer ?? Customer::query()->find($agreement->customer_id);
        abort_unless($customer && $this->scopeService->canAccessCustomer($request->user(), $customer), 403);
    }

    protected function typeExpectsExecutedUpload(string $type): bool
    {
        return in_array($type, [Agreement::TYPE_CONTRACT, Agreement::TYPE_RENEWAL, Agreement::TYPE_NDA, Agreement::TYPE_MOU], true);
    }

    protected function applyExecutedStatus(Agreement $agreement, Request $request, bool $markExecuted): void
    {
        if (!$markExecuted) {
            return;
        }

        $this->assertMayMarkSigned($request, $agreement);

        $agreement->forceFill([
            'status' => 'signed',
            'signed_at' => now(),
        ])->save();
    }

    protected function assertMayMarkSigned(Request $request, Agreement $agreement): void
    {
        if ($agreement->storage_path) {
            return;
        }

        abort_unless($request->user()->canApprove(), 403, 'Sign-off requires an approver role, or upload the executed document file.');
    }
}