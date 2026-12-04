<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        if (! $app->environment('testing')) {
            throw new RuntimeException(
                'Database safety: testing environment required.'
            );
        }

        $connection = DB::connection();

        if ($connection->getDriverName() === 'sqlite') {
            if ($connection->getDatabaseName() !== ':memory:') {
                throw new RuntimeException(
                    'Database safety: only in-memory SQLite is allowed.'
                );
            }

            return $app;
        }

        if ($connection->getDriverName() !== 'mysql') {
            throw new RuntimeException(
                'Database safety: unsupported test driver.'
            );
        }

        $expectedDatabase = getenv('TEST_SAFE_DB_DATABASE');
        $expectedUser = getenv('TEST_SAFE_DB_USERNAME');
        $expectedSocket = getenv('TEST_SAFE_DB_SOCKET');

        if (
            ! $expectedDatabase
            || ! str_ends_with($expectedDatabase, '_test')
            || ! $expectedUser
            || strtolower($expectedUser) === 'root'
            || ! $expectedSocket
        ) {
            throw new RuntimeException(
                'Database safety: explicit isolated MySQL test configuration required.'
            );
        }

        if (
            $connection->getDatabaseName() !== $expectedDatabase
            || $connection->getConfig('username') !== $expectedUser
            || $connection->getConfig('unix_socket') !== $expectedSocket
        ) {
            throw new RuntimeException(
                'Database safety: unsafe MySQL configuration.'
            );
        }

        $actual = $connection->selectOne(
            'SELECT DATABASE() AS db,
            @@socket AS socket,
            CURRENT_USER() AS authenticated_user'
        );

        if (
            $actual->db !== $expectedDatabase
            || $actual->socket !== $expectedSocket
            || $actual->authenticated_user !== $expectedUser.'@localhost'
        ) {
            throw new RuntimeException(
                'Database safety: unexpected MySQL connection.'
            );
        }

        return $app;
    }
}
