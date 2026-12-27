<?php

// Run by AsxSqliteHandlerTest, several times at once: php claim.php <file> <context> <start time> <vendor>
// Prints 1 if this process got the action

use Michel\AsxBundle\AsxSqliteHandler;

require $argv[4].'/autoload.php';
// The bundle itself: always the sources next to these tests
require dirname(__DIR__, 2).'/src/AsxActionHandler.php';
require dirname(__DIR__, 2).'/src/AsxSqliteHandler.php';

$handler = new AsxSqliteHandler(['path' => $argv[1]]);
while (microtime(true) < (float) $argv[3]) {
    usleep(100);
}
// The first use also creates the file and its tables, at the same time in every process
$handler->save('own-'.getmypid(), AsxSqliteHandler::GUEST, '', '', [], time() + 60);
echo $argv[2] === '' ? 1 : (int) $handler->claim($argv[2], 0);
