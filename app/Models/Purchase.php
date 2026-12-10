<?php

namespace App\Models;

use App\Models\Concerns\HasCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;
use LogicException;

#[Fillable([
    'branch_id',
    'company_id',
    'supplier_id',
    'purchase_date',
    'invoice_number',
    'reference_number',
    'status',
    'payment_status',
    'total_amount',
    'paid_amount',
    'balance_amount',
    'notes',
    'created_by',
    'received_by',
    'received_at',
    'email_sent_at',
    'email_sent_by',
    'email_status',
    'email_recipient',
])]
class Purchase extends Model
{
    use HasCompany, HasFactory;

    private bool $postingReceipt = false;

    protected static function booted(): void
    {
        static::saving(function (self $purchase): void {
            if ($purchase->isDirty('status') && $purchase->status === 'received' && ! $purchase->postingReceipt) {
                throw ValidationException::withMessages(['status' => __('purchases.received_requires_posting')]);
            }
        });
    }

    public static function validateEditableStatus(mixed $status): void
    {
        if (! in_array($status, ['draft', 'ordered'], true)) {
            throw ValidationException::withMessages(['status' => __('purchases.invalid_save_status')]);
        }
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function emailSentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'email_sent_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class);
    }

    public function goodsReceivingNotes(): HasMany
    {
        return $this->hasMany(GoodsReceivingNote::class);
    }

    public function emailLogs(): HasMany
    {
        return $this->hasMany(PurchaseEmailLog::class);
    }

    public function initialSupplierPayment(): HasOne
    {
        return $this->hasOne(SupplierPayment::class);
    }

    public function canBeModified(): bool
    {
        return ! in_array($this->status, ['received', 'cancelled'], true)
            && ! ($this->has_received_items ?? $this->items()->where('received_quantity', '>', 0)->exists())
            && ! ($this->has_posted_receipts ?? $this->goodsReceivingNotes()->where('status', 'posted')->exists());
    }

    public function updateFromPostedReceipt(GoodsReceivingNote $receipt): void
    {
        if ($this->getConnection()->transactionLevel() === 0 || ! $receipt->exists || $receipt->status !== 'posted'
            || (int) $receipt->purchase_id !== (int) $this->id
            || (int) $receipt->company_id !== (int) $this->company_id
            || (int) $receipt->branch_id !== (int) $this->branch_id) {
            throw new LogicException('Purchase receipt progress requires a matching posted receipt in the posting transaction.');
        }

        $this->postingReceipt = true;
        try {
            $fullyReceived = ! $this->items()->whereColumn('received_quantity', '<', 'ordered_quantity')->exists();
            if (! $this->update([
                'status' => $fullyReceived ? 'received' : 'ordered',
                'received_by' => $receipt->posted_by,
                'received_at' => $receipt->posted_at,
            ])) {
                throw new LogicException('Could not update purchase receipt progress.');
            }
        } finally {
            $this->postingReceipt = false;
        }
    }

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date',
            'received_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'total_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'balance_amount' => 'decimal:2',
        ];
    }
}
