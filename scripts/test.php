<?php

declare(strict_types=1);

/*
 * 测试运行器：本机一次只跑一个模块或一个测试类，不提供全量入口。
 *
 * 用法（composer test 即 php scripts/test.php）：
 *   composer test Primitives                      跑 tests/Primitives
 *   composer test VectorCoverageTest              跑 tests/VectorCoverageTest.php
 *   composer test -- Plugin --filter=RuntimeTest  名字之后的选项原样交给 PHPUnit
 *   composer test -- --list                       列出能跑的名字
 *   composer test -- --all                        跑全部，只有在 GitHub Actions 里才收
 *
 * 不写名字、写了几个名字都直接拒绝，一个测试进程也不起。
 * 同时开几个 composer test，或直接 vendor/bin/phpunit 不带路径，与全量是同一回事，不要这样绕开。
 */

$root = dirname(__DIR__);
$arguments = array_slice($argv, 1);

// 能点名的测试：tests 下的模块目录，以及直接放在 tests 下的测试类
$targets = [];
foreach (scandir($root . '/tests') ?: [] as $entry) {
    if ($entry === '.' || $entry === '..') {
        continue;
    }
    if (is_dir($root . '/tests/' . $entry)) {
        $targets[$entry] = 'tests/' . $entry;
    } elseif (str_ends_with($entry, 'Test.php')) {
        $targets[substr($entry, 0, -4)] = 'tests/' . $entry;
    }
}

// 说明为什么不跑、该怎么写，以退出码 2 结束
$refuse = static function (string $reason) use ($targets): never {
    fwrite(STDERR, '[test] ✗ ' . $reason . "\n");
    fwrite(STDERR, "  测试必须分开跑，一次一个：composer test <模块>，跑完一个再跑下一个\n");
    fwrite(STDERR, '  可选的名字：' . implode(' ', array_keys($targets)) . "\n");
    exit(2);
};

// 选项都写成 --名=值，不以 - 开头的就是要跑的名字
$options = [];
$names = [];
foreach ($arguments as $argument) {
    if (str_starts_with($argument, '-')) {
        $options[] = $argument;
    } else {
        $names[] = $argument;
    }
}

if (in_array('--list', $options, true)) {
    echo implode("\n", array_keys($targets)), "\n";
    exit(0);
}

if (in_array('--all', $options, true)) {
    // 认 GITHUB_ACTIONS 而不是 CI：本机为了关掉交互也常设 CI=true，不能因此放开全量
    if (getenv('GITHUB_ACTIONS') !== 'true') {
        $refuse('全量测试已禁用，--all 只有 CI 能用');
    }
    $command = array_values(array_filter($options, static fn (string $option): bool => $option !== '--all'));
} else {
    if ($names === []) {
        $refuse('没写跑哪个模块，全量测试已禁用');
    }
    if (count($names) > 1) {
        $refuse('一次只能跑一个，收到 ' . count($names) . ' 个：' . implode(' ', $names));
    }
    if (!isset($targets[$names[0]])) {
        $refuse('没有这个模块或测试类：' . $names[0]);
    }
    $target = $targets[$names[0]];
    echo '[test] 只跑 ', $target, "\n";
    $command = [...$options, $target];
}

$process = proc_open([PHP_BINARY, 'vendor/bin/phpunit', ...$command], [STDIN, STDOUT, STDERR], $pipes, $root);
if (!is_resource($process)) {
    fwrite(STDERR, "Cannot start PHPUnit.\n");
    exit(1);
}
exit(proc_close($process));
