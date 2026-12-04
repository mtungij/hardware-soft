<?php

namespace App\Models;

use App\Models\Concerns\HasCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsNotification extends Model
{
    use HasCompany;

    public const STATUSES = ['queued', 'sending', 'accepted', 'failed', 'unknown', 'suppressed'];

    public const TYPES = ['test', 'quotation'];

    public const RETRYABLE = ['unauthorized', 'forbidden', 'rate_limited', 'rejected', 'unavailable', 'credentials'];

    public const MAX_ATTEMPTS = 3;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['queued_at' => 'datetime', 'attempted_at' => 'datetime', 'sent_at' => 'datetime', 'failed_at' => 'datetime', 'attempts' => 'integer'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function retryable(): bool
    {
        return in_array($this->status, ['failed', 'suppressed'], true)
            && in_array($this->failure_reason, self::RETRYABLE, true)
            && $this->attempts < self::MAX_ATTEMPTS
            && ($this->failure_reason !== 'rate_limited' || $this->failed_at?->lte(now()->subMinute()));
    }
}
