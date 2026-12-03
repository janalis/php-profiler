<?php

declare(strict_types=1);

namespace PhpProfiler\Tooling;

use Closure;

/**
 * Decides whether a failed quality run failed only because GitHub never assigned a runner to
 * some of its jobs, as happens when no hosted macOS runner is free. Those jobs are cancelled
 * with no runner and no step, and the quality gate fails without any code having been tested.
 */
final class RunnerRetry
{
    /** Attempts a run may reach through these reruns: the original and three retries. */
    public const int MAX_ATTEMPTS = 4;

    /**
     * How many minute-long polls the retry job's reruns share: runner-retry.yml's 345 minutes
     * leave a quarter hour for the API calls.
     */
    public const int RETRY_POLLS = 330;

    /** The jobs that only summarize or continue from the others. */
    private const array FOLLOWERS = ['quality-gate', 'release-continuation'];

    /**
     * @param array<string, mixed> $run the workflow run, as the REST API returns it
     * @param list<array<string, mixed>> $jobs the jobs of the run's latest attempt
     * @param ?string $branchHead the current head of the run's branch, or null when it is gone
     */
    public static function shouldRerun(array $run, array $jobs, string $repository, ?string $branchHead): bool
    {
        if (
            ($run['name'] ?? null) !== 'quality'
            || ($run['status'] ?? null) !== 'completed'
            || ($run['conclusion'] ?? null) !== 'failure'
            || ($run['head_repository']['full_name'] ?? null) !== $repository
            || ($run['run_attempt'] ?? self::MAX_ATTEMPTS) >= self::MAX_ATTEMPTS
            // A push or pull request rerun joins its ref's concurrency group and would cancel a newer
            // commit's run there; dispatched runs have their own group but are held to the same rule.
            || ($run['head_sha'] ?? null) !== $branchHead
        ) {
            return false;
        }
        $unassigned = 0;
        foreach ($jobs as $job) {
            $conclusion = $job['conclusion'] ?? null;
            if (in_array($conclusion, ['success', 'skipped'], true)) {
                continue;
            }
            $neverRan =
                $conclusion === 'cancelled'
                && (string) ($job['runner_name'] ?? '') === ''
                && ($job['steps'] ?? []) === []
                && ($job['run_attempt'] ?? null) === $run['run_attempt'];
            if ($neverRan) {
                $unassigned++;
            } elseif (!in_array($job['name'] ?? null, self::FOLLOWERS, true)) {
                // A job that ran and failed, or one still pending, is not a missing runner. The
                // followers fail because of the others, unless they themselves never ran.
                return false;
            }
        }
        return $unassigned > 0;
    }

    /** How long a failed run is left to the retry job its completion starts, before a sweep. */
    public const int SWEEP_GRACE_SECONDS = 15 * 60;

    /**
     * How far back a sweep looks: older failures are left alone. It outlasts a sweep that spends
     * the whole wait on a main run, holding back the sweeps after it.
     */
    public const int SWEEP_WINDOW_SECONDS = 12 * 3600;

    /**
     * The failed quality runs a scheduled sweep should hand to retry(), newest first, and
     * whether to wait for their reruns. GitHub can drop the completion event that starts the
     * retry job, as during an Actions incident; the sweep picks up such runs once the event's job
     * would long have rerun them. A run already rerun is no longer a completed failure, and
     * retry() itself decides whether to rerun. Only a main push run is waited for, so that the
     * release continues when it passes; it comes last, after the runs rerun without a wait. Any
     * other run's rerun, when it fails again, is left to a later sweep.
     *
     * @param list<array<string, mixed>> $runs workflow runs, as the REST API lists them
     * @return list<array{id: int, wait: bool}>
     */
    public static function sweepCandidates(array $runs, int $now): array
    {
        $candidates = [];
        foreach ($runs as $run) {
            $updated = strtotime((string) ($run['updated_at'] ?? ''));
            if (
                ($run['name'] ?? null) !== 'quality'
                || ($run['status'] ?? null) !== 'completed'
                || ($run['conclusion'] ?? null) !== 'failure'
                || !is_int($run['id'] ?? null)
                || ($run['run_attempt'] ?? self::MAX_ATTEMPTS) >= self::MAX_ATTEMPTS
                || $updated === false
                || ($now - $updated) < self::SWEEP_GRACE_SECONDS
                || ($now - $updated) > self::SWEEP_WINDOW_SECONDS
            ) {
                continue;
            }
            $wait = ($run['event'] ?? null) === 'push' && ($run['head_branch'] ?? null) === 'main';
            $candidates[] = ['id' => $run['id'], 'wait' => $wait, 'updated' => $updated];
        }
        usort(
            $candidates,
            static fn(array $left, array $right): int => (
                [$left['wait'], $right['updated']] <=> [$right['wait'], $left['updated']]
            ),
        );
        return array_map(static fn(array $run): array => ['id' => $run['id'], 'wait' => $run['wait']], $candidates);
    }

