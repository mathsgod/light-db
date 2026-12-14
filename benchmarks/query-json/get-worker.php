<?php
declare(strict_types=1);

use Light\Db\Database;
use Light\Db\Model;

$mode = $argv[2] ?? '';
if (!in_array($mode, ['cold', 'new-database', 'metadata-ready', 'reused-database'], true)) {
    throw new InvalidArgumentException('Invalid Get benchmark mode.');
}

require dirname(__DIR__, 2).'/vendor/autoload.php';

final class BenchmarkGetUser extends Model
{
    protected static $_table = 'bench_plain_users';
}

$pdo = connection();
$database = new Database($pdo);
Database::setDefault($database);
$id = intdiv($count + 1, 2);
$metadata = null;

if ($mode !== 'cold') {
    if (BenchmarkGetUser::Get($id) === null) {
        throw new RuntimeException('Warmup record is missing.');
    }
    if ($mode !== 'reused-database') {
        $database = new Database($pdo);
        Database::setDefault($database);
    }
}

if ($mode === 'metadata-ready') {
    $pdo->calls = 0;
    $start = hrtime(true);
    $database->metadata(BenchmarkGetUser::class);
    $metadata = [
        'ms' => (hrtime(true) - $start) / 1e6,
        'pdo_calls' => $pdo->calls,
    ];
}

$pdo->calls = 0;
$start = hrtime(true);
$user = BenchmarkGetUser::Get($id);
$elapsed = (hrtime(true) - $start) / 1e6;
$calls = $pdo->calls;

$expected = [
    'user_id' => $id,
    'name' => 'User '.$id,
    'email' => 'user'.$id.'@example.test',
    'age' => 18 + $id % 63,
    'balance' => sprintf('%d.%02d', $id % 10000, $id % 100),
    'created_at' => '2026-01-01 12:00:00',
    'payload' => str_repeat('x', 128),
];
$actual = $user?->toArray();
if ($actual === null || count($actual) !== count($expected) || array_diff_key($actual, $expected) !== []) {
    throw new RuntimeException('Get returned an unexpected record shape.');
}
foreach ($expected as $key => $value) {
    if ($actual[$key] !== $value) {
        throw new RuntimeException('Get returned an unexpected value for '.$key);
    }
}

echo json_encode([
    'mode' => $mode,
    'get_ms' => $elapsed,
    'get_pdo_calls' => $calls,
    'metadata' => $metadata,
], JSON_THROW_ON_ERROR), "\n";
