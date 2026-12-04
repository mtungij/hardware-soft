<?php

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

test('projection regression uses the isolated database', function () {
    if (DB::getDriverName() === 'sqlite') {
        expect(DB::connection()->getDatabaseName())
            ->toBe(':memory:');

        return;
    }

    $connection = DB::selectOne(
        'SELECT DATABASE() AS db,
        @@socket AS socket,
        CURRENT_USER() AS authenticated_user'
    );

    expect(app()->environment())->toBe('testing')
        ->and(DB::getDriverName())->toBe('mysql')
        ->and($connection->db)
        ->toBe(getenv('TEST_SAFE_DB_DATABASE'))
        ->and($connection->socket)
        ->toBe(getenv('TEST_SAFE_DB_SOCKET'))
        ->and($connection->authenticated_user)
        ->toBe(getenv('TEST_SAFE_DB_USERNAME').'@localhost');
});
