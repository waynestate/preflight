<?php

declare(strict_types=1);

namespace WayneState\Preflight;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * The daily security sweep (D-230): audit every composer.lock of the
 * configured repos and keep their advisories moving (D-228).
 *
 * Per repo the sweep clones the repo shallowly, audits each tracked
 * composer.lock with Composer, updates the packages an advisory names when a
 * plain update fixes it (widening only afterwards, one package at a time as a
 * last resort), pushes a security/<date>-<packages> branch and opens a review
 * merge request for what was fixed, and keeps one issue per repo for the
 * advisories that need a person (abandoned packages, or constraints that must
 * change). A lock whose composer.json is missing or carries a template
 * placeholder name (such as wsu/{{app_slug}}) is audited in a temp dir outside
 * the clone instead, reported in the issue as a template lock a person must
 * regenerate, and never updated. It never auto-merges, never ignores an
 * advisory, and never writes to composer.json. At most three pushed branches
 * may have unfinished pipelines at once (calm CI).
 *
 * @psalm-type Config = array{git_author_name: string, git_author_email: string, repos: list<string>}
 * @psalm-type Advisory = array{advisoryId: string, packageName: string, title: string, cve: ?string, link: ?string, affectedVersions: string, severity: ?string, lockPath: string}
 * @psalm-type Audit = array{advisories: list<Advisory>, abandoned: array<string, ?string>}
 * @psalm-type ProcessResult = array{exit: int, stdout: string, stderr: string}
 */
final class SecuritySweep
{
    /** @var Config */
    private readonly array $config;

    /** @var list<string> */
    private readonly array $composerCommand;

    /** @var \Closure(string, string, ?array<string, mixed>): array<mixed> */
    private readonly \Closure $http;

    private readonly string $cloneBaseUrl;

    private readonly bool $dryRun;

    private readonly ?string $ref;

    private readonly string $today;

    private readonly ?string $token;

    /** @var \Closure(int): void */
    private readonly \Closure $sleep;

    /** @var \Closure(string): void */
    private readonly \Closure $output;

    /**
     * (repo, branch) pairs pushed this run, for calm CI.
     *
     * @var list<array{project: string, branch: string}>
     */
    private array $pushed = [];

    /**
     * How often an empty pipeline list was seen per pushed pair.
     *
     * @var array<string, int>
     */
    private array $emptyPolls = [];

    /**
     * Last failed attempt's composer stderr, per package name.
     *
     * @var array<string, string>
     */
    private array $failedStderr = [];

    /**
     * Abandoned package names to replacement (or null), for this repo.
     *
     * @var array<string, ?string>
     */
    private array $abandonedMap = [];

    /**
     * Lock paths audited as templates (audit only), for this repo.
     *
     * @var list<string>
     */
    private array $templateLockPaths = [];

    /**
     * @param array<mixed> $config
     * @param list<string> $composerCommand
     * @param callable(string $method, string $path, ?array<string, mixed> $body): array<mixed> $http Decoded JSON body; throws on a non-2xx status.
     * @param array{
     *     dry_run?: bool,
     *     ref?: ?string,
     *     today?: ?string,
     *     token?: ?string,
     *     sleep?: callable(int): void,
     *     output?: callable(string): void,
     * } $options
     */
    public function __construct(
        array $config,
        array $composerCommand = ['composer'],
        ?callable $http = null,
        string $cloneBaseUrl = '',
        array $options = [],
    ) {
        $config = self::assertConfig($config);
        if ($cloneBaseUrl === '') {
            throw new InvalidArgumentException('a clone base URL is required');
        }
        $this->config = $config;
        $this->composerCommand = $composerCommand;
        $this->http = Closure::fromCallable($http ?? static function (string $method, string $path, ?array $body): array {
            throw new RuntimeException('no HTTP callable was injected into the security sweep');
        });
        $this->cloneBaseUrl = rtrim($cloneBaseUrl, '/');
        $this->dryRun = (bool) ($options['dry_run'] ?? false);
        $ref = $options['ref'] ?? null;
        $this->ref = is_string($ref) && $ref !== '' ? $ref : null;
        $today = $options['today'] ?? null;
        $this->today = is_string($today) && $today !== ''
            ? $today
            : (new DateTimeImmutable('now', new DateTimeZone('America/Detroit')))->format('Y-m-d');
        $token = $options['token'] ?? null;
        $this->token = is_string($token) && $token !== '' ? $token : null;
        $sleep = $options['sleep'] ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $this->sleep = Closure::fromCallable($sleep);
        $output = $options['output'] ?? static function (string $line): void {
            fwrite(STDOUT, $line . PHP_EOL);
        };
        $this->output = Closure::fromCallable($output);
    }

    /**
     * Sweep every configured repo. A failing repo never stops the next one.
     *
     * @return int 0 when every repo was processed, 1 when at least one failed
     */
    public function run(): int
    {
        $failed = 0;
        foreach ($this->config['repos'] as $repo) {
            try {
                $this->processRepo($repo);
            } catch (Throwable $e) {
                $failed++;
                ($this->output)('[' . $repo . '] failed: ' . $e->getMessage());
            }
        }
        ($this->output)(sprintf(
            'security sweep: %d repo(s) processed, %d failed',
            count($this->config['repos']),
            $failed,
        ));

        return $failed > 0 ? 1 : 0;
    }

