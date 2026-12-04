<?php

namespace App\Services\Sms;

use App\Jobs\SendSmsNotification;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanySmsSetting;
use App\Models\Customer;
use App\Models\Quotation;
use App\Models\SmsNotification;
use App\Models\User;
use App\Services\PosQuotationService;
use App\Support\BranchAccess;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class SmsGatewayService
{
    public function __construct(private KadolabSmsProvider $provider) {}

    public function setting(int $company): ?CompanySmsSetting
    {
        return CompanySmsSetting::withoutGlobalScopes()->where('company_id', $company)->first();
    }

    public function requireSettings(int $company): CompanySmsSetting
    {
        $setting = $this->setting($company);
        if (! $setting?->ready()) {
            throw ValidationException::withMessages(['sms_phone' => __('sms.unavailable')]);
        }

        return $setting;
    }

    public function queue(User $user, ?int $branch, string $phone, string $message, string $type, string $key, ?int $quotation = null, ?int $customer = null): SmsNotification
    {
        abort_unless($user->company_id && Str::isUuid($key) && in_array($type, SmsNotification::TYPES, true)
            && $user->can($type === 'test' ? 'sms.test' : 'sms.send') && BranchAccess::canAccessBranch($user, $branch), 403);
        $resolved = BranchAccess::staff();
        abort_unless(! $resolved || (int) $resolved->id === (int) $user->id, 403);
        abort_unless(($type === 'quotation') === ($quotation !== null)
            && $this->ownsRelated($user->company_id, $branch, $quotation, $customer), 404);
        if ($quotation !== null) {
            app(PosQuotationService::class)->find($user, $quotation, 'quotations.send');
        }
        $phone = SmsPhoneNormalizer::normalize($phone);
        $message = trim($message);
        $this->validateMessage($message);

        $dedupe = hash('sha256', "$type:$user->id:$quotation:$key");

        return DB::transaction(function () use ($user, $branch, $phone, $message, $type, $dedupe, $quotation, $customer) {
            Company::withoutGlobalScopes()->lockForUpdate()->findOrFail($user->company_id);
            $this->requireSettings($user->company_id);
            $record = $this->visible($user)->where('dedupe_key', $dedupe)->first();
            if ($record) {
                return $record;
            }
            $this->throttle($user, $type);

            $record = SmsNotification::withoutGlobalScopes()->createOrFirst(['company_id' => $user->company_id, 'dedupe_key' => $dedupe], [
                'branch_id' => $branch, 'user_id' => $user->id, 'customer_id' => $customer,
                'recipient_phone' => $phone, 'message' => $message, 'notification_type' => $type,
                'related_model_type' => $quotation ? 'quotation' : null, 'related_model_id' => $quotation,
                'status' => 'queued', 'queued_at' => now(),
            ]);
            if ($record->wasRecentlyCreated) {
                $this->dispatch($record->id);
            }

            return $record;
        });
    }

    public function visible(User $user): Builder
    {
        $quotes = app(PosQuotationService::class)->visible(Quotation::withoutGlobalScopes(), $user)
            ->select('quotations.id')->whereColumn('quotations.id', 'sms_notifications.related_model_id');

        return BranchAccess::scopeAccessibleToUser(SmsNotification::withoutGlobalScopes(), $user)
            ->where(fn ($query) => $query->where('notification_type', '!=', 'quotation')->orWhereExists($quotes->toBase()));
    }

    public function retry(User $user, int $id): SmsNotification
    {
        abort_unless($user->can('sms.logs.retry'), 403);

        return DB::transaction(function () use ($user, $id) {
            $record = $this->visible($user)->lockForUpdate()->findOrFail($id);
            if (! $record->retryable()) {
                throw ValidationException::withMessages(['sms_phone' => __('sms.retry_unavailable')]);
            }

            Company::withoutGlobalScopes()->lockForUpdate()->findOrFail($record->company_id);
            $this->requireSettings($record->company_id);
            $this->throttle($user, 'retry');
            $record->update(['status' => 'queued', 'queued_at' => now(), 'sent_at' => null, 'failed_at' => null, 'provider_http_status' => null, 'failure_reason' => null]);
            $this->dispatch($id);

            return $record;
        });
    }

    public function deliver(int $id): void
    {
        $claimed = SmsNotification::withoutGlobalScopes()->whereKey($id)->where('status', 'queued')
            ->where('attempts', '<', SmsNotification::MAX_ATTEMPTS)
            ->update(['status' => 'sending', 'attempted_at' => now(), 'attempts' => DB::raw('attempts + 1')]);
        if (! $claimed) {
            return;
        }

        $record = SmsNotification::withoutGlobalScopes()->findOrFail($id);
        if (! $this->ownsRelated($record->company_id, $record->branch_id, $record->related_model_id, $record->customer_id)) {
            $this->finish($id, 'suppressed', 'ownership');

            return;
        }
        $setting = $this->setting($record->company_id);
        if (! $setting?->ready()) {
            $this->finish($id, 'suppressed', 'unavailable');

            return;
        }

        try {
            $token = $setting->api_token;
        } catch (DecryptException) {
            $this->finish($id, 'failed', 'credentials');

            return;
        }

        try {
            [$status, $reason, $code] = $this->provider->send($token, $record->recipient_phone, $record->message);
            $this->finish($id, $status, $reason, $code);
        } catch (Throwable) {
            // HTTP exceptions can contain headers, numbers or message bodies. Never serialize them.
            $this->markUnknown($id);
        } finally {
            unset($token);
        }
    }

    public function markUnknown(int $id): void
    {
        $this->finish($id, 'unknown', 'interrupted');
    }

    public function recover(): void
    {
        $stale = now()->subMinutes(5);
        SmsNotification::withoutGlobalScopes()->where('status', 'sending')->where('attempted_at', '<', $stale)
            ->limit(100)->pluck('id')->each(fn ($id) => $this->markUnknown($id));

        SmsNotification::withoutGlobalScopes()->where('status', 'queued')->where('queued_at', '<', $stale)
            ->where('updated_at', '<', $stale)->orderBy('queued_at')->limit(100)->pluck('id')->each(function ($id) use ($stale) {
                $reserved = SmsNotification::withoutGlobalScopes()->whereKey($id)->where('status', 'queued')->where('updated_at', '<', $stale)
                    ->update(['updated_at' => now()]);
                if ($reserved) {
                    $this->dispatch($id);
                }
            });
    }

    public function validateMessage(string $message): void
    {
        if (trim($message) === '' || strlen($message) > 6400 || SmsSegments::count($message)['segments'] > (int) config('sms.max_segments')) {
            throw ValidationException::withMessages(['sms_message' => __('sms.message_limit', ['max' => config('sms.max_segments')])]);
        }
    }

    private function dispatch(int $id): void
    {
        DB::afterCommit(function () use ($id) {
            try {
                SendSmsNotification::dispatch($id);
            } catch (Throwable) {
                Log::warning('SMS queue handoff failed', ['notification_id' => $id]);
            }
        });
    }

    private function ownsRelated(int $company, ?int $branch, ?int $quotation, ?int $customer): bool
    {
        return ($branch === null || Branch::withoutGlobalScopes()->where('company_id', $company)->whereKey($branch)->exists())
            && ($customer === null || Customer::withoutGlobalScopes()->where('company_id', $company)
                ->where('branch_id', $branch)->whereKey($customer)->exists())
            && ($quotation === null || Quotation::withoutGlobalScopes()->where('company_id', $company)
                ->where('branch_id', $branch)->where('customer_id', $customer)->where('source_type', 'pos')->whereKey($quotation)->exists());
    }

    private function finish(int $id, string $status, ?string $reason, ?int $code = null): void
    {
        SmsNotification::withoutGlobalScopes()->whereKey($id)->where('status', 'sending')->update([
            'status' => $status, 'failure_reason' => $reason, 'provider_http_status' => $code,
            'sent_at' => $status === 'accepted' ? now() : null,
            'failed_at' => $status !== 'accepted' ? now() : null,
        ]);
    }

    private function throttle(User $user, string $type): void
    {
        $limit = $type === 'test' ? 3 : 15;
        $key = "sms:$type:$user->company_id";
        if (! RateLimiter::attempt($key, $limit, fn () => true, 60)) {
            throw ValidationException::withMessages(['sms_message' => __('sms.too_many')]);
        }
    }
}
