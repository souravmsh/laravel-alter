<?php

/*
 * Standalone smoke test for the Laravel-independent logic (parameter order,
 * transaction resolution, rollback targeting). Run with: php tests/smoke.php
 * Full command/DB integration tests live in tests/Feature (PHPUnit + Testbench).
 */

if (! function_exists('config')) {
    function config($key = null, $default = null)
    {
        return $GLOBALS['__alter_test_config'][$key] ?? $default;
    }
}

$src = __DIR__.'/../src';
require $src.'/Services/AlterTypeDetector.php';
require $src.'/Services/AlterRepository.php';
require $src.'/Services/AlterManager.php';
require $src.'/Services/AlterStatementService.php';
require $src.'/Services/AlterRunner.php';

use Souravmsh\LaravelAlter\Services\AlterManager;
use Souravmsh\LaravelAlter\Services\AlterRunner;
use Souravmsh\LaravelAlter\Services\AlterRepository;
use Souravmsh\LaravelAlter\Services\AlterStatementService;
use Souravmsh\LaravelAlter\Services\AlterTypeDetector;

$pass = 0;
function check(bool $condition, string $label): void
{
    global $pass;

    if (! $condition) {
        throw new RuntimeException("FAILED: {$label}");
    }

    $pass++;
    echo "ok - {$label}\n";
}

