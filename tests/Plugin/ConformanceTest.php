<?php

declare(strict_types=1);

namespace XiHan\Framework\Tests\Plugin;

use PHPUnit\Framework\TestCase;

/**
 * 用 `xihan plugin verify` 对示例插件 echo 跑全部用例（invocation.md §7）：把 echo 放进临时目录，按当前平台生成启动脚本，
 * 断言每个用例都通过、没有跳过。
 *
 * 命令是 NuGet 上的 .NET 工具，版本钉在 `.config/dotnet-tools.json`，先执行一次 `dotnet tool restore`；
 * 没有 .NET 时失败，只有设了环境变量 `XIHAN_CONFORMANCE_REQUIRED=0` 才跳过。
 * 宿主只继承 handshake.md §1 列出的环境变量，所以启动脚本写死 PHP 与入口脚本的绝对路径。
 */
final class ConformanceTest extends TestCase
{
    /** 黑盒核对的全部用例，按执行顺序 */
    private const array CASES = [
        'handshake', 'refusal', 'session', 'lifecycle', 'order', 'unknown-operation', 'declared-operations',
        'unavailable', 'event', 'event-envelope', 'unsubscribed', 'stream', 'configuration', 'stop-early', 'stdin',
    ];

    public function testEchoPassesEveryBlackBoxCase(): void
    {
        $dotnet = self::findDotnet();
        if ($dotnet === null) {
            // 缺 .NET 默认失败，门禁不因环境里没有它而静默变绿；只有显式设为 0 才跳过
            if (getenv('XIHAN_CONFORMANCE_REQUIRED') === '0') {
                self::markTestSkipped(
                    'dotnet is not on PATH and XIHAN_CONFORMANCE_REQUIRED=0; `xihan plugin verify` is a .NET tool.',
                );
            }
            self::fail(
                'dotnet is not on PATH; `xihan plugin verify` is a .NET tool. '
                . 'Install the .NET SDK and run `dotnet tool restore`, or set XIHAN_CONFORMANCE_REQUIRED=0 to skip this test.',
            );
        }
        $root = dirname(__DIR__, 2);
        $directory = self::pluginDirectory($root);
        try {
            [$exitCode, $output, $errors] = self::execute([
                $dotnet, 'tool', 'run', 'xihan', 'plugin', 'verify',
                '--dir', $directory,
                '--json',
                '--quiet',
                '--config', '{"greeting":"hello"}',
                '--sample', 'echoes.create={"text":"hi"}',
                '--exclude', 'echoes.crash',
                // event-envelope 经回显信封的操作核对 data_schema 原样交给作者（invocation.md §7，ADR-0327）
                '--envelopes', 'events.list',
            ], $root);
        } finally {
            self::remove($directory);
        }
        $results = json_decode($output, true);
        self::assertIsArray($results, sprintf("The command printed no JSON (exit %d):\n%s\n%s", $exitCode, $output, $errors));
        $cases = [];
        foreach ($results as $result) {
            self::assertIsArray($result);
            $name = $result['case'] ?? null;
            self::assertIsString($name);
            $cases[] = $name;
            self::assertTrue($result['passed'] ?? false, sprintf('%s: %s', $name, self::text($result['message'] ?? '')));
            self::assertFalse($result['skipped'] ?? true, sprintf('%s was skipped: %s', $name, self::text($result['message'] ?? '')));
        }
        self::assertSame(self::CASES, $cases);
        self::assertSame(0, $exitCode, $errors);
    }

    /**
     * 在 PATH 里找 dotnet；找不到为 null。
     */
    private static function findDotnet(): ?string
    {
        $names = PHP_OS_FAMILY === 'Windows' ? ['dotnet.exe'] : ['dotnet'];
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            foreach ($names as $name) {
                $path = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name;
                if ($directory !== '' && is_file($path) && is_executable($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    /**
     * 建插件目录：清单（entry 按平台写）与启动脚本（Unix 上是带 shebang 的 sh，Windows 上是 .cmd）。
     */
    private static function pluginDirectory(string $root): string
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xihan-echo-php-' . bin2hex(random_bytes(6));
        if (!mkdir($directory, 0700)) {
            self::fail('Cannot create the plugin directory.');
        }
        $windows = PHP_OS_FAMILY === 'Windows';
        $entry = $windows ? 'echo.cmd' : 'echo';
        $manifest = (string) file_get_contents($root . '/examples/echo/xihan.manifest.json');
        $manifest = str_replace('"entry": "echo"', '"entry": "' . $entry . '"', $manifest);
        file_put_contents($directory . '/xihan.manifest.json', $manifest);
        $script = $root . '/examples/echo/bin/echo.php';
        if ($windows) {
            file_put_contents($directory . '/echo.cmd', sprintf("@echo off\r\n\"%s\" \"%s\" %%*\r\n", PHP_BINARY, $script));
        } else {
            $quote = static fn (string $text): string => "'" . str_replace("'", "'\\''", $text) . "'";
            file_put_contents($directory . '/echo', sprintf("#!/bin/sh\nexec %s %s \"\$@\"\n", $quote(PHP_BINARY), $quote($script)));
            chmod($directory . '/echo', 0755);
        }

        return $directory;
    }

    /**
     * 运行命令，返回退出码、stdout 与 stderr；stderr 写进临时文件，两个管道不会互相等。
     *
     * @param list<string> $command
     *
     * @return array{int, string, string}
     */
    private static function execute(array $command, string $directory): array
    {
        $errors = tmpfile();
        if ($errors === false) {
            self::fail('Cannot create a temporary file.');
        }
        // 第一次运行 dotnet 会在 stdout 上打欢迎语，混进 JSON
        $environment = getenv() + ['DOTNET_NOLOGO' => '1'];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errors], $pipes, $directory, $environment);
        if (!is_resource($process)) {
            self::fail('Cannot start ' . $command[0] . '.');
        }
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);
        rewind($errors);
        $text = (string) stream_get_contents($errors);
        fclose($errors);

        return [$exitCode, $output, $text];
    }

    /**
     * 删除插件目录。
     */
    private static function remove(string $directory): void
    {
        foreach (glob($directory . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($directory);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