    /**
     * Validate a sweep config and return it narrowed to Config.
     *
     * @param array<mixed> $config
     * @return Config
     */
    private static function assertConfig(array $config): array
    {
        $name = $config['git_author_name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new InvalidArgumentException('config: git_author_name must be a non-empty string');
        }
        $email = $config['git_author_email'] ?? null;
        if (!is_string($email) || $email === '') {
            throw new InvalidArgumentException('config: git_author_email must be a non-empty string');
        }
        $repos = $config['repos'] ?? null;
        if (!is_array($repos)) {
            throw new InvalidArgumentException('config: repos must be a list of group/name paths');
        }
        $paths = [];
        foreach ($repos as $repo) {
            if (!is_string($repo) || $repo === '' || !str_contains($repo, '/')) {
                throw new InvalidArgumentException('config: every repo must be a group/name path');
            }
            $paths[] = $repo;
        }

        return ['git_author_name' => $name, 'git_author_email' => $email, 'repos' => $paths];
    }

    private function emit(string $repo, string $message): void
    {
        ($this->output)('[' . $repo . '] ' . $message);
    }

    /** The last $lines lines of $text (all of it when it has fewer). */
    private function tail(string $text, int $lines): string
    {
        $all = explode("\n", rtrim($text, "\n"));

        return implode("\n", array_slice($all, -$lines));
    }

    /**
     * Stable sort key for an advisory.
     *
     * @param Advisory $a
     */
    private static function advisoryKey(array $a): string
    {
        return $a['lockPath'] . '|' . $a['packageName'] . '|' . $a['advisoryId'];
    }

    /**
     * Clone, audit, update and report one repo. The temp dir is always removed.
     */
    private function processRepo(string $repo): void
    {
        $clone = $this->cloneRepo($repo);
        try {
            $found = $this->findLockDirs($clone['dir']);
            $locks = $found['normal'];
            $templateLocks = $found['audit_only'];
            $this->templateLockPaths = [];
            foreach ($templateLocks as $lock) {
                $this->templateLockPaths[] = self::lockFilePath($lock);
            }
            if ($locks === [] && $templateLocks === []) {
                $this->emit($repo, 'no composer.lock to audit');

                return;
            }

            $audits = [];
            $this->abandonedMap = [];
            foreach ($locks as $lock) {
                $audits[$lock] = $this->audit($clone['dir'], $lock);
                $this->abandonedMap = array_merge($this->abandonedMap, $audits[$lock]['abandoned']);
            }
            foreach ($templateLocks as $lock) {
                $audits[$lock] = $this->auditTemplateLock($clone['dir'], $lock);
                $this->abandonedMap = array_merge($this->abandonedMap, $audits[$lock]['abandoned']);
                $this->emit($repo, 'audit only (template): ' . self::lockFilePath($lock));
            }

            $all = [];
            foreach ($audits as $audit) {
                foreach ($audit['advisories'] as $advisory) {
                    $all[] = $advisory;
                }
            }
            if ($all === []) {
                $this->emit($repo, 'clean: no advisories in ' . count($audits) . ' lock file(s)');

                return;
            }

            // Skip when this job already has an open MR; a dry run without a
            // token cannot look one up, so it skips the lookup.
            if (!($this->dryRun && $this->token === null)) {
                $mergeRequests = ($this->http)('GET', '/projects/' . rawurlencode($repo) . '/merge_requests?state=opened&labels=security-sweep&per_page=100', null);
                foreach ($mergeRequests as $mergeRequest) {
                    $source = is_array($mergeRequest) && is_string($mergeRequest['source_branch'] ?? null) ? $mergeRequest['source_branch'] : '';
                    if (str_starts_with($source, 'security/')) {
                        $iid = isset($mergeRequest['iid']) ? $mergeRequest['iid'] : '?';
                        $this->emit($repo, 'skipped: open MR !' . $iid . ' (' . implode(', ', $this->uniquePackages($all)) . ')');

                        return;
                    }
                }
            }

            // Template locks are never given to the update step.
            $this->failedStderr = [];
            $changedLocks = [];
            $afterAudits = [];
            $versions = [];
            foreach ($locks as $lock) {
                $result = $this->updateLock($clone['dir'], $lock, $audits[$lock]);
                $afterAudits[$lock] = $result['after'];
                $versions[self::lockFilePath($lock)] = [
                    'before' => $this->lockVersions($result['original']),
                    'after' => $this->lockVersions($result['lockBytes']),
                ];
                if ($result['changed']) {
                    $changedLocks[] = $lock;
                }
            }
            // A template lock's audit stands as its after state: its
            // advisories always count as remaining.
            foreach ($templateLocks as $lock) {
                $afterAudits[$lock] = $audits[$lock];
            }

            // Nothing may have touched a composer.json.
            foreach ($locks as $lock) {
                $diff = $this->runProcess(['git', 'diff', '--quiet', '--', $lock . '/composer.json'], $clone['dir']);
                if ($diff['exit'] !== 0) {
                    throw new RuntimeException('composer.json differs from the clone in ' . $lock);
                }
            }

            $removed = [];
            foreach ($changedLocks as $lock) {
                $afterIds = $this->idsOf($afterAudits[$lock]['advisories']);
                foreach ($audits[$lock]['advisories'] as $advisory) {
                    if (!in_array(self::identity($advisory), $afterIds, true)) {
                        $removed[] = $advisory;
                    }
                }
            }
            $fixedNames = $this->uniquePackages($removed);

            $remaining = $this->dedupe([]);
            foreach ($afterAudits as $audit) {
                $remaining = $this->dedupe(array_merge($remaining, $audit['advisories']));
            }
            foreach ($audits as $audit) {
                foreach ($audit['abandoned'] as $package => $replacement) {
                    foreach ($audit['advisories'] as $advisory) {
                        if ($advisory['packageName'] === $package) {
                            $remaining = $this->dedupe(array_merge($remaining, [$advisory]));
                        }
                    }
                }
            }

            if ($this->dryRun) {
                $this->reportDryRun($repo, $clone['dir'], $changedLocks, $fixedNames, $removed, $versions, $remaining);

                return;
            }

            if ($changedLocks !== []) {
                $this->pushAndMr($repo, $clone['dir'], $clone['branch'], $changedLocks, $fixedNames, $removed, $versions);
            }
            if ($remaining !== []) {
                $this->ensureIssue($repo, $remaining);
            }
            $this->emit($repo, 'done: ' . count($fixedNames) . ' package(s) fixed, ' . count($remaining) . ' advisory(ies) need a person');
        } finally {
            $this->removeDir($clone['dir']);
        }
    }

