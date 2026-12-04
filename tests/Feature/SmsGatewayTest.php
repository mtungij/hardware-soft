<?php

use App\Jobs\SendSmsNotification;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanySmsSetting;
use App\Models\SmsNotification;
use App\Models\User;
use App\Services\Sms\SmsGatewayService;
use App\Services\Sms\SmsPhoneNormalizer;
use App\Services\Sms\SmsSegments;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->admin = User::withoutGlobalScopes()->where('email', 'admin@buildmart.test')->firstOrFail();
    $this->company = $this->admin->company;
    $this->gateway = app(SmsGatewayService::class);
    $this->endpoint = 'https://sms-api.kadolab.com/api/send-sms';
    Http::preventStrayRequests();
    Queue::fake();
});

function fakeSmsCompany($test): User
{
    $company = Company::create(['company_name' => 'Second Company', 'business_type' => 'hardware', 'phone' => '255700000009', 'whatsapp_number' => '255700000009']);
    $user = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
    $user->givePermissionTo(['sms.settings.view', 'sms.settings.manage', 'sms.test', 'sms.logs.view', 'sms.logs.retry']);

    return $user;
}

function fakeSmsSetting(User $user, string $token = 'fake-company-one-token', bool $enabled = true): CompanySmsSetting
{
    return CompanySmsSetting::withoutGlobalScopes()->create([
        'company_id' => $user->company_id, 'api_token' => $token, 'enabled' => $enabled, 'provider' => 'kadolab',
    ]);
}

it('normalizes local and international forms and counts GSM extension and UTF-16 segments', function () {
    foreach (['0712 345678', '255712345678', '+255 (712) 345-678'] as $phone) {
        expect(SmsPhoneNormalizer::normalize($phone))->toBe('+255712345678');
    }
    expect(SmsPhoneNormalizer::normalize('0612345678'))->toBe('+255612345678')
        ->and(SmsPhoneNormalizer::normalize('+44 7700 900123'))->toBe('+447700900123');
    foreach (['++255712345678', '+25571234567', 'hello0712345678', '447700900123', '0000', '+012345678'] as $phone) {
        expect(fn () => SmsPhoneNormalizer::normalize($phone))->toThrow(ValidationException::class);
    }
    expect(SmsSegments::count(str_repeat('a', 160)))->toBe(['characters' => 160, 'segments' => 1, 'alphabet' => 'GSM-7'])
        ->and(SmsSegments::count(str_repeat('a', 161))['segments'])->toBe(2)
        ->and(SmsSegments::count(str_repeat('^', 153))['segments'])->toBe(3)
        ->and(SmsSegments::count(str_repeat('😀', 35))['segments'])->toBe(1)
        ->and(SmsSegments::count(str_repeat('😀', 36)))->toBe(['characters' => 36, 'segments' => 2, 'alphabet' => 'Unicode']);
});

it('encrypts replacement credentials, leaves them blank in HTML and session, and disables the company on confirmed removal', function () {
    Http::fake();
    $this->actingAs($this->admin)->withSession(['staff_locale' => 'en']);
    $this->get(route('settings.sms'))->assertOk()->assertSee('Token not configured');
    $input = ['enabled' => '1', 'default_language' => 'en', 'message_signature' => 'Buildmart'];
    $secret = 'fake-integration-credential-never-output';
    $this->post(route('settings.sms.update'), $input + ['sms_api_token' => $secret])->assertRedirect(route('settings.sms'));
    $setting = $this->gateway->setting($this->company->id);
    expect($setting->getRawOriginal('api_token'))->not->toContain($secret)
        ->and($setting->api_token)->toBe($secret)
        ->and($setting->toArray())->not->toHaveKey('api_token');
    $this->get(route('settings.sms'))->assertOk()->assertSee('Token configured')->assertDontSee($secret)
        ->assertSee('Hello, this is a test SMS from '.$this->company->company_name);
    $this->post(route('settings.sms.update'), $input + ['sms_api_token' => ''])->assertRedirect();
    expect($setting->refresh()->api_token)->toBe($secret);
    $this->from(route('settings.sms'))->post(route('settings.sms.update'), ['sms_api_token' => $secret.' has spaces'])
        ->assertSessionHasErrors('sms_api_token')->assertSessionMissing('_old_input.sms_api_token');
    $this->delete(route('settings.sms.token.destroy'))->assertSessionHasErrors('confirm_removal');
    expect($setting->refresh()->configured())->toBeTrue();
    $this->delete(route('settings.sms.token.destroy'), ['confirm_removal' => '1'])->assertRedirect();
    expect($setting->refresh()->ready())->toBeFalse()->and($setting->api_token)->toBeNull();
    Http::assertNothingSent();
});

