<?php

declare(strict_types=1);

namespace WayneState\Preflight\Tests;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use WayneState\Preflight\SecuritySweep;

/**
 * The daily security sweep (D-230) against real git: each test builds local
 * bare remotes, runs the sweep with a fake Composer driven by a committed
 * fake.json and a fake GitLab API that records every call, and then checks
 * what was pushed, what the API saw, and the exact argv of every composer
 * run. No global git config is used: every fixture commit passes -c user.name
 * and -c user.email.
 */
final class SecuritySweepTest extends TestCase
{
    private const FAKE_COMPOSER = __DIR__ . '/fixtures/security-sweep/fake-composer.php';
    private const TODAY = '2026-12-21';
    private const AUTHOR_NAME = 'Sweep Bot';
    private const AUTHOR_EMAIL = 'sweep-bot@example.com';
    private const COMPOSER_JSON = '{"name": "fixture/app", "require": {"vendor/pkg": "^1.0"}}';

    /** @var list<string> */
    private array $tempRoots = [];

    /** @var list<string> */
    private array $lines = [];

    /** @var list<int> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->lines = [];
        $this->sleeps = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->tempRoots as $dir) {
            $this->removeDir($dir);
        }
        $this->tempRoots = [];
        putenv('FAKE_COMPOSER_LOG');
        putenv('FAKE_COMPOSER_CONFIG');
        parent::tearDown();
    }

    /** A fresh temp dir, tracked for cleanup in tearDown. */
    private function tempDir(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->tempRoots[] = $dir;

        return $dir;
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
     * Run git without a shell; stderr goes to a temp file so the pipes never
     * deadlock.
     *
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function git(array $args, ?string $cwd = null): array
    {
        $stderrFile = tempnam(sys_get_temp_dir(), 'sweeptest-err-');
        $process = proc_open(array_merge(['git'], $args), [
            1 => ['pipe', 'w'],
            2 => ['file', (string) $stderrFile, 'w'],
        ], $pipes, $cwd);
        if (!is_resource($process)) {
            $this->fail('cannot start git');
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
        $stderr = is_file((string) $stderrFile) ? (string) file_get_contents((string) $stderrFile) : '';
        @unlink((string) $stderrFile);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * Assert a git command succeeded, with its stderr in the failure text.
     *
     * @param list<string> $args
     */
    private function assertGit(array $args, ?string $cwd = null): void
    {
        $result = $this->git($args, $cwd);
        $this->assertSame(0, $result['exit'], 'git ' . implode(' ', $args) . ' failed: ' . $result['stderr']);
    }

    /**
     * Build a bare remote at <base>/<group>/<name>.git from the given files.
     * The fixture commit uses its own identity so a later assertion that the
     * pushed branch was committed by the config author is meaningful. Returns
     * the work dir the files were committed from (kept until tearDown).
     *
     * @param array<string, string> $files
     */
    private function makeRemote(string $base, string $group, string $name, array $files): string
    {
        $work = $this->tempDir('sweep-work-');
        foreach ($files as $path => $contents) {
            $target = $work . '/' . $path;
            $parent = dirname($target);
            if (!is_dir($parent)) {
                mkdir($parent, 0777, true);
            }
            file_put_contents($target, $contents);
        }
        $this->assertGit(['init', '-b', 'main'], $work);
        $this->assertGit(['add', '-A'], $work);
        $this->assertGit([
            '-c', 'user.name=Fixture Bot',
            '-c', 'user.email=fixture@example.com',
            'commit', '-m', 'fixture',
        ], $work);
        $dest = $base . '/' . $group . '/' . $name . '.git';
        if (!is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0777, true);
        }
        $this->assertGit(['clone', '--bare', $work, $dest]);

        return $work;
    }

    /**
     * Run the sweep over the given repos against the given clone base, with a
     * fresh fake composer argv log.
     *
     * @param list<string> $repos
     * @param array<string, mixed> $options Extra options merged over the defaults.
     * @return array{code: int, api: SweepApi, log: string}
     */
    private function runSweep(SweepApi $api, string $cloneBase, array $repos, array $options = []): array
    {
        $logFile = $this->tempDir('sweep-log-') . '/composer-argv.log';
        putenv('FAKE_COMPOSER_LOG=' . $logFile);
        $sweep = new SecuritySweep(
            [
                'git_author_name' => self::AUTHOR_NAME,
                'git_author_email' => self::AUTHOR_EMAIL,
                'repos' => $repos,
            ],
            [PHP_BINARY, self::FAKE_COMPOSER],
            $api,
            $cloneBase,
            array_merge([
                'dry_run' => false,
                'ref' => null,
                'today' => self::TODAY,
                'token' => 'test-token',
                'sleep' => function (int $seconds): void {
                    $this->sleeps[] = $seconds;
                },
                'output' => function (string $line): void {
                    $this->lines[] = $line;
                },
            ], $options),
        );
        $code = $sweep->run();

        return ['code' => $code, 'api' => $api, 'log' => $logFile];
    }

    /**
     * The fake composer argv log lines.
     *
     * @return list<string>
     */
    private function composerLog(string $logFile): array
    {
        if (!is_file($logFile)) {
            return [];
        }

        return explode("\n", trim((string) file_get_contents($logFile)));
    }

    /**
     * The logged update commands, in the order they ran.
     *
     * @return list<string>
     */
    private function updateLines(string $logFile): array
    {
        $out = [];
        foreach ($this->composerLog($logFile) as $line) {
            if (str_contains($line, ' update ')) {
                $out[] = $line;
            }
        }

        return $out;
    }

    /**
     * Branch names present on a bare remote.
     *
     * @return list<string>
     */
    private function remoteBranches(string $remote): array
    {
        $result = $this->git(['ls-remote', '--heads', $remote]);
        $branches = [];
        foreach (explode("\n", trim($result['stdout'])) as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (is_array($parts) && count($parts) === 2 && str_starts_with($parts[1], 'refs/heads/')) {
                $branches[] = substr($parts[1], strlen('refs/heads/'));
            }
        }

        return $branches;
    }

    /**
     * Encode a body as pretty JSON with a trailing newline.
     *
     * @param array<string, mixed> $data
     */
    private static function jsonBody(array $data): string
    {
        $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded . "\n" : '{}';
    }

    /**
     * A composer.lock body with the given package versions.
     *
     * @param array<string, string> $packages
     */
    private static function lockJson(array $packages): string
    {
        $list = [];
        foreach ($packages as $name => $version) {
            $list[] = ['name' => $name, 'version' => $version];
        }

        return self::jsonBody(['packages' => $list]);
    }

    /**
     * One advisory entry for a fake.json.
     *
     * @return array<string, mixed>
     */
    private static function advisory(
        string $id,
        string $title,
        ?string $cve = null,
        ?string $severity = null,
        string $affected = '<1.1.0',
    ): array {
        return [
            'advisoryId' => $id,
            'title' => $title,
            'cve' => $cve,
            'link' => 'https://example.org/' . $id,
            'affectedVersions' => $affected,
            'severity' => $severity,
        ];
    }

    /**
     * Standard single-lock repo files: composer.json, composer.lock, fake.json.
     *
     * @param array<string, string> $lockPackages
     * @param array<string, mixed> $fake
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    private function repoFiles(array $lockPackages, array $fake, string $json = self::COMPOSER_JSON, array $extra = []): array
    {
        return array_merge($extra, [
            'composer.json' => $json,
            'composer.lock' => self::lockJson($lockPackages),
            'fake.json' => self::jsonBody($fake),
        ]);
    }

    public function testCleanRepoMakesNoApiWrites(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $this->makeRemote($base, 'enterprise-apps', 'creed', $this->repoFiles(['vendor/pkg' => '1.0.0'], [
            'advisories' => [],
            'affected' => [],
            'abandoned' => [],
            'updates' => [],
        ]));
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/creed']);

        $this->assertSame(0, $result['code']);
        $this->assertSame([], $api->calls);
        $this->assertSame([], $api->createdMrs);
        $this->assertSame(['main'], $this->remoteBranches($base . '/enterprise-apps/creed.git'));
        $this->assertContains('[enterprise-apps/creed] clean: no advisories in 1 lock file(s)', $this->lines);
        $this->assertContains('security sweep: 1 repo(s) processed, 0 failed', $this->lines);
    }

    public function testFixableAdvisoryPushesABranchAndOpensAReviewMr(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $remote = $base . '/enterprise-apps/creed.git';
        $branch = 'security/2026-12-21-vendor-pkg';
        $this->makeRemote($base, 'enterprise-apps', 'creed', $this->repoFiles(['vendor/pkg' => '1.0.0'], [
            'advisories' => ['vendor/pkg' => [self::advisory('ADV-1', 'RCE in pkg', 'CVE-2026-1234', 'critical')]],
            'affected' => ['vendor/pkg' => ['1.0.0']],
            'abandoned' => [],
            'updates' => ['vendor/pkg' => ['version' => '1.1.0']],
        ]));
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/creed']);

        $this->assertSame(0, $result['code']);
        $this->assertCount(1, $api->createdMrs);
        $mr = $api->createdMrs[0];
        $this->assertSame('Security: vendor/pkg (D-228)', $mr['title']);
        $this->assertSame($branch, $mr['source_branch']);
        $this->assertSame('main', $mr['target_branch']);
        $this->assertSame('security-sweep', $mr['labels']);
        $this->assertTrue($mr['remove_source_branch']);
        $this->assertArrayNotHasKey('auto_merge', $mr);
        $this->assertArrayNotHasKey('merge_when_pipeline_succeeds', $mr);
        $expectedDescription = "Opened by the daily security sweep (D-230). For review: not set to auto-merge.\n"
            . "\n"
            . "- vendor/pkg (composer.lock): 1.0.0 -> 1.1.0\n"
            . "  - advisory: ADV-1 | severity: critical | CVE-2026-1234\n"
            . "  - title: RCE in pkg\n"
            . "  - affected versions: <1.1.0\n"
            . "  - link: https://example.org/ADV-1\n"
            . "\n"
            . "- composer.json has no config.platform.php: resolved on the job's PHP version, check the PHP floor.\n";
        $this->assertSame($expectedDescription, $mr['description']);
        $this->assertSame(['main', $branch], $this->remoteBranches($remote));
        $commit = $this->git(['--git-dir', $remote, 'log', '-1', '--format=%an|%ae|%s', $branch]);
        $this->assertSame('Sweep Bot|sweep-bot@example.com|Security: vendor/pkg (D-228)', trim($commit['stdout']));
        $jsonOnBranch = $this->git(['--git-dir', $remote, 'show', $branch . ':composer.json']);
        $this->assertSame(self::COMPOSER_JSON, trim($jsonOnBranch['stdout']));
        $lockOnBranch = $this->git(['--git-dir', $remote, 'show', $branch . ':composer.lock']);
        $this->assertStringContainsString('"version": "1.1.0"', $lockOnBranch['stdout']);
        $updates = $this->updateLines($result['log']);
        $this->assertCount(1, $updates);
        $this->assertStringContainsString(' --no-cooldown ', $updates[0]);
        $this->assertStringContainsString(' --ignore-platform-req=ext-*', $updates[0]);
        $this->assertStringNotContainsString(' -W ', $updates[0]);
    }

    public function testWideningIsOnlyUsedAfterAPlainUpdateFails(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $this->makeRemote($base, 'enterprise-apps', 'creed', $this->repoFiles(['vendor/pkg' => '1.0.0'], [
            'advisories' => ['vendor/pkg' => [self::advisory('ADV-1', 'RCE in pkg', null, 'high')]],
            'affected' => ['vendor/pkg' => ['1.0.0']],
            'abandoned' => [],
            'updates' => ['vendor/pkg' => ['version' => '1.1.0', 'needs_w' => true]],
        ]));
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/creed']);

        $this->assertSame(0, $result['code']);
        $this->assertCount(1, $api->createdMrs);
        $this->assertSame('security/2026-12-21-vendor-pkg', $api->createdMrs[0]['source_branch']);
        $updates = $this->updateLines($result['log']);
        $this->assertCount(2, $updates);
        $this->assertStringNotContainsString(' -W ', $updates[0]);
        $this->assertStringContainsString(' -W ', $updates[1]);
        $this->assertStringContainsString(' --minimal-changes', $updates[1]);
    }

    public function testRewrittenComposerJsonFailsTheRepoAndPushesNothing(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $remote = $base . '/enterprise-apps/creed.git';
        $this->makeRemote($base, 'enterprise-apps', 'creed', $this->repoFiles(['vendor/pkg' => '1.0.0'], [
            'advisories' => ['vendor/pkg' => [self::advisory('ADV-1', 'RCE in pkg', null, 'high')]],
            'affected' => ['vendor/pkg' => ['1.0.0']],
            'abandoned' => [],
            'updates' => ['vendor/pkg' => ['version' => '1.1.0', 'rewrite_json' => true]],
        ]));
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/creed']);

        $this->assertSame(1, $result['code']);
        $this->assertContains(
            '[enterprise-apps/creed] failed: composer update rewrote composer.json in this lock dir; both files were restored',
            $this->lines,
        );
        $this->assertSame([], $api->createdMrs);
        $this->assertSame([], $api->createdIssues);
        $this->assertSame(['main'], $this->remoteBranches($remote));
        $this->assertContains('security sweep: 1 repo(s) processed, 1 failed', $this->lines);
    }

    public function testUnfixableAdvisoryOpensAnIssueAndASecondRunDoesNotPutIt(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $remote = $base . '/enterprise-apps/creed.git';
        $this->makeRemote($base, 'enterprise-apps', 'creed', $this->repoFiles(['vendor/pkg' => '1.0.0'], [
            'advisories' => ['vendor/pkg' => [self::advisory('ADV-1', 'RCE in pkg', 'CVE-2026-9999', 'high')]],
            'affected' => ['vendor/pkg' => ['1.0.0']],
            'abandoned' => [],
            'updates' => ['vendor/pkg' => ['fails' => 'conflict: vendor/pkg requires php >= 8.4']],
        ]));
        $api = new SweepApi();
        $first = $this->runSweep($api, $base, ['enterprise-apps/creed']);

        $this->assertSame(0, $first['code']);
        $this->assertSame([], $api->createdMrs);
        $this->assertCount(1, $api->createdIssues);
        $issue = $api->createdIssues[0];
        $this->assertSame('Security: advisories needing a person (D-228)', $issue['title']);
        $this->assertSame('security-sweep', $issue['labels']);
        $this->assertStringContainsString(
            'reason: no update within the current composer.json constraints fixes it: there is no fixed release, or a constraint must change',
            (string) $issue['description'],
        );
        $this->assertStringContainsString('conflict: vendor/pkg requires php >= 8.4', (string) $issue['description']);
        $this->assertStringContainsString('```', (string) $issue['description']);
        $this->assertSame(['main'], $this->remoteBranches($remote));

        $second = $this->runSweep($api, $base, ['enterprise-apps/creed']);
        $this->assertSame(0, $second['code']);
        $this->assertCount(1, $api->createdIssues);
        $this->assertSame([], $api->updatedIssues);
        $puts = array_values(array_filter(
            $api->calls,
            static fn(array $call): bool => $call['method'] === 'PUT',
        ));
        $this->assertSame([], $puts);
        $this->assertContains('[enterprise-apps/creed] issue #10 already up to date', $this->lines);
    }

    public function testAbandonedPackagesGoToTheIssueAndAreNeverUpdated(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $this->makeRemote($base, 'enterprise-apps', 'old-app', $this->repoFiles(['vendor/old' => '1.0.0'], [
            'advisories' => ['vendor/old' => [self::advisory('ADV-OLD', 'End of life', null, 'medium')]],
            'affected' => ['vendor/old' => ['1.0.0']],
            'abandoned' => ['vendor/old' => 'vendor/new'],
            'updates' => [],
        ]));
        $this->makeRemote($base, 'enterprise-apps', 'legacy', $this->repoFiles(['vendor/gone' => '2.0.0'], [
            'advisories' => ['vendor/gone' => [self::advisory('ADV-GONE', 'Unmaintained', null, 'low')]],
            'affected' => ['vendor/gone' => ['2.0.0']],
            'abandoned' => ['vendor/gone' => null],
            'updates' => [],
        ]));
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/old-app', 'enterprise-apps/legacy']);

        $this->assertSame(0, $result['code']);
        $this->assertSame([], $api->createdMrs);
        $this->assertSame(['main'], $this->remoteBranches($base . '/enterprise-apps/old-app.git'));
        $this->assertSame(['main'], $this->remoteBranches($base . '/enterprise-apps/legacy.git'));
        $this->assertCount(2, $api->createdIssues);
        $descriptions = array_map(
            static fn(array $issue): string => (string) ($issue['description'] ?? ''),
            $api->createdIssues,
        );
        $joined = implode("\n", $descriptions);
        $this->assertStringContainsString('reason: package is abandoned (replacement: vendor/new)', $joined);
        $this->assertStringContainsString('reason: package is abandoned (replacement: none)', $joined);
        $this->assertStringNotContainsString('last failed attempt', $joined);
        $this->assertSame([], $this->updateLines($result['log']));
    }

    public function testOneFixableAndOneUnfixableGivesAnMrAndAnIssue(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $this->makeRemote($base, 'enterprise-apps', 'creed', $this->repoFiles(
            ['vendor/bad' => '1.0.0', 'vendor/good' => '1.0.0'],
            [
                'advisories' => [
                    'vendor/bad' => [self::advisory('ADV-BAD', 'Bad flaw', null, 'high')],
                    'vendor/good' => [self::advisory('ADV-GOOD', 'Good flaw', null, 'high')],
                ],
                'affected' => ['vendor/bad' => ['1.0.0'], 'vendor/good' => ['1.0.0']],
                'abandoned' => [],
                'updates' => [
                    'vendor/good' => ['version' => '1.1.0'],
                    'vendor/bad' => ['fails' => 'bad conflict: constraint must change'],
                ],
            ],
        ));
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/creed']);

        $this->assertSame(0, $result['code']);
        $this->assertCount(1, $api->createdMrs);
        $mr = $api->createdMrs[0];
        $this->assertSame('Security: vendor/good (D-228)', $mr['title']);
        $this->assertSame('security/2026-12-21-vendor-good', $mr['source_branch']);
        $this->assertStringContainsString('vendor/good', (string) $mr['description']);
        $this->assertStringNotContainsString('vendor/bad', (string) $mr['description']);
        $this->assertCount(1, $api->createdIssues);
        $issue = (string) $api->createdIssues[0]['description'];
        $this->assertStringContainsString('vendor/bad', $issue);
        $this->assertStringNotContainsString('vendor/good', $issue);
        $this->assertStringContainsString('bad conflict: constraint must change', $issue);
        $this->assertContains('[enterprise-apps/creed] done: 1 package(s) fixed, 1 advisory(ies) need a person', $this->lines);
    }

    public function testAnOpenSecurityMrSkipsTheRepo(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $remote = $base . '/enterprise-apps/creed.git';
        $this->makeRemote($base, 'enterprise-apps', 'creed', $this->repoFiles(['vendor/pkg' => '1.0.0'], [
            'advisories' => ['vendor/pkg' => [self::advisory('ADV-1', 'RCE in pkg', null, 'high')]],
            'affected' => ['vendor/pkg' => ['1.0.0']],
            'abandoned' => [],
            'updates' => ['vendor/pkg' => ['version' => '1.1.0']],
        ]));
        $api = new SweepApi();
        $api->openMrs = [['iid' => 42, 'source_branch' => 'security/2026-12-20-vendor-pkg']];
        $result = $this->runSweep($api, $base, ['enterprise-apps/creed']);

        $this->assertSame(0, $result['code']);
        $this->assertContains('[enterprise-apps/creed] skipped: open MR !42 (vendor/pkg)', $this->lines);
        $this->assertSame([], $api->createdMrs);
        $this->assertSame([], $api->createdIssues);
        $this->assertSame(['main'], $this->remoteBranches($remote));
        $this->assertSame([], $this->updateLines($result['log']));
    }

    public function testDryRunWritesAndPushesNothing(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $remote = $base . '/enterprise-apps/creed.git';
        $this->makeRemote($base, 'enterprise-apps', 'creed', $this->repoFiles(['vendor/pkg' => '1.0.0'], [
            'advisories' => ['vendor/pkg' => [self::advisory('ADV-1', 'RCE in pkg', 'CVE-2026-1234', 'critical')]],
            'affected' => ['vendor/pkg' => ['1.0.0']],
            'abandoned' => [],
            'updates' => ['vendor/pkg' => ['version' => '1.1.0']],
        ]));
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/creed'], [
            'dry_run' => true,
            'token' => null,
        ]);

        $this->assertSame(0, $result['code']);
        $this->assertSame([], $api->calls);
        $this->assertSame([], $api->createdMrs);
        $this->assertSame([], $api->createdIssues);
        $this->assertSame(['main'], $this->remoteBranches($remote));
        $this->assertContains('[enterprise-apps/creed] dry-run branch: security/2026-12-21-vendor-pkg', $this->lines);
        $this->assertContains('[enterprise-apps/creed] dry-run MR title: Security: vendor/pkg (D-228)', $this->lines);
        $this->assertContains('[enterprise-apps/creed] dry-run MR description:', $this->lines);
        $this->assertContains('[enterprise-apps/creed] Opened by the daily security sweep (D-230). For review: not set to auto-merge.', $this->lines);
        $this->assertContains('[enterprise-apps/creed] dry-run git diff --stat:', $this->lines);
        $this->assertContains('[enterprise-apps/creed] dry-run complete: nothing pushed, nothing written to the API', $this->lines);
    }

    public function testALockUnderDeployIsIncludedAndOneUnderTestsIsIgnored(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $remote = $base . '/enterprise-apps/creed.git';
        $fake = [
            'advisories' => [
                'vendor/deploy' => [self::advisory('ADV-D', 'Deploy flaw', null, 'high')],
                'vendor/testpkg' => [self::advisory('ADV-T', 'Test flaw', null, 'high')],
            ],
            'affected' => ['vendor/deploy' => ['1.0.0'], 'vendor/testpkg' => ['1.0.0']],
            'abandoned' => [],
            'updates' => [
                'vendor/deploy' => ['version' => '1.1.0'],
                'vendor/testpkg' => ['fails' => 'should never run'],
            ],
        ];
        $this->makeRemote($base, 'enterprise-apps', 'creed', $this->repoFiles(
            ['vendor/root' => '1.0.0'],
            $fake,
            self::COMPOSER_JSON,
            [
                'deploy/composer.json' => '{"name": "fixture/deploy", "require": {"vendor/deploy": "^1.0"}}',
                'deploy/composer.lock' => self::lockJson(['vendor/deploy' => '1.0.0']),
                'tests/composer.json' => '{"name": "fixture/tests", "require": {"vendor/testpkg": "^1.0"}}',
                'tests/composer.lock' => self::lockJson(['vendor/testpkg' => '1.0.0']),
            ],
        ));
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/creed']);

        $this->assertSame(0, $result['code']);
        $this->assertCount(1, $api->createdMrs);
        $mr = $api->createdMrs[0];
        $this->assertSame('Security: vendor/deploy (D-228)', $mr['title']);
        $this->assertSame('security/2026-12-21-vendor-deploy', $mr['source_branch']);
        $this->assertStringContainsString('(deploy/composer.lock)', (string) $mr['description']);
        $this->assertSame([], $api->createdIssues);
        $this->assertSame(['main', 'security/2026-12-21-vendor-deploy'], $this->remoteBranches($remote));
        $this->assertContains('[enterprise-apps/creed] done: 1 package(s) fixed, 0 advisory(ies) need a person', $this->lines);
    }

    public function testAFailingRepoDoesNotStopTheNextOne(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $this->makeRemote($base, 'enterprise-apps', 'broken', $this->repoFiles(['vendor/pkg' => '1.0.0'], [
            'advisories' => ['vendor/pkg' => [self::advisory('ADV-1', 'RCE in pkg', null, 'high')]],
            'affected' => ['vendor/pkg' => ['1.0.0']],
            'abandoned' => [],
            'updates' => ['vendor/pkg' => ['version' => '1.1.0', 'rewrite_json' => true]],
        ]));
        $this->makeRemote($base, 'enterprise-apps', 'fine', $this->repoFiles(['vendor/pkg' => '1.0.0'], [
            'advisories' => [],
            'affected' => [],
            'abandoned' => [],
            'updates' => [],
        ]));
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/broken', 'enterprise-apps/fine']);

        $this->assertSame(1, $result['code']);
        $failedLine = array_search('[enterprise-apps/broken] failed: composer update rewrote composer.json in this lock dir; both files were restored', $this->lines, true);
        $cleanLine = array_search('[enterprise-apps/fine] clean: no advisories in 1 lock file(s)', $this->lines, true);
        $this->assertIsInt($failedLine);
        $this->assertIsInt($cleanLine);
        $this->assertTrue($failedLine < $cleanLine);
        $this->assertContains('security sweep: 2 repo(s) processed, 1 failed', $this->lines);
    }

    public function testTheFourthPushWaitsForCalmCiCapacity(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $repos = [];
        for ($i = 1; $i <= 4; $i++) {
            $package = 'vendor/p' . $i;
            $repos[] = 'enterprise-apps/app' . $i;
            $this->makeRemote($base, 'enterprise-apps', 'app' . $i, $this->repoFiles([$package => '1.0.0'], [
                'advisories' => [$package => [self::advisory('ADV-' . $i, 'Flaw ' . $i, null, 'high')]],
                'affected' => [$package => ['1.0.0']],
                'abandoned' => [],
                'updates' => [$package => ['version' => '1.1.0']],
            ]));
        }
        $api = new SweepApi();
        foreach ($repos as $i => $repo) {
            $branch = 'security/2026-12-21-vendor-p' . ($i + 1);
            $api->pipelineStatuses[$repo . '|' . $branch] = 'running';
        }
        $result = $this->runSweep($api, $base, $repos, [
            'sleep' => function (int $seconds) use ($api): void {
                $this->sleeps[] = $seconds;
                $api->pipelineStatuses = array_fill_keys(array_keys($api->pipelineStatuses), 'success');
            },
        ]);

        $this->assertSame(0, $result['code']);
        $this->assertSame([30], $this->sleeps);
        $this->assertCount(4, $api->createdMrs);
        foreach ($repos as $i => $repo) {
            $this->assertSame(
                ['main', 'security/2026-12-21-vendor-p' . ($i + 1)],
                $this->remoteBranches($base . '/' . $repo . '.git'),
            );
        }
    }

    public function testATemplatePlaceholderNameIsAuditOnlyAndGoesToTheIssue(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $remote = $base . '/enterprise-apps/sourdough.git';
        $work = $this->makeRemote($base, 'enterprise-apps', 'sourdough', [
            'templates/raw/composer.json' => '{"name": "wsu/{{app_slug}}", "require": {"vendor/pkg": "^1.0"}}',
            'templates/raw/composer.lock' => self::lockJson(['vendor/pkg' => '1.0.0']),
            'fake.json' => self::jsonBody([
                'advisories' => ['vendor/pkg' => [self::advisory('ADV-1', 'RCE in pkg', 'CVE-2026-1234', 'critical')]],
                'affected' => ['vendor/pkg' => ['1.0.0']],
                'abandoned' => [],
                'updates' => ['vendor/pkg' => ['version' => '1.1.0']],
            ]),
        ]);
        putenv('FAKE_COMPOSER_CONFIG=' . $work . '/fake.json');
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/sourdough']);

        $this->assertSame(0, $result['code']);
        $this->assertSame([], $api->createdMrs);
        $this->assertCount(1, $api->createdIssues);
        $issue = (string) $api->createdIssues[0]['description'];
        $this->assertStringContainsString('vendor/pkg', $issue);
        $this->assertStringContainsString('templates/raw/composer.lock', $issue);
        $this->assertStringContainsString('this lock belongs to a template and must be regenerated by a person', $issue);
        $this->assertSame(['main'], $this->remoteBranches($remote));
        $this->assertSame([], $this->updateLines($result['log']));
        $this->assertContains('[enterprise-apps/sourdough] audit only (template): templates/raw/composer.lock', $this->lines);
        $this->assertContains('[enterprise-apps/sourdough] done: 0 package(s) fixed, 1 advisory(ies) need a person', $this->lines);
    }

    public function testALockWithoutAComposerJsonIsAuditOnlyAndGoesToTheIssue(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $remote = $base . '/enterprise-apps/sourdough.git';
        $work = $this->makeRemote($base, 'enterprise-apps', 'sourdough', [
            'templates/raw-vue/composer.lock' => self::lockJson(['vendor/pkg' => '1.0.0']),
            'fake.json' => self::jsonBody([
                'advisories' => ['vendor/pkg' => [self::advisory('ADV-1', 'RCE in pkg', 'CVE-2026-1234', 'critical')]],
                'affected' => ['vendor/pkg' => ['1.0.0']],
                'abandoned' => [],
                'updates' => ['vendor/pkg' => ['version' => '1.1.0']],
            ]),
        ]);
        putenv('FAKE_COMPOSER_CONFIG=' . $work . '/fake.json');
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/sourdough']);

        $this->assertSame(0, $result['code']);
        $this->assertSame([], $api->createdMrs);
        $this->assertCount(1, $api->createdIssues);
        $issue = (string) $api->createdIssues[0]['description'];
        $this->assertStringContainsString('vendor/pkg', $issue);
        $this->assertStringContainsString('templates/raw-vue/composer.lock', $issue);
        $this->assertStringContainsString('this lock belongs to a template and must be regenerated by a person', $issue);
        $this->assertSame(['main'], $this->remoteBranches($remote));
        $this->assertSame([], $this->updateLines($result['log']));
        $this->assertContains('[enterprise-apps/sourdough] audit only (template): templates/raw-vue/composer.lock', $this->lines);
        $this->assertContains('[enterprise-apps/sourdough] done: 0 package(s) fixed, 1 advisory(ies) need a person', $this->lines);
    }

    public function testANormalLockAndATemplateLockGiveAnMrAndAnIssueApart(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $remote = $base . '/enterprise-apps/sourdough.git';
        $work = $this->makeRemote($base, 'enterprise-apps', 'sourdough', [
            'composer.json' => self::COMPOSER_JSON,
            'composer.lock' => self::lockJson(['vendor/good' => '1.0.0']),
            'templates/raw/composer.json' => '{"name": "wsu/{{app_slug}}", "require": {"vendor/bad": "^1.0"}}',
            'templates/raw/composer.lock' => self::lockJson(['vendor/bad' => '1.0.0']),
            'fake.json' => self::jsonBody([
                'advisories' => [
                    'vendor/good' => [self::advisory('ADV-GOOD', 'Good flaw', null, 'high')],
                    'vendor/bad' => [self::advisory('ADV-BAD', 'Bad flaw', null, 'high')],
                ],
                'affected' => ['vendor/good' => ['1.0.0'], 'vendor/bad' => ['1.0.0']],
                'abandoned' => [],
                'updates' => [
                    'vendor/good' => ['version' => '1.1.0'],
                    'vendor/bad' => ['version' => '1.1.0'],
                ],
            ]),
        ]);
        putenv('FAKE_COMPOSER_CONFIG=' . $work . '/fake.json');
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/sourdough']);

        $this->assertSame(0, $result['code']);
        $this->assertCount(1, $api->createdMrs);
        $mr = $api->createdMrs[0];
        $this->assertSame('Security: vendor/good (D-228)', $mr['title']);
        $this->assertSame('security/2026-12-21-vendor-good', $mr['source_branch']);
        $this->assertStringContainsString('vendor/good', (string) $mr['description']);
        $this->assertStringNotContainsString('vendor/bad', (string) $mr['description']);
        $this->assertCount(1, $api->createdIssues);
        $issue = (string) $api->createdIssues[0]['description'];
        $this->assertStringContainsString('vendor/bad', $issue);
        $this->assertStringContainsString('templates/raw/composer.lock', $issue);
        $this->assertStringNotContainsString('vendor/good', $issue);
        $this->assertStringContainsString('this lock belongs to a template and must be regenerated by a person', $issue);
        $updates = $this->updateLines($result['log']);
        $this->assertCount(1, $updates);
        $this->assertStringContainsString('vendor/good', $updates[0]);
        $this->assertStringNotContainsString('vendor/bad', $updates[0]);
        $this->assertContains('[enterprise-apps/sourdough] audit only (template): templates/raw/composer.lock', $this->lines);
        $this->assertContains('[enterprise-apps/sourdough] done: 1 package(s) fixed, 1 advisory(ies) need a person', $this->lines);
    }

    public function testACleanTemplateLockCountsAsClean(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $work = $this->makeRemote($base, 'enterprise-apps', 'sourdough', [
            'templates/raw/composer.json' => '{"name": "wsu/{{app_slug}}", "require": {"vendor/pkg": "^1.0"}}',
            'templates/raw/composer.lock' => self::lockJson(['vendor/pkg' => '1.0.0']),
            'fake.json' => self::jsonBody([
                'advisories' => [],
                'affected' => [],
                'abandoned' => [],
                'updates' => [],
            ]),
        ]);
        putenv('FAKE_COMPOSER_CONFIG=' . $work . '/fake.json');
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/sourdough']);

        $this->assertSame(0, $result['code']);
        $this->assertSame([], $api->calls);
        $this->assertSame([], $api->createdMrs);
        $this->assertSame([], $api->createdIssues);
        $this->assertContains('[enterprise-apps/sourdough] audit only (template): templates/raw/composer.lock', $this->lines);
        $this->assertContains('[enterprise-apps/sourdough] clean: no advisories in 1 lock file(s)', $this->lines);
    }

    public function testAFailingAuditOnANormalLockFailsTheRepo(): void
    {
        $base = $this->tempDir('sweep-remotes-');
        $remote = $base . '/enterprise-apps/creed.git';
        $this->makeRemote($base, 'enterprise-apps', 'creed', $this->repoFiles(['vendor/pkg' => '1.0.0'], [
            'advisories' => [],
            'affected' => [],
            'abandoned' => [],
            'updates' => [],
            'audit_error' => 'Invalid composer.json: the name field is a malformed string',
        ]));
        $api = new SweepApi();
        $result = $this->runSweep($api, $base, ['enterprise-apps/creed']);

        $joined = implode("\n", $this->lines);
        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString(
            '[enterprise-apps/creed] failed: composer audit in . did not return a JSON object with an advisories key:',
            $joined,
        );
        $this->assertStringContainsString('the name field is a malformed string', $joined);
        $this->assertSame([], $api->createdMrs);
        $this->assertSame([], $api->createdIssues);
        $this->assertSame(['main'], $this->remoteBranches($remote));
        $this->assertContains('security sweep: 1 repo(s) processed, 1 failed', $this->lines);
    }
}

/**
 * A recording stand-in for the GitLab v4 API: serves canned merge requests,
 * issues and pipeline statuses, and records every call with its body so the
 * tests can assert on exactly what the sweep would have written.
 */
final class SweepApi
{
    /** @var list<array{method: string, path: string, body: ?array<string, mixed>}> */
    public array $calls = [];

    /** @var list<array<string, mixed>> */
    public array $openMrs = [];

    /**
     * project|branch to pipeline status.
     *
     * @var array<string, string>
     */
    public array $pipelineStatuses = [];

    /** @var list<array<string, mixed>> */
    public array $issues = [];

    /** @var list<array<string, mixed>> */
    public array $createdMrs = [];

    /** @var list<array<string, mixed>> */
    public array $createdIssues = [];

    /** @var list<array<string, mixed>> */
    public array $updatedIssues = [];

    public int $nextMrIid = 100;

    public int $nextIssueIid = 10;

    /**
     * Serve one API call.
     *
     * @param array<string, mixed>|null $body
     * @return array<mixed>
     */
    public function __invoke(string $method, string $path, ?array $body): array
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'body' => $body];

        if ($method === 'GET' && str_contains($path, '/merge_requests?')) {
            return $this->forProject($this->openMrs, $this->project($path));
        }
        if ($method === 'GET' && str_contains($path, '/pipelines?')) {
            return $this->pipelines($path);
        }
        if ($method === 'GET' && str_contains($path, '/issues?')) {
            return $this->forProject($this->issues, $this->project($path));
        }
        if ($method === 'POST' && str_ends_with($path, '/merge_requests')) {
            $mr = array_merge(['project' => $this->project($path)], (array) $body, ['iid' => $this->nextMrIid++]);
            $this->createdMrs[] = $mr;

            return $mr;
        }
        if ($method === 'POST' && str_ends_with($path, '/issues')) {
            $issue = array_merge(['project' => $this->project($path)], (array) $body, ['iid' => $this->nextIssueIid++]);
            $this->createdIssues[] = $issue;
            $this->issues[] = $issue;

            return $issue;
        }
        if ($method === 'PUT' && str_contains($path, '/issues/')) {
            $this->updatedIssues[] = (array) $body;

            return ['ok' => true];
        }

        throw new RuntimeException('unexpected API call: ' . $method . ' ' . $path);
    }

    /** @return list<array<string, mixed>> */
    private function pipelines(string $path): array
    {
        $query = parse_url($path, PHP_URL_QUERY);
        $params = [];
        if (is_string($query)) {
            parse_str($query, $params);
        }
        $ref = is_string($params['ref'] ?? null) ? $params['ref'] : '';
        $status = $this->pipelineStatuses[$this->project($path) . '|' . $ref] ?? null;
        if ($status === null) {
            return [];
        }

        return [['id' => 1, 'status' => $status]];
    }

    /**
     * Entries belonging to $project; canned entries without a project match every project.
     *
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private function forProject(array $entries, string $project): array
    {
        return array_values(array_filter(
            $entries,
            static fn(array $entry): bool => !array_key_exists('project', $entry) || $entry['project'] === $project,
        ));
    }

    private function project(string $path): string
    {
        if (preg_match('#^/projects/([^/]+)/#', $path, $match) !== 1) {
            return '';
        }

        return rawurldecode($match[1]);
    }
}
