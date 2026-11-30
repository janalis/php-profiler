<?php

declare(strict_types=1);

require_once __DIR__ . '/support.php';

use PhpProfiler\Tooling\Process;

/**
 * Runs scripts/retry-timeout.sh on a command that records each attempt in the counter file
 * named by $COUNTER and then runs $body. Returns the exit status, the attempts, stderr and the
 * counter's path.
 */
function retryTimeout(string $attempts, string $seconds, string $body): array
{
    $directory = temporaryDirectory();
    $counter = "{$directory}/attempts";
    $command = "printf x >> '{$counter}'\nCOUNTER='{$counter}'\n{$body}";
    $result = Process::run([
        dirname(__DIR__, 2) . '/scripts/retry-timeout.sh',
        $attempts,
        $seconds,
        'bash',
        '-c',
        $command,
    ]);
    return [$result['status'], strlen((string) @file_get_contents($counter)), $result['stderr'], $counter];
}

return [
    'a command that succeeds runs once' => static function (): void {
        same([0, 1], array_slice(retryTimeout('3', '30', 'exit 0'), 0, 2));
    },
    'a failure that is not a timeout is returned at once' => static function (): void {
        same([7, 1], array_slice(retryTimeout('3', '30', 'exit 7'), 0, 2));
    },
    'a stalled attempt is killed and retried' => static function (): void {
        // The first attempt stalls; the second, finding two marks, succeeds well within its time.
        [$status, $attempts, $stderr] = retryTimeout('3', '3', <<<'SH'
            if [ "$(wc -c < "$COUNTER")" -lt 2 ]; then sleep 30; fi
            SH);
        same([0, 2], [$status, $attempts], $stderr);
        same(true, str_contains($stderr, 'attempt 1 of 3 timed out after 3s'), $stderr);
    },
    'attempts stop at the limit with the timeout status' => static function (): void {
        [$status, $attempts, $stderr] = retryTimeout('2', '1', 'sleep 30');
        same([124, 2], [$status, $attempts], $stderr);
        same(true, str_contains($stderr, 'attempt 2 of 2 timed out after 1s'), $stderr);
    },
    'no process of a timed-out attempt outlives it' => static function (): void {
        // The command's child records its pid; a timeout must stop it with the command.
        [$status, , $stderr, $counter] = retryTimeout('1', '1', 'sleep 30 & printf %s $! > "$COUNTER.child"; wait');
        same(124, $status, $stderr);
        $child = (string) file_get_contents("{$counter}.child");
        same(1, Process::run(['kill', '-0', $child])['status'], "child {$child} survived");
    },
    'an interrupted run stops the command and its children' => static function (): void {
        $directory = temporaryDirectory();
        $script = dirname(__DIR__, 2) . '/scripts/retry-timeout.sh';
        // Job control keeps SIGINT deliverable to the background script, as at a terminal.
        $result = Process::run(['bash', '-c', <<<SH
                set -m
                '{$script}' 1 30 bash -c 'sleep 30 & printf %s \$! > "\$0"; wait' '{$directory}/child' &
                script=\$!
                until [ -s '{$directory}/child' ]; do sleep 0.1; done
                kill -INT "\$script"
                wait "\$script"
                SH]);
        same(130, $result['status'], $result['stderr']);
        $child = (string) file_get_contents("{$directory}/child");
        same(1, Process::run(['kill', '-0', $child])['status'], "child {$child} survived");
    },
    'usage errors exit with status 2' => static function (): void {
        foreach ([['0', '1', 'true'], ['1', 'x', 'true'], ['1', '1']] as $arguments) {
            $result = Process::run([dirname(__DIR__, 2) . '/scripts/retry-timeout.sh', ...$arguments]);
            same(2, $result['status']);
        }
    },
];