it('resolves the tenant token when workers claim IDs and suppresses disabled or unconfigured tenants without falling back', function () {
    $second = fakeSmsCompany($this);
    fakeSmsSetting($this->admin);
    $target = fakeSmsSetting($second, 'old-second-credential');
    $one = $this->gateway->queue($this->admin, $this->admin->branch_id, '0712345678', 'First message', 'test', (string) str()->uuid());
    $two = $this->gateway->queue($second, null, '+447700900123', 'Second message', 'test', (string) str()->uuid());
    $suppressed = $this->gateway->queue($second, null, '+447700900124', 'Suppressed message', 'test', (string) str()->uuid());
    $target->update(['api_token' => 'fake-company-two-token']);
    Queue::assertPushedOn('sms', SendSmsNotification::class);
    Queue::assertPushed(SendSmsNotification::class, fn ($job) => $job->afterCommit && $job->connection === 'database'
        && $job->notificationId === $two->id && ! str_contains(serialize($job), 'credential'));
    Http::fake([$this->endpoint => Http::response(['request_response' => 'fixture'], 200)]);
    $this->actingAs($this->admin);
    (new SendSmsNotification($two->id))->handle($this->gateway);
    (new SendSmsNotification($one->id))->handle($this->gateway);
    Http::assertSent(fn (Request $request) => $request->url() === $this->endpoint && $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer fake-company-two-token') && $request->hasHeader('Accept', 'application/json')
        && $request->data() === ['phoneNumbers' => ['+447700900123'], 'message' => 'Second message']);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer fake-company-one-token')
        && $request->data() === ['phoneNumbers' => ['+255712345678'], 'message' => 'First message']);
    CompanySmsSetting::withoutGlobalScopes()->whereKey($target->id)->update(['enabled' => false]);
    (new SendSmsNotification($suppressed->id))->handle($this->gateway);
    expect(SmsNotification::withoutGlobalScopes()->find($suppressed->id)->status)->toBe('suppressed');
    $this->app['auth']->forgetGuards();
    expect(fn () => $this->gateway->queue($second, null, '0712345678', 'No fallback', 'test', (string) str()->uuid()))->toThrow(ValidationException::class);
    $target->enabled = true;
    $target->api_token = null;
    $target->save();
    expect(fn () => $this->gateway->queue($second, null, '0712345678', 'No token', 'test', (string) str()->uuid()))->toThrow(ValidationException::class);
    Http::assertSentCount(2);
});

it('classifies HTTP outcomes conservatively and drops provider bodies', function (int $http, string $body, string $state, ?string $reason) {
    fakeSmsSetting($this->admin);
    Http::fake([$this->endpoint => Http::response($body, $http)]);
    $row = $this->gateway->queue($this->admin, $this->admin->branch_id, '0712345678', 'Provider test', 'test', (string) str()->uuid());
    $this->gateway->deliver($row->id);
    $row->refresh();
    expect($row->status)->toBe($state)->and($row->failure_reason)->toBe($reason)
        ->and($row->provider_http_status)->toBe($http)->and((bool) $row->sent_at)->toBe($state === 'accepted')
        ->and(json_encode($row->getAttributes()))->not->toContain('sensitive-response');
})->with([
    'accepted' => [200, '{"fixture":true}', 'accepted', null],
    'accepted empty' => [202, '', 'accepted', null],
    'invalid token' => [401, '{"debug":"sensitive-response"}', 'failed', 'unauthorized'],
    'forbidden' => [403, '', 'failed', 'forbidden'],
    'rate limited' => [429, '', 'failed', 'rate_limited'],
    'server failure' => [500, '', 'unknown', 'response'],
    'malformed' => [200, '<h1>sensitive-response</h1>', 'unknown', 'response'],
    'ambiguous' => [200, '{}', 'unknown', 'response'],
    'redirect' => [302, '', 'unknown', 'response'],
]);

it('never retries an ambiguous connection and claims duplicate jobs only once', function () {
    fakeSmsSetting($this->admin);
    $calls = 0;
    Http::fake([$this->endpoint => function () use (&$calls) {
        $calls++;
        throw new ConnectionException('Credential and phone would be sensitive here');
    }]);
    $key = (string) str()->uuid();
    $enqueue = fn () => $this->gateway->queue($this->admin, $this->admin->branch_id, '0712345678', 'Duplicate test', 'test', $key);
    $row = $enqueue();
    expect($enqueue()->id)->toBe($row->id);
    Queue::assertPushed(SendSmsNotification::class, 1);
    $this->gateway->deliver($row->id);
    $this->gateway->deliver($row->id);
    expect($calls)->toBe(1)->and($row->refresh()->status)->toBe('unknown')->and($row->failure_reason)->toBe('connection');
    expect(fn () => $this->gateway->retry($this->admin, $row->id))->toThrow(ValidationException::class);
});

