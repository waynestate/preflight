<?php

declare(strict_types=1);

// A fake Composer for the security sweep tests (D-230). It stands in for the
// real binary and is run as [PHP_BINARY, this-file]. `audit --locked` prints
// Composer-style JSON for the packages locked in composer.lock, using the
// nearest fake.json (in the lock dir or any parent up to the repo root) to
// decide which locked versions are affected; when no fake.json is found that
// way (audits of template locks run in a temp dir outside the clone), the
// file named by FAKE_COMPOSER_CONFIG is used instead. A fake.json entry
// "audit_error": "<text>" makes the audit print <text> to stderr and exit 2
// with no JSON, like a Composer schema error. `update` applies what fake.json
// says each package's update does: move it to a new version, refuse unless
// -W is passed, fail with stderr text, or rewrite composer.json. Its argv is
// appended to the file named by FAKE_COMPOSER_LOG so tests can assert on the
// exact commands the sweep ran.

/** @var list<string> $argv */

$logFile = getenv('FAKE_COMPOSER_LOG');
if (is_string($logFile) && $logFile !== '') {
    file_put_contents($logFile, implode(' ', $argv) . "\n", FILE_APPEND);
}

if (count($argv) < 2) {
    fwrite(STDERR, "usage: fake-composer.php <audit|update> [options]\n");
    exit(2);
}

$cwd = getcwd();
if ($cwd === false) {
    fwrite(STDERR, "fake-composer: cannot read the working directory\n");
    exit(2);
}

$config = fakeComposerConfig($cwd);
$command = $argv[1];

if ($command === 'audit') {
    fakeComposerAudit($config, $cwd);
}
if ($command === 'update') {
    fakeComposerUpdate($config, $cwd, array_slice($argv, 2));
}

fwrite(STDERR, 'fake-composer: unknown command ' . $command . "\n");
exit(2);

/**
 * Find the nearest fake.json at or above $start and decode it; when there is
 * none (an audit in a temp dir outside the clone), fall back to the file
 * named by FAKE_COMPOSER_CONFIG.
 *
 * @return array<string, mixed>
 */
function fakeComposerConfig(string $start): array
{
    $dir = $start;
    while (true) {
        $file = $dir . '/fake.json';
        if (is_file($file)) {
            $data = json_decode((string) file_get_contents($file), true);

            return is_array($data) ? $data : [];
        }
        $parent = dirname($dir);
        if ($parent === $dir) {
            return fakeComposerEnvConfig();
        }
        $dir = $parent;
    }
}

/**
 * Fallback config for audits run outside the clone (template locks): the
 * file named by FAKE_COMPOSER_CONFIG, when it is set and readable.
 *
 * @return array<string, mixed>
 */
function fakeComposerEnvConfig(): array
{
    $file = getenv('FAKE_COMPOSER_CONFIG');
    if (!is_string($file) || $file === '' || !is_file($file)) {
        return [];
    }
    $data = json_decode((string) file_get_contents($file), true);

    return is_array($data) ? $data : [];
}

/**
 * Package name to locked version from a composer.lock file.
 *
 * @return array<string, string>
 */
function fakeComposerLockPackages(string $lockFile): array
{
    $map = [];
    if (!is_file($lockFile)) {
        return $map;
    }
    $data = json_decode((string) file_get_contents($lockFile), true);
    if (!is_array($data) || !isset($data['packages']) || !is_array($data['packages'])) {
        return $map;
    }
    foreach ($data['packages'] as $package) {
        if (is_array($package) && is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
            $map[$package['name']] = $package['version'];
        }
    }

    return $map;
}

/**
 * The locked versions of $name that carry an advisory, per fake.json.
 *
 * @param array<string, mixed> $config
 * @return list<string>
 */
function fakeComposerAffected(array $config, string $name): array
{
    $out = [];
    $affected = $config['affected'] ?? null;
    if (!is_array($affected)) {
        return $out;
    }
    $versions = $affected[$name] ?? null;
    if (!is_array($versions)) {
        return $out;
    }
    foreach ($versions as $version) {
        if (is_string($version)) {
            $out[] = $version;
        }
    }

    return $out;
}

/**
 * Normalized advisory entries for $name from fake.json, in Composer shape.
 *
 * @param array<string, mixed> $config
 * @return list<array<string, mixed>>
 */
function fakeComposerAdvisories(array $config, string $name): array
{
    $out = [];
    $advisories = $config['advisories'] ?? null;
    if (!is_array($advisories)) {
        return $out;
    }
    $entries = $advisories[$name] ?? null;
    if (!is_array($entries)) {
        return $out;
    }
    foreach ($entries as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $out[] = [
            'advisoryId' => is_string($entry['advisoryId'] ?? null) ? $entry['advisoryId'] : '',
            'packageName' => $name,
            'title' => is_string($entry['title'] ?? null) ? $entry['title'] : '',
            'cve' => is_string($entry['cve'] ?? null) ? $entry['cve'] : null,
            'link' => is_string($entry['link'] ?? null) ? $entry['link'] : null,
            'affectedVersions' => is_string($entry['affectedVersions'] ?? null) ? $entry['affectedVersions'] : '',
            'severity' => is_string($entry['severity'] ?? null) ? $entry['severity'] : null,
        ];
    }

    return $out;
}

