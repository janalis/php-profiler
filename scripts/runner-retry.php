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
    // A run deleted since a sweep inspected it, before this job ran, is nothing to retry.
    $gone = Process::run(['gh', 'api', "repos/{$repository}/actions/runs/{$runId}", '--jq', '.id']);
    if ($gone['status'] !== 0 && RunnerRetry::runGone($gone['stderr'])) {
        echo '::warning::', RunnerRetry::annotation("quality run {$runId}: " . trim($gone['stderr'])), "\n";
        exit(0);
    }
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
    echo $outcome, "\n";
    exit(0);
}
// Failed quality runs whose completion may never have started the retry job, every page of them.
// A run is listed by its creation, which can precede its last attempt by hours of reruns.
$listed = Process::output([
    'gh',
    'api',
    '--paginate',
    '--jq',
    // Only the fields sweepCandidates() reads: no title or other free text, so each line is a
    // short JSON object, and one that does not decode means the output itself is broken.
    '.workflow_runs[] | {id, name, status, conclusion, run_attempt, updated_at}',
    "repos/{$repository}/actions/workflows/ci.yml/runs?status=failure&per_page=100&created=%3E%3D"
        . gmdate('Y-m-d\TH:i:s\Z', time() - (2 * RunnerRetry::SWEEP_WINDOW_SECONDS)),
]);
['runs' => $runs, 'skipped' => $skipped] = RunnerRetry::listedRuns($listed);
if ($skipped > 0) {
    echo "::warning::{$skipped} listed line(s) held no run and were skipped\n";
}
// A listing whose every line is unreadable is broken as a whole, not empty.
if ($runs === [] && $skipped > 0) {
    echo "::error::the listing of failed quality runs held no run\n";
    exit(1);
}
$print = static function (string $line): void {
    echo $line, "\n";
};
$failures = RunnerRetry::sweep(
    RunnerRetry::sweepCandidates($runs, time()),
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
// Main push runs that passed on a rerun, whose release may have been left to nobody.
$passed = RunnerRetry::listedRuns(Process::output([
    'gh',
    'api',
    '--paginate',
    '--jq',
    '.workflow_runs[] | {id, name, status, conclusion, run_attempt, updated_at, event, head_branch, head_sha}',
    "repos/{$repository}/actions/workflows/ci.yml/runs?status=success&event=push&branch=main&per_page=100&created=%3E%3D"
        . gmdate('Y-m-d\TH:i:s\Z', time() - (2 * RunnerRetry::SWEEP_WINDOW_SECONDS)),
]));
if ($passed['skipped'] > 0) {
    echo "::warning::{$passed['skipped']} listed line(s) held no passed run and were skipped\n";
}
if ($passed['runs'] === [] && $passed['skipped'] > 0) {
    echo "::error::the listing of passed main runs held no run\n";
    $failures++;
}
$failures += RunnerRetry::continueReleases(
    RunnerRetry::continuationCandidates($passed['runs'], time()),
    static function () use ($repository): string {
        $head = trim(Process::output(['gh', 'api', "repos/{$repository}/branches/main", '--jq', '.commit.sha']));
        if (!preg_match('/\A[0-9a-f]{40}\z/D', $head)) {
            throw new UnexpectedValueException("main's head is not a commit: {$head}");
        }
        return $head;
    },
    static fn(string $sha): array => RunnerRetry::listedRuns(Process::output([
        'gh',
        'api',
        '--paginate',
        '--jq',
        '.workflow_runs[] | {id, created_at, conclusion}',
        "repos/{$repository}/actions/workflows/release.yml/runs?per_page=100&head_sha={$sha}",
    ]))['runs'],
    $continueRelease,
    $print,
);
exit($failures === 0 ? 0 : 1);