    /**
     * How many minute-long polls a sweep's one wait may take: the job's 360 minutes leave an
     * hour for the API calls of the polls and of the runs handled before it.
     */
    public const int SWEEP_POLLS = 300;

    /**
     * Hands each candidate to $retry and returns how many failed. A run deleted since the
     * listing is a warning and does not stop the others; any other error counts, so that a
     * refused rerun or a lost release is seen. One run at most is waited for, and only once it
     * was rerun, so the waits stay within the job's time limit; a second run to wait for is left
     * to a later sweep rather than rerun with nobody to continue its release.
     *
     * @param list<array{id: int, wait: bool}> $candidates as sweepCandidates() gives them
     * @param Closure(int, int, bool &$reran): string $retry retry()s a run with that many polls and sets
     *     its third, by-reference argument to whether it reran
     * @param Closure(string): void $print writes one line of the sweep's log
     */
    public static function sweep(array $candidates, Closure $retry, Closure $print): int
    {
        if ($candidates === []) {
            $print('no failed quality run to sweep');
        }
        $waited = false;
        $failures = 0;
        foreach ($candidates as ['id' => $runId, 'wait' => $wait]) {
            if ($wait && $waited) {
                $print("quality run {$runId}: left to a later sweep, which waits for one run");
                continue;
            }
            $reran = false;
            try {
                $print($retry($runId, $wait ? self::SWEEP_POLLS : 0, $reran));
            } catch (\Throwable $error) {
                $message = self::annotation("quality run {$runId}: {$error->getMessage()}");
                if (!$reran && self::runGone($error->getMessage())) {
                    $print("::warning::{$message}");
                } else {
                    $print("::error::{$message}");
                    $failures++;
                }
            }
            $waited = $waited || $wait && $reran;
        }
        return $failures;
    }

    /**
     * The runs in `gh api --paginate --jq '.workflow_runs[] | {...}'` output: one JSON object
     * with an integer id a line, and how many lines held none. Only a line feed ends a line: JSON escapes it inside
     * strings, while a run's title may hold any other byte that some line-break patterns match,
     * such as 0x85 within UTF-8 characters. A line that is not a JSON object is skipped and
     * counted, as is an object with no run id, such as an error message.
     *
     * @return array{runs: list<array<string, mixed>>, skipped: int}
     */
    public static function listedRuns(string $output): array
    {
        $runs = [];
        $skipped = 0;
        foreach (explode("\n", $output) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $run = json_decode($line, true);
            if (is_array($run) && !array_is_list($run) && is_int($run['id'] ?? null)) {
                $runs[] = $run;
            } else {
                $skipped++;
            }
        }
        return ['runs' => $runs, 'skipped' => $skipped];
    }

    /**
     * Whether a sweep's error for one run only says that the run is gone, deleted since it was
     * listed: gh reports the API's 404 or 410. Any other error, such as a refused rerun or a
     * failed release dispatch, fails the sweep, so that it is seen.
     */
    public static function runGone(string $message): bool
    {
        return (bool) preg_match('/\(HTTP 4(?:04|10)\)/', $message);
    }

