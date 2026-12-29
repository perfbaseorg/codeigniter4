<p align="center">
  <a href="https://perfbase.com">
    <img src="https://cdn.perfbase.com/img/logo-full.svg" alt="Perfbase" width="300">
  </a>
</p>

<h3 align="center">Perfbase for CodeIgniter 4</h3>
<p align="center">
  CodeIgniter 4 integration for <a href="https://perfbase.com">Perfbase</a>.
</p>

<p align="center">
  <a href="https://packagist.org/packages/perfbase/codeigniter4"><img src="https://img.shields.io/packagist/v/perfbase/codeigniter4" alt="Packagist Version"></a>
  <a href="https://github.com/perfbaseorg/codeigniter4/blob/main/LICENSE.txt"><img src="https://img.shields.io/packagist/l/perfbase/codeigniter4" alt="License"></a>
  <a href="https://github.com/perfbaseorg/codeigniter4/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/perfbaseorg/codeigniter4/ci.yml?branch=main" alt="CI"></a>
  <img src="https://img.shields.io/badge/php-8.2%2B-blue" alt="PHP Version">
  <img src="https://img.shields.io/badge/codeigniter-4.x-blue" alt="CodeIgniter Version">
</p>

This package is a thin adapter over [`perfbase/php-sdk`](https://packagist.org/packages/perfbase/php-sdk). It wires CodeIgniter request and Spark command lifecycles into the Perfbase SDK. Traces are sent by the SDK as they finish, or, if you choose so, kept and sent in bulk by this package (see [Sending](#sending)).

## What This Package Supports

Supported in v1:

- HTTP request profiling through a global CodeIgniter filter
- Spark CLI profiling through the decorated `Commands` service
- optional authenticated user enrichment through a custom resolver or CodeIgniter Shield
- uncaught HTTP exception cleanup through a Perfbase-aware exception service
- worker-safe lifecycle cleanup for FrankenPHP worker mode

Not supported in v1:

- queue worker adapters
- scheduler adapters
- automatic profiling for third-party task runners
- custom dashboards or CodeIgniter-specific UI

## Requirements

- PHP `>=8.2 <8.7`
- CodeIgniter `^4.3.8` (verified up to `4.7`)
- Perfbase PHP extension
- `perfbase/php-sdk` `^1.11`

Optional:

- `codeigniter4/shield` for first-class authenticated user resolution

The current verified support floor is CodeIgniter `4.3.8` on PHP `8.2+`.

## Installation

Install the package:

```bash
composer require perfbase/codeigniter4
```

This package resolves `perfbase/php-sdk` from Packagist by default. If you need to test against an unpublished SDK branch in a monorepo, add a temporary Composer repository override locally instead of assuming a built-in path repository.

## Quick Start

1. Install the package.
2. Run the installer:

```bash
php spark perfbase:install
```

3. Set your API key in the environment or published config.
4. Make sure the Perfbase PHP extension is installed and enabled.
5. Verify the setup:

```bash
php spark perfbase:doctor
```

### What `perfbase:install` Does

The installer:

- publishes `app/Config/Perfbase.php`
- registers the `perfbase` filter alias in `app/Config/Filters.php`
- adds `perfbase` to global `before` and `after` filters

If you only want the alias and do not want the command to modify global filters:

```bash
php spark perfbase:install --alias-only
```

If you prefer to publish the config manually:

```bash
php spark publish --namespace Perfbase\\CodeIgniter4
```

## Configuration

After installation, configuration lives in `app/Config/Perfbase.php`.

The package also supports environment-backed defaults via `src/Config/Perfbase.php`.

### Configuration Options

```php
public bool $enabled = false;
public bool $debug = false;
public bool $logErrors = true;
public string $apiKey = '';
public string $apiUrl = 'https://ingress.perfbase.cloud';
public float $sampleRate = 0.1;
public int $timeout = 10;
public ?string $proxy = null;
public int $flags = FeatureFlags::DefaultFlags;
public string $appVersion = '';
public ?string $userResolver = null;
public array|string $profileHttpStatusCodes = ''; // normalized to [...range(200, 299), ...range(500, 599)]
public array $includeHttp = ['*'];
public array $excludeHttp = [];
public array $includeConsole = ['*'];
public array $excludeConsole = ['serve', 'queue:work'];
public string $sendingMode = 'sync';   // sync, database or file
public int $bufferMaxMegabytes = 100;
public int $bufferMaxHours = 24;
public string $bufferDbGroup = '';     // the default database group when empty
public string $bufferTable = 'perfbase_traces';
public string $bufferPath = '';        // writable/perfbase when empty
```

### Environment Variables

```dotenv
perfbase.enabled=true
perfbase.debug=false
perfbase.logErrors=true
perfbase.apiKey=
perfbase.apiUrl=https://ingress.perfbase.cloud
perfbase.sampleRate=0.1
perfbase.timeout=10
perfbase.proxy=
perfbase.flags=
perfbase.appVersion=
perfbase.userResolver=
perfbase.profileHttpStatusCodes=200,201,...,299,500,501,...,599
perfbase.includeHttp=*
perfbase.excludeHttp=
perfbase.includeConsole=*
perfbase.excludeConsole=
perfbase.sendingMode=sync
perfbase.bufferMaxMegabytes=100
perfbase.bufferMaxHours=24
perfbase.bufferDbGroup=
perfbase.bufferTable=perfbase_traces
perfbase.bufferPath=
```

A blank value (for example `perfbase.flags=`) means "not set" and keeps the default from the config class. Numeric values such as `perfbase.timeout=12` are cast to the types the SDK requires.

`perfbase.flags` is the SDK `FeatureFlags` bitmask. Leave it blank for `FeatureFlags::DefaultFlags` (every feature except `TrackCpuTime`, `TrackMemoryAllocation` and `TrackProcessList`). `0` enables every feature except the opt-in flags `UsePreciseClock`, `TrackCpuTime` and `TrackProcessList`; a mask containing only opt-in flags adds them to that set, and any mask containing a regular flag is used exactly. See the SDK `FeatureFlags` class for the list (`TrackPdo`, `TrackHttp`, `TrackCaches`, `TrackExceptions`, `TrackHost`, and so on). `TrackHost` describes the server: host name, kernel, processors, memory and disks.

`profileHttpStatusCodes` is a comma-separated allowlist. The default behavior is equivalent to `[...range(200, 299), ...range(500, 599)]`, so 404 responses are dropped by default while 5xx responses are kept.

### Example Production Configuration

```php
<?php

namespace Config;

use Perfbase\CodeIgniter4\Config\Perfbase as BasePerfbase;
use Perfbase\SDK\FeatureFlags;

final class Perfbase extends BasePerfbase
{
    public bool $enabled = true;
    public bool $debug = false;
    public bool $logErrors = true;
    public string $apiKey = '';
    public float $sampleRate = 0.2;
    public int $timeout = 10;
    public int $flags = FeatureFlags::DefaultFlags;
    public string $appVersion = '1.0.0';
    public array $profileHttpStatusCodes = [200, 201, 202, 204];
    public array $excludeHttp = ['/health', '/up'];
    // Keep the long-running defaults when overriding the console exclusions.
    public array $excludeConsole = ['serve', 'queue:work', 'cache:*', 'migrate:*'];
}
```

## Sending

| `sendingMode` | What happens | Choose it when |
| --- | --- | --- |
| `sync` (default) | Each trace is sent when its request or command ends | You want no setup and can spare the upload time |
| `database` | The trace is saved as one row; `php spark perfbase:sync` sends rows in bulk | Requests should wait for one database insert, not for an upload, or you have several servers |
| `file` | The trace is saved as one file in `writable/perfbase`; `php spark perfbase:sync` sends them | Requests should wait for one local file write only, and you want no database writes |

Set it in `app/Config/Perfbase.php` (`public string $sendingMode = 'file';`) or with `perfbase.sendingMode=file` in `.env`.

For `database`, make the table once:

```bash
php spark migrate -n 'Perfbase\CodeIgniter4'
```

`php spark migrate --all` includes this migration too, whatever the mode. Unused, the table stays empty.

For `database` and `file`, add a cron line:

```cron
* * * * * cd /path/to/app && php spark perfbase:sync >> /dev/null 2>&1
```

With [codeigniter4/tasks](https://github.com/codeigniter4/tasks) you can schedule it in `app/Config/Tasks.php` instead:

```php
$schedule->command('perfbase:sync')->everyMinute();
```

Then add `tasks:run` to `excludeConsole`, or every run of the scheduler records a trace of its own.

- `php spark perfbase:sync --dry-run` shows how much is waiting.
- `php spark perfbase:clear` deletes what is waiting. It asks first; `--force` does not.
- `php spark perfbase:show` prints the newest waiting trace. See [Show what is sent](#show-what-is-sent).
- With `file`, only the owner can read the folder, so run the cron line as the same user as your app. Each server has its own folder and needs its own cron line. A `bufferPath` inside the web folder is refused and traces are sent at once.
- With `database`, a trace saved while your app has a transaction open goes over a second connection, so it never joins or breaks that transaction. SQLite allows one writer: there such a trace is dropped if your transaction has already written.
- A trace too large to save within PHP's `memory_limit` is dropped and logged.
- The `perfbase:sync`, `perfbase:clear` and `perfbase:show` commands are never profiled.
- If a query fails, CodeIgniter writes its own log entry with the database's error message.

### Limits

- Buffer full (100 MB): new traces are dropped, with at most one log line per hour. The size is checked about every 10 seconds, so it can run slightly over.
- Trace older than 24 hours: deleted unsent, and the number is logged.
- Ingest unreachable, key refused or monthly limit reached: everything waits for the next run.
- A trace the ingest will never accept (too large or malformed): deleted and logged.
- One upload may take 60 seconds; `timeout` only limits how long connecting may take.
- A run stops after 50 seconds. A run that is killed loses nothing; its traces are free again after 2 minutes. A trace the ingest had already accepted may then be sent twice.
- The buffer's log lines have the level `error`, because CodeIgniter's production setting drops warnings.

## Show what is sent

`perfbase:show` prints a trace in readable form and sends nothing: its attributes, calls, queries, messages and server details.

```bash
php spark perfbase:show --run "orders:import --limit 5"   # run a command and print its trace
php spark perfbase:show                                   # the newest trace that waits (database or file)
```

`--run` really runs the command. It ignores the sample rate, but not your `includeConsole` and `excludeConsole` lists. It needs an extension that has `perfbase_decode()`.

## Verification and Diagnostics

Run:

```bash
php spark perfbase:doctor
```

The doctor checks:

- whether profiling is enabled
- whether an API key is configured
- whether the SDK booted successfully
- whether the Perfbase extension is available
- whether the `perfbase` alias exists
- whether global `before` and `after` filters are configured
- whether Shield was detected
- whether FrankenPHP worker mode is active or configured

If worker mode is detected, the doctor also prints a reminder to restart workers after config or deployment changes.

## Verification and Compatibility Testing

Required PR CI stays intentionally small:

- PHP `8.2` / CodeIgniter `4.3.8`
- PHP `8.4`, `8.5` and `8.6` / CodeIgniter `4.7`

Manual compatibility probes cover the wider declared CodeIgniter 4 range and are used when validating the support floor or widening support claims.

If you run local `composer install` on PHP `8.4`, Composer may resolve a newer compatible CodeIgniter release than the declared floor. Use `bin/test-compat` or the manual compatibility workflow when you need to verify the floor explicitly.

### Local Docker Compatibility Probes

Run compatibility probes locally without depending on the host PHP version:

```bash
bin/test-compat --php 8.2 --framework 4.3.8
bin/test-compat --php 8.2 --framework 4.4.8
bin/test-compat --php 8.2 --framework 4.6.5
```

Notes:

- The script uses Packagist dependency resolution, matching the published package behavior.
- `--ignore-php-platform` is intended for floor exploration when the package's current declared PHP floor is higher than the probe target.
- The script runs `composer update`, `composer run phpstan`, and `composer run test` inside the selected container image.

### GitHub Actions Compatibility Probes

The manual workflow in `.github/workflows/compatibility.yml` runs a small set of explicit PHP/CodeIgniter pairs:

- PHP `8.2` / CodeIgniter `4.3.8`
- PHP `8.2` / CodeIgniter `4.4.8`
- PHP `8.2` / CodeIgniter `4.5.8`
- PHP `8.2` / CodeIgniter `4.6.5`
- PHP `8.4`, `8.5` and `8.6` / CodeIgniter `4.7.6`

This workflow is manual on purpose. It is for compatibility investigation and release-floor validation, not for every pull request.

## HTTP Profiling

HTTP profiling is implemented by the `perfbase` filter.

The package:

- starts profiling in the filter `before()` phase
- finalizes successful requests in `after()`
- finalizes uncaught exception paths through the Perfbase exception service
- only submits HTTP traces whose response status is in `profileHttpStatusCodes` (default: `2xx` and `5xx`)
- records the full request URL, including the query string, in `http_url` with credential-looking values redacted
- prefers route patterns for low-cardinality action naming
- falls back to `Controller::method` and then the sanitized path

### HTTP Attributes

The HTTP lifecycle sets:

- `source=http`
- `action`
- `http_method`
- `http_url`
- `http_status_code`
- `user_ip`
- `user_agent`
- `user_id` when available
- `exception` (the exception class name, never its message) on uncaught exceptions
- `hostname`
- `environment`
- `app_version`
- `php_version`

`http_url` is the full request URL including the query string (`/ajax?method=example` is often what makes a trace useful). It is passed through the SDK `UrlSanitizer`, which replaces the values of credential-looking parameters (`token`, `password`, `api_key`, `signature`, `nonce`, session IDs, `email`, and similar) with `REDACTED` and drops user info and fragments. `action`, which groups traces, never contains the query string.

## Spark CLI Profiling

CLI profiling is wired through the decorated `Commands` service. The package preserves CodeIgniter's native `pre_command` and `post_command` events, then uses `perfbase_pre_command` and `perfbase_post_command` for the profiling lifecycle.

The package:

- starts profiling before the command runs
- records the command name as the action
- records exit codes on completion
- records the class name of a thrown exception on failure (never its message)
- always clears active command state after completion
- profiles only the outermost command: commands started from another command (`$this->call()`, `command()`) are part of the outer trace, and so is a command run inside a profiled HTTP request
- skips long-running commands by default (`excludeConsole = ['serve', 'queue:work']`). A trace for `spark serve` or a `codeigniter4/queue` worker would only end when the process exits. If you override `excludeConsole`, keep these entries

## Filter Matching

HTTP and console include/exclude filters support:

- `*`
- `.*`
- glob patterns such as `/admin/*` or `cache:*`
- regex patterns such as `/^GET \/api\//`

HTTP matching evaluates:

- request path
- `METHOD path`
- route pattern when available
- `METHOD routePattern`
- controller
- method
- `Controller::method`

Console matching evaluates the Spark command name.

Malformed regex filters fail closed and will not match.

## Sampling

`sampleRate` must be between `0.0` and `1.0`.

- `0.0` disables profiling for that context
- `1.0` profiles every matching request or command
- values between `0.0` and `1.0` are sampled probabilistically

## User Resolution

User resolution runs in this order:

1. configured custom resolver from `$userResolver`
2. runtime CodeIgniter Shield detection
3. a request-attached `$request->user` fallback

Only stable scalar identifiers are recorded.

### Custom User Resolver

Set `userResolver` to either:

- a CodeIgniter service name
- a fully-qualified class name

The resolver must implement `Perfbase\CodeIgniter4\Contracts\UserResolverInterface`:

```php
namespace App\Support;

use CodeIgniter\HTTP\RequestInterface;
use Perfbase\CodeIgniter4\Contracts\UserResolverInterface;

final class PerfbaseUserResolver implements UserResolverInterface
{
    public function resolve(RequestInterface $request): ?string
    {
        return '123';
    }
}
```

Then configure either:

```php
public ?string $userResolver = 'perfbaseUserResolver';
```

or:

```php
public ?string $userResolver = App\Support\PerfbaseUserResolver::class;
```

### Shield Integration

If Shield is installed and its auth service is available, the package will try to resolve the current user automatically. Shield is optional and is not a hard Composer dependency.

## Error Handling

The package fails open by default.

- profiling failures must not break the host application in production
- submission failures, including an exception thrown by the SDK's `submitTrace()`, are handled internally; the application's response and its own exceptions are never replaced by a profiling error
- the SDK client is only built for contexts that will be profiled, so a disabled install without an API key logs nothing
- invalid runtime conditions are logged only when configured
- when `debug=true`, profiling errors are rethrown to make integration problems visible

Use `debug=true` only while integrating or diagnosing package behavior.

## Worker Mode

The package is designed to be safe under FrankenPHP worker mode:

- request and command state is kept only in the active lifecycle registry
- successful, failed, and exceptional flows all clear active lifecycle state
- the trace is cleared when a profile ends, also after a failed upload, so it never carries into the next request or command. A request whose `after` filter is skipped (a redirect or 404 thrown past it, or a later filter answering) is not sent
- no request-specific data is cached in the client provider, error handler, or exception service

If you run CodeIgniter under FrankenPHP workers:

- restart workers after changing Perfbase config
- restart workers after changing deployment artifacts
- keep any custom user resolver stateless or request-scoped

## Troubleshooting

### `perfbase:doctor` says the extension is unavailable

The Perfbase PHP extension is not loaded in the PHP runtime executing CodeIgniter. Verify the extension is installed, enabled, and visible to both web and CLI SAPIs.

### `perfbase:doctor` says the filter alias or globals are missing

Run:

```bash
php spark perfbase:install
```

If you manage filters manually, verify that:

- the `perfbase` alias exists in `app/Config/Filters.php`
- `perfbase` is present in both global `before` and `after` filters

### No traces are being sent

Check, in order:

1. `enabled` is true
2. `apiKey` is configured
3. the extension is available
4. your request or command is not excluded by filters
5. `sampleRate` is not effectively disabling the context

### Profiling errors should fail loudly during integration

Set:

```php
public bool $debug = true;
```

That makes profiling errors rethrow instead of being swallowed.

## Development

```bash
composer install
composer run test
composer run phpstan
composer run lint
```

Current local verification for this package:

- PHPUnit passing
- PHPStan passing
- coverage at or above the framework guide thresholds

## Documentation

Full documentation is available at [perfbase.com/docs](https://perfbase.com/docs).

- **Docs**: [perfbase.com/docs](https://perfbase.com/docs)
- **Issues**: [github.com/perfbaseorg/codeigniter4/issues](https://github.com/perfbaseorg/codeigniter4/issues)
- **Support**: [support@perfbase.com](mailto:support@perfbase.com)

## License

Apache-2.0. See [LICENSE.txt](LICENSE.txt).
