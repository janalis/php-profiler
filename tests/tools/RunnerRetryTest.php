<?php

declare(strict_types=1);

require_once __DIR__ . '/support.php';
require_once ROOT . '/scripts/lib/RunnerRetry.php';

use PhpProfiler\Tooling\RunnerRetry;

const RETRY_REPOSITORY = 'owner/repository';

const RETRY_SHA = '0123456789abcdef0123456789abcdef01234567';

/** A failed first attempt of a quality run on the current branch head. */
function retryRun(array $changes = []): array
{
    return array_replace([
        'name' => 'quality',
        'status' => 'completed',
        'conclusion' => 'failure',
        'head_sha' => RETRY_SHA,
        'head_branch' => 'main',
        'head_repository' => ['full_name' => RETRY_REPOSITORY],
        'run_attempt' => 1,
    ], $changes);
}

function retryJob(string $name, string $conclusion, array $changes = []): array
{
    $ran = !in_array($conclusion, ['cancelled', 'skipped'], true);
    return array_replace([
        'name' => $name,
        'conclusion' => $conclusion,
        'run_attempt' => 1,
        'runner_name' => $ran ? 'GitHub Actions 1000020387' : '',
        'steps' => $ran ? [['name' => 'Set up job', 'conclusion' => 'success']] : [],
    ], $changes);
}

/** The macOS job GitHub never assigned, beside passing jobs and the failed gate. */
function unassignedJobs(): array
{
    return [
        retryJob('coverage', 'success'),
        retryJob('zts-thread-isolation', 'cancelled'),
        retryJob('quality-gate', 'failure'),
        retryJob('release-continuation', 'skipped'),
    ];
}

/**
 * Runs RunnerRetry::retry() against attempts that follow one another on each rerun; each entry
 * is [run changes, jobs]. Returns the outcome, the reruns, the release dispatches and sleeps.
 */
function retryScenario(
    array $attempts,
    array $run = [],
    int $polls = RunnerRetry::RETRY_POLLS,
    bool $finishes = true,
    bool $accepted = true,
): array {
    $state = ['attempt' => 0, 'reruns' => 0, 'releases' => 0, 'sleeps' => 0];
    $current = static function () use (&$state, $attempts, $run, $finishes): array {
        [$changes] = $attempts[$state['attempt']];
        $number = $state['attempt'] + 1;
        $status = $finishes || $state['attempt'] === 0 ? 'completed' : 'in_progress';
        return retryRun([...$run, ...$changes, 'run_attempt' => $number, 'status' => $status]);
    };
    $get = static function (string $path) use (&$state, $attempts, $current): mixed {
        if ($path === 'actions/runs/7') {
            return $current();
        }
        $number = $state['attempt'] + 1;
        same("actions/runs/7/attempts/{$number}/jobs?per_page=100", $path);
        return ['jobs' => array_map(static fn(array $job): array => [
            ...$job,
            'run_attempt' => $number,
        ], $attempts[$state['attempt']][1])];
    };
    $outcome = RunnerRetry::retry(
        7,
        RETRY_REPOSITORY,
        $get,
        static fn(string $branch): ?string => $branch === 'gone' ? null : RETRY_SHA,
        static function () use (&$state, $accepted): bool {
            $state['reruns']++;
            if (!$accepted) {
                return false;
            }
            $state['attempt']++;
            return true;
        },
        static function () use (&$state): void {
            $state['releases']++;
        },
        static function (int $seconds) use (&$state): void {
            same(60, $seconds);
            $state['sleeps']++;
        },
        $polls,
    );
    return [$outcome, $state['reruns'], $state['releases'], $state['sleeps']];
}

/** Jobs where every job passed. */
function passedJobs(): array
{
    return [
        retryJob('coverage', 'success'),
        retryJob('zts-thread-isolation', 'success'),
        retryJob('quality-gate', 'success'),
    ];
}