/**
 * Print the audit JSON and exit 1 when advisories exist, like Composer does.
 *
 * @param array<string, mixed> $config
 */
function fakeComposerAudit(array $config, string $cwd): void
{
    $error = $config['audit_error'] ?? null;
    if (is_string($error) && $error !== '') {
        fwrite(STDERR, $error . "\n");
        exit(2);
    }
    $packages = fakeComposerLockPackages($cwd . '/composer.lock');
    $advisories = [];
    foreach ($packages as $name => $version) {
        if (!in_array($version, fakeComposerAffected($config, $name), true)) {
            continue;
        }
        $entries = fakeComposerAdvisories($config, $name);
        if ($entries !== []) {
            $advisories[$name] = $entries;
        }
    }
    $abandoned = [];
    $abandonedMap = $config['abandoned'] ?? null;
    if (is_array($abandonedMap)) {
        foreach ($abandonedMap as $name => $replacement) {
            if (is_string($name) && array_key_exists($name, $packages)) {
                $abandoned[$name] = is_string($replacement) ? $replacement : null;
            }
        }
    }
    $encoded = json_encode(
        ['advisories' => $advisories, 'abandoned' => $abandoned, 'dev' => false],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
    );
    if (!is_string($encoded)) {
        fwrite(STDERR, "fake-composer: cannot encode the audit output\n");
        exit(2);
    }
    echo $encoded . "\n";
    exit($advisories === [] ? 0 : 1);
}

/**
 * The update spec for $name from fake.json, or null when it has none.
 *
 * @param array<string, mixed> $config
 * @return array<string, mixed>|null
 */
function fakeComposerUpdateSpec(array $config, string $name): ?array
{
    $updates = $config['updates'] ?? null;
    if (!is_array($updates)) {
        return null;
    }
    $spec = $updates[$name] ?? null;

    return is_array($spec) ? $spec : null;
}

/**
 * @param array<string, mixed> $spec
 */
function fakeComposerBool(array $spec, string $key): bool
{
    return ($spec[$key] ?? false) === true;
}

/**
 * The stderr text when this update attempt fails, or null when it succeeds.
 * A "fails" entry fails in every mode; "needs_w" fails without -W only.
 *
 * @param array<string, mixed> $spec
 */
function fakeComposerFailText(array $spec, bool $withW): ?string
{
    $fails = $spec['fails'] ?? null;
    if (is_string($fails) && $fails !== '') {
        return $fails;
    }
    if (!$withW && fakeComposerBool($spec, 'needs_w')) {
        return 'fake-composer: nothing to update within the current constraints (retry with -W)';
    }

    return null;
}

/**
 * Apply the updates fake.json describes and exit like Composer would.
 *
 * @param array<string, mixed> $config
 * @param list<string> $args
 */
function fakeComposerUpdate(array $config, string $cwd, array $args): void
{
    $names = [];
    $withW = false;
    foreach ($args as $arg) {
        if ($arg === '-W') {
            $withW = true;
            continue;
        }
        if (str_starts_with($arg, '-')) {
            continue;
        }
        $names[] = $arg;
    }
    $lockFile = $cwd . '/composer.lock';
    $data = json_decode((string) file_get_contents($lockFile), true);
    if (!is_array($data) || !isset($data['packages']) || !is_array($data['packages'])) {
        fwrite(STDERR, "fake-composer: cannot read {$lockFile}\n");
        exit(1);
    }
    $packages = $data['packages'];
    $errors = [];
    $rewroteJson = false;
    foreach ($names as $name) {
        $spec = fakeComposerUpdateSpec($config, $name);
        if ($spec === null) {
            continue;
        }
        $failText = fakeComposerFailText($spec, $withW);
        if ($failText !== null) {
            $errors[] = $failText;
            continue;
        }
        if (fakeComposerBool($spec, 'rewrite_json')) {
            $rewroteJson = true;
        }
        $version = $spec['version'] ?? null;
        if (!is_string($version) || $version === '') {
            continue;
        }
        $moved = false;
        foreach ($packages as $i => $package) {
            if (is_array($package) && ($package['name'] ?? null) === $name) {
                $package['version'] = $version;
                $packages[$i] = $package;
                $moved = true;
            }
        }
        if (!$moved) {
            $errors[] = "fake-composer: {$name} is not in the lock file";
        }
    }
    if ($errors !== []) {
        fwrite(STDERR, implode("\n", $errors) . "\n");
        exit(1);
    }
    if ($rewroteJson) {
        $jsonFile = $cwd . '/composer.json';
        $current = (string) file_get_contents($jsonFile);
        file_put_contents($jsonFile, rtrim($current, "\r\n") . "\n// rewritten by the fake composer\n");
    }
    $data['packages'] = $packages;
    $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        fwrite(STDERR, "fake-composer: cannot encode the lock file\n");
        exit(2);
    }
    file_put_contents($lockFile, $encoded . "\n");
    exit(0);
}
