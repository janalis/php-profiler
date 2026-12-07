# Changelog

All notable changes are documented here using Semantic Versioning. See the README and compatibility documentation for measurement and platform limitations.

## [Unreleased]

## [0.1.0-alpha.24] - 2026-12-07

### Commits

- fix(deps): ship the native extension built with cc 1.12.0 (#141)

### Changed

- The native extension is built with cc 1.12.0 (from 1.11.3), the Rust build dependency that compiles its C sources; the extension's behaviour and C sources are unchanged, and the native mutation equivalence audit was renewed for it.

### Release note corrections

- alpha.22's published notes omitted its fixes: a deferred fatal error is raised before other extensions' VM interrupt handlers again, so an async signal handler cannot run user code after it (alpha.21 ran those handlers first); and every early return of the FrankenPHP worker wrapper on a deferred fatal error is `false`, keeping `frankenphp_handle_request()`'s `bool` type.
- alpha.23's fix concerns a fatal error already pending when a request that is not a worker's calls `frankenphp_handle_request()`: it now gets FrankenPHP's own refusal, as before alpha.21; alpha.21 and alpha.22 returned without calling FrankenPHP. Worker detection itself defers a fatal error only on the worker path.

## [0.1.0-alpha.23] - 2026-11-29

### Commits

- fix: restore alpha.21's release notes and tighten review follow-ups (#108)

### Fixed

- A `frankenphp_handle_request()` call that is not a worker's still gets FrankenPHP's own refusal when a fatal error was deferred while the extension checked for a worker; alpha.22 returned `false` instead.

## [0.1.0-alpha.22] - 2026-11-29

### Commits

- fix: type the worker wrapper's early returns and raise deferred fatals first (#106)

## [0.1.0-alpha.21] - 2026-11-24

### Commits

- fix: raise worker-end fatals, drop shutdown-report fatals, chain interrupts first (#102)
- fix: end the worker script on a fatal error deferred by worker detection (#99)
- fix: keep sampling-only sessions working under observer Off (#97)
- feat: allow sampling-only sessions with php_profiler.observer=Off (#94)
- fix: number Chrome trace threads from 1 so Perfetto keeps fibers apart (#90)
- fix: raise a deferred request startup bailout with observers too (#85)

### Added

- With `php_profiler.observer=Off`, `Profiler::start($path, ['sampling' => true])` starts a sampling-only session where sampling is supported. Sampling needs no fcall observer, so idle processes keep the absent-extension speed and can still be profiled statistically. Its report marks call instrumentation unavailable (`capabilities.call_instrumentation` is `false`); every sampled (version 2) report now carries that capability, and version 1 reports are unchanged.

### Fixed

- In FrankenPHP worker mode, a fatal error raised while ending the worker script's capture before the next request now ends the script; the next request's begin cleared it.
- A fatal error raised while request shutdown writes the automatic report is dropped again, so a VM interrupt can no longer raise it inside a later extension's shutdown hook. The profiler's interrupt hook also runs other extensions' interrupt handlers before raising a deferred fatal error.
- In FrankenPHP worker mode, a fatal error raised while the extension read `$_SERVER` to recognise a worker now ends the worker script. It was cleared when the next request began, so the script ran on.
- With `php_profiler.observer=Off`, a sampling-only session no longer stops sampling with a failure when a closure or a fiber is sampled: `Off` now skips only the fcall observer and keeps the closure-identity slot and fiber observers, which add no per-call work. A fatal error raised inside one of its profiler methods now ends the script once the method returns, instead of being lost.
- A sampling-only report's call metrics keep their "no call instrumentation" provenance when a memory or clock marker also applies.
- `scripts/export-report.php --format chrome-trace` rejects a `context_id` of `PHP_INT_MAX`, which left no thread id.
- `scripts/export-report.php --format chrome-trace` numbers threads from 1. Perfetto folded thread 0 into the main thread, so the main context and the first fiber shared one track and overlapping slices were moved to an overflow track.
- With observers on, a fatal error raised while the extension logged during request startup now fails request startup too. It was raised when the first observed call returned; with no call before the end of `php -r` code, PHP then crashed at shutdown.

## [0.1.0-alpha.20] - 2026-11-24

### Commits

- fix: keep php_profiler.observer's startup value and ignore a late CPU opt-out (#83)

### Fixed

- `php_profiler.observer` keeps the value read at PHP startup in C as well: a later system-level change, such as a ZTS Apache vhost's `php_admin_flag`, no longer writes it from several request threads at once.
- `Engine::without_thread_cpu()` has no effect once a capture started, instead of turning its genuine start reading into a CPU clock regression.

## [0.1.0-alpha.19] - 2026-11-23

### Commits

- fix: fail request startup on a deferred bailout when observers are Off (#80)

### Fixed

- With `php_profiler.observer=Off`, a fatal error (for example the memory limit) raised while the extension logged during request startup no longer lets the request run on: request startup now fails, as it does when observers are on.
- Request startup clears the previous request's thread-CPU flag.

## [0.1.0-alpha.18] - 2026-11-23

### Commits

- feat: add a cpu session option that skips thread-CPU clock reads (#70)
- feat: add php_profiler.observer to skip observer registration (#69)

### Added

- `php_profiler.observer` system INI setting (default `On`). `Off` registers no Zend fcall or fiber observer and no closure-identity cache slot, so a loaded but unused extension avoids the observer dispatch cost. `Profiler::start()` and `Profiler::enable()` then throw `PhpProfiler\ConfigurationException`; automatic capture (`php_profiler.mode=always|trigger`) captures nothing, and the first request that asks for it logs that once per process. The sampling interrupt hook stays registered but can never start.
- A `cpu` session option (default `true`) and matching `php_profiler.cpu` INI setting. With `cpu => false`, a session reads no thread-CPU clock: observer boundaries skip both `CLOCK_THREAD_CPUTIME_ID` reads per call while no recording session measures CPU, and the report lists `inclusive_cpu_ns`, `exclusive_cpu_ns`, `session.thread_cpu_ns` and `timeline.active_cpu_ns` in `unavailable_metrics` instead of presenting zeros as measurements. Overlapping sessions that measure CPU keep genuine readings, and a thread-CPU clock failure invalidates only those sessions.

## [0.1.0-alpha.17] - 2026-11-23

### Commits

- feat: add a report export script for callgrind, Chrome trace and folded stacks (#77)

### Added

- `scripts/export-report.php` converts a JSON report to Callgrind (KCachegrind, QCacheGrind), Chrome Trace Event JSON from the timeline (Perfetto, `chrome://tracing`) or folded stacks from sampling (`flamegraph.pl`, speedscope). It runs on a plain PHP 8.3+ CLI with no extension, omits unavailable metrics instead of printing zeros and records truncation in the output.

## [0.1.0-alpha.16] - 2026-11-21

### Commits

- feat: support PHP 8.6 (#62)

### Added

- PHP 8.6 support. The build accepts PHP 8.6.0's API version (20261112) through ext-php-rs-build 0.2.1, and CI tests 8.6 NTS and ZTS.

## [0.1.0-alpha.15] - 2026-11-20

### Commits

- fix: reject a signed or spaced FrankenPHP version (#48)

### Fixed

- A FrankenPHP module version with a sign or a leading space, such as `-1.0.0`, no longer counts as 1.13.4 or later: like any unparsable version, it keeps every `frankenphp_handle_request()` call treated as a worker's.

## [0.1.0-alpha.14] - 2026-11-20

### Commits

- fix: keep a request's capture when FrankenPHP refuses a worker call (#44)

### Fixed

- On FrankenPHP 1.13.4+, calling `frankenphp_handle_request()` outside worker mode no longer ends the current request's capture before FrankenPHP refuses the call: the report covers the whole request, including what runs after the refusal.

## [0.1.0-alpha.13] - 2026-11-19

### Commits

- fix: end FrankenPHP worker requests where they end (#37)

### Fixed

- End a FrankenPHP worker's start, and any session started between its requests, before the worker waits for its next request, so the start's report no longer counts that wait and sessions started between requests are no longer dropped.
- Never read the request headers FrankenPHP was still building when reading them bailed out.
- Refuse a direct call of `PhpProfiler\Internal\frankenphp_request()` from a worker's request handler instead of restarting the request and running the handler again.
- `frankenphp_request_headers()` exists from FrankenPHP 1.1, not 1.3: the documentation now says so.

## [0.1.0-alpha.12] - 2026-11-19

### Commits

- feat: capture each FrankenPHP worker request (#35)

### Added

- Capture each request a FrankenPHP worker serves through `frankenphp_handle_request()` as its own request, with its own `X-Php-Profiler-Id` header and report, instead of one session spanning the worker's life.

## [0.1.0-alpha.11] - 2026-11-18

### Commits

- fix: read FrankenPHP trigger headers from the request only (#34)

### Fixed

- Read FrankenPHP trigger headers from `frankenphp_request_headers()` (FrankenPHP 1.1+), which holds request headers alone: a trigger variable inherited from the process environment no longer makes FrankenPHP ignore every request, and one set with a Caddyfile `env` setting, which FrankenPHP copies over request headers, no longer captures every request whatever trigger header it carries.

## [0.1.0-alpha.10] - 2026-11-17

### Commits

- fix: refuse empty release notes before the version bump merges (#31)

### Fixed

- List commits that announce a breaking change only in their body among a release's commits, and refuse to prepare a release whose notes would be empty, instead of merging the version bump and then failing to publish it.
- Keep the changelog's closing note and fenced examples out of other versions' release notes.

## [0.1.0-alpha.9] - 2026-11-17

### Commits

- fix: publish only the released version's changelog section as release notes (#28)

### Fixed

- Publish only the released version's CHANGELOG section as its GitHub release notes, instead of the whole file, and repair the notes when finalization is retried.

## [0.1.0-alpha.8] - 2026-11-17

### Commits

- fix: read FrankenPHP trigger headers and ignore triggers outside requests (#25)

### Fixed

- Capture trigger requests under FrankenPHP outside worker mode, whose `getenv` serves only the process environment: SAPIs other than php-fpm, `php-cgi`, Apache and LiteSpeed now read the trigger header from `$_SERVER`.
- Ignore triggers when php-fpm, Apache, the built-in server, NGINX Unit or LiteSpeed run without a request method, as `php-fpm -i` does: FPM then reads the process environment, so an inherited `HTTP_X_PHP_PROFILER_TRIGGER` captured a profile.

## [0.1.0-alpha.7] - 2026-11-17

### Commits

- fix: let only environment-reading SAPIs refuse inherited triggers (#23)

### Fixed

- Accept trigger headers again when they equal an inherited `HTTP_X_PHP_PROFILER_TRIGGER` under php-fpm, Apache, the built-in server, NGINX Unit and LiteSpeed in server mode, which read request headers only: they no longer compare headers with the inherited value, so response timing reveals nothing about it. Every other SAPI (such as `php-cgi`, phpdbg, embed and FrankenPHP) refuses every trigger when PHP starts with that variable defined, and logs that once per process with a message naming it. LiteSpeed's command-line mode, like the CLI, never reads a trigger.

## [0.1.0-alpha.6] - 2026-11-17

### Commits

- fix: refuse only the inherited trigger value so FPM headers capture again (#21)

### Fixed

- Accept trigger headers under php-fpm, Apache and the built-in server again when the process environment PHP starts with defines `HTTP_X_PHP_PROFILER_TRIGGER`: only a value equal to the inherited one is refused, and that misconfiguration is logged once per process instead of on every request.

## [0.1.0-alpha.5] - 2026-11-17

### Commits

- fix: log trigger requests shadowed by the process environment (#19)

### Fixed

- Log a configuration error instead of silently ignoring trigger requests while the process environment defines `HTTP_X_PHP_PROFILER_TRIGGER`, and read that environment once at startup instead of on every request, where thread-safe builds could race with `putenv()`.
- Reject trigger secrets containing a NUL byte as a configuration error, since no header can match them.

## [0.1.0-alpha.4] - 2026-11-17

### Commits

- fix: never take automatic capture triggers from the process environment (#17)

### Fixed

- Never take an automatic capture trigger from the PHP process environment (phpdbg, embed hosts and `php-cgi`'s environment fallback).
- Compare trigger secrets byte for byte instead of through a lossy UTF-8 conversion.
- Log unusable trigger secrets only for requests that carry the trigger header.

## [0.1.0-alpha.3] - 2026-11-16

### Commits

- fix: list automatic capture proof inputs in the release transition inventory (#15)
- feat: configure and trigger request profiling through HTTP headers (#13)

### Added

- Automatic whole-request profiling configured through administrator-only INI settings, with authenticated HTTP triggers, response correlation IDs, and private JSON report files.

## [0.1.0-alpha.2] - 2026-11-13

### Commits

- fix: verify fresh Packagist metadata after publication (#11)

### Fixed

- Refresh cached Packagist metadata when verifying an automatically published alpha.

## [0.1.0-alpha.1] - 2026-11-13

### Commits

- fix: explicitly continue verified default-token releases (#9)
- fix: validate runtime versions against workspace metadata (#7)
- fix: validate PIE packaging and automatic release candidates (#5)
- feat: add local Rust PHP profiler and repository quality tooling

### Added

- Local Rust PHP profiler with runtime control, call graphs, timelines, JSON reports, and supported-platform sampling.
- Repository development and pinned Rust/PHP/C formatting commands.
- Reproducible PIE source archives, isolated installation checks, and Linux/macOS package metadata.
- Protected quality gates and automatic alpha release candidates, checksums, and Packagist verification.

### Changed

- Register the native extension as `php_profiler`.
- Preserve evidence and installed development tools during build cleanup.

### Fixed

- Resume main quality validation after a release candidate merge and dispatch failure.
- Assert frame completion before teardown so a broken close operation fails promptly.
- Preserve same-line closure identity regression coverage through PHP formatting.
- Isolate coverage profiles by executable and preserve strict LLVM diagnostics.
- Keep private Zend helpers out of standalone Rust mutation test builds.
- Renew the audited native mutation coordinates after formatting, preserving raw outcomes.
- Update pinned GitHub Actions and release version tooling.