it('rate limits Test SMS and locks a bounded manual retry after a definite rejection', function () {
    fakeSmsSetting($this->admin);
    Http::fake([$this->endpoint => Http::sequence()->push('', 429)->push(['fixture' => true], 200)]);
    $enqueue = fn () => $this->gateway->queue($this->admin, $this->admin->branch_id, '0712345678', 'Retry test', 'test', (string) str()->uuid());
    $row = $enqueue();
    $enqueue();
    $enqueue();
    expect($enqueue)->toThrow(ValidationException::class);
    $this->gateway->deliver($row->id);
    expect($row->refresh()->retryable())->toBeFalse();
    $this->travel(61)->seconds();
    expect($this->gateway->retry($this->admin, $row->id)->status)->toBe('queued');
    expect(fn () => $this->gateway->retry($this->admin, $row->id))->toThrow(ValidationException::class);
    $this->gateway->deliver($row->id);
    expect($row->refresh()->status)->toBe('accepted')->and($row->attempts)->toBe(2);
    expect(fn () => $this->gateway->retry($this->admin, $row->id))->toThrow(ValidationException::class);
    Http::assertSentCount(2);
});

it('protects credentials and logs by tenant, branch and permission on GET and Livewire actions', function () {
    $second = fakeSmsCompany($this);
    fakeSmsSetting($this->admin);
    fakeSmsSetting($second, 'fake-other-company-secret');
    $other = $this->gateway->queue($second, null, '0712345678', 'Other company message', 'test', (string) str()->uuid());
    $this->actingAs($this->admin)->withSession(['staff_locale' => 'en']);
    $this->get(route('settings.sms.logs'))->assertOk()->assertDontSee('Other company message');
    Volt::test('settings.sms-logs')->call('viewDetails', $other->id)->assertNotFound();
    $secondBranch = Branch::withoutGlobalScopes()->create(['company_id' => $this->admin->company_id, 'name' => 'Another branch', 'code' => 'OTHER']);
    $restricted = User::factory()->create(['company_id' => $this->admin->company_id, 'branch_id' => $secondBranch->id]);
    $branchMessage = $this->gateway->queue($this->admin, $this->admin->branch_id, '0712345678', 'First branch message', 'test', (string) str()->uuid());
    $this->actingAs($restricted);
    $this->get(route('settings.sms'))->assertForbidden();
    $this->get(route('settings.sms.logs'))->assertForbidden();
    $this->post(route('settings.sms.update'), ['sms_api_token' => 'bad'])->assertForbidden();
    Volt::test('settings.sms')->assertForbidden();
    expect(fn () => $this->gateway->queue($restricted, $restricted->branch_id, '0712345678', 'Unauthorized', 'test', (string) str()->uuid()))
        ->toThrow(HttpException::class);
    $restricted->givePermissionTo(['sms.logs.view', 'sms.logs.retry']);
    $this->get(route('settings.sms.logs'))->assertOk()->assertDontSee('First branch message');
    Volt::test('settings.sms-logs')->call('viewDetails', $branchMessage->id)->assertNotFound();
    expect(DB::table('sms_notifications')->count())->toBe(2);
});

it('queues test SMS from settings without sending it in the request', function () {
    fakeSmsSetting($this->admin);
    $this->actingAs($this->admin);
    Http::fake();
    Volt::test('settings.sms')->set('sms_phone', '0612345678')->set('sms_message', 'SMS ya majaribio')
        ->call('sendTest')->assertHasNoErrors()->call('sendTest')->assertHasNoErrors();
    expect(SmsNotification::firstOrFail()->recipient_phone)->toBe('+255612345678');
    Queue::assertPushed(SendSmsNotification::class, 1);
    Http::assertNothingSent();
});

it('dispatches only after commit and distinguishes unclaimed recovery from an interrupted request', function () {
    fakeSmsSetting($this->admin);
    $enqueue = fn () => $this->gateway->queue($this->admin, $this->admin->branch_id, '0712345678', 'Recovery test', 'test', (string) str()->uuid());

    DB::beginTransaction();
    try {
        $enqueue();
        Queue::assertNothingPushed();
    } finally {
        DB::rollBack();
    }
    Queue::assertNothingPushed();
    expect(SmsNotification::count())->toBe(0);

    $row = $enqueue();
    $interrupted = $enqueue();
    Queue::assertPushed(SendSmsNotification::class, 2);
    $stale = now()->subMinutes(10);
    DB::table('sms_notifications')->where('id', $row->id)->update(['queued_at' => $stale, 'updated_at' => $stale]);
    DB::table('sms_notifications')->where('id', $interrupted->id)->update(['status' => 'sending', 'attempted_at' => $stale]);
    $this->gateway->recover();
    $this->gateway->recover();
    Queue::assertPushed(SendSmsNotification::class, 3);
    expect($row->refresh()->status)->toBe('queued')
        ->and($interrupted->refresh()->status)->toBe('unknown')
        ->and($interrupted->retryable())->toBeFalse();
});
