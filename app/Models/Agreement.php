<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Agreement extends Model
{
    public const TYPE_NDA = 'nda';
    public const TYPE_MOU = 'mou';
    public const TYPE_CONTRACT = 'contract';
    public const TYPE_RENEWAL = 'renewal';

    public const TYPES = ['nda', 'mou', 'contract', 'renewal'];

    protected $fillable = [
        'customer_id', 'type', 'title', 'document_url', 'storage_path', 'original_filename', 'status',
        'sent_at', 'signed_at', 'signatory_name', 'signatory_title',
        'value', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'signed_at' => 'datetime', 'value' => 'decimal:2'];
    }

    public function customer() { return $this->belongsTo(Customer::class); }
    public function createdBy() { return $this->belongsTo(User::class, 'created_by'); }
}