return [
    'a sweep dispatches the retry job only for runs to rerun, and fails after them on an error' =>
        static function (): void {
            $lines = [];
            $dispatched = [];
            $failures = RunnerRetry::sweep(
                [7, 6, 5, 4, 3, 2, 1],
                // Run 6 already has a runner-retry run queued or running: it is not inspected.
                [6 => true, 99 => true],
                static function (int $runId): bool {
                    // Run 4 failed for another reason; run 5 is gone; run 3's inspection fails;
                    // run 7's jobs answer 404 while the run itself is still there.
                    return match ($runId) {
                        7 => throw new RuntimeException('gh exited with status 1: gh: Not Found (HTTP 404)'),
                        6 => throw new LogicException('run 6 inspected'),
                        5 => throw new RuntimeException('gh exited with status 1: gh: Not Found (HTTP 404)'),
                        3 => throw new RuntimeException('gh exited with status 1: gh: Server Error (HTTP 502)'),
                        4 => false,
                        default => true,
                    };
                },
                static function (int $runId) use (&$dispatched): void {
                    $dispatched[] = $runId;
                    if ($runId === 2) {
                        throw new RuntimeException("gh exited with status 1: gh: refused 100%\n(HTTP 403)");
                    }
                },
                static fn(int $runId): bool => $runId === 5,
                static function (string $line) use (&$lines): void {
                    $lines[] = $line;
                },
            );
            same(3, $failures);
            same([2, 1], $dispatched);
            same([
                '::error::quality run 7: gh exited with status 1: gh: Not Found (HTTP 404)',
                'quality run 6: runner-retry already on it',
                '::warning::quality run 5: gh exited with status 1: gh: Not Found (HTTP 404)',
                'quality run 4: no rerun',
                '::error::quality run 3: gh exited with status 1: gh: Server Error (HTTP 502)',
                '::error::quality run 2: gh exited with status 1: gh: refused 100%25%0A(HTTP 403)',
                'quality run 1: handed to runner-retry',
            ], $lines);
            $lines = [];
            same(0, RunnerRetry::sweep(
                [],
                [],
                static fn(int $runId): bool => true,
                static function (int $runId): void {},
                static fn(int $runId): bool => true,
                static function (string $line) use (&$lines): void {
                    $lines[] = $line;
                },
            ));
            same(['no failed quality run to sweep'], $lines);
        },
    'a sweep inspects a run as its retry job would' => static function (): void {
        $get = static fn(array $run, mixed $jobs): Closure => static function (string $path) use ($run, $jobs): mixed {
            if ($path === 'actions/runs/7') {
                return $run;
            }
            same('actions/runs/7/attempts/1/jobs?per_page=100', $path);
            return $jobs;
        };
        $head = static fn(string $branch): ?string => RETRY_SHA;
        $run = retryRun(['run_attempt' => 1]);
        $unassigned = ['jobs' => array_map(static fn(array $job): array => [
            ...$job,
            'run_attempt' => 1,
        ], unassignedJobs())];
        same(true, RunnerRetry::needsRerun(7, RETRY_REPOSITORY, $get($run, $unassigned), $head));
        $failed = $unassigned;
        $failed['jobs'][1] = [
            ...$failed['jobs'][1],
            'runner_name' => 'runner',
            'steps' => [['name' => 'test']],
            'conclusion' => 'failure',
        ];
        same(false, RunnerRetry::needsRerun(7, RETRY_REPOSITORY, $get($run, $failed), $head));
        // A response with nothing to inspect is an error the sweep reports, not a run to skip.
        same(
            'no jobs to inspect',
            throws(UnexpectedValueException::class, static fn() => RunnerRetry::needsRerun(
                7,
                RETRY_REPOSITORY,
                $get($run, ['message' => 'x']),
                $head,
            ))->getMessage(),
        );
        same(
            'no attempt to inspect',
            throws(UnexpectedValueException::class, static fn() => RunnerRetry::needsRerun(
                7,
                RETRY_REPOSITORY,
                $get(['id' => 7], $unassigned),
                $head,
            ))->getMessage(),
        );
    },
    'a sweep leaves a run to the runner-retry run queued or running for it' => static function (): void {
        $retry = static fn(string $title, string $status): array => [
            'id' => 1,
            'display_title' => $title,
            'status' => $status,
        ];
        same([7 => true, 8 => true], RunnerRetry::activeRetries([
            $retry(RunnerRetry::RETRY_TITLE . '7', 'queued'),
            $retry(RunnerRetry::RETRY_TITLE . '8', 'in_progress'),
            $retry(RunnerRetry::RETRY_TITLE . '9', 'completed'),
            $retry(RunnerRetry::RETRY_TITLE . '07', 'queued'),
            $retry(RunnerRetry::RETRY_TITLE . '10 ', 'queued'),
            $retry('runner-retry', 'queued'),
            ['id' => 2, 'status' => 'queued'],
        ]));
    },
    'the workflows title their runs as the sweep reads them' => static function (): void {
        foreach ([
            'release.yml' => [RunnerRetry::RELEASE_TITLE, 'inputs.quality_run_id || github.event.workflow_run.id'],
            'runner-retry.yml' => [RunnerRetry::RETRY_TITLE, 'github.event.workflow_run.id || inputs.quality_run_id'],
        ] as $workflow => [$title, $runId]) {
            $text = (string) file_get_contents(ROOT . "/.github/workflows/{$workflow}");
            same(1, preg_match('/^run-name: (.*)$/m', $text, $match), $workflow);
            same($title . '${{ ' . $runId . ' }}', $match[1], $workflow);
        }
    },
    'a sweep continues the release of a main run that passed' => static function (): void {
        $now = 1_800_000_000;
        $at = static fn(int $ago): string => gmdate('Y-m-d\TH:i:s\Z', $now - $ago);
        $grace = RunnerRetry::SWEEP_GRACE_SECONDS;
        $passed = static fn(array $changes): array => retryRun([
            'conclusion' => 'success',
            'event' => 'push',
            'run_attempt' => 2,
            'updated_at' => $at($grace + 60),
            ...$changes,
        ]);
        $runs = [
            $passed(['id' => 1, 'updated_at' => $at($grace + 600)]),
            $passed(['id' => 2]),
            // A run that passed on its first attempt counts too: its release can be displaced.
            $passed(['id' => 3, 'run_attempt' => 1, 'updated_at' => $at($grace + 120)]),
            $passed(['id' => 4, 'head_branch' => 'topic']),
            $passed(['id' => 5, 'event' => 'pull_request']),
            $passed(['id' => 6, 'updated_at' => $at($grace - 60)]),
            $passed(['id' => 7, 'updated_at' => $at(RunnerRetry::SWEEP_WINDOW_SECONDS + 60)]),
            $passed(['id' => 8, 'conclusion' => 'failure']),
            $passed(['id' => 9, 'head_sha' => null]),
        ];
        same(
            [
                ['id' => 2, 'head_sha' => RETRY_SHA, 'updated' => $now - $grace - 60],
                ['id' => 3, 'head_sha' => RETRY_SHA, 'updated' => $now - $grace - 120],
                ['id' => 1, 'head_sha' => RETRY_SHA, 'updated' => $now - $grace - 600],
            ],
            RunnerRetry::continuationCandidates($runs, $now),
        );
        // A release continued a run when it names it and is queued, running or ran.
        $passedAt = $now - 1000;
        $release = static fn(int $runId, ?string $conclusion, int $id = 50): array => [
            'id' => $id,
            'display_title' => RunnerRetry::RELEASE_TITLE . $runId,
            'status' => $conclusion === null ? 'in_progress' : 'completed',
            'conclusion' => $conclusion,
        ];
        // Release run 51 was cancelled once its job had started; 50 was displaced before.
        $started = static fn(int $releaseRunId): bool => $releaseRunId === 51;
        $never = static fn(int $releaseRunId): bool => throw new LogicException("inspected {$releaseRunId}");
        same('release for quality run 3', $release(3, null)['display_title']);
        same(false, RunnerRetry::releaseContinued([], 3, $never));
        same(false, RunnerRetry::releaseContinued(
            [
                $release(3, 'skipped'),
                $release(3, 'cancelled', 50),
                $release(4, 'success'),
                $release(33, 'success'),
                ['display_title' => 'automatic-alpha-release', 'status' => 'completed', 'conclusion' => 'success'],
            ],
            3,
            $started,
        ));
        same(true, RunnerRetry::releaseContinued([$release(3, null)], 3, $never));
        same(true, RunnerRetry::releaseContinued([$release(4, 'success'), $release(3, 'failure')], 3, $never));
        same(true, RunnerRetry::releaseContinued([$release(3, 'cancelled', 51)], 3, $started));
        // Only the newest run at main's head is released, once, unless a release continued it,
        // and not while another release is queued or running.
        $continue = static function (array $candidates, Closure $head, Closure $releases) use ($started): array {
            $lines = [];
            $continued = [];
            $failures = RunnerRetry::continueReleases(
                $candidates,
                $head,
                $releases,
                $started,
                static function (int $runId) use (&$continued): void {
                    $continued[] = $runId;
                },
                static function (string $line) use (&$lines): void {
                    $lines[] = $line;
                },
            );
            return [$failures, $continued, $lines];
        };
        $candidates = [
            ['id' => 4, 'head_sha' => 'old', 'updated' => $passedAt + 20],
            ['id' => 3, 'head_sha' => 'head', 'updated' => $passedAt + 10],
            ['id' => 2, 'head_sha' => 'head', 'updated' => $passedAt],
        ];
        $head = static fn(): string => 'head';
        same([0, [3], ['quality run 3: passed; release continued']], $continue(
            $candidates,
            $head,
            static fn(): array => [],
        ));
        same([0, [], []], $continue($candidates, $head, static fn(): array => [$release(3, 'success')]));
        // A release for another run continued nothing of this one; a displaced one neither.
        same([0, [3], ['quality run 3: passed; release continued']], $continue(
            $candidates,
            $head,
            static fn(): array => [$release(2, 'success'), $release(5, 'success'), $release(3, 'cancelled', 50)],
        ));
        // A release a person cancelled once it ran stays cancelled.
        same([0, [], []], $continue($candidates, $head, static fn(): array => [$release(3, 'cancelled', 51)]));
        // A pending release would be displaced by a dispatch: a later sweep does it. One queued
        // or running is ahead in the group, and the dispatch waits behind it.
        $pending = [...$release(8, null), 'status' => 'pending'];
        same([0, [], ['quality run 3: release left for a later sweep, another one is pending']], $continue(
            $candidates,
            $head,
            static fn(): array => [$pending, $release(3, 'cancelled', 50)],
        ));
        foreach (['queued', 'in_progress'] as $status) {
            same([0, [3], ['quality run 3: passed; release continued']], $continue(
                $candidates,
                $head,
                static fn(): array => [[...$release(8, null), 'status' => $status], $release(3, 'cancelled', 50)],
            ));
        }
        same([0, [], []], $continue([$candidates[0]], $head, static fn(): array => []));
        // No candidate needs no lookup; a failed lookup is an error, not a newer commit.
        same(
            [0, [], []],
            $continue([], static fn(): string => throw new RuntimeException('unused'), static fn(): array => []),
        );
        same(
            [1, [], ['::error::release continuation: gh: Server Error (HTTP 502)']],
            $continue(
                $candidates,
                static fn(): string => throw new RuntimeException('gh: Server Error (HTTP 502)'),
                static fn(): array => [],
            ),
        );
        same(
            [1, [], ['::error::quality run 3: listing refused']],
            $continue($candidates, $head, static fn(): array => throw new RuntimeException('listing refused')),
        );
    },
    'only a run\'s own lookup says it is gone, and a release run\'s jobs tell whether it started' =>
        static function (): void {
            $notFound = ['status' => 1, 'stdout' => '', 'stderr' => 'gh: Not Found (HTTP 404)'];
            $api = static fn(array $answers): Closure => static function (string $path) use ($answers): array {
                return $answers[$path] ?? throw new LogicException("unexpected {$path}");
            };
            $jobs = static fn(array $steps): array => [
                'status' => 0,
                'stdout' => json_encode(['jobs' => [['name' => 'release', 'steps' => $steps]]]),
                'stderr' => '',
            ];
            same(true, RunnerRetry::runDeleted(9, $api(['actions/runs/9' => $notFound])));
            same(false, RunnerRetry::runDeleted(9, $api(['actions/runs/9' => [
                'status' => 0,
                'stdout' => '{}',
                'stderr' => '',
            ]])));
            same(false, RunnerRetry::runDeleted(9, $api(['actions/runs/9' => [
                ...$notFound,
                'stderr' => 'gh: Server Error (HTTP 502)',
            ]])));
            $jobsPath = 'actions/runs/9/jobs?per_page=100';
            same(true, RunnerRetry::releaseStarted(9, $api([$jobsPath => $jobs([['name' => 'Set up job']])])));
            same(false, RunnerRetry::releaseStarted(9, $api([$jobsPath => $jobs([])])));
            // A deleted release run started nothing; a 404 for its jobs alone is an error.
            same(false, RunnerRetry::releaseStarted(9, $api([$jobsPath => $notFound, 'actions/runs/9' => $notFound])));
            same(
                'release run 9: gh: Not Found (HTTP 404)',
                throws(RuntimeException::class, static fn() => RunnerRetry::releaseStarted(9, $api([
                    $jobsPath => $notFound,
                    'actions/runs/9' => ['status' => 0, 'stdout' => '{}', 'stderr' => ''],
                ])))->getMessage(),
            );
            throws(UnexpectedValueException::class, static fn() => RunnerRetry::releaseStarted(9, $api([$jobsPath => [
                'status' => 0,
                'stdout' => '{"message":"x"}',
                'stderr' => '',
            ]])));
            // A broken listing of release runs is an error, not an empty one.
            same([[
                'id' => 1,
                'status' => 'completed',
            ]], RunnerRetry::releaseRuns('{"id":1,"status":"completed"}' . "\n"));
            same([], RunnerRetry::releaseRuns(''));
            same(
                '1 line(s) of the listing of release runs held no run',
                throws(UnexpectedValueException::class, static fn() => RunnerRetry::releaseRuns('{"id":1}'
                . "\nnot json\n"))->getMessage(),
            );
        },
    'listed runs are split at line feeds alone' => static function (): void {
        // 😅 and ą end in byte 0x85, which an unanchored \R takes for a line break.
        $first = json_encode(['id' => 1, 'display_title' => 'fix 😅 ą'], JSON_UNESCAPED_UNICODE);
        $second = json_encode(['id' => 2, 'display_title' => "line\nbreak"]);
        same([
            'runs' => [
                ['id' => 1, 'display_title' => 'fix 😅 ą'],
                ['id' => 2, 'display_title' => "line\nbreak"],
            ],
            'skipped' => 0,
        ], RunnerRetry::listedRuns("{$first}\n{$second}\n"));
        same(['runs' => [], 'skipped' => 0], RunnerRetry::listedRuns(''));
        // A line that is not a run is counted and skipped; the other runs are kept.
        same([
            'runs' => [['id' => 1, 'display_title' => 'fix 😅 ą']],
            'skipped' => 5,
        ], RunnerRetry::listedRuns("{\"id\": 2, \"display_ti\n{$first}\n[1]\n\xff\n{\"message\": \"Server Error\"}\n{\"id\": \"3\"}\n"));
    },
    'only a run gone since the listing is a warning in a sweep' => static function (): void {
        same(true, RunnerRetry::runGone('gh exited with status 1: gh: Not Found (HTTP 404)'));
        same(true, RunnerRetry::runGone('gh: Gone (HTTP 410)'));
        foreach (['HTTP 403', 'HTTP 400', 'HTTP 422', 'HTTP 502', 'HTTP 4040'] as $status) {
            same(false, RunnerRetry::runGone("gh exited with status 1: gh: refused ({$status})"), $status);
        }
        same('a%250%0Ab%0Dc', RunnerRetry::annotation("a%0\nb\rc"));
    },
    'a sweep takes failed runs past the grace, newest first' => static function (): void {
        $now = 1_800_000_000;
        $at = static fn(int $ago): string => gmdate('Y-m-d\TH:i:s\Z', $now - $ago);
        $grace = RunnerRetry::SWEEP_GRACE_SECONDS;
        $runs = [
            retryRun(['id' => 1, 'updated_at' => $at($grace + 600)]),
            retryRun(['id' => 2, 'updated_at' => $at($grace + 60)]),
            // Its completion's retry job has not had its turn yet.
            retryRun(['id' => 3, 'updated_at' => $at($grace - 60)]),
            retryRun(['id' => 4, 'updated_at' => $at(RunnerRetry::SWEEP_WINDOW_SECONDS + 60)]),
            retryRun(['id' => 5, 'updated_at' => $at($grace + 60), 'run_attempt' => RunnerRetry::MAX_ATTEMPTS]),
            retryRun(['id' => 6, 'updated_at' => $at($grace + 60), 'status' => 'in_progress']),
            retryRun(['id' => 7, 'updated_at' => $at($grace + 60), 'conclusion' => 'success']),
            retryRun(['id' => 8, 'updated_at' => $at($grace + 60), 'name' => 'release']),
            retryRun(['id' => 9, 'updated_at' => 'not a date']),
            retryRun(['id' => '10', 'updated_at' => $at($grace + 60)]),
            retryRun([
                'id' => 11,
                'updated_at' => $at($grace + 60),
                'run_attempt' => RunnerRetry::MAX_ATTEMPTS - 1,
            ]),
        ];
        same([2, 11, 1], RunnerRetry::sweepCandidates($runs, $now));
        same([], RunnerRetry::sweepCandidates([], $now));
    },
    'a job that never got a runner is rerun' => static function (): void {
        same(true, RunnerRetry::shouldRerun(retryRun(), unassignedJobs(), RETRY_REPOSITORY, RETRY_SHA));
        // A null runner name, as the API gives for jobs that never queued, counts as none.
        $jobs = unassignedJobs();
        $jobs[1]['runner_name'] = null;
        same(true, RunnerRetry::shouldRerun(retryRun(), $jobs, RETRY_REPOSITORY, RETRY_SHA));
        same(true, RunnerRetry::shouldRerun(
            retryRun(['run_attempt' => 2]),
            array_map(static fn(array $job): array => [...$job, 'run_attempt' => 2], unassignedJobs()),
            RETRY_REPOSITORY,
            RETRY_SHA,
        ));
    },
    'a failure in code that ran is never rerun' => static function (): void {
        foreach ([
            'failed job' => retryJob('integration (8.3, nts)', 'failure'),
            'cancelled after starting' => retryJob('zts-thread-isolation', 'cancelled', [
                'runner_name' => 'GitHub Actions 1000021951',
            ]),
            'cancelled with steps' => retryJob('address-sanitizer', 'cancelled', [
                'steps' => [['name' => 'Set up job', 'conclusion' => 'success']],
            ]),
            'timed out' => retryJob('mutation', 'timed_out'),
            'still pending' => retryJob('mutation', 'cancelled', ['conclusion' => null]),
            'earlier attempt' => retryJob('address-sanitizer', 'cancelled', ['run_attempt' => 2]),
        ] as $case => $job) {
            $jobs = [...unassignedJobs(), $job];
            same(false, RunnerRetry::shouldRerun(retryRun(), $jobs, RETRY_REPOSITORY, RETRY_SHA), $case . ':');
        }
        // A failed gate alone, with every job it needs successful, is not a missing runner.
        same(false, RunnerRetry::shouldRerun(
            retryRun(),
            [
                retryJob('coverage', 'success'),
                retryJob('quality-gate', 'failure'),
            ],
            RETRY_REPOSITORY,
            RETRY_SHA,
        ));
        same(false, RunnerRetry::shouldRerun(retryRun(), [], RETRY_REPOSITORY, RETRY_SHA));
    },
    'only a failed, current quality run of this repository is rerun' => static function (): void {
        foreach ([
            'superseded run' => [retryRun(['conclusion' => 'cancelled']), RETRY_SHA],
            'successful run' => [retryRun(['conclusion' => 'success']), RETRY_SHA],
            'running' => [retryRun(['status' => 'in_progress']), RETRY_SHA],
            'other workflow' => [retryRun(['name' => 'automatic-alpha-release']), RETRY_SHA],
            'fork' => [retryRun(['head_repository' => ['full_name' => 'fork/repository']]), RETRY_SHA],
            'no fork repository' => [retryRun(['head_repository' => null]), RETRY_SHA],
            'retries spent' => [retryRun(['run_attempt' => RunnerRetry::MAX_ATTEMPTS]), RETRY_SHA],
            'missing attempt' => [retryRun(['run_attempt' => '1']), RETRY_SHA],
            'newer commit' => [retryRun(), str_repeat('f', 40)],
            'deleted branch' => [retryRun(), null],
        ] as $case => [$run, $head]) {
            same(false, RunnerRetry::shouldRerun($run, unassignedJobs(), RETRY_REPOSITORY, $head), $case . ':');
        }
        // The last attempt's own unassigned jobs are not rerun again.
        $last = RunnerRetry::MAX_ATTEMPTS;
        $jobs = array_map(static fn(array $job): array => [...$job, 'run_attempt' => $last], unassignedJobs());
        same(false, RunnerRetry::shouldRerun(retryRun(['run_attempt' => $last]), $jobs, RETRY_REPOSITORY, RETRY_SHA));
    },
    'an unassigned follower alone is rerun' => static function (): void {
        $jobs = [retryJob('coverage', 'success'), retryJob('quality-gate', 'cancelled')];
        same(true, RunnerRetry::shouldRerun(retryRun(), $jobs, RETRY_REPOSITORY, RETRY_SHA));
    },
    'a main push run that passes on a rerun continues the release' => static function (): void {
        $failed = [['conclusion' => 'failure'], unassignedJobs()];
        $passed = [['conclusion' => 'success'], passedJobs()];
        [$outcome, $reruns, $releases, $sleeps] = retryScenario([$failed, $passed], ['event' => 'push']);
        same([1, 1, 1], [$reruns, $releases, $sleeps], $outcome);
        same('quality run 7 attempt 2: success; release continued', $outcome);
        // A second missing runner gets another attempt.
        [$outcome, $reruns, $releases] = retryScenario([$failed, $failed, $passed], ['event' => 'push']);
        same([2, 1], [$reruns, $releases], $outcome);
    },
    'reruns stop at the last attempt and never release a failure' => static function (): void {
        $failed = [['conclusion' => 'failure'], unassignedJobs()];
        [$outcome, $reruns, $releases] = retryScenario([$failed, $failed, $failed, $failed], ['event' => 'push']);
        same([3, 0], [$reruns, $releases], $outcome);
        same('quality run 7 attempt 4: failure', $outcome);
    },
    'only a main push run is released by the retry' => static function (): void {
        $failed = [['conclusion' => 'failure'], unassignedJobs()];
        $passed = [['conclusion' => 'success'], passedJobs()];
        // Dispatched runs continue through their own release-continuation job.
        foreach ([
            ['event' => 'pull_request'],
            ['event' => 'workflow_dispatch'],
            ['event' => 'push', 'head_branch' => 'feature'],
        ] as $run) {
            [$outcome, $reruns, $releases] = retryScenario([$failed, $passed], $run);
            same([1, 0], [$reruns, $releases], $outcome);
        }
    },
    'a run that needs no rerun is left alone' => static function (): void {
        [$outcome, $reruns, $releases, $sleeps] = retryScenario([[['conclusion' => 'success'], passedJobs()]], [
            'event' => 'push',
        ]);
        same([0, 0, 0], [$reruns, $releases, $sleeps]);
        same('quality run 7 attempt 1: no rerun', $outcome);
        [$outcome, $reruns] = retryScenario([[['conclusion' => 'failure'], unassignedJobs()]], [
            'head_branch' => 'gone',
        ]);
        same(0, $reruns, $outcome);
    },
    'a rerun that never completes stops the wait' => static function (): void {
        $failed = [['conclusion' => 'failure'], unassignedJobs()];
        [$outcome, $reruns, $releases, $sleeps] = retryScenario([$failed, $failed], ['event' => 'push'], 2, false);
        same([1, 0, 2], [$reruns, $releases, $sleeps]);
        same('quality run 7: attempt 2 did not complete in time', $outcome);
    },
    'the reruns share one wait budget' => static function (): void {
        // Each rerun here completes on its first poll; two polls cannot cover three reruns.
        $failed = [['conclusion' => 'failure'], unassignedJobs()];
        [$outcome, $reruns, $releases, $sleeps] = retryScenario(
            [$failed, $failed, $failed, $failed],
            ['event' => 'push'],
            2,
        );
        // No rerun is requested once the wait is spent: nobody would continue a release from it.
        same([2, 0, 2], [$reruns, $releases, $sleeps], $outcome);
        same('quality run 7 attempt 3: failure; no wait left for another rerun', $outcome);
    },
    'a run already rerun elsewhere is left to that rerun' => static function (): void {
        // GitHub refuses the request when someone reran the run after it was inspected.
        $failed = [['conclusion' => 'failure'], unassignedJobs()];
        [$outcome, $reruns, $releases, $sleeps] = retryScenario([$failed], ['event' => 'push'], accepted: false);
        same([1, 0, 0], [$reruns, $releases, $sleeps]);
        same('quality run 7 attempt 1: already rerun elsewhere', $outcome);
    },
    'only gh\'s already-running refusal counts as a concurrent rerun' => static function (): void {
        // gh's output for run 45456810366, whose rerun raced a manual one.
        same(
            true,
            RunnerRetry::alreadyRunning("gh: This workflow is already running (HTTP 403)\n"
            . '{"message":"This workflow is already running","status":"403"}'),
        );
        same(false, RunnerRetry::alreadyRunning('gh: Resource not accessible by integration (HTTP 403)'));
        same(false, RunnerRetry::alreadyRunning('gh: This workflow is already running (HTTP 500)'));
        same(false, RunnerRetry::alreadyRunning(''));
    },
    'a rerun closure without a bool result is refused' => static function (): void {
        $failed = [['conclusion' => 'failure'], unassignedJobs()];
        $refused = false;
        try {
            RunnerRetry::retry(
                7,
                RETRY_REPOSITORY,
                static fn(string $path): mixed => (
                    str_ends_with($path, '/7')
                        ? retryRun(['run_attempt' => 1])
                        : ['jobs' => array_map(static fn(array $job): array => [
                            ...$job,
                            'run_attempt' => 1,
                        ], $failed[1])]
                ),
                static fn(): string => RETRY_SHA,
                static function (): void {},
                static function (): void {},
                static function (): void {},
            );
        } catch (UnexpectedValueException) {
            $refused = true;
        }
        same(true, $refused);
    },
    'unexpected API answers fail the job without a rerun' => static function (): void {
        $calls = 0;
        $never = static function () use (&$calls): void {
            $calls++;
        };
        $run = static fn(string $path): mixed => (
            str_ends_with($path, '/7') ? retryRun() : ['message' => 'rate limited']
        );
        foreach ([
            ['quality run 7: no attempt to inspect', static fn(string $path): mixed => ['message' => 'Not Found']],
            ['quality run 7 attempt 1: no jobs to inspect', $run],
            ['quality run 7: no attempt to inspect', static fn(string $path): mixed => null],
        ] as [$message, $get]) {
            same(
                $message,
                throws(UnexpectedValueException::class, static fn() => RunnerRetry::retry(
                    7,
                    RETRY_REPOSITORY,
                    $get,
                    static fn(): string => RETRY_SHA,
                    $never,
                    $never,
                    $never,
                ))->getMessage(),
            );
        }
        same(0, $calls);
    },
    'the wait ignores the previous attempt until the new one completes' => static function (): void {
        // Right after a rerun, the API can still show the completed previous attempt.
        $runs = [
            retryRun(['event' => 'push']),
            retryRun(['event' => 'push']),
            retryRun(['event' => 'push', 'run_attempt' => 2, 'status' => 'in_progress', 'conclusion' => null]),
            retryRun(['event' => 'push', 'run_attempt' => 2, 'conclusion' => 'success']),
        ];
        $counts = ['reruns' => 0, 'releases' => 0, 'sleeps' => 0];
        $get = static function (string $path) use (&$runs): mixed {
            if ($path === 'actions/runs/7') {
                return count($runs) > 1 ? array_shift($runs) : $runs[0];
            }
            return ['jobs' => str_contains($path, '/attempts/1/') ? unassignedJobs() : passedJobs()];
        };
        $outcome = RunnerRetry::retry(
            7,
            RETRY_REPOSITORY,
            $get,
            static fn(): string => RETRY_SHA,
            static function () use (&$counts): bool {
                $counts['reruns']++;
                return true;
            },
            static function () use (&$counts): void {
                $counts['releases']++;
            },
            static function () use (&$counts): void {
                $counts['sleeps']++;
            },
        );
        same(['reruns' => 1, 'releases' => 1, 'sleeps' => 3], $counts, $outcome);
    },
];
