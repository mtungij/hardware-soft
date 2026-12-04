<?php

// Router for a local PHP web server using only the synthetic memory fixture.
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$source = realpath(getenv('HARDEX_MEMORY_SOURCE') ?: __DIR__.'/../..');
if (PHP_SAPI !== 'cli-server' || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'hardex_backfill_validation'
    || getenv('DB_URL') !== ''
    || getenv('DB_SOCKET') !== '/home/james/hardex-mysql-ssd/mysql.sock'
    || getenv('DB_USERNAME') !== 'hardex_backfill_test') {
    throw new RuntimeException('Run this router only on the private MySQL fixture.');
}

$asset = realpath($source.'/public'.rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? ''));
if ($asset && str_starts_with($asset, $source.'/public/') && is_file($asset) && ! str_ends_with($asset, '.php')) {
    return false;
}

$autoload = require __DIR__.'/../../vendor/autoload.php';
foreach (['App\\' => 'app', 'Database\\Seeders\\' => 'database/seeders'] as $prefix => $directory) {
    $autoload->addPsr4($prefix, $source.'/'.$directory, true);
    $classes = [];
    foreach ($autoload->getClassMap() as $class => $file) {
        if (str_starts_with($class, $prefix)) {
            $classes[$class] = $source.'/'.$directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        }
    }
    $autoload->addClassMap($classes);
}
$request = Request::capture();
$started = hrtime(true);
$attempts = $completed = 0;
$queryMs = 0.0;
$slowest = [];
$lastQuery = null;
$metadataReads = 0;
$sampled = 0;
$emergencyMemory = str_repeat(' ', 256 * 1024);
$status = null;
register_shutdown_function(function () use (
    &$emergencyMemory, &$status, &$attempts, &$completed, &$metadataReads, &$queryMs, &$lastQuery, &$slowest, $request, $started
): void {
    $emergencyMemory = null;
    $fatal = error_get_last();
    $oom = str_contains($fatal['message'] ?? '', 'Allowed memory size');
    error_log(json_encode([
        'metrics' => true, 'path' => $request->path(), 'status' => $status ?? ($oom ? 500 : null), 'limit' => ini_get('memory_limit'),
        'probe' => substr(preg_replace('/[^a-zA-Z0-9-]/', '', $request->header('X-Memory-Probe', '')), 0, 60),
        'peak_bytes' => memory_get_peak_usage(true), 'attempts' => $attempts, 'completed' => $completed,
        'metadata_reads' => $metadataReads, 'query_ms' => round($queryMs, 2),
        'response_ms' => round((hrtime(true) - $started) / 1e6, 2), 'last_query' => $lastQuery,
        'slowest' => $slowest,
        'oom' => $oom, 'fatal_location' => $oom ? basename($fatal['file']).':'.$fatal['line'] : null,
    ]));
    if ($oom) {
        // Capture the original failure before Laravel's renderer can re-enter a broken guard.
        if (! headers_sent()) {
            http_response_code(500);
        }
        exit(1);
    }
});
$app = require $source.'/bootstrap/app.php';
$app->instance('request', $request);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$config = config('database.connections.mysql');
if (! $app->environment('testing') || config('database.default') !== 'mysql'
    || $config['database'] !== 'hardex_backfill_validation'
    || $config['username'] !== 'hardex_backfill_test' || filled($config['url'])
    || $config['unix_socket'] !== getenv('DB_SOCKET')) {
    throw new RuntimeException('Unexpected database configuration for the memory fixture.');
}

$connection = DB::connection();

$actual = $connection->selectOne(
    'SELECT DATABASE() AS db, @@socket AS socket, CURRENT_USER() AS db_user'
);

if (
    $actual->db !== 'hardex_backfill_validation'
    || $actual->socket !== '/home/james/hardex-mysql-ssd/mysql.sock'
    || $actual->db_user !== 'hardex_backfill_test@localhost'
) {
    throw new RuntimeException('Unsafe benchmark database connection.');
}

