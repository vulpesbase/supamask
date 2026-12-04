<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use Supamask\Security\BlockRecord;
use Supamask\Security\JsonFileBlockRecordStore;
use Supamask\Security\PersistentBlocklist;

$mode = $argv[1] ?? '';
$path = $argv[2] ?? '';
$identity = $argv[3] ?? '';
$store = new JsonFileBlockRecordStore($path);

if ($mode === 'list') {
    echo json_encode(array_map(static fn (BlockRecord $record): array => $record->toArray(), $store->all()), JSON_THROW_ON_ERROR);
    exit(0);
}

if ($mode === 'contains') {
    $evaluator = new PersistentBlocklist($store);
    echo $evaluator->contains($identity) ? "blocked\n" : "allowed\n";
    exit(0);
}

if ($mode !== 'barrier-add' || $identity === '') {
    fwrite(STDERR, "Invalid worker arguments.\n");
    exit(2);
}

fwrite(STDOUT, "READY\n");
fflush(STDOUT);
if (fgets(STDIN) !== "GO\n") {
    fwrite(STDERR, "Worker start signal was not received.\n");
    exit(3);
}

$inserted = $store->add(new BlockRecord(
    $identity,
    new DateTimeImmutable('2026-12-04T10:00:00.000000Z'),
));
fwrite(STDOUT, $inserted ? "INSERTED\n" : "DUPLICATE\n");
