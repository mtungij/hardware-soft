<?php

namespace App\Jobs;

use App\Models\CompanyWhatsAppSetting;
use App\Models\CustomerAccount;
use App\Models\Quotation;
use App\Models\WhatsAppNotification;
use App\Services\Gowa;
use App\Services\WhatsAppDebtPdfService;
use App\Services\WhatsAppDebtReminderService;
use App\Support\WhatsAppCategories;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class SendWhatsAppNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public int $maxExceptions = 3;

    public bool $failOnTimeout = true;

    public int $retryDeadline;

    public function __construct(public int $notificationId)
    {
        $this->onQueue('whatsapp');
        $this->retryDeadline = now()->addDay()->timestamp;
    }

    // A release for quiet hours, throttling or overlap is not a failed send.
    // Laravel uses this fixed deadline instead of the reservation attempt limit.
    public function retryUntil(): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp($this->retryDeadline ?? now()->addDay()->timestamp);
    }

    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function middleware(): array
    {
        $deviceId = WhatsAppNotification::withoutGlobalScopes()->whereKey($this->notificationId)->value('device_id') ?: 'missing';

        return [(new WithoutOverlapping('whatsapp-device:'.hash('sha256', $deviceId)))->releaseAfter(10)->expireAfter(90)];
    }

    public function handle(Gowa $gowa): void
    {
        $notification = WhatsAppNotification::withoutGlobalScopes()->find($this->notificationId);

        if (! $notification || ! in_array($notification->status, ['queued', 'pending'], true)) {
            return;
        }

        $posQuotation = str_starts_with($notification->notification_type, 'pos_quotation_');
        if ($posQuotation && ! $this->quotationIsCurrent($notification)) {
            $this->suppress($notification, 'Quotation is closed or this delivery was replaced.');

            return;
        }

        if (! $this->credentialsAreCurrent($notification)) {
            return;
        }

        if ($notification->notification_type === 'debug_after_commit') {
            $this->suppress($notification, 'Diagnostic notification is not eligible for delivery.');

            return;
        }

        if (! WhatsAppCategories::allows($notification->company_id, $notification->category)) {
            $this->suppress($notification, 'Company manufacturing module is disabled.');

            return;
        }

        $setting = CompanyWhatsAppSetting::withoutGlobalScopes()->where('company_id', $notification->company_id)->first();

        if (! $setting || ! $setting->enabled || $setting->sending_paused || blank($setting->device_id) || $setting->device_id !== $notification->device_id) {
            $this->suppress($notification, 'Company WhatsApp settings are disabled, paused, missing, or no longer match this notification.');

            return;
        }

        if ($setting->last_device_state !== 'logged_in' && $posQuotation) {
            $this->suppress($notification, 'Quotation WhatsApp device is disconnected.');

            return;
        }

        if ($setting->last_device_state !== 'logged_in') {
            $this->defer($notification, ['status' => 'pending', 'failure_reason' => __('application.whatsapp_device_is_not_connected_6070387b')]);

            return;
        }

        if ($delay = $this->quietHoursDelay($setting)) {
            $this->defer($notification, ['status' => 'pending', 'available_at' => now()->addSeconds($delay)]);
            $this->release($delay);

            return;
        }

        if ($delay = $this->throttleDelay($setting)) {
            $this->defer($notification, ['status' => 'queued', 'available_at' => now()->addSeconds($delay)]);
            $this->release($delay);

            return;
        }

        if (! $this->revalidateDebt($notification, $setting)) {
            return;
        }

        $claimed = DB::transaction(function () use ($notification): bool {
            $current = WhatsAppNotification::withoutGlobalScopes()->where('company_id', $notification->company_id)->lockForUpdate()->find($notification->id);
            if (! $current || ! in_array($current->status, ['queued', 'pending'], true)) {
                return false;
            }
            $current->update(['status' => 'sending', 'attempts' => $current->attempts + 1, 'failure_reason' => null]);

            return true;
        });
        if (! $claimed) {
            return;
        }
        $notification->refresh();

        $sendingToProvider = false;
        try {
            $numberCacheKey = 'whatsapp:number:'.hash('sha256', $setting->device_id.'|'.$notification->phone);
            $isOnWhatsApp = Cache::remember($numberCacheKey, (int) config('gowa.number_check_ttl', 86400), fn (): bool => $gowa->isOnWhatsApp($setting->device_id, $notification->phone));
            if (! $isOnWhatsApp) {
                $this->suppress($notification, 'Recipient number is not registered on WhatsApp.');

                return;
            }
            $deliver = function () use ($notification, $setting, $gowa) {
                if ($notification->encrypted_message) {
                    // Rotation and PIN authentication take the same account lock.
                    // Keep the credential current through the transport boundary.
                    CustomerAccount::withoutGlobalScopes()->where('company_id', $notification->company_id)
                        ->whereKey(data_get($notification->metadata, 'customer_account_id'))->lockForUpdate()->first();
                    if (! $this->credentialsAreCurrent($notification)) {
                        return null;
                    }
                }
                $message = $notification->resolvedDeliveryMessage();

                return match ($notification->attachment_type) {
                    'file' => $gowa->sendFile($setting->device_id, $notification->phone, $this->attachmentPath($notification), $message),
                    'image' => $gowa->sendImage($setting->device_id, $notification->phone, $this->attachmentPath($notification), $message),
                    default => $gowa->sendText($setting->device_id, $notification->phone, $message),
                };
            };
            $sendingToProvider = true;
            $response = $notification->encrypted_message ? DB::transaction($deliver) : $deliver();
            if ($response === null) {
                return;
            }

        } catch (Throwable $exception) {
            if ($notification->encrypted_message) {
                $exception = new RuntimeException('Protected customer notification delivery failed.');
            }
            $status = $exception instanceof RequestException ? $exception->response?->status() : null;
            if ($posQuotation && $sendingToProvider) {
                $unsupported = $notification->attachment_type === 'file' && in_array($status, [404, 405, 415, 501], true);
                $ambiguous = ! $unsupported && ($status === null || $status >= 500);
                $notification->update([
                    'status' => 'failed', 'failed_at' => now(),
                    'failure_reason' => match (true) {
                        $unsupported => 'GOWA rejected the quotation document format or endpoint.',
                        $ambiguous => 'GOWA did not confirm acceptance.',
                        default => 'GOWA rejected this quotation message.',
                    },
                    'metadata' => array_merge($notification->metadata ?? [], ['uncertain' => $ambiguous, 'unsupported_document' => $unsupported]),
                ]);

                return;
            }
            $notification->update(['status' => 'queued', 'failure_reason' => $this->safeFailure($exception)]);

            if ($status === 429 || $status === null || $status >= 500) {
                throw $exception;
            }

            $notification->update(['status' => 'failed', 'failed_at' => now()]);

            return;
        }

        if ($posQuotation && blank(data_get($response, 'results.message_id'))) {
            $notification->update([
                'status' => 'failed', 'failed_at' => now(), 'failure_reason' => 'GOWA returned no message ID.',
                'metadata' => array_merge($notification->metadata ?? [], ['uncertain' => true]),
            ]);

            return;
        }

        // Once GOWA accepts the send, a local bookkeeping/cache failure must
        // never reset it to queued and trigger another recipient send.
        $notification->update([
            'status' => 'sent',
            'sent_at' => now(),
            'encrypted_message' => null,
            'message_id' => data_get($response, 'results.message_id'),
            'failed_at' => null,
        ]);
        Cache::put('whatsapp:last-send:'.hash('sha256', $setting->device_id), now()->timestamp, 3600);
    }

    public function failed(?Throwable $exception): void
    {
        $notification = WhatsAppNotification::withoutGlobalScopes()->find($this->notificationId);
        if ($notification && str_starts_with($notification->notification_type, 'pos_quotation_')) {
            $uncertain = $notification->status === 'sending';
            WhatsAppNotification::withoutGlobalScopes()->whereKey($this->notificationId)
                ->where('status', $notification->status)->whereIn('status', ['queued', 'pending', 'sending'])
                ->update([
                    'status' => 'failed',
                    'failed_at' => now(),
                    'failure_reason' => $uncertain ? 'GOWA did not confirm acceptance.' : 'Quotation delivery exhausted its retries.',
                    'metadata' => json_encode(array_merge($notification->metadata ?? [], ['uncertain' => $uncertain]), JSON_THROW_ON_ERROR),
                ]);

            return;
        }

        WhatsAppNotification::withoutGlobalScopes()->whereKey($this->notificationId)
            ->whereIn('status', ['queued', 'pending', 'sending'])->update([
                'status' => 'failed',
                'failed_at' => now(),
                'failure_reason' => $exception ? $this->safeFailure($exception) : 'WhatsApp delivery exhausted all retries.',
            ]);
    }

    private function quotationIsCurrent(WhatsAppNotification $notification): bool
    {
        $quote = Quotation::withoutGlobalScopes()->where('company_id', $notification->company_id)
            ->where('branch_id', $notification->branch_id)->where('source_type', 'pos')
            ->find(data_get($notification->metadata, 'quotation_id'));

        return $quote && ! in_array($quote->effectiveStatus(), ['cancelled', 'expired'], true)
            && in_array($notification->id, [$quote->whatsapp_text_id, $quote->whatsapp_pdf_id]);
    }

    private function credentialsAreCurrent(WhatsAppNotification $notification): bool
    {
        if (! $notification->encrypted_message) {
            return true;
        }
        $account = CustomerAccount::withoutGlobalScopes()
            ->where('company_id', $notification->company_id)
            ->find(data_get($notification->metadata, 'customer_account_id'));
        if (! $account || ! $account->isActive() || ! $account->must_change_password
            || (int) $account->credential_version !== (int) data_get($notification->metadata, 'credential_version')
            || ! $account->temporary_pin_expires_at || $account->temporary_pin_expires_at->isPast()
            || $account->temporary_pin_used_at || $account->temporary_pin_attempts >= 5
            || $account->login_phone !== $notification->phone) {
            $this->suppress($notification, 'Customer login PIN is expired, used, or replaced.');
            $notification->update(['encrypted_message' => null]);

            return false;
        }

        return true;
    }

    private function quietHoursDelay(CompanyWhatsAppSetting $setting): ?int
    {
        if (! $setting->quiet_hours_start || ! $setting->quiet_hours_end) {
            return null;
        }

        $now = CarbonImmutable::now($setting->timezone);
        $start = $now->setTimeFromTimeString($setting->quiet_hours_start);
        $end = $now->setTimeFromTimeString($setting->quiet_hours_end);

        if ($start->equalTo($end)) {
            return null;
        }

        if ($start->lessThan($end)) {
            return $now->betweenIncluded($start, $end) ? max(1, $now->diffInSeconds($end)) : null;
        }

        if ($now->greaterThanOrEqualTo($start)) {
            return max(1, $now->diffInSeconds($end->addDay()));
        }

        return $now->lessThanOrEqualTo($end) ? max(1, $now->diffInSeconds($end)) : null;
    }

    private function throttleDelay(CompanyWhatsAppSetting $setting): ?int
    {
        $deviceKey = hash('sha256', $setting->device_id);
        $lastSend = (int) Cache::get('whatsapp:last-send:'.$deviceKey, 0);
        $minimum = max(1, (int) $setting->minimum_send_interval_seconds);

        if ($lastSend && now()->timestamp - $lastSend < $minimum) {
            return $minimum - (now()->timestamp - $lastSend);
        }

        $minuteKey = 'whatsapp:minute:'.$deviceKey;
        $hourKey = 'whatsapp:hour:'.$deviceKey;

        if (RateLimiter::tooManyAttempts($minuteKey, max(1, (int) $setting->maximum_messages_per_minute))) {
            return max(1, RateLimiter::availableIn($minuteKey));
        }

        if (RateLimiter::tooManyAttempts($hourKey, max(1, (int) $setting->maximum_messages_per_hour))) {
            return max(1, RateLimiter::availableIn($hourKey));
        }

        RateLimiter::hit($minuteKey, 60);
        RateLimiter::hit($hourKey, 3600);

        return null;
    }

    private function attachmentPath(WhatsAppNotification $notification): string
    {
        $path = $notification->attachment_path;

        if (blank($path)) {
            throw new RuntimeException(__('application.whatsapp_attachment_path_is_missing_9cf3a4cb'));
        }

        return str_starts_with($path, DIRECTORY_SEPARATOR) ? $path : Storage::disk('local')->path($path);
    }

    private function revalidateDebt(WhatsAppNotification $notification, CompanyWhatsAppSetting $setting): bool
    {
        if (! str_starts_with($notification->notification_type, 'debt_') && $notification->notification_type !== 'management_debt_summary') {
            return true;
        }

        if (! $setting->debt_reminders_enabled || ! $setting->categoryEnabled('customer_debt')) {
            $this->suppress($notification, 'Debt reminders were disabled before delivery.');

            return false;
        }

        $debts = app(WhatsAppDebtReminderService::class);
        $company = $setting->company()->withoutGlobalScopes()->first();
        if (! $company) {
            $this->suppress($notification, 'Debt reminder company no longer exists.');

            return false;
        }
        $setting->setRelation('company', $company);

        if (str_starts_with($notification->notification_type, 'debt_')) {
            $message = $debts->revalidateCustomerNotification($notification, $setting);
            if ($message === null) {
                $this->suppress($notification, 'Debt was settled, disabled, or its due state changed before delivery.');

                return false;
            }
            if ($message !== $notification->message) {
                $notification->update(['message' => $message]);
            }
        }

        if ($notification->notification_type === 'management_debt_summary') {
            $recipient = $notification->recipient()->with(['user.roles', 'branch'])->first();
            if (! $recipient || ! $debts->canReceiveManagementSummary($recipient->user)) {
                $this->suppress($notification, 'Management recipient no longer has receivables permission.');

                return false;
            }
            $date = CarbonImmutable::parse(data_get($notification->metadata, 'summary_date'), $setting->timezone);
            $rows = $debts->enabledRows($debts->managementDebts($company, $recipient, $date), $setting, $date);
            if ($rows->isEmpty()) {
                $this->suppress($notification, 'All debts in this management summary were settled before delivery.');

                return false;
            }
            $updates = ['message' => $debts->managementMessage($company, $rows, $date)];
            if ($notification->attachment_type === 'file') {
                $updates['attachment_path'] = app(WhatsAppDebtPdfService::class)->generate($company, $recipient, $date, $rows);
            }
            $notification->update($updates);
        }

        return true;
    }

    private function suppress(WhatsAppNotification $notification, string $reason): void
    {
        WhatsAppNotification::withoutGlobalScopes()->where('company_id', $notification->company_id)->whereKey($notification->id)
            ->whereIn('status', ['queued', 'pending', 'sending'])
            ->update(['status' => 'suppressed', 'failure_reason' => $reason, 'failed_at' => now()]);
    }

    private function defer(WhatsAppNotification $notification, array $attributes): void
    {
        WhatsAppNotification::withoutGlobalScopes()->where('company_id', $notification->company_id)->whereKey($notification->id)
            ->whereIn('status', ['queued', 'pending'])->update($attributes);
    }

    private function safeFailure(Throwable $exception): string
    {
        return str($exception->getMessage())->replaceMatches('/https?:\/\/[^\s]+/', '[GOWA endpoint]')->limit(1000)->toString();
    }
}