$profile = getenv('HARDEX_DASHBOARD_PROFILE') === '1';
$signatures = [];
$statements = [];
$queryOrigin = null;
$renderMs = 0.0;
$renderQueryMs = 0.0;
if ($profile) {
    Livewire\on('render', function ($component) use (&$renderMs, &$renderQueryMs, &$queryMs) {
        if ($component->getName() !== 'dashboard') {
            return;
        }

        $startedRendering = hrtime(true);
        $sqlBeforeRender = $queryMs;

        return function ($html) use (&$renderMs, &$renderQueryMs, &$queryMs, $startedRendering, $sqlBeforeRender) {
            $renderMs += (hrtime(true) - $startedRendering) / 1e6;
            $renderQueryMs += $queryMs - $sqlBeforeRender;

            return $html;
        };
    });
}
$compiledViews = rtrim((string) config('view.compiled'), '/').'/';
$connection->beforeExecuting(function (string $sql) use (&$attempts, &$lastQuery, &$metadataReads, &$sampled, $request, $profile, &$queryOrigin, $source, $compiledViews): void {
    $attempts++;
    $table = preg_match('/\\bfrom +[`"]?([a-z_][a-z0-9_]*(?:\\.[a-z_][a-z0-9_]*)?)/i', $sql, $parts) ? $parts[1] : null;
    $lastQuery = [
        'table' => $table,
        'select_all' => str_starts_with(strtolower($sql), 'select * from'),
        'metadata_table' => null,
    ];
    if ($table === 'stock_movements' && preg_match('/^select \* from `stock_movements` where (?:`[a-z_]+`(?:\.`[a-z_]+`)? = \?)(?: and `[a-z_]+`(?:\.`[a-z_]+`)? = \?)*$/i', $sql)) {
        $lastQuery['sql'] = $sql;
    }
    if ($table === 'information_schema.columns') {
        $metadataReads++;
        if (preg_match("/table_name = '([a-z_]+)'/i", $sql, $parts)) {
            $lastQuery['metadata_table'] = $parts[1];
        }
    }

    if ($profile) {
        $queryOrigin = null;
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 64);
        foreach ($frames as $index => $frame) {
            $file = $frame['file'] ?? '';
            if (str_starts_with($file, $compiledViews)
                && preg_match('#/\*\*PATH (.+?) ENDPATH\*\*/#', file_get_contents($file), $view)) {
                $queryOrigin = substr($view[1], strlen($source) + 1).' render (compiled line '.$frame['line'].')';
                break;
            }
            if (str_starts_with($file, $source.'/app/') || str_starts_with($file, $source.'/routes/')
                || str_starts_with($file, $source.'/resources/views/')) {
                $caller = $frames[$index + 1] ?? [];
                $method = isset($caller['class']) ? class_basename($caller['class']).'::'.$caller['function'] : ($caller['function'] ?? '');
                $queryOrigin = substr($file, strlen($source) + 1).':'.$frame['line'].($method ? ' '.$method : '');
                break;
            }
        }
    }

    // Sample before PDO executes. Track constant-size state and avoid logging SQL binds or cookies.
    if (($attempts & ($attempts - 1)) === 0 && $sampled++ < 20 && getenv('HARDEX_MEMORY_TRACE') === '1') {
        $scopeCalls = array_values(array_filter(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40),
            fn (array $frame) => ($frame['class'] ?? '') === 'App\\Models\\Scopes\\CompanyScope'));
        error_log(json_encode([
            'path' => $request->path(), 'attempt' => $attempts, 'query' => $lastQuery,
            'memory' => memory_get_usage(true), 'scope_frames' => count($scopeCalls),
        ]));
    }
});
$connection->listen(function (QueryExecuted $event) use (&$completed, &$queryMs, &$lastQuery, &$slowest, $profile, &$signatures, &$statements, &$queryOrigin): void {
    $completed++;
    $queryMs += $event->time;
    if ($profile && count($signatures) < 1000) {
        $fingerprint = hash('sha256', $event->sql);
        $signature = hash('sha256', serialize([$event->sql, $event->bindings]));
        $signatures[$signature] = ($signatures[$signature] ?? 0) + 1;
        $statements[$fingerprint] ??= [
            'sql' => $event->sql, 'table' => $lastQuery['table'], 'count' => 0, 'total_ms' => 0.0,
            'max_ms' => -1.0, 'variants' => [], 'origins' => [],
        ];
        $statement = &$statements[$fingerprint];
        $statement['count']++;
        $statement['total_ms'] += $event->time;
        $statement['variants'][$signature] ??= ['bindings' => $event->bindings, 'count' => 0];
        $statement['variants'][$signature]['count']++;
        if ($queryOrigin !== null) {
            $statement['origins'][$queryOrigin] = true;
        }
        if ($event->time > $statement['max_ms']) {
            $statement['max_ms'] = $event->time;
            $statement['sample'] = $signature;
        }
    }
    if ($event->time >= 50 && ($event->time > ($slowest[4]['ms'] ?? 0))) {
        $slowest[] = ['ms' => $event->time, 'query' => $lastQuery];
        usort($slowest, fn ($left, $right) => $right['ms'] <=> $left['ms']);
        $slowest = array_slice($slowest, 0, 5);
    }
});