try {
    // Detector, including WITH ... main verbs.
    $detector = new AlterTypeDetector;
    check($detector->detect('INSERT INTO t VALUES (1)') === 'INSERT', 'detector insert');
    check($detector->verb('WITH x AS (SELECT 1) INSERT INTO t SELECT * FROM x') === 'insert', 'detector WITH main verb insert');
    check($detector->verb('-- comment
UPDATE t SET a = 1') === 'update', 'detector comment prefix');
    check($detector->mapVerbToType('delete') === 'DELETE', 'detector map verb');

    // add(): parameter order rollback 3rd, transaction 4th.
    $manager = new AlterManager;
    (new ReflectionProperty(AlterManager::class, 'file'))->setValue($manager, '2026_01_01_000000_users');
    $manager->date('2026-01-01')
        ->add('a', 'SQL-A', 'ROLLBACK-A', true)
        ->add('b', 'SQL-B', transaction: false)
        ->add('c', 'SQL-C', '');
    $items = (new ReflectionProperty(AlterManager::class, 'items'))->getValue($manager);
    $a = $items['2026_01_01_000000_users::a'];
    check($a['rollback'] === 'ROLLBACK-A' && $a['transaction'] === true, 'add positional rollback+transaction');
    check($items['2026_01_01_000000_users::b']['transaction'] === false, 'add named transaction false');
    check($items['2026_01_01_000000_users::c']['rollback'] === null, 'add empty rollback normalized to null');

    $threw = false;
    try {
        $manager->add('a', 'SQL');
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    check($threw, 'add duplicate key rejected');

    $threw = false;
    try {
        $manager->add('', 'SQL');
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    check($threw, 'add empty key rejected');

    // Statement service targeting with stub manager/repository.
    $serviceItems = [
        ['id' => 'f::a', 'file' => 'f', 'key' => 'a', 'date' => '', 'action' => 'SQL-A', 'rollback' => 'RB-A', 'transaction' => null],
        ['id' => 'f::b', 'file' => 'f', 'key' => 'b', 'date' => '', 'action' => 'SQL-B', 'rollback' => null, 'transaction' => null],
        ['id' => 'f::c', 'file' => 'f', 'key' => 'c', 'date' => '', 'action' => 'SQL-C', 'rollback' => 'RB-C', 'transaction' => null],
    ];
    $serviceDone = [
        'f::a' => ['id' => 2, 'file' => 'f', 'key' => 'a', 'batch' => 1, 'type' => 'INSERT'],
        'f::b' => ['id' => 1, 'file' => 'f', 'key' => 'b', 'batch' => 1, 'type' => 'UPDATE'],
        'f::c' => ['id' => 3, 'file' => 'f', 'key' => 'c', 'batch' => 2, 'type' => 'SKIPPED'],
        'gone::x' => ['id' => 4, 'file' => 'gone', 'key' => 'x', 'batch' => 3, 'type' => 'INSERT'],
    ];

    $stubManager = new class($serviceItems) extends AlterManager
    {
        public function __construct(private array $stubItems) {}

        public function load(): array
        {
            return $this->stubItems;
        }
    };
    $stubRepo = new class($serviceDone) extends AlterRepository
    {
        public function __construct(private array $stubDone) {}

        public function done(): array
        {
            return $this->stubDone;
        }
    };
    $service = new AlterStatementService($stubManager, $stubRepo);

    check(array_column($service->executed(), 'key') === ['a', 'b'], 'executed excludes SKIPPED, newest first');
    check($service->orphans() === ['gone::x'], 'orphans detected');
    check($service->skippableCount('f', '*') === 0, 'skippableCount all done/skipped');
    check($service->skippableCount('f', null) === 0, 'skippableCount omitted key = whole file');

    $pendingRepo = new class([]) extends AlterRepository
    {
        public function __construct(private array $stubDone) {}

        public function done(): array
        {
            return $this->stubDone;
        }
    };
    $pendingService = new AlterStatementService($stubManager, $pendingRepo);
    check(count($pendingService->pending()) === 3, 'pending() all not-yet-run statements');
    check(array_column($pendingService->pending('f'), 'key') === ['a', 'b', 'c'], 'pending(file) whole file');
    check(array_column($pendingService->pending('f', 'b'), 'key') === ['b'], 'pending(file,key) single statement');
    check(count($pendingService->pending('f', '*')) === 3, 'pending(file,*) whole file');
    check($pendingService->pending('missing') === [], 'pending(unknown file) empty');
    check($service->pending('f', 'a') === [], 'pending(file,key) already-run statement excluded');

    $targets = $service->rollbackTargets();
    check($targets['candidates'] === [] && $targets['orphans'] === ['gone::x'], 'orphan-only newest batch blocks default rollback scope');

    $targets = $service->rollbackTargets(step: 2);
    check(array_column($targets['candidates'], 'key') === ['a', 'b'], 'step=2 candidates newest first');

    // Date normalization.
    check(AlterManager::normalizeDate('2026-01-02') === '2026-01-02', 'normalize Y-m-d');
    check(AlterManager::normalizeDate('2026/1/2') === '2026-01-02', 'normalize slashes + padding');
    check(AlterManager::normalizeDate('2026_01_02 10:11:12') === '2026-01-02', 'normalize underscores + time suffix');
    check(AlterManager::normalizeDate('2026-02-30') === null, 'normalize rejects invalid calendar date');
    check(AlterManager::normalizeDate('not-a-date') === null, 'normalize rejects junk');
    check(AlterManager::normalizeDate('') === null, 'normalize rejects empty');

    // Date-aware targeting with stub manager/repository.
    $datedItems = [
        ['id' => 'f::a', 'file' => 'f', 'key' => 'a', 'date' => '2026-01-01', 'action' => 'SQL-A', 'rollback' => 'RB-A', 'transaction' => null],
        ['id' => 'f::b', 'file' => 'f', 'key' => 'b', 'date' => '2026/01/02', 'action' => 'SQL-B', 'rollback' => 'RB-B', 'transaction' => null],
        ['id' => 'f::c', 'file' => 'f', 'key' => 'c', 'date' => '2026-01-02 10:00:00', 'action' => 'SQL-C', 'rollback' => 'RB-C', 'transaction' => null],
        ['id' => 'g::d', 'file' => 'g', 'key' => 'd', 'date' => '2026-01-02', 'action' => 'SQL-D', 'rollback' => 'RB-D', 'transaction' => null],
    ];
    $datedDone = [
        'f::a' => ['id' => 10, 'file' => 'f', 'key' => 'a', 'batch' => 1, 'type' => 'INSERT', 'date' => '2026-01-01'],
        'f::b' => ['id' => 11, 'file' => 'f', 'key' => 'b', 'batch' => 1, 'type' => 'INSERT', 'date' => null],
        'f::c' => ['id' => 12, 'file' => 'f', 'key' => 'c', 'batch' => 2, 'type' => 'INSERT', 'date' => '2025-12-31'],
        'g::d' => ['id' => 13, 'file' => 'g', 'key' => 'd', 'batch' => 2, 'type' => 'INSERT', 'date' => '2026-01-02'],
        'gone::x' => ['id' => 14, 'file' => 'gone', 'key' => 'x', 'batch' => 3, 'type' => 'INSERT', 'date' => '2026-01-01'],
        'gone2::y' => ['id' => 15, 'file' => 'gone2', 'key' => 'y', 'batch' => 3, 'type' => 'INSERT', 'date' => null],
    ];
    $datedManager = new class($datedItems) extends AlterManager
    {
        public function __construct(private array $stubItems) {}

        public function load(): array
        {
            return $this->stubItems;
        }
    };
    $datedRepo = new class($datedDone) extends AlterRepository
    {
        public function __construct(private array $stubDone) {}

        public function done(): array
        {
            return $this->stubDone;
        }
    };
    $datedService = new AlterStatementService($datedManager, $datedRepo);

    $noneDone = new class([]) extends AlterRepository
    {
        public function __construct(private array $stubDone) {}

        public function done(): array
        {
            return $this->stubDone;
        }
    };
    $datedPending = new AlterStatementService($datedManager, $noneDone);
    check(array_column($datedPending->pending(null, null, '2026-01-02'), 'key') === ['b', 'c', 'd'], 'pending(date) across files, normalized');
    check(array_column($datedPending->pending('f', null, '2026-01-02'), 'key') === ['b', 'c'], 'pending(file,date)');
    check($datedPending->pending('f', 'b', '2026-01-01') === [], 'pending(file,key,date) intersection miss');
    check($datedPending->skippableCount(null, null, '2026-01-02') === 3, 'skippableCount by date without file');

    // Stored date wins over the file date in executed().
    $executedC = array_values(array_filter($datedService->executed(), fn ($i) => $i['key'] === 'c'))[0];
    check($executedC['date'] === '2025-12-31', 'executed prefers stored date over file date');

    // b has no stored date, so its file date (2026/01/02) is used.
    $targets = $datedService->rollbackTargets(date: '2026-01-02');
    check(array_column($targets['candidates'], 'key') === ['d', 'b'] && $targets['orphans'] === [], 'rollbackTargets(date) newest first, orphans by stored date');

    $targets = $datedService->rollbackTargets(date: '2026-01-01');
    check(array_column($targets['candidates'], 'key') === ['a'] && $targets['orphans'] === ['gone::x'], 'rollbackTargets(date) orphan with matching stored date');

    $targets = $datedService->rollbackTargets(date: '2026-01-01', file: 'f', key: 'a');
    check(array_column($targets['candidates'], 'key') === ['a'] && $targets['orphans'] === [], 'rollbackTargets(date,file,key) intersection');

    $threw = false;
    try {
        $datedService->rollbackTargets(step: 1, date: '2026-01-01');
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    check($threw, 'rollbackTargets step+date rejected');

    check(array_column($datedService->status('2026-01-02'), 'key') === ['b', 'd'], 'status(date) uses effective date');
    check($datedService->orphans('2026-01-01') === ['gone::x'], 'orphans(date) excludes unknown-date orphans');

    $threw = false;
    try {
        $datedPending->skippableCount(null, null);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    check($threw, 'skippableCount without file or date rejected');

    // Backfill map: only done rows with a missing date, normalized.
    $backfillRepo = new class($datedDone) extends AlterRepository
    {
        public array $filled = [];

        public function __construct(private array $stubDone) {}

        public function done(): array
        {
            return $this->stubDone;
        }

        public function fillMissingDates(array $datesById): void
        {
            $this->filled = $datesById;
        }
    };
    $backfillService = new AlterStatementService($datedManager, $backfillRepo);
    check($backfillService->backfillDates() === 1 && $backfillRepo->filled === ['f::b' => '2026-01-02'], 'backfillDates fills only missing stored dates');

    // Transaction resolution matrix.
    $runner = new AlterRunner($stubRepo, $detector);
    $resolve = new ReflectionMethod(AlterRunner::class, 'resolveTransaction');
    $matrix = [
        [false, true, 'off'], [false, null, 'off'],
        [true, false, 'off'], [true, true, 'force'], [true, null, 'auto'],
        [null, true, 'force'], [null, false, 'off'], [null, null, 'auto'],
        ['false', true, 'off'],
    ];
    foreach ($matrix as [$global, $local, $expected]) {
        $GLOBALS['__alter_test_config']['alter.default_transaction'] = $global;
        check(
            $resolve->invoke($runner, $local) === $expected,
            'resolve global='.var_export($global, true).' local='.var_export($local, true)." => {$expected}"
        );
    }

    echo "\nAll {$pass} smoke checks passed.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "\n{$e->getMessage()}\n");
    exit(1);
}
