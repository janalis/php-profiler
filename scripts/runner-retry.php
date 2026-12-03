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
    || !$sweep && !preg_match('/\A\d+\z/D', $positionals[1])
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
$retry = static fn(int $runId, int $polls = 330): string => RunnerRetry::retry(
    $runId,
    $repository,
    $get,
    $branchHead,
    static function () use ($repository, $runId): bool {
        $command = ['gh', 'api', '--method', 'POST', "repos/{$repository}/actions/runs/{$runId}/rerun-failed-jobs"];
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
    static fn() => Process::check([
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
    ]),
    static fn(int $seconds) => sleep($seconds),
    $polls,
);
if (!$sweep) {
    echo $retry((int) $positionals[1]), "\n";
    exit(0);
}
// Failed quality runs whose completion may never have started the retry job, every page of them.
// A run is listed by its creation, which can precede its last attempt by hours of reruns.
$listed = Process::output([
    'gh',
    'api',
    '--paginate',
    '--jq',
    '.workflow_runs[]',
    "repos/{$repository}/actions/workflows/ci.yml/runs?status=failure&per_page=100&created=%3E%3D"
        . gmdate('Y-m-d\TH:i:s\Z', time() - (2 * RunnerRetry::SWEEP_WINDOW_SECONDS)),
]);
$candidates = RunnerRetry::sweepCandidates(RunnerRetry::listedRuns($listed), time());
if ($candidates === []) {
    echo "no failed quality run to sweep\n";
}
// A run that cannot be handled, such as one deleted since the listing, does not stop the others,
// and it is a warning, not a failed sweep: every later sweep would meet it again. At most one
// run is waited for, so the waits stay within the job's time limit.
$waited = false;
foreach ($candidates as ['id' => $runId, 'wait' => $wait]) {
    $wait = $wait && !$waited;
    $waited = $waited || $wait;
    try {
        echo $retry($runId, $wait ? 330 : 0), "\n";
    } catch (Throwable $error) {
        echo '::warning::quality run ', $runId, ': ', str_replace(["\r", "\n"], ' ', $error->getMessage()), "\n";
    }
}
