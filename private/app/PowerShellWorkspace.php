<?php
declare(strict_types=1);
namespace App;

/** Runs a fixed data transform. The process receives UTF-8 bytes, never a user path or command. */
final class PowerShellWorkspace
{
    public const OPERATIONS = ['text_stats', 'format_json', 'csv_stats'];
    public const MAX_INPUT = 512 * 1024;
    private const MAX_OUTPUT = 2 * 1024 * 1024;
    private const TIMEOUT_SECONDS = 12;

    private static function executable(): ?string
    {
        $path = Config::get('workspace_powershell', '');
        if (!is_string($path) || !preg_match('~^(?:[A-Za-z]:[/\\\\]|/)~D', $path)
            || !in_array(strtolower(basename(str_replace('\\', '/', $path))), ['pwsh', 'pwsh.exe'], true)
            || !is_file($path) || !is_executable($path)) return null;
        return $path;
    }

    public static function enabled(): bool
    {
        return self::executable() !== null && function_exists('proc_open');
    }

    public static function readText(string $path): string
    {
        clearstatcache(true);
        $resolved = realpath($path);
        if ($resolved === false || !is_file($resolved)) throw new ApiException('当前会话文件不存在。', 404);
        $normalize = static function (string $value): string {
            return PHP_OS_FAMILY === 'Windows' ? strtolower(str_replace('\\', '/', $value)) : $value;
        };
        if (is_link($path) || $normalize($resolved) !== $normalize($path)) {
            throw new ApiException('本地工具只能读取当前会话中的普通文件。', 409);
        }
        $stream = @fopen($resolved, 'rb');
        if ($stream === false) throw new ApiException('当前会话文件暂不可读。', 409);
        try {
            $stat = fstat($stream);
            if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
                throw new ApiException('本地工具只能读取单链接的普通文件。', 409);
            }
            if ($stat['size'] > self::MAX_INPUT) throw new ApiException('本地工具输入最多 512 KB。', 413);
            $content = stream_get_contents($stream, self::MAX_INPUT + 1);
        } finally {
            fclose($stream);
        }
        if ($content === false || str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) {
            throw new ApiException('本地工具需要 UTF-8 文本。', 422);
        }
        if (strlen($content) > self::MAX_INPUT) throw new ApiException('本地工具输入最多 512 KB。', 413);
        return $content;
    }

    public static function run(string $operation, string $input, \Closure $shouldStop): string
    {
        $executable = self::executable();
        if ($executable === null || !function_exists('proc_open')) throw new ApiException('本地 PowerShell 工具未启用。', 403);
        if (!in_array($operation, self::OPERATIONS, true)) throw new ApiException('不支持此 PowerShell 操作。');
        if ($shouldStop()) throw new ApiException('生成已停止。', 409);
        // File handles avoid Windows pipe deadlocks when a child stops reading or writing.
        $stdin = tmpfile();
        $stdout = tmpfile();
        $stderr = tmpfile();
        $process = null;
        $running = false;
        try {
            if (!$stdin || !$stdout || !$stderr || fwrite($stdin, $input) !== strlen($input) || !rewind($stdin)) {
                throw new ApiException('无法准备本地工具输入。', 503);
            }
            $env = ['POWERSHELL_TELEMETRY_OPTOUT'=>'1', 'POWERSHELL_UPDATECHECK'=>'Off', 'PSModulePath'=>dirname($executable).DIRECTORY_SEPARATOR.'Modules'];
            foreach (['SystemRoot','WINDIR','TEMP','TMP','HOME','USERPROFILE','LOCALAPPDATA','APPDATA','LANG'] as $name) {
                $value = getenv($name);
                if ($value !== false) $env[$name] = $value;
            }
            $workerDirectory = dirname(__DIR__).'/workers';
            $command = [$executable, '-NoLogo', '-NoProfile', '-NonInteractive', '-File', $workerDirectory.'/workspace_powershell.ps1', '-Operation', $operation];
            $start = hrtime(true);
            $process = @proc_open($command, [$stdin, $stdout, $stderr], $pipes, $workerDirectory, $env, ['bypass_shell'=>true, 'suppress_errors'=>true]);
            if (!is_resource($process)) throw new ApiException('无法启动本地 PowerShell 工具。', 503);
            $running = true;
            do {
                if ($shouldStop()) throw new ApiException('生成已停止。', 409);
                if (hrtime(true) - $start > self::TIMEOUT_SECONDS * 1_000_000_000) {
                    throw new ApiException('本地 PowerShell 操作超过 12 秒。', 504);
                }
                $status = proc_get_status($process);
                $running = $status['running'];
                if ($running) usleep(25_000);
            } while ($running);

            if ($status['exitcode'] === 2) throw new ApiException('文件内容或格式无效，或者结果超过 2 MB。', 422);
            if ($status['exitcode'] !== 0) throw new ApiException('本地 PowerShell 工具启动或执行失败。', 503);
            rewind($stdout);
            $result = stream_get_contents($stdout, self::MAX_OUTPUT + 1);
            if ($result === false || strlen($result) > self::MAX_OUTPUT || !mb_check_encoding($result, 'UTF-8')) {
                throw new ApiException('本地工具输出无效。', 500);
            }
            return $result;
        } finally {
            if (is_resource($process)) {
                if ($running) proc_terminate($process, 9);
                proc_close($process);
            }
            foreach ([$stdin, $stdout, $stderr] as $stream) if (is_resource($stream)) fclose($stream);
        }
    }
}
