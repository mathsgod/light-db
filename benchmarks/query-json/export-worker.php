<?php
declare(strict_types=1);

use Light\Db\Database;
use Light\Db\Model;

$mode = $argv[2] ?? '';
if (!in_array($mode, ['models', 'readonly-cursor', 'projected-stream'], true)) {
    throw new InvalidArgumentException('Invalid export benchmark mode.');
}

require dirname(__DIR__, 2).'/vendor/autoload.php';

final class BenchmarkExportUser extends Model
{
    protected static $_table = 'bench_json_users';
}

$pdo = connection();
Database::setDefault(new Database($pdo));
// Warm schema and first-use query code, without buffering a large result.
if (BenchmarkExportUser::Get(1) === null) {
    throw new RuntimeException('Warmup record is missing.');
}

$csv = tmpfile();
if ($csv === false) {
    throw new RuntimeException('Could not open temporary CSV.');
}

$pdo->calls = 0;
memory_reset_peak_usage();
$start = hrtime(true);
$query = BenchmarkExportUser::Query()->orderBy('user_id');
$rows = match ($mode) {
    'models' => $query,
    'readonly-cursor' => $query->asReadOnly()->cursor(),
    'projected-stream' => $query->streamRows('user_id', 'name', 'email'),
};
$first = null;
$written = 0;
foreach ($rows as $row) {
    $fields = $row instanceof Model
        ? [$row->user_id, $row->name, $row->email]
        : [$row['user_id'], $row['name'], $row['email']];
    if (fputcsv($csv, $fields, escape: '') === false) {
        throw new RuntimeException('Could not write CSV row.');
    }
    $first ??= hrtime(true);
    ++$written;
}
if (!fflush($csv)) {
    throw new RuntimeException('Could not flush CSV.');
}
$done = hrtime(true);
$rss = getrusage()['ru_maxrss'];
$heap = memory_get_peak_usage(false);
$calls = $pdo->calls;

if ($written !== $count || $first === null) {
    throw new RuntimeException('Incorrect CSV row count.');
}
$bytes = ftell($csv);
rewind($csv);
$hash = hash_init('sha256');
hash_update_stream($hash, $csv);
fclose($csv);

echo json_encode([
    'mode' => $mode,
    'rows' => $written,
    'first_ms' => ($first - $start) / 1e6,
    'total_ms' => ($done - $start) / 1e6,
    'peak_rss_mib' => $rss / 1024,
    'php_peak_mib' => $heap / 1048576,
    'pdo_calls' => $calls,
    'csv_bytes' => $bytes,
    'checksum' => hash_final($hash),
], JSON_THROW_ON_ERROR), "\n";
