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
                for ((tenth = 0; tenth < 100; tenth++)); do
                    [ -s '{$directory}/child' ] && break
                    sleep 0.1
                done
                [ -s '{$directory}/child' ] || exit 99
                kill -INT "\$script"
                wait "\$script"
                SH]);
        same(130, $result['status'], $result['stderr']);
        // The script waits for the command's group to go before it exits.
        $child = (string) file_get_contents("{$directory}/child");
        same(1, Process::run(['kill', '-0', $child])['status'], "child {$child} survived");
    },
    'an interrupted run kills a command that ignores TERM' => static function (): void {
        $directory = temporaryDirectory();
        $script = dirname(__DIR__, 2) . '/scripts/retry-timeout.sh';
        $result = Process::run(['bash', '-c', <<<SH
                set -m
                '{$script}' 1 60 bash -c 'trap "" TERM; printf %s \$\$ > "\$0"; sleep 30' '{$directory}/command' &
                script=\$!
                for ((tenth = 0; tenth < 100; tenth++)); do
                    [ -s '{$directory}/command' ] && break
                    sleep 0.1
                done
                [ -s '{$directory}/command' ] || exit 99
                kill -INT "\$script"
                wait "\$script"
                SH]);
        same(130, $result['status'], $result['stderr']);
        $command = (string) file_get_contents("{$directory}/command");
        same(1, Process::run(['kill', '-0', $command])['status'], "command {$command} survived");
    },
    'a second signal during the cleanup still kills a command that ignores TERM' => static function (): void {
        // GitHub cancels a job with INT, then TERM a few seconds later, inside the TERM grace.
        // The command notes each TERM it shrugs off, so the second signal is sent only once the
        // cleanup has begun.
        $directory = temporaryDirectory();
        $script = dirname(__DIR__, 2) . '/scripts/retry-timeout.sh';
        $result = Process::run(['bash', '-c', <<<SH
                set -m
                '{$script}' 1 60 bash -c 'trap "printf t >> \"\$0.term\"" TERM; printf %s \$\$ > "\$0"; while :; do sleep 1; done' '{$directory}/command' &
                script=\$!
                for ((tenth = 0; tenth < 100; tenth++)); do
                    [ -s '{$directory}/command' ] && break
                    sleep 0.1
                done
                [ -s '{$directory}/command' ] || exit 99
                kill -INT "\$script"
                for ((tenth = 0; tenth < 50; tenth++)); do
                    [ -s '{$directory}/command.term' ] && break
                    sleep 0.1
                done
                [ -s '{$directory}/command.term' ] || exit 98
                kill -TERM "\$script"
                wait "\$script"
                SH]);
        same(130, $result['status'], $result['stderr']);
        $command = (string) file_get_contents("{$directory}/command");
        same(1, Process::run(['kill', '-0', $command])['status'], "command {$command} survived");
    },
    'the command keeps the caller\'s descriptor 3' => static function (): void {
        $directory = temporaryDirectory();
        $result = Process::run([
            'bash',
            '-c',
            sprintf(
                "%s 1 30 bash -c 'printf reported >&3' 3> %s",
                escapeshellarg(dirname(__DIR__, 2) . '/scripts/retry-timeout.sh'),
                escapeshellarg("{$directory}/fd3"),
            ),
        ]);
        same([0, 'reported'], [$result['status'], (string) @file_get_contents("{$directory}/fd3")], $result['stderr']);
    },
    'a helper left running by a failed command is stopped' => static function (): void {
        [$status, , $stderr, $counter] = retryTimeout(
            '1',
            '30',
            'sleep 30 > /dev/null 2>&1 & printf %s $! > "$COUNTER.helper"; exit 5',
        );
        same(5, $status, $stderr);
        $helper = (string) file_get_contents("{$counter}.helper");
        $alive = Process::run(['kill', '-0', $helper])['status'];
        Process::run(['kill', $helper]);
        same(1, $alive, "helper {$helper} survived");
    },
    'the command reads no input from the caller' => static function (): void {
        $result = Process::run([
            'bash',
            '-c',
            sprintf(
                "printf 'caller input' | %s 1 30 cat",
                escapeshellarg(dirname(__DIR__, 2) . '/scripts/retry-timeout.sh'),
            ),
        ]);
        same([0, ''], [$result['status'], $result['stdout']], $result['stderr']);
    },
    'a command that fails at once prints no job status line' => static function (): void {
        [$status, , $stderr] = retryTimeout('1', '30', 'exit 3');
        same([3, ''], [$status, $stderr]);
        $result = Process::run([
            dirname(__DIR__, 2) . '/scripts/retry-timeout.sh',
            '1',
            '30',
            'profiler-no-such-command',
        ]);
        same(127, $result['status'], $result['stderr']);
        same(false, str_contains($result['stderr'], 'Exit 127'), $result['stderr']);
    },
    'a helper left running by a successful command is kept' => static function (): void {
        [$status, , $stderr, $counter] = retryTimeout(
            '1',
            '30',
            'sleep 30 > /dev/null 2>&1 & printf %s $! > "$COUNTER.helper"',
        );
        same(0, $status, $stderr);
        $helper = (string) file_get_contents("{$counter}.helper");
        $alive = Process::run(['kill', '-0', $helper])['status'];
        Process::run(['kill', $helper]);
        same(0, $alive, "helper {$helper} was stopped");
    },
    'usage errors exit with status 2' => static function (): void {
        foreach ([['0', '1', 'true'], ['1', 'x', 'true'], ['1', '1']] as $arguments) {
            $result = Process::run([dirname(__DIR__, 2) . '/scripts/retry-timeout.sh', ...$arguments]);
            same(2, $result['status']);
        }
    },
];
