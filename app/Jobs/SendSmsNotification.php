<?php

namespace App\Jobs;

use App\Services\Sms\SmsGatewayService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendSmsNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public int $notificationId)
    {
        $this->onConnection('database')->onQueue('sms')->afterCommit();
    }

    public function handle(SmsGatewayService $gateway): void
    {
        $gateway->deliver($this->notificationId);
    }
}
