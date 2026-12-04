<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

test('a cold session resolves its identity once and keeps company reads scoped', function (string $guardName, string $path) {
    $staffCompany = Company::create([
        'company_name' => 'Staff Fixture', 'business_type' => 'Hardware Store',
        'phone' => '+255700123452', 'whatsapp_number' => '+255700123452',
    ]);
    Setting::create(['company_id' => $staffCompany->id, 'company_name' => $staffCompany->company_name]);
    $staff = User::factory()->create(['company_id' => $staffCompany->id, 'is_system_owner' => false]);
    $otherCompany = Company::create([
        'company_name' => 'Memory Fixture', 'business_type' => 'Hardware Store',
        'phone' => '+255700123451', 'whatsapp_number' => '+255700123451',
    ]);
    Setting::create(['company_id' => $otherCompany->id, 'company_name' => 'Memory Fixture']);
    $customer = Customer::create(['company_id' => $otherCompany->id, 'name' => 'Memory Customer', 'phone' => '+255700123450']);
    $account = CustomerAccount::create([
        'company_id' => $otherCompany->id, 'customer_id' => $customer->id,
        'name' => $customer->name, 'phone' => $customer->phone,
        'email' => 'memory-customer@example.test', 'password' => 'fixture-password', 'status' => 'active',
    ]);
    $identity = $guardName === 'web' ? $staff : $account;
    $guard = Auth::guard($guardName);
    $guard->forgetUser();

    // Use the actual session provider. actingAs() preloads the guard and hides the recursion.
    $this->withSession([$guard->getName() => $identity->getAuthIdentifier()]);
    $this->withoutExceptionHandling();

    $connection = DB::connection();
    $identityReads = 0;
    $queries = 0;
    $measuring = true;
    $connection->beforeExecuting(function (string $sql) use (&$queries, &$identityReads, &$measuring, $identity): void {
        if (! $measuring) {
            return;
        }

        // Stop the broken revision before OOM. The application never logs the bindings.
        expect(++$queries)->toBeLessThan(50);
        if (preg_match('/^select \* from [`"]?'.preg_quote($identity->getTable(), '/').'[`"]? where/i', $sql)) {
            $identityReads++;
        }
    });

    try {
        $this->get($path)->assertOk()->assertJsonPath('name', $identity->company->company_name);
        expect($identityReads)->toBe(1);
        expect(Setting::query()->pluck('company_id')->unique()->values()->all())->toEqual([$identity->company_id]);
    } finally {
        $measuring = false;
    }
})->with([
    'staff manifest' => ['web', '/manifest.webmanifest'],
    'customer manifest' => ['customer', '/manifest.webmanifest?portal=customer'],
]);
