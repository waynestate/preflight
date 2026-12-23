#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * security-sweep.php: the daily Composer security job (D-230, D-228).
 *
 * Audits every tracked composer.lock of the configured repos, updates the
 * packages an advisory names when a plain update fixes them, pushes a
 * security/<date>-<packages> branch and opens a review merge request for what
 * was fixed, and keeps one issue per repo for the advisories that need a
 * person. It never auto-merges, never ignores an advisory, and never writes
 * to composer.json.
 *
 * Usage:
 *   php bin/security-sweep.php --config=<file> [--dry-run] [--repo=<group/name>] [--ref=<branch>]
 *
 * --dry-run also from SECURITY_SWEEP_DRY_RUN=1, --repo from SECURITY_SWEEP_REPO,
 * --ref from SECURITY_SWEEP_REF (an empty value means unset). A flag beats its
 * environment variable. --ref without --repo is an error.
 *
 * The config file is JSON: {"git_author_name": "...", "git_author_email": "...",
 * "repos": ["group/name", ...]}.
 *
 * Environment: RENOVATE_TOKEN (required unless dry-run), CI_API_V4_URL (the
 * GitLab API base) and CI_SERVER_URL (for example https://git.wayne.edu). The
 * token goes into the git extra header, COMPOSER_AUTH and the PRIVATE-TOKEN
 * header only: it is never printed, never put in a URL or an argument, and is
 * removed from the environment before any child process starts.
 *
 * Exit codes: 0 every repo processed, 1 at least one repo failed, 2 bad
 * usage or config.
 */

use WayneState\Preflight\SecuritySweep;

require __DIR__ . '/../src/SecuritySweep.php';

/**
 * @param list<string> $argv
 */
function security_sweep_main(array $argv): int
{
    $usage = "Usage: php bin/security-sweep.php --config=<file> [--dry-run] [--repo=<group/name>] [--ref=<branch>]\n";
    $configPath = null;
    $flagDryRun = false;
    $flagRepo = null;
    $flagRef = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--dry-run') {
            $flagDryRun = true;
        } elseif (str_starts_with($arg, '--config=')) {
            $configPath = substr($arg, 9);
        } elseif (str_starts_with($arg, '--repo=')) {
            $flagRepo = substr($arg, 7);
        } elseif (str_starts_with($arg, '--ref=')) {
            $flagRef = substr($arg, 6);
        } elseif ($arg === '--help' || $arg === '-h') {
            fwrite(STDOUT, $usage);

            return 0;
        } else {
            fwrite(STDERR, 'security-sweep: unknown argument: ' . $arg . "\n" . $usage);

            return 2;
        }
    }

    $envValue = static function (string $name): ?string {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    };
    $dryRun = $flagDryRun || getenv('SECURITY_SWEEP_DRY_RUN') === '1';
    $repo = $flagRepo ?? $envValue('SECURITY_SWEEP_REPO');
    $ref = $flagRef ?? $envValue('SECURITY_SWEEP_REF');

    if ($configPath === null) {
        fwrite(STDERR, 'security-sweep: --config=<file> is required' . "\n" . $usage);

        return 2;
    }
    if ($ref !== null && $repo === null) {
        fwrite(STDERR, "security-sweep: --ref needs --repo\n");

        return 2;
    }
    $raw = @file_get_contents($configPath);
    if ($raw === false) {
        fwrite(STDERR, 'security-sweep: cannot read config file: ' . $configPath . "\n");

        return 2;
    }
    $config = json_decode($raw, true);
    if (!is_array($config)) {
        fwrite(STDERR, "security-sweep: the config file must be a JSON object\n");

        return 2;
    }
    if ($repo !== null) {
        $config['repos'] = [$repo];
    }
    $token = $envValue('RENOVATE_TOKEN');
    if (!$dryRun && $token === null) {
        fwrite(STDERR, "security-sweep: RENOVATE_TOKEN is required unless --dry-run is set\n");

        return 2;
    }
    $serverUrl = $envValue('CI_SERVER_URL');
    if ($serverUrl === null) {
        fwrite(STDERR, "security-sweep: CI_SERVER_URL is required\n");

        return 2;
    }
    $apiUrl = $envValue('CI_API_V4_URL');
    if ($token !== null && $apiUrl === null) {
        fwrite(STDERR, "security-sweep: CI_API_V4_URL is required when a token is present\n");

        return 2;
    }
    $apiUrl ??= '';
    $serverUrl = rtrim($serverUrl, '/');

    // Auth for the child processes, set here so git and Composer inherit it.
    if ($token !== null) {
        putenv('GIT_CONFIG_COUNT=1');
        putenv('GIT_CONFIG_KEY_0=http.' . $serverUrl . '/.extraHeader');
        putenv('GIT_CONFIG_VALUE_0=Authorization: Basic ' . base64_encode('oauth2:' . $token));
        $host = parse_url($serverUrl, PHP_URL_HOST);
        $composerAuth = json_encode(['gitlab-token' => [is_string($host) ? $host : $serverUrl => $token]]);
        if (!is_string($composerAuth)) {
            fwrite(STDERR, "security-sweep: cannot encode COMPOSER_AUTH\n");

            return 2;
        }
        putenv('COMPOSER_AUTH=' . $composerAuth);
    }
    putenv('COMPOSER_NO_INTERACTION=1');
    // The tokens are done being read; no child process may see them.
    putenv('RENOVATE_TOKEN');
    putenv('GITHUB_COM_TOKEN');

    $http = static function (string $method, string $path, ?array $body) use ($apiUrl, $token): array {
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($token !== null) {
            $headers[] = 'PRIVATE-TOKEN: ' . $token;
        }
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $body === null ? false : json_encode($body, JSON_THROW_ON_ERROR),
                'ignore_errors' => true,
                'timeout' => 30,
            ],
        ]);
        $rawBody = @file_get_contents($apiUrl . $path, false, $context);
        if ($rawBody === false) {
            throw new RuntimeException('HTTP request failed: ' . $method . ' ' . $path);
        }
        $status = 0;
        // http_get_last_response_headers() exists from PHP 8.5, where the
        // $http_response_header variable is deprecated.
        $headerLines = function_exists('http_get_last_response_headers')
            ? http_get_last_response_headers()
            : $http_response_header;
        if (!is_array($headerLines)) {
            $headerLines = [];
        }
        foreach ($headerLines as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                $status = (int) $match[1];
            }
        }
        if ($status < 200 || $status > 299) {
            throw new RuntimeException('HTTP ' . $status . ' for ' . $method . ' ' . $path);
        }
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('response is not a JSON object: ' . $method . ' ' . $path);
        }

        return $decoded;
    };

    try {
        $sweep = new SecuritySweep(
            $config,
            ['composer'],
            $http,
            $serverUrl,
            [
                'dry_run' => $dryRun,
                'ref' => $ref,
                'token' => $token,
            ],
        );
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, 'security-sweep: ' . $e->getMessage() . "\n");

        return 2;
    }

    return $sweep->run();
}

/** @var list<string> $argv */
exit(security_sweep_main($argv));