    /** A GitHub workflow command's message, with the characters the runner decodes escaped. */
    public static function annotation(string $message): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $message);
    }

    /**
     * Whether `gh api`'s output for a refused rerun request says the run is already running:
     * someone reran it after it was inspected. gh prints the API message and its status.
     */
    public static function alreadyRunning(string $output): bool
    {
        return str_contains($output, 'This workflow is already running') && str_contains($output, 'HTTP 403');
    }

    /**
     * Reruns run $runId while shouldRerun() holds, waiting for each new attempt to complete.
     * Events caused by the default token start no workflow, so a rerun's completion may not
     * reach this workflow or the release: this job waits for it, and continues the release
     * itself when a main push run passes on a rerun, as release-continuation does for
     * dispatched runs. Returns what happened.
     *
     * @param Closure(string): mixed $get GETs a repository API path
     * @param Closure(string): ?string $branchHead the branch's current head, null when gone
     * @param Closure(): bool $rerun reruns the run's failed jobs; false when the run is already
     *     running again, rerun by someone else between the inspection and the request
     * @param Closure(): void $continueRelease dispatches the release for this run
     * @param Closure(int): void $sleep waits that many seconds
     * @param int $polls minute-long waits for all reruns together, within the job's time limit;
     *     none requests one rerun and leaves its outcome to a later sweep
     * @param bool $reran set to whether a rerun was requested, even when an error follows
     */
    public static function retry(
        int $runId,
        string $repository,
        Closure $get,
        Closure $branchHead,
        Closure $rerun,
        Closure $continueRelease,
        Closure $sleep,
        int $polls = self::RETRY_POLLS,
        bool &$reran = false,
    ): string {
        $reran = false;
        $poll = 0;
        while (true) {
            $run = $get("actions/runs/{$runId}");
            $attempt = is_array($run) ? $run['run_attempt'] ?? null : null;
            if (!is_int($attempt)) {
                return "quality run {$runId}: no attempt to inspect";
            }
            $jobs = $get("actions/runs/{$runId}/attempts/{$attempt}/jobs?per_page=100");
            if (!is_array($jobs) || !is_array($jobs['jobs'] ?? null)) {
                return "quality run {$runId} attempt {$attempt}: no jobs to inspect";
            }
            if (!self::shouldRerun(
                $run,
                $jobs['jobs'],
                $repository,
                $branchHead((string) ($run['head_branch'] ?? '')),
            )) {
                break;
            }
            if ($reran && $poll >= $polls) {
                // A rerun nobody waits for could pass with no release continuing from it.
                return "quality run {$runId} attempt {$attempt}: failure; no wait left for another rerun";
            }
            $accepted = $rerun();
            if (!is_bool($accepted)) {
                throw new \UnexpectedValueException('the rerun closure must return a bool');
            }
            if ($accepted === false) {
                // Whoever reran it owns that attempt. A rerun by a person starts this workflow
                // again when it completes; one by the default token cannot exist here, since
                // this workflow's concurrency group holds one job per run.
                return "quality run {$runId} attempt {$attempt}: already rerun elsewhere";
            }
            $reran = true;
            if ($polls === 0) {
                return "quality run {$runId}: attempt " . ($attempt + 1) . ' requested, left to a later sweep';
            }
            // The polls are shared by every rerun, so the wait ends here, with a message, before
            // the job's own time limit cuts it short.
            while (true) {
                if ($poll >= $polls) {
                    return "quality run {$runId}: attempt " . ($attempt + 1) . ' did not complete in time';
                }
                $sleep(60);
                $poll++;
                $next = $get("actions/runs/{$runId}");
                if (
                    is_array($next)
                    && is_int($next['run_attempt'] ?? null)
                    && $next['run_attempt'] > $attempt
                    && ($next['status'] ?? null) === 'completed'
                ) {
                    break;
                }
            }
        }
        $outcome = "quality run {$runId} attempt {$attempt}: " . ($run['conclusion'] ?? 'unknown');
        if (!$reran) {
            return "quality run {$runId} attempt {$attempt}: no rerun";
        }
        if (
            ($run['conclusion'] ?? null) === 'success'
            && ($run['event'] ?? null) === 'push'
            && ($run['head_branch'] ?? null) === 'main'
        ) {
            $continueRelease();
            return $outcome . '; release continued';
        }
        return $outcome;
    }
}
