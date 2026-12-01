<?php
declare(strict_types=1);

if (PHP_OS_FAMILY !== 'Windows') {
    echo "ConversationSymlinkTest: Windows junction test skipped\n";
    exit;
}

// All tested classes resolve __DIR__ inside TEMP. Never load real storage,
// database, configuration, or Bootstrap.
$tmp = rtrim(sys_get_temp_dir(), '\\/') . '/private-ai-junction-' . bin2hex(random_bytes(8));
$project = $tmp . '/project';
$chatId = bin2hex(random_bytes(16));
$uploadId = bin2hex(random_bytes(16));
$artifactId = bin2hex(random_bytes(16));
mkdir($project . '/app', 0700, true);
foreach (['ApiException', 'ArtifactRepository', 'ConversationWorkspace'] as $class) {
    if (!copy(dirname(__DIR__) . '/app/' . $class . '.php', $project . '/app/' . $class . '.php')) {
        throw new RuntimeException('Unable to copy the isolated path fixture');
    }
}
$script = <<<'POWERSHELL'
param([string]$Root, [string]$Action, [string]$ChatId, [string]$UploadId, [string]$ArtifactId)
$ErrorActionPreference = 'Stop'
$rootPath = [IO.Path]::GetFullPath($Root).TrimEnd('\', '/')
$tempPath = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\', '/')
if ([IO.Directory]::GetParent($rootPath).FullName -ne $tempPath -or
    [IO.Path]::GetFileName($rootPath) -notmatch '^private-ai-junction-[a-f0-9]{16}$') {
    throw 'Fixture root must be the generated directory directly inside TEMP'
}
foreach ($id in @($ChatId, $UploadId, $ArtifactId)) {
    if ($id -notmatch '^[a-f0-9]{32}$') { throw 'Invalid fixture ID' }
}
function Remove-FixtureTree([string]$Path) {
    $full = [IO.Path]::GetFullPath($Path)
    if ($full -ne $rootPath -and -not $full.StartsWith($rootPath + '\', [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Fixture cleanup escaped its TEMP directory'
    }
    $item = Get-Item -LiteralPath $Path -Force
    if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) {
        # Remove only the junction; never enumerate or recursively delete its target.
        Remove-Item -LiteralPath $Path -Force
        return
    }
    if ($item.PSIsContainer) {
        foreach ($child in Get-ChildItem -LiteralPath $Path -Force) {
            Remove-FixtureTree $child.FullName
        }
    }
    Remove-Item -LiteralPath $Path -Force
}
$project = Join-Path $rootPath 'project'
$storage = Join-Path $project 'storage'
$outside = Join-Path $rootPath 'outside'
switch ($Action) {
    'setup' {
        foreach ($path in @((Join-Path $storage 'artifacts'), (Join-Path $outside 'uploads'), (Join-Path $outside 'artifacts'), (Join-Path $outside 'new-uploads'), (Join-Path $outside "storage/conversations/$ChatId/uploads"))) {
            New-Item -ItemType Directory -Path $path -Force | Out-Null
        }
        [IO.File]::WriteAllText((Join-Path $outside "uploads/$UploadId.txt"), 'OUTSIDE_UPLOAD')
        [IO.File]::WriteAllText((Join-Path $outside "artifacts/$ArtifactId.md"), 'OUTSIDE_ARTIFACT')
        [IO.File]::WriteAllText((Join-Path $outside "new-uploads/$UploadId.txt"), 'OUTSIDE_NEW_UPLOAD')
        New-Item -ItemType Junction -Path (Join-Path $storage 'uploads') -Target (Join-Path $outside 'uploads') | Out-Null
        New-Item -ItemType Junction -Path (Join-Path $storage "artifacts/$ChatId") -Target (Join-Path $outside 'artifacts') | Out-Null
    }
    'workspace' {
        New-Item -ItemType Directory -Path (Join-Path $storage "conversations/$ChatId") -Force | Out-Null
        New-Item -ItemType Junction -Path (Join-Path $storage "conversations/$ChatId/uploads") -Target (Join-Path $outside 'new-uploads') | Out-Null
    }
    'storage' {
        Move-Item -LiteralPath $storage -Destination (Join-Path $project 'storage-original')
        New-Item -ItemType Junction -Path $storage -Target (Join-Path $outside 'storage') | Out-Null
    }
    'cleanup' { Remove-FixtureTree $rootPath }
    default { throw 'Unknown fixture action' }
}
POWERSHELL;
$scriptPath = $tmp . '/junction-fixture.ps1';
// Windows PowerShell 5.1 needs the BOM to preserve Unicode TEMP paths.
file_put_contents($scriptPath, "\xEF\xBB\xBF" . $script);
$runFixture = static function (string $action) use ($scriptPath, $tmp, $chatId, $uploadId, $artifactId): void {
    $args = ['powershell.exe', '-NoLogo', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
        '-File', $scriptPath, '-Root', $tmp, '-Action', $action, '-ChatId', $chatId,
        '-UploadId', $uploadId, '-ArtifactId', $artifactId];
    $process = proc_open($args, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Unable to launch the junction fixture');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException("Junction fixture $action failed: $output$error");
    clearstatcache();
};
$checks = 0;
$reject = static function (callable $operation, int $status, string $label) use (&$checks): void {
    try { $operation(); }
    catch (\App\ApiException $e) {
        if ($e->httpStatus !== $status) throw new RuntimeException("$label returned {$e->httpStatus}, expected $status", 0, $e);
        $checks++;
        echo "PASS $label rejected ($status)\n";
        return;
    }
    throw new RuntimeException("$label followed a junction outside private storage");
};
$assertTarget = static function (string $path, string $target): void {
    clearstatcache();
    if (!is_file($path) || realpath($path) !== realpath($target)) {
        throw new RuntimeException('The junction fixture does not reach the intended outside file');
    }
};
try {
    $runFixture('setup');
    foreach (['ApiException', 'ArtifactRepository', 'ConversationWorkspace'] as $class) require $project . '/app/' . $class . '.php';
    $attachment = ['chat_id' => $chatId, 'saved_name' => $uploadId . '.txt'];
    $artifact = ['chat_id' => $chatId, 'id' => $artifactId, 'filename' => 'result.md'];
    $assertTarget($project . '/storage/uploads/' . $uploadId . '.txt', $tmp . '/outside/uploads/' . $uploadId . '.txt');
    $reject(static fn() => \App\ConversationWorkspace::attachmentPath($attachment), 404, 'Legacy upload junction');
    $assertTarget($project . '/storage/artifacts/' . $chatId . '/' . $artifactId . '.md', $tmp . '/outside/artifacts/' . $artifactId . '.md');
    $reject(static fn() => \App\ConversationWorkspace::artifactPath($artifact), 404, 'Legacy artifact junction');

    $runFixture('workspace');
    $assertTarget($project . '/storage/conversations/' . $chatId . '/uploads/' . $uploadId . '.txt', $tmp . '/outside/new-uploads/' . $uploadId . '.txt');
    $reject(static fn() => \App\ConversationWorkspace::attachmentPath($attachment), 409, 'Conversation upload junction');

    $runFixture('storage');
    if (realpath($project . '/storage') !== realpath($tmp . '/outside/storage')) throw new RuntimeException('Storage-root junction fixture is missing');
    $reject(static fn() => \App\ConversationWorkspace::folder($chatId, 'uploads'), 409, 'Storage-root junction');
    echo "ConversationSymlinkTest: $checks checks OK (isolated TEMP project)\n";
} finally {
    $runFixture('cleanup');
}