$response = $kernel->handle($request);
$status = $response->getStatusCode();
$handledMs = (hrtime(true) - $started) / 1e6;
$response->send();
$kernel->terminate($request, $response);
if ($profile && $status === 200) {
    uasort($statements, fn ($left, $right) => $right['total_ms'] <=> $left['total_ms']);
    $plans = [];
    $analyze = getenv('HARDEX_DASHBOARD_EXPLAIN') === '1';
    $pdo = $connection->getPdo();
    $observer = $analyze ? DB::build(config('database.connections.mysql'))->getPdo() : null;
    $thread = $analyze ? $pdo->query('SELECT PS_CURRENT_THREAD_ID()')->fetchColumn() : null;
    if ($analyze) {
        $pdo->exec('START TRANSACTION READ ONLY');
    }
    foreach (array_slice($statements, 0, 20, true) as $fingerprint => $statement) {
        $sql = $statement['sql'];
        $record = [
            'fingerprint' => $fingerprint, 'sql' => $sql, 'table' => $statement['table'],
            'origins' => array_keys($statement['origins']), 'count' => $statement['count'],
            'total_ms' => round($statement['total_ms'], 2),
            'duplicate_count' => $statement['count'] - count($statement['variants']),
        ];
        if ($analyze && preg_match('/^(?:select\b|with product_totals as \()/i', $sql)
            && ! preg_match('/\b(?:for update|for share|lock in share mode|into outfile|into dumpfile)\b/i', $sql)) {
            try {
                $bindings = $connection->prepareBindings($statement['variants'][$statement['sample']]['bindings']);
                $explain = $pdo->prepare('EXPLAIN '.$sql);
                $explain->execute($bindings);
                $record['plan'] = $explain->fetchAll(PDO::FETCH_ASSOC);
                $execution = $pdo->prepare('EXPLAIN ANALYZE '.$sql);
                $execution->execute($bindings);
                $record['analyze'] = $execution->fetchColumn();
                $event = $observer->prepare('SELECT ROWS_EXAMINED, TIMER_WAIT / 1000000000 AS server_ms
                    FROM performance_schema.events_statements_history_long WHERE THREAD_ID = ?
                    AND ROWS_SENT IS NOT NULL ORDER BY EVENT_ID DESC LIMIT 1');
                $query = $pdo->prepare($sql);
                $returned = $examined = $serverMs = 0;
                foreach ($statement['variants'] as $variant) {
                    $query->execute($connection->prepareBindings($variant['bindings']));
                    $returned += $query->rowCount() * $variant['count'];
                    $query->closeCursor();
                    $event->execute([$thread]);
                    $sample = $event->fetch(PDO::FETCH_ASSOC);
                    $examined = $sample === false || $examined === null ? null : $examined + $sample['ROWS_EXAMINED'] * $variant['count'];
                    $serverMs = $sample === false || $serverMs === null ? null : $serverMs + $sample['server_ms'] * $variant['count'];
                }
                $record['replay_rows_examined'] = $examined;
                $record['replay_rows_returned'] = $returned;
                $record['replay_mysql_ms'] = $serverMs === null ? null : round($serverMs, 2);
            } catch (PDOException $error) {
                $record['plan_sqlstate'] = $error->getCode();
            }
        }
        $plans[] = $record;
    }
    if ($analyze) {
        $pdo->exec('ROLLBACK');
    }
    error_log(json_encode([
        'dashboard_profile' => true, 'laravel_ms' => round($handledMs, 2),
        'livewire_render_ms' => round($renderMs, 2), 'render_query_ms' => round($renderQueryMs, 2), 'query_ms' => round($queryMs, 2),
        'duplicate_queries' => array_sum($signatures) - count($signatures), 'plans' => $plans,
    ]));
}
