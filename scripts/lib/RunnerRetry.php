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
     * How far back a sweep looks: older failures are left alone, as a person will have seen
     * them by then.
     */
    public const int SWEEP_WINDOW_SECONDS = 12 * 3600;

    /** The title release.yml gives its run, followed by the quality run it continues. */
    public const string RELEASE_TITLE = 'release for quality run ';

    /** The title runner-retry.yml gives its run, followed by the quality run it inspects. */
    public const string RETRY_TITLE = 'runner-retry for quality run ';

    /**
     * The failed quality runs a sweep should hand to runner-retry, newest first. GitHub can drop
     * the completion event that starts the retry job, as during an Actions incident; the sweep
     * picks up such runs once the event's job would long have rerun them, and dispatches the
     * retry job for each, which waits for its reruns in its own concurrency group, so that one
     * long wait never holds back the others. A run already rerun is no longer a completed
     * failure, and retry() itself decides whether to rerun.
     *
     * @param list<array<string, mixed>> $runs workflow runs, as the REST API lists them
     * @return list<int>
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
            $candidates[$run['id']] = $updated;
        }
        arsort($candidates);
        return array_keys($candidates);
    }

    /**
     * The main push runs that passed, past the grace and within the window, newest first. A
     * run's completion starts its release, and runner-retry continues it when a rerun passes
     * while it waits. A rerun that outlasted that wait, a waiting job that was lost, a dropped
     * completion event, or a pending release displaced in its concurrency group leaves the run
     * with nobody to continue it, and a sweep does so.
     *
     * @param list<array<string, mixed>> $runs workflow runs, as the REST API lists them
     * @return list<array{id: int, head_sha: string, updated: int}>
     */
    public static function continuationCandidates(array $runs, int $now): array
    {
        $candidates = [];
        foreach ($runs as $run) {
            $updated = strtotime((string) ($run['updated_at'] ?? ''));
            if (
                ($run['name'] ?? null) !== 'quality'
                || ($run['status'] ?? null) !== 'completed'
                || ($run['conclusion'] ?? null) !== 'success'
                || ($run['event'] ?? null) !== 'push'
                || ($run['head_branch'] ?? null) !== 'main'
                || !is_int($run['id'] ?? null)
                || !is_string($run['head_sha'] ?? null)
                || $updated === false
                || ($now - $updated) < self::SWEEP_GRACE_SECONDS
                || ($now - $updated) > self::SWEEP_WINDOW_SECONDS
            ) {
                continue;
            }
            $candidates[] = ['id' => $run['id'], 'head_sha' => $run['head_sha'], 'updated' => $updated];
        }
        usort($candidates, static fn(array $left, array $right): int => $right['updated'] <=> $left['updated']);
        return $candidates;
    }

    /**
     * Whether a release run has continued that quality run: its own completion's, runner-retry's
     * dispatch, or a person's. The release names its quality run in its title, since every
     * release run is listed at main's head commit, whatever it was for. One that is queued or
     * running will continue it. A skipped one is a failed attempt's completion, which continued
     * nothing. A cancelled one whose job never started was displaced in the release's
     * concurrency group. One whose job started is left to a person, as a failed one is, whether
     * a person or GitHub stopped it: neither can be told apart, and repeating a release someone
     * stopped is the worse mistake.
     *
     * @param list<array<string, mixed>> $releaseRuns
     * @param Closure(int): bool $started whether that release run's job started a step
     */
    public static function releaseContinued(array $releaseRuns, int $runId, Closure $started): bool
    {
        foreach ($releaseRuns as $release) {
            if (($release['display_title'] ?? null) !== self::RELEASE_TITLE . $runId) {
                continue;
            }
            $conclusion = $release['conclusion'] ?? null;
            if (
                ($release['status'] ?? null) !== 'completed'
                || !in_array($conclusion, ['skipped', 'cancelled'], true)
                || $conclusion === 'cancelled' && is_int($release['id'] ?? null) && $started($release['id'])
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Continues the release for the newest candidate at main's head, unless releaseContinued()
     * finds a release run for it, and returns how many errors there were: none or one. Only
     * main's head matters, since a newer commit's run releases from there; looking it up is
     * left until there is a candidate. While another release run is pending in the release's
     * concurrency group, the dispatch waits for a later sweep: the group keeps one pending run,
     * and a new one would displace it. GitHub reports a run whose job waits in a job-level group
     * as pending, as measured on 2026-12-06. One that is queued or running is ahead in the group, and
     * a dispatch only waits behind it.
     *
     * @param list<array{id: int, head_sha: string, updated: int}> $candidates as
     *     continuationCandidates() gives them
     * @param Closure(): string $mainHead main's current head; throws when it cannot be read
     * @param Closure(): list<array<string, mixed>> $releaseRuns the release runs of the last day
     * @param Closure(int): bool $started whether that release run's job started a step
     * @param Closure(int): void $continueRelease dispatches the release for that quality run
     * @param Closure(string): void $print writes one line of the sweep's log
     */
    public static function continueReleases(
        array $candidates,
        Closure $mainHead,
        Closure $releaseRuns,
        Closure $started,
        Closure $continueRelease,
        Closure $print,
    ): int {
        if ($candidates === []) {
            return 0;
        }
        $runId = null;
        try {
            $head = $mainHead();
            foreach ($candidates as $candidate) {
                if ($candidate['head_sha'] !== $head) {
                    continue;
                }
                $runId = $candidate['id'];
                $releases = $releaseRuns();
                if (self::releaseContinued($releases, $runId, $started)) {
                    break;
                }
                foreach ($releases as $release) {
                    if (($release['status'] ?? null) === 'pending') {
                        $print("quality run {$runId}: release left for a later sweep, another one is pending");
                        break 2;
                    }
                }
                $continueRelease($runId);
                $print("quality run {$runId}: passed; release continued");
                break;
            }
        } catch (\Throwable $error) {
            $subject = $runId === null ? 'release continuation' : "quality run {$runId}";
            $print('::error::' . self::annotation("{$subject}: {$error->getMessage()}"));
            return 1;
        }
        return 0;
    }

    /**
     * The quality runs that a runner-retry run, as the REST API lists them, is queued or running
     * for, by its title.
     *
     * @param list<array<string, mixed>> $retryRuns
     * @return array<int, true>
     */
    public static function activeRetries(array $retryRuns): array
    {
        $active = [];
        foreach ($retryRuns as $retry) {
            $title = $retry['display_title'] ?? null;
            if (
                ($retry['status'] ?? 'completed') !== 'completed'
                && is_string($title)
                && preg_match('/\A' . preg_quote(self::RETRY_TITLE, '/') . '([1-9]\d*)\z/D', $title, $match)
            ) {
                $active[(int) $match[1]] = true;
            }
        }
        return $active;
    }

    /**
     * Dispatches the retry job for each candidate that shouldRerun() holds for, so that a run
     * that failed for any other reason starts no job, and returns how many failed. A run deleted
     * since the listing is a warning; any other error, such as a refused dispatch, does not stop
     * the others and fails the sweep after them, so that it is seen.
     *
     * @param list<int> $candidates as sweepCandidates() gives them
     * @param array<int, true> $active the runs a runner-retry run is queued or running for, as
     *     activeRetries() gives them: a second dispatch would only wait behind the first
     * @param Closure(int): bool $needsRerun whether shouldRerun() holds for that run's last attempt
     * @param Closure(int): void $dispatch starts runner-retry for that quality run
     * @param Closure(int): bool $deleted whether the run's own lookup says it is gone, as
     *     runDeleted() tells: a 404 from another call says nothing about the run
     * @param Closure(string): void $print writes one line of the sweep's log
     */
    public static function sweep(
        array $candidates,
        array $active,
        Closure $needsRerun,
        Closure $dispatch,
        Closure $deleted,
        Closure $print,
    ): int {
        if ($candidates === []) {
            $print('no failed quality run to sweep');
        }
        $failures = 0;
        foreach ($candidates as $runId) {
            if (isset($active[$runId])) {
                $print("quality run {$runId}: runner-retry already on it");
                continue;
            }
            try {
                if (!$needsRerun($runId)) {
                    $print("quality run {$runId}: no rerun");
                    continue;
                }
                $dispatch($runId);
                $print("quality run {$runId}: handed to runner-retry");
            } catch (\Throwable $error) {
                $message = self::annotation("quality run {$runId}: {$error->getMessage()}");
                if (self::runGone($error->getMessage()) && $deleted($runId)) {
                    $print("::warning::{$message}");
                } else {
                    $print("::error::{$message}");
                    $failures++;
                }
            }
        }
        return $failures;
    }

    /**
     * Whether shouldRerun() holds for run $runId's last attempt, as retry() inspects it. A run
     * or jobs response with nothing to inspect throws, so the sweep reports it.
     *
     * @param Closure(string): mixed $get GETs a repository API path
     * @param Closure(string): ?string $branchHead the branch's current head, null when gone
     */
    public static function needsRerun(int $runId, string $repository, Closure $get, Closure $branchHead): bool
    {
        $run = $get("actions/runs/{$runId}");
        $attempt = is_array($run) ? $run['run_attempt'] ?? null : null;
        if (!is_int($attempt)) {
            throw new \UnexpectedValueException('no attempt to inspect');
        }
        $jobs = $get("actions/runs/{$runId}/attempts/{$attempt}/jobs?per_page=100");
        if (!is_array($jobs) || !is_array($jobs['jobs'] ?? null)) {
            throw new \UnexpectedValueException('no jobs to inspect');
        }
        return self::shouldRerun($run, $jobs['jobs'], $repository, $branchHead((string) ($run['head_branch'] ?? '')));
    }

    /**
     * Whether run $runId is gone: its own lookup answers 404 or 410. Only that lookup tells, as
     * a 404 from another call, such as for its jobs, can mean something else.
     *
     * @param Closure(string): array{status: ?int, stdout: string, stderr: string} $api runs
     *     `gh api` on a repository path
     */
    public static function runDeleted(int $runId, Closure $api): bool
    {
        $lookup = $api("actions/runs/{$runId}");
        return $lookup['status'] !== 0 && self::runGone($lookup['stderr']);
    }

    /**
     * Whether a release run's job started a step: one that did not was displaced in its
     * concurrency group before it ran. A release run deleted since it was listed did not start
     * anything that would hold a dispatch back. Any other failure throws.
     *
     * @param Closure(string): array{status: ?int, stdout: string, stderr: string} $api runs
     *     `gh api` on a repository path
     */
    public static function releaseStarted(int $releaseRunId, Closure $api): bool
    {
        $result = $api("actions/runs/{$releaseRunId}/jobs?per_page=100");
        if ($result['status'] !== 0) {
            if (self::runGone($result['stderr']) && self::runDeleted($releaseRunId, $api)) {
                return false;
            }
            throw new \RuntimeException("release run {$releaseRunId}: " . trim($result['stderr']));
        }
        $jobs = json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($jobs) || !is_array($jobs['jobs'] ?? null)) {
            throw new \UnexpectedValueException("release run {$releaseRunId}: no jobs to inspect");
        }
        foreach ($jobs['jobs'] as $job) {
            if (is_array($job) && is_array($job['steps'] ?? null) && $job['steps'] !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * The release runs in a listing, as listedRuns() reads it. A line that holds no run throws:
     * a broken listing must not read as no release, which would dispatch one.
     *
     * @return list<array<string, mixed>>
     */
    public static function releaseRuns(string $output): array
    {
        ['runs' => $runs, 'skipped' => $skipped] = self::listedRuns($output);
        if ($skipped > 0) {
            throw new \UnexpectedValueException("{$skipped} line(s) of the listing of release runs held no run");
        }
        return $runs;
    }

    /**
     * Whether an error only says that the run is gone, deleted since it was listed: gh reports
     * the API's 404 or 410.
     */
    public static function runGone(string $message): bool
    {
        return (bool) preg_match('/\(HTTP 4(?:04|10)\)/', $message);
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
     * dispatched runs. Returns what happened; a run or jobs response with nothing to inspect
     * throws, as for a sweep, so the job fails where it can be seen.
     *
     * @param Closure(string): mixed $get GETs a repository API path
     * @param Closure(string): ?string $branchHead the branch's current head, null when gone
     * @param Closure(): bool $rerun reruns the run's failed jobs; false when the run is already
     *     running again, rerun by someone else between the inspection and the request
     * @param Closure(): void $continueRelease dispatches the release for this run
     * @param Closure(int): void $sleep waits that many seconds
     * @param int $polls minute-long waits for all reruns together, within the job's time limit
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
    ): string {
        $reran = false;
        $poll = 0;
        while (true) {
            $run = $get("actions/runs/{$runId}");
            $attempt = is_array($run) ? $run['run_attempt'] ?? null : null;
            if (!is_int($attempt)) {
                throw new \UnexpectedValueException("quality run {$runId}: no attempt to inspect");
            }
            $jobs = $get("actions/runs/{$runId}/attempts/{$attempt}/jobs?per_page=100");
            if (!is_array($jobs) || !is_array($jobs['jobs'] ?? null)) {
                throw new \UnexpectedValueException("quality run {$runId} attempt {$attempt}: no jobs to inspect");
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
