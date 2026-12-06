<?php

declare(strict_types=1);

// Reruns a failed quality run's jobs when GitHub never assigned them a runner.
require_once __DIR__ . '/lib/Arguments.php';
require_once __DIR__ . '/lib/Fail.php';
require_once __DIR__ . '/lib/Process.php';
require_once __DIR__ . '/lib/RunnerRetry.php';

use PhpProfiler\Tooling\Arguments;
use PhpProfiler\Tooling\Process;
use PhpProfiler\Tooling\ProcessFailedStatus;
use PhpProfiler\Tooling\RunnerRetry;

$usage = 'runner-retry.php <repository> (<quality-run-id> | --sweep)';
['options' => $options, 'positionals' => $positionals] = Arguments::parse($argv, [], ['sweep'], $usage);
$sweep = isset($options['sweep']);
if (
    count($positionals) !== ($sweep ? 1 : 2)
    || !preg_match('/\A[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+\z/D', $positionals[0])
    || !$sweep && !preg_match('/\A[1-9]\d*\z/D', $positionals[1])
) {
    Arguments::fail('expected a repository and one quality run id, or a repository and --sweep', $usage);
}
$repository = $positionals[0];

$get = static fn(string $path): mixed => json_decode(
    Process::output(['gh', 'api', "repos/{$repository}/{$path}"]),
    true,
    flags: JSON_THROW_ON_ERROR,
);
$branchHead = static function (string $branch) use ($repository): ?string {
    if ($branch === '') {
        return null;
    }
    $result = Process::run([
        'gh',
        'api',
        "repos/{$repository}/branches/" . rawurlencode($branch),
        '--jq',
        '.commit.sha',
    ]);
    return $result['status'] === 0 ? trim($result['stdout']) : null;
};
$continueRelease = static fn(int $runId) => Process::check([
    'gh',
    'workflow',
    'run',
    'release.yml',
    '--repo',
    $repository,
    '--ref',
    'main',
    '-f',
    "quality_run_id={$runId}",
]);
if (!$sweep) {
    $runId = (int) $positionals[1];
    // A run deleted since a sweep inspected it, before this job ran or while it waited, is
    // nothing to retry. Only its own lookup tells: another call's 404 is an error.
    $gone = static function () use ($repository, $runId): ?string {
        $lookup = Process::run(['gh', 'api', "repos/{$repository}/actions/runs/{$runId}", '--jq', '.id']);
        return $lookup['status'] !== 0 && RunnerRetry::runGone($lookup['stderr']) ? trim($lookup['stderr']) : null;
    };
    $deleted = $gone();
    if ($deleted !== null) {
        echo '::warning::', RunnerRetry::annotation("quality run {$runId}: {$deleted}"), "\n";
        exit(0);
    }
    try {
        $outcome = RunnerRetry::retry(
            $runId,
            $repository,
            $get,
            $branchHead,
            static function () use ($repository, $runId): bool {
                $command = [
                    'gh',
                    'api',
                    '--method',
                    'POST',
                    "repos/{$repository}/actions/runs/{$runId}/rerun-failed-jobs",
                ];
                $result = Process::run($command);
                if ($result['status'] === 0) {
                    return true;
                }
                // Someone reran the run after it was inspected: GitHub refuses a second rerun.
                if (RunnerRetry::alreadyRunning($result['stdout'] . $result['stderr'])) {
                    return false;
                }
                throw new ProcessFailedStatus($command, $result['status'] ?? -1, $result['stderr']);
            },
            static fn() => $continueRelease($runId),
            static fn(int $seconds) => sleep($seconds),
        );
    } catch (Throwable $error) {
        $message = $error->getMessage();
        $message = RunnerRetry::annotation(
            str_starts_with($message, "quality run {$runId}") ? $message : "quality run {$runId}: {$message}",
        );
        if (RunnerRetry::runGone($message) && $gone() !== null) {
            echo "::warning::{$message}\n";
            exit(0);
        }
        echo "::error::{$message}\n";
        exit(1);
    }
    echo $outcome, "\n";
    exit(0);
}
$print = static function (string $line): void {
    echo $line, "\n";
};
// A workflow's runs of the last day, every page of them: a run is listed by its creation, which
// can precede its last attempt by hours of reruns. Only the fields the sweep reads are listed,
// with no free text but the titles our own workflows set, so each line is a short JSON object,
// and one that does not decode means the output itself is broken. A listing that cannot be
// read, or holds no readable run at all, is an error that fails the sweep without holding back
// the rest of it.
$failures = 0;
$listing = static function (string $what, string $workflow, string $filter, string $fields) use (
    $repository,
    &$failures,
): ?array {
    try {
        ['runs' => $runs, 'skipped' => $skipped] = RunnerRetry::listedRuns(Process::output([
            'gh',
            'api',
            '--paginate',
            '--jq',
            ".workflow_runs[] | {{$fields}}",
            "repos/{$repository}/actions/workflows/{$workflow}/runs?{$filter}per_page=100&created=%3E%3D"
                . gmdate('Y-m-d\TH:i:s\Z', time() - (2 * RunnerRetry::SWEEP_WINDOW_SECONDS)),
        ]));
    } catch (RuntimeException $error) {
        echo '::error::', RunnerRetry::annotation("the listing of {$what}: {$error->getMessage()}"), "\n";
        $failures++;
        return null;
    }
    if ($skipped > 0) {
        echo "::warning::{$skipped} line(s) of the listing of {$what} held no run and were skipped\n";
    }
    if ($runs === [] && $skipped > 0) {
        echo "::error::the listing of {$what} held no run\n";
        $failures++;
        return null;
    }
    return $runs;
};
// Failed quality runs whose completion may never have started the retry job.
$runs = $listing(
    'failed quality runs',
    'ci.yml',
    'status=failure&',
    'id, name, status, conclusion, run_attempt, updated_at',
);
// runner-retry runs of the same day: a failed run that one is queued or running for is left to it.
$retries = $listing('runner-retry runs', 'runner-retry.yml', '', 'id, status, display_title');
// Without that listing a run may be dispatched twice, which only waits behind the first.
if ($runs !== null) {
    $failures += RunnerRetry::sweep(
        RunnerRetry::sweepCandidates($runs, time()),
        RunnerRetry::activeRetries($retries ?? []),
        static fn(int $runId): bool => RunnerRetry::needsRerun($runId, $repository, $get, $branchHead),
        // A dispatch by the default token still starts the workflow, unlike its other events.
        static fn(int $runId) => Process::check([
            'gh',
            'workflow',
            'run',
            'runner-retry.yml',
            '--repo',
            $repository,
            '--ref',
            'main',
            '-f',
            "quality_run_id={$runId}",
        ]),
        $print,
    );
}
// Main push runs that passed, whose release may have been left to nobody.
$passed = $listing(
    'passed main runs',
    'ci.yml',
    'status=success&event=push&branch=main&',
    'id, name, status, conclusion, run_attempt, updated_at, event, head_branch, head_sha',
) ?? [];
$failures += RunnerRetry::continueReleases(
    RunnerRetry::continuationCandidates($passed, time()),
    static function () use ($repository): string {
        $head = trim(Process::output(['gh', 'api', "repos/{$repository}/branches/main", '--jq', '.commit.sha']));
        if (!preg_match('/\A[0-9a-f]{40}\z/D', $head)) {
            throw new UnexpectedValueException("main's head is not a commit: {$head}");
        }
        return $head;
    },
    static function () use ($repository): array {
        ['runs' => $runs, 'skipped' => $skipped] = RunnerRetry::listedRuns(Process::output([
            'gh',
            'api',
            '--paginate',
            '--jq',
            '.workflow_runs[] | {id, display_title, status, conclusion}',
            "repos/{$repository}/actions/workflows/release.yml/runs?per_page=100&created=%3E%3D"
                . gmdate('Y-m-d\TH:i:s\Z', time() - (2 * RunnerRetry::SWEEP_WINDOW_SECONDS)),
        ]));
        // A broken listing must not read as no release at all, which would dispatch one.
        if ($skipped > 0) {
            throw new UnexpectedValueException("{$skipped} line(s) of the listing of release runs held no run");
        }
        return $runs;
    },
    static function (int $releaseRunId) use ($repository): bool {
        $command = ['gh', 'api', "repos/{$repository}/actions/runs/{$releaseRunId}/jobs?per_page=100"];
        $result = Process::run($command);
        // A release run deleted since the listing ran nothing that would hold a dispatch back.
        if ($result['status'] !== 0) {
            if (RunnerRetry::runGone($result['stderr'])) {
                return false;
            }
            throw new ProcessFailedStatus($command, $result['status'] ?? -1, $result['stderr']);
        }
        $jobs = json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($jobs) || !is_array($jobs['jobs'] ?? null)) {
            throw new UnexpectedValueException("release run {$releaseRunId}: no jobs to inspect");
        }
        foreach ($jobs['jobs'] as $job) {
            if (is_array($job) && is_array($job['steps'] ?? null) && $job['steps'] !== []) {
                return true;
            }
        }
        return false;
    },
    $continueRelease,
    $print,
);
exit($failures === 0 ? 0 : 1);
