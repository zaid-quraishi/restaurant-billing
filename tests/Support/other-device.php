<?php

// The other device in ConcurrentWritesTest: a separate process with its own connection.
//
// Runs the given statements in a transaction, reports "ready", and keeps the transaction open
// until somebody is blocked by it. Then it commits, while that request is still waiting.

$input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);

$db = new PDO($input['dsn'], $input['username'], $input['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->beginTransaction();
foreach ($input['statements'] as [$sql, $bindings]) {
    $db->prepare($sql)->execute($bindings);
}
echo "ready\n";

$blocked = $db->prepare('select count(*) from pg_locks where not granted and pg_backend_pid() = any(pg_blocking_pids(pid))');
$deadline = microtime(true) + 5;
do {
    usleep(20_000);
    $blocked->execute();
    $waited = (int) $blocked->fetchColumn() > 0;
} while (! $waited && microtime(true) < $deadline);

$db->commit();
echo $waited ? "somebody waited\n" : "nobody waited\n";
