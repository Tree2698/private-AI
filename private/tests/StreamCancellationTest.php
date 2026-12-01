<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/Bootstrap.php';
$id = str_repeat('a',32);
$task = str_repeat('b',32);
\App\StreamCancellation::begin($id,$task);
assert(!\App\StreamCancellation::isMarked($id,$task));
\App\StreamCancellation::mark($id,$task);
assert(\App\StreamCancellation::isMarked($id,$task));
\App\StreamCancellation::clear($id,$task);
assert(!\App\StreamCancellation::isMarked($id,$task));
try { \App\StreamCancellation::mark($id,$task); throw new \RuntimeException('expected missing task'); }
catch(\App\ApiException $e) { assert($e->httpStatus===409); }
echo "StreamCancellationTest: OK\n";