    /** @return array{dir: string, branch: string} */
    private function cloneRepo(string $repo): array
    {
        $dir = sys_get_temp_dir() . '/security-sweep-' . bin2hex(random_bytes(8));
        $url = $this->cloneBaseUrl . '/' . $repo . '.git';
        $command = ['git', 'clone', '--depth', '1'];
        if ($this->ref !== null) {
            $command[] = '--branch';
            $command[] = $this->ref;
        }
        $command[] = $url;
        $command[] = $dir;
        $clone = $this->runProcess($command, null);
        if ($clone['exit'] !== 0) {
            throw new RuntimeException('git clone failed for ' . $repo . ': ' . $this->tail($clone['stderr'], 5));
        }
        $head = $this->runProcess(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], $dir);
        if ($head['exit'] !== 0 || trim($head['stdout']) === '') {
            throw new RuntimeException('cannot read the cloned branch of ' . $repo);
        }

        return ['dir' => $dir, 'branch' => trim($head['stdout'])];
    }

    /**
     * Tracked composer.lock files outside tests, vendor, fixtures and
     * node_modules segments, as paths relative to the clone root ('.' for the
     * root). A lock with a usable composer.json beside it is normal; a lock
     * whose composer.json is missing or whose name is not a valid Composer
     * package name (a template placeholder) is audit-only.
     *
     * @return array{normal: list<string>, audit_only: list<string>}
     */
    private function findLockDirs(string $root): array
    {
        $list = $this->runProcess(['git', 'ls-files'], $root);
        if ($list['exit'] !== 0) {
            throw new RuntimeException('git ls-files failed: ' . $this->tail($list['stderr'], 5));
        }
        $normal = [];
        $auditOnly = [];
        foreach (explode("\n", trim($list['stdout'])) as $line) {
            $line = trim($line);
            if ($line === '' || basename($line) !== 'composer.lock') {
                continue;
            }
            $excluded = false;
            foreach (explode('/', $line) as $segment) {
                if (in_array($segment, ['tests', 'vendor', 'fixtures', 'node_modules'], true)) {
                    $excluded = true;
                    break;
                }
            }
            if ($excluded) {
                continue;
            }
            $dir = dirname($line);
            $json = $dir === '.' ? 'composer.json' : $dir . '/composer.json';
            if ($this->isTemplateLock($root . '/' . $json)) {
                $auditOnly[] = $dir;
                continue;
            }
            $normal[] = $dir;
        }
        sort($normal);
        sort($auditOnly);

        return ['normal' => $normal, 'audit_only' => $auditOnly];
    }

    /**
     * True when the lock beside $jsonPath must be audited only: the
     * composer.json is missing, or its name is a string that is not a valid
     * Composer package name (a template placeholder such as wsu/{{app_slug}}).
     * A missing name stays a normal lock.
     */
    private function isTemplateLock(string $jsonPath): bool
    {
        if (!is_file($jsonPath)) {
            return true;
        }
        $data = json_decode((string) file_get_contents($jsonPath), true);
        if (!is_array($data) || !isset($data['name']) || !is_string($data['name'])) {
            return false;
        }

        return preg_match('#^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$#', $data['name']) !== 1;
    }

    /** Best-effort recursive delete of a temp dir. */
    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    /**
     * Identity of an advisory: advisoryId plus packageName.
     *
     * @param Advisory $a
     */
    private static function identity(array $a): string
    {
        return $a['advisoryId'] . '|' . $a['packageName'];
    }

    /** Display path of a lock file ('composer.lock' or 'dir/composer.lock'). */
    private static function lockFilePath(string $lockDir): string
    {
        return $lockDir === '.' ? 'composer.lock' : $lockDir . '/composer.lock';
    }

    /** Display path of the composer.json beside a lock dir. */
    private static function jsonFilePath(string $lockDir): string
    {
        return $lockDir === '.' ? 'composer.json' : $lockDir . '/composer.json';
    }

    /**
     * @param list<Advisory> $advisories
     * @return list<string>
     */
    private function idsOf(array $advisories): array
    {
        $ids = [];
        foreach ($advisories as $advisory) {
            $ids[] = self::identity($advisory);
        }

        return $ids;
    }

    /**
     * Sorted unique package names.
     *
     * @param list<Advisory> $advisories
     * @return list<string>
     */
    private function uniquePackages(array $advisories): array
    {
        $names = [];
        foreach ($advisories as $advisory) {
            $names[] = $advisory['packageName'];
        }
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    /**
     * Deduplicate advisories by identity plus lock path.
     *
     * @param list<Advisory> $advisories
     * @return list<Advisory>
     */
    private function dedupe(array $advisories): array
    {
        $seen = [];
        $out = [];
        foreach ($advisories as $advisory) {
            $key = self::advisoryKey($advisory);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $advisory;
        }

        return $out;
    }

    /**
     * Run composer audit in one lock dir and normalize its JSON. The exit code
     * is ignored on purpose: it is non-zero when advisories exist.
     *
     * @return Audit
     */
    private function audit(string $root, string $lockDir): array
    {
        $command = array_merge($this->composerCommand, ['audit', '--locked', '--format=json', '--no-plugins', '--no-scripts']);
        $result = $this->runProcess($command, $root . '/' . $lockDir);
        $data = json_decode($result['stdout'], true);
        if (!is_array($data) || !array_key_exists('advisories', $data)) {
            throw new RuntimeException(
                'composer audit in ' . $lockDir . ' did not return a JSON object with an advisories key: ' . $this->tail($result['stderr'], 5),
            );
        }
        $lockPath = self::lockFilePath($lockDir);
        $advisories = [];
        foreach (['advisories', 'filter'] as $group) {
            if (!isset($data[$group]) || !is_array($data[$group])) {
                continue;
            }
            foreach ($data[$group] as $package => $entries) {
                $advisories = array_merge($advisories, $this->advisoriesFromEntries($entries, (string) $package, $lockPath));
            }
        }
        $abandoned = [];
        if (isset($data['abandoned']) && is_array($data['abandoned'])) {
            foreach ($data['abandoned'] as $package => $replacement) {
                $abandoned[(string) $package] = is_string($replacement) ? $replacement : null;
            }
        }

        return ['advisories' => $advisories, 'abandoned' => $abandoned];
    }

    /**
     * Audit one template lock in a temp dir outside the clone: the lock is
     * copied in beside a stand-in composer.json named waynestate/template, the
     * same audit command runs there, and the advisories keep the real lock
     * path. The temp dir is removed afterwards, also on failure. Nothing in
     * the clone changes.
     *
     * @return Audit
     */
    private function auditTemplateLock(string $cloneDir, string $lockDir): array
    {
        $tmp = sys_get_temp_dir() . '/security-sweep-template-' . bin2hex(random_bytes(8));
        mkdir($tmp, 0777, true);
        try {
            $lockSource = $cloneDir . '/' . self::lockFilePath($lockDir);
            if (!copy($lockSource, $tmp . '/composer.lock')) {
                throw new RuntimeException('cannot copy ' . self::lockFilePath($lockDir) . ' for the template audit');
            }
            file_put_contents($tmp . '/composer.json', $this->templateJsonBytes($cloneDir, $lockDir));
            $result = $this->audit($tmp, '.');
            $realPath = self::lockFilePath($lockDir);
            foreach ($result['advisories'] as $i => $advisory) {
                $result['advisories'][$i]['lockPath'] = $realPath;
            }

            return $result;
        } finally {
            $this->removeDir($tmp);
        }
    }

    /**
     * Stand-in composer.json bytes for a template lock: the original's decoded
     * content with only name replaced by waynestate/template, or just the name
     * when the original is missing or not a JSON object.
     */
    private function templateJsonBytes(string $cloneDir, string $lockDir): string
    {
        $jsonPath = $cloneDir . '/' . self::jsonFilePath($lockDir);
        if (is_file($jsonPath)) {
            $data = json_decode((string) file_get_contents($jsonPath), true);
            if (is_array($data)) {
                $data['name'] = 'waynestate/template';
                $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                if (is_string($encoded)) {
                    return $encoded;
                }
            }
        }

        return '{"name": "waynestate/template"}';
    }

    /**
     * Normalize one package's advisory entries. The value may be a list or an
     * object keyed by index; cve, link and severity may be null.
     *
     * @param mixed $entries
     * @return list<Advisory>
     */
    private function advisoriesFromEntries(mixed $entries, string $package, string $lockPath): array
    {
        $out = [];
        if (!is_array($entries)) {
            return $out;
        }
        foreach ($entries as $item) {
            if (!is_array($item)) {
                continue;
            }
            $out[] = [
                'advisoryId' => is_string($item['advisoryId'] ?? null) ? $item['advisoryId'] : '',
                'packageName' => is_string($item['packageName'] ?? null) ? $item['packageName'] : $package,
                'title' => is_string($item['title'] ?? null) ? $item['title'] : '',
                'cve' => is_string($item['cve'] ?? null) ? $item['cve'] : null,
                'link' => is_string($item['link'] ?? null) ? $item['link'] : null,
                'affectedVersions' => is_string($item['affectedVersions'] ?? null) ? $item['affectedVersions'] : '',
                'severity' => is_string($item['severity'] ?? null) ? $item['severity'] : null,
                'lockPath' => $lockPath,
            ];
        }

        return $out;
    }

    /**
     * Sorted package names that still carry an advisory.
     *
     * @param list<Advisory> $advisories
     * @return list<string>
     */
    private function remainingNames(array $advisories): array
    {
        return $this->uniquePackages($advisories);
    }

    /** @param list<Advisory> $advisories */
    private function hasAdvisoryFor(array $advisories, string $package): bool
    {
        foreach ($advisories as $advisory) {
            if ($advisory['packageName'] === $package) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remember the failed attempt's stderr for each package it named.
     *
     * @param list<string> $names
     */
    private function recordFailed(array $names, string $stderr): void
    {
        foreach ($names as $name) {
            $this->failedStderr[$name] = $stderr;
        }
    }

    /**
     * Update one lock dir's advisory packages (abandoned ones are never
     * updated). Order: all names without -W, then the remainder with
     * -W --minimal-changes, then each remaining name alone, first without and
     * then with -W. A new lock is kept only when its advisory identities are a
     * strict subset of the previous ones.
     *
     * @param Audit $before
     * @return array{changed: bool, after: Audit, original: string, lockBytes: string}
     */
    private function updateLock(string $root, string $lockDir, array $before): array
    {
        $lockPath = $root . '/' . $lockDir . '/composer.lock';
        $jsonPath = $root . '/' . $lockDir . '/composer.json';
        $original = (string) file_get_contents($lockPath);
        $jsonBytes = (string) file_get_contents($jsonPath);
        $lockBytes = $original;
        $advisories = $before['advisories'];

        $names = [];
        foreach ($before['advisories'] as $advisory) {
            if (!array_key_exists($advisory['packageName'], $before['abandoned'])) {
                $names[] = $advisory['packageName'];
            }
        }
        $names = array_values(array_unique($names));
        sort($names);

        if ($names !== []) {
            $result = $this->attempt($root, $lockDir, $names, false, $lockBytes, $jsonBytes, $advisories);
            $this->applyAttempt($lockPath, $jsonPath, $result, $names, $lockBytes, $advisories);

            $remaining = $this->remainingNames($advisories);
            if ($remaining !== []) {
                $result = $this->attempt($root, $lockDir, $remaining, true, $lockBytes, $jsonBytes, $advisories);
                $this->applyAttempt($lockPath, $jsonPath, $result, $remaining, $lockBytes, $advisories);
                $remaining = $this->remainingNames($advisories);
            }
            if ($remaining !== [] && count($remaining) > 1) {
                foreach ($remaining as $name) {
                    $result = $this->attempt($root, $lockDir, [$name], false, $lockBytes, $jsonBytes, $advisories);
                    $this->applyAttempt($lockPath, $jsonPath, $result, [$name], $lockBytes, $advisories);
                    if ($this->hasAdvisoryFor($advisories, $name)) {
                        $result = $this->attempt($root, $lockDir, [$name], true, $lockBytes, $jsonBytes, $advisories);
                        $this->applyAttempt($lockPath, $jsonPath, $result, [$name], $lockBytes, $advisories);
                    }
                }
            }
        }

        return [
            'changed' => $lockBytes !== $original,
            'after' => ['advisories' => $advisories, 'abandoned' => $before['abandoned']],
            'original' => $original,
            'lockBytes' => $lockBytes,
        ];
    }

    /**
     * Fold an attempt result back into the running state. A rewritten
     * composer.json fails the repo (both files were already restored).
     *
     * @param list<string> $names
     * @param list<Advisory> $advisories
     * @param array{ok: bool, jsonChanged: bool, lockBytes: string, adv: list<Advisory>, stderr: string} $result
     * @return void
     */
    private function applyAttempt(
        string $lockPath,
        string $jsonPath,
        array $result,
        array $names,
        string &$lockBytes,
        array &$advisories,
    ): void {
        if ($result['jsonChanged']) {
            throw new RuntimeException('composer update rewrote composer.json in this lock dir; both files were restored');
        }
        if ($result['ok']) {
            $lockBytes = $result['lockBytes'];
            $advisories = $result['adv'];
        } else {
            $this->recordFailed($names, $result['stderr']);
        }
    }

    /**
     * One composer update attempt. The bytes of composer.lock and
     * composer.json are kept beforehand; a changed composer.json restores both
     * and reports jsonChanged, a non-zero exit restores the lock, and a zero
     * exit re-audits: the new lock is reported only when its advisory
     * identities are a strict subset of the previous ones, otherwise the old
     * lock is restored.
     *
     * @param list<string> $names
     * @param list<Advisory> $advisories
     * @return array{ok: bool, jsonChanged: bool, lockBytes: string, adv: list<Advisory>, stderr: string}
     */
    private function attempt(
        string $root,
        string $lockDir,
        array $names,
        bool $withW,
        string $lockBytes,
        string $jsonBytes,
        array $advisories,
    ): array {
        $lockPath = $root . '/' . $lockDir . '/composer.lock';
        $jsonPath = $root . '/' . $lockDir . '/composer.json';
        $command = array_merge($this->composerCommand, ['update', ...$names,
            '--no-cooldown', '--no-install', '--no-scripts', '--no-plugins', '--no-audit', '--no-progress',
            '--ignore-platform-req=ext-*',
        ]);
        if ($withW) {
            $command[] = '-W';
            $command[] = '--minimal-changes';
        }
        $result = $this->runProcess($command, $root . '/' . $lockDir);
        $newJson = (string) file_get_contents($jsonPath);
        $newLock = (string) file_get_contents($lockPath);
        if ($newJson !== $jsonBytes) {
            file_put_contents($lockPath, $lockBytes);
            file_put_contents($jsonPath, $jsonBytes);

            return ['ok' => false, 'jsonChanged' => true, 'lockBytes' => $lockBytes, 'adv' => $advisories, 'stderr' => $result['stderr']];
        }
        if ($result['exit'] !== 0) {
            file_put_contents($lockPath, $lockBytes);

            return ['ok' => false, 'jsonChanged' => false, 'lockBytes' => $lockBytes, 'adv' => $advisories, 'stderr' => $result['stderr']];
        }
        $after = $this->audit($root, $lockDir);
        if ($this->isStrictSubset($this->idsOf($after['advisories']), $this->idsOf($advisories))) {
            return ['ok' => true, 'jsonChanged' => false, 'lockBytes' => $newLock, 'adv' => $after['advisories'], 'stderr' => $result['stderr']];
        }
        file_put_contents($lockPath, $lockBytes);

        return ['ok' => true, 'jsonChanged' => false, 'lockBytes' => $lockBytes, 'adv' => $advisories, 'stderr' => $result['stderr']];
    }

    /**
     * @param list<string> $new
     * @param list<string> $old
     */
    private function isStrictSubset(array $new, array $old): bool
    {
        $newSet = array_values(array_unique($new));
        $oldSet = array_values(array_unique($old));

        return count(array_diff($newSet, $oldSet)) === 0 && count($newSet) < count($oldSet);
    }

    /**
     * security/<today>-<names>: joined with '-', '/' becomes '-', only
     * [A-Za-z0-9._-] survive.
     *
     * @param list<string> $names
     */
    private function buildBranchName(array $names): string
    {
        $part = implode('-', $names);
        $part = str_replace('/', '-', $part);
        $part = (string) preg_replace('/[^A-Za-z0-9._-]/', '', $part);
        $part = substr($part, 0, 80);
        $part = rtrim($part, '.-');

        return 'security/' . $this->today . '-' . $part;
    }

    /**
     * Commit the changed locks, push the branch (calm CI first) and open the
     * review merge request. Never auto-merge, never call a merge endpoint.
     *
     * @param list<string> $changedLocks
     * @param list<string> $names
     * @param list<Advisory> $removed
     * @param array<string, array{before: array<string, string>, after: array<string, string>}> $versions
     */
    private function pushAndMr(
        string $repo,
        string $root,
        string $targetBranch,
        array $changedLocks,
        array $names,
        array $removed,
        array $versions,
    ): void {
        $branch = $this->buildBranchName($names);
        $remote = $this->runProcess(['git', 'ls-remote', '--heads', 'origin', $branch], $root);
        foreach (explode("\n", trim($remote['stdout'])) as $line) {
            if (str_ends_with(trim($line), 'refs/heads/' . $branch)) {
                $this->emit($repo, 'branch ' . $branch . ' already exists on origin; not pushing, no merge request');

                return;
            }
        }
        $checkout = $this->runProcess(['git', 'checkout', '-b', $branch], $root);
        if ($checkout['exit'] !== 0) {
            throw new RuntimeException('git checkout -b ' . $branch . ' failed: ' . $this->tail($checkout['stderr'], 5));
        }
        foreach ($changedLocks as $lock) {
            $add = $this->runProcess(['git', 'add', '--', $lock . '/composer.lock'], $root);
            if ($add['exit'] !== 0) {
                throw new RuntimeException('git add failed for ' . $lock . ': ' . $this->tail($add['stderr'], 5));
            }
        }
        $commit = $this->runProcess([
            'git', '-c', 'user.name=' . $this->config['git_author_name'], '-c', 'user.email=' . $this->config['git_author_email'],
            'commit', '-m', 'Security: ' . implode(', ', $names) . ' (D-228)',
        ], $root);
        if ($commit['exit'] !== 0) {
            throw new RuntimeException('git commit failed: ' . $this->tail($commit['stderr'], 5));
        }
        $this->waitForCapacity($repo, $branch);
        $push = $this->runProcess(['git', 'push', 'origin', $branch], $root);
        if ($push['exit'] !== 0) {
            throw new RuntimeException('git push failed for ' . $branch . ': ' . $this->tail($push['stderr'], 5));
        }
        $this->pushed[] = ['project' => $repo, 'branch' => $branch];

        $title = mb_substr('Security: ' . implode(', ', $names) . ' (D-228)', 0, 250);
        $mergeRequest = ($this->http)('POST', '/projects/' . rawurlencode($repo) . '/merge_requests', [
            'source_branch' => $branch,
            'target_branch' => $targetBranch,
            'title' => $title,
            'labels' => 'security-sweep',
            'remove_source_branch' => true,
            'description' => $this->mrDescription($root, $removed, $versions, $changedLocks),
        ]);
        $iid = isset($mergeRequest['iid']) ? $mergeRequest['iid'] : '?';
        $this->emit($repo, 'pushed ' . $branch . ' and opened MR !' . $iid . ': ' . $title);
    }

    /**
     * Calm CI: wait while three or more of this run's pushed branches have an
     * unfinished pipeline. An empty pipeline list counts as unfinished for the
     * first two polls of a pair only; a failed lookup does not fail the repo.
     * After 40 polls the sweep gives up and pushes anyway.
     */
    private function waitForCapacity(string $repo, string $branch): void
    {
        $polls = 0;
        while (true) {
            $unfinished = 0;
            foreach ($this->pushed as $push) {
                $key = $push['project'] . '|' . $push['branch'];
                try {
                    $pipelines = ($this->http)('GET', '/projects/' . rawurlencode($push['project']) . '/pipelines?ref=' . rawurlencode($push['branch']) . '&per_page=1', null);
                } catch (Throwable) {
                    $unfinished++;

                    continue;
                }
                if ($pipelines !== []) {
                    $status = $pipelines[0]['status'] ?? null;
                    if (is_string($status) && in_array($status, ['created', 'waiting_for_resource', 'preparing', 'pending', 'running'], true)) {
                        $unfinished++;
                    }
                } else {
                    $this->emptyPolls[$key] = ($this->emptyPolls[$key] ?? 0) + 1;
                    if ($this->emptyPolls[$key] <= 2) {
                        $unfinished++;
                    }
                }
            }
            if ($unfinished < 3) {
                return;
            }
            $polls++;
            if ($polls >= 40) {
                $this->emit($repo, 'still ' . $unfinished . ' pipeline(s) unfinished after 40 polls; pushing ' . $branch . ' anyway');

                return;
            }
            ($this->sleep)(30);
        }
    }

    /**
     * Keep one issue per repo for the advisories that need a person: create it
     * when missing, update its description only when it changed.
     *
     * @param list<Advisory> $remaining
     */
    private function ensureIssue(string $repo, array $remaining): void
    {
        $title = 'Security: advisories needing a person (D-228)';
        $description = $this->issueDescription($remaining);
        $issues = ($this->http)('GET', '/projects/' . rawurlencode($repo) . '/issues?state=opened&labels=security-sweep&per_page=100', null);
        $existing = null;
        foreach ($issues as $issue) {
            if (is_array($issue) && ($issue['title'] ?? null) === $title) {
                $existing = $issue;
                break;
            }
        }
        if ($existing === null) {
            $issue = ($this->http)('POST', '/projects/' . rawurlencode($repo) . '/issues', [
                'title' => $title,
                'labels' => 'security-sweep',
                'description' => $description,
            ]);
            $iid = isset($issue['iid']) ? $issue['iid'] : '?';
            $this->emit($repo, 'opened issue #' . $iid . ' for ' . count($remaining) . ' advisory(ies)');

            return;
        }
        $current = is_string($existing['description'] ?? null) ? $existing['description'] : '';
        $iid = $existing['iid'] ?? '?';
        if ($current !== $description) {
            ($this->http)('PUT', '/projects/' . rawurlencode($repo) . '/issues/' . rawurlencode((string) $iid), ['description' => $description]);
            $this->emit($repo, 'updated issue #' . $iid . ' (' . count($remaining) . ' advisory(ies))');
        } else {
            $this->emit($repo, 'issue #' . $iid . ' already up to date');
        }
    }

    /**
     * Merge request description: one fixed sentence, then one block per fixed
     * advisory with the locked version before and after.
     *
     * @param list<Advisory> $removed
     * @param array<string, array{before: array<string, string>, after: array<string, string>}> $versions
     * @param list<string> $changedLocks
     */
    private function mrDescription(string $root, array $removed, array $versions, array $changedLocks): string
    {
        $lines = ['Opened by the daily security sweep (D-230). For review: not set to auto-merge.', ''];
        $sorted = $this->sortByKey($removed);
        foreach ($sorted as $advisory) {
            $version = $versions[$advisory['lockPath']] ?? ['before' => [], 'after' => []];
            $before = $version['before'][$advisory['packageName']] ?? '?';
            $after = $version['after'][$advisory['packageName']] ?? '?';
            $lines[] = '- ' . $advisory['packageName'] . ' (' . $advisory['lockPath'] . '): ' . $before . ' -> ' . $after;
            $lines[] = '  - advisory: ' . $advisory['advisoryId'] . ' | severity: ' . ($advisory['severity'] ?? 'unknown')
                . ($advisory['cve'] !== null ? ' | ' . $advisory['cve'] : '');
            $lines[] = '  - title: ' . $advisory['title'];
            $lines[] = '  - affected versions: ' . $advisory['affectedVersions'];
            if ($advisory['link'] !== null) {
                $lines[] = '  - link: ' . $advisory['link'];
            }
            $lines[] = '';
        }
        foreach ($changedLocks as $lock) {
            if (!$this->hasPlatformPhp($root, $lock)) {
                $lines[] = '- ' . self::jsonFilePath($lock) . ' has no config.platform.php: resolved on the job\'s PHP version, check the PHP floor.';
            }
        }

        return rtrim(implode("\n", $lines), "\n") . "\n";
    }

    /**
     * Issue description: deterministic (no date) and sorted, one block per
     * advisory with its reason, plus the last failed attempt's stderr when
     * there is one.
     *
     * @param list<Advisory> $remaining
     */
    private function issueDescription(array $remaining): string
    {
        $lines = [
            'Advisories that need a person. Regenerated by the daily security sweep (D-230); this description is deterministic and sorted.',
            '',
        ];
        foreach ($this->sortByKey($remaining) as $advisory) {
            $lines[] = '- ' . $advisory['packageName'] . ' (' . $advisory['lockPath'] . ')';
            $lines[] = '  - advisory: ' . $advisory['advisoryId'];
            $lines[] = '  - cve: ' . ($advisory['cve'] ?? 'none');
            $lines[] = '  - severity: ' . ($advisory['severity'] ?? 'unknown');
            $lines[] = '  - title: ' . $advisory['title'];
            $lines[] = '  - affected versions: ' . $advisory['affectedVersions'];
            if ($advisory['link'] !== null) {
                $lines[] = '  - link: ' . $advisory['link'];
            }
            $lines[] = '  - reason: ' . $this->reasonFor($advisory);
            $stderr = $this->failedStderr[$advisory['packageName']] ?? null;
            if ($stderr !== null && trim($stderr) !== '') {
                $lines[] = '  - last failed attempt (composer stderr):';
                $lines[] = '    ```';
                foreach (explode("\n", $this->tail($stderr, 15)) as $line) {
                    $lines[] = '    ' . $line;
                }
                $lines[] = '    ```';
            }
            $lines[] = '';
        }

        return rtrim(implode("\n", $lines), "\n") . "\n";
    }

    /** @param Advisory $a */
    private function reasonFor(array $a): string
    {
        if (in_array($a['lockPath'], $this->templateLockPaths, true)) {
            return 'this lock belongs to a template and must be regenerated by a person';
        }

        return $this->abandonedReason($a['packageName'])
            ?? 'no update within the current composer.json constraints fixes it: there is no fixed release, or a constraint must change';
    }

    /** @return ?string */
    private function abandonedReason(string $package): ?string
    {
        $replacement = $this->abandonedMap[$package] ?? null;
        if ($replacement === null && !array_key_exists($package, $this->abandonedMap)) {
            return null;
        }

        return 'package is abandoned (replacement: ' . ($replacement ?? 'none') . ')';
    }

    /** True when the lock dir's composer.json pins config.platform.php. */
    private function hasPlatformPhp(string $root, string $lockDir): bool
    {
        $data = json_decode((string) file_get_contents($root . '/' . $lockDir . '/composer.json'), true);
        if (!is_array($data)) {
            return false;
        }
        $platform = $data['config']['platform']['php'] ?? null;

        return (is_string($platform) && $platform !== '') || is_numeric($platform);
    }

    /**
     * @param list<Advisory> $advisories
     * @return list<Advisory>
     */
    private function sortByKey(array $advisories): array
    {
        $sorted = $advisories;
        usort($sorted, [self::class, 'compareAdvisories']);

        return $sorted;
    }

    /**
     * Sort comparator for advisories.
     *
     * @param Advisory $a
     * @param Advisory $b
     */
    private static function compareAdvisories(array $a, array $b): int
    {
        return strcmp(self::advisoryKey($a), self::advisoryKey($b));
    }

    /**
     * Dry run: print what would be pushed or written, plus git diff --stat.
     * No push, no POST, no PUT.
     *
     * @param list<string> $changedLocks
     * @param list<string> $names
     * @param list<Advisory> $removed
     * @param array<string, array{before: array<string, string>, after: array<string, string>}> $versions
     * @param list<Advisory> $remaining
     */
    private function reportDryRun(
        string $repo,
        string $root,
        array $changedLocks,
        array $names,
        array $removed,
        array $versions,
        array $remaining,
    ): void {
        if ($changedLocks !== []) {
            $this->emit($repo, 'dry-run branch: ' . $this->buildBranchName($names));
            $this->emit($repo, 'dry-run MR title: ' . mb_substr('Security: ' . implode(', ', $names) . ' (D-228)', 0, 250));
            $this->emit($repo, 'dry-run MR description:');
            foreach (explode("\n", rtrim($this->mrDescription($root, $removed, $versions, $changedLocks), "\n")) as $line) {
                $this->emit($repo, $line);
            }
        }
        if ($remaining !== []) {
            $this->emit($repo, 'dry-run issue description:');
            foreach (explode("\n", rtrim($this->issueDescription($remaining), "\n")) as $line) {
                $this->emit($repo, $line);
            }
        }
        $stat = $this->runProcess(['git', 'diff', '--stat'], $root);
        $this->emit($repo, 'dry-run git diff --stat:');
        foreach (explode("\n", trim($stat['stdout'])) as $line) {
            $this->emit($repo, $line === '' ? '(no changes)' : $line);
        }
        $this->emit($repo, 'dry-run complete: nothing pushed, nothing written to the API');
    }

    /**
     * Package names to locked versions from composer.lock bytes.
     *
     * @return array<string, string>
     */
    private function lockVersions(string $lockBytes): array
    {
        $data = json_decode($lockBytes, true);
        if (!is_array($data) || !isset($data['packages']) || !is_array($data['packages'])) {
            return [];
        }
        $map = [];
        foreach ($data['packages'] as $package) {
            if (is_array($package) && is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
                $map[$package['name']] = $package['version'];
            }
        }

        return $map;
    }

    /**
     * Run a command without a shell: stdout is drained from a pipe, stderr is
     * redirected to a temp file so the two never deadlock.
     *
     * @param list<string> $command
     * @return ProcessResult
     */
    private function runProcess(array $command, ?string $cwd): array
    {
        $stderrFile = tempnam(sys_get_temp_dir(), 'security-sweep-err-');
        $process = proc_open($command, [
            1 => ['pipe', 'w'],
            2 => ['file', (string) $stderrFile, 'w'],
        ], $pipes, $cwd);
        if (!is_resource($process)) {
            throw new RuntimeException('cannot start process: ' . $command[0]);
        }
        $stdout = '';
        while (!feof($pipes[1])) {
            $chunk = fread($pipes[1], 8192);
            if ($chunk === false) {
                break;
            }
            $stdout .= $chunk;
        }
        fclose($pipes[1]);
        $exit = proc_close($process);
        $stderr = is_file($stderrFile) ? (string) file_get_contents($stderrFile) : '';
        @unlink((string) $stderrFile);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
