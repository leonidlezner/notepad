<?php

declare(strict_types=1);

/**
 * Lists the open issues SonarQube Cloud found. Settings: sonar-project.properties (organization, project key)
 * and .sonar.env (SONAR_TOKEN, optional SONAR_HOST_URL); environment variables override .sonar.env.
 */

$root = dirname(__DIR__);

/** @return array<string, string> */
function sonar_read(string $file): array
{
    $values = [];
    foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $values[trim($key)] = trim($value);
    }
    return $values;
}

function sonar_fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

$options = ['json' => false, 'branch' => null, 'pull-request' => null, 'severities' => null, 'all' => false];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo "Usage: php bin/sonar-issues.php [--json] [--all] [--branch=NAME] [--pull-request=ID] [--severities=BLOCKER,CRITICAL,...]\n"
            . "--all also lists resolved issues.\n";
        exit(0);
    }
    if ($arg === '--json' || $arg === '--all') {
        $options[substr($arg, 2)] = true;
    } elseif (preg_match('/^--(branch|pull-request|severities)=(.+)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    } else {
        sonar_fail("Unknown option $arg (see --help)");
    }
}

$project = sonar_read($root . '/sonar-project.properties');
$secret = sonar_read($root . '/.sonar.env');
$setting = static fn (string $key, array $from): string => (getenv($key) !== false ? (string) getenv($key) : ($from[$key] ?? ''));
$token = $setting('SONAR_TOKEN', $secret);
$host = rtrim($setting('SONAR_HOST_URL', $secret) ?: 'https://sonarcloud.io', '/');
$organization = $project['sonar.organization'] ?? '';
$projectKey = $project['sonar.projectKey'] ?? '';
if ($token === '') {
    sonar_fail('SONAR_TOKEN is missing: copy .sonar.env.example to .sonar.env and fill it in.');
}
if ($organization === '' || $projectKey === '' || str_starts_with($organization, 'your-')) {
    sonar_fail('Set sonar.organization and sonar.projectKey in sonar-project.properties.');
}

$issues = [];
$page = 1;
do {
    $query = [
        'organization' => $organization,
        'componentKeys' => $projectKey,
        'ps' => 500,
        'p' => $page,
        's' => 'SEVERITY',
        'asc' => 'false',
    ];
    if (!$options['all']) {
        $query['resolved'] = 'false';
    }
    foreach (['branch' => 'branch', 'pull-request' => 'pullRequest', 'severities' => 'severities'] as $option => $param) {
        if ($options[$option] !== null) {
            $query[$param] = $options[$option];
        }
    }
    $context = stream_context_create(['http' => [
        'header' => "Authorization: Bearer $token\r\nAccept: application/json\r\n",
        'ignore_errors' => true,
        'timeout' => 30,
    ]]);
    $body = @file_get_contents($host . '/api/issues/search?' . http_build_query($query), false, $context);
    $status = (int) (preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m) ? $m[1] : 0);
    $data = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || !is_array($data)) {
        $message = is_array($data) ? ($data['errors'][0]['msg'] ?? '') : '';
        sonar_fail("SonarQube Cloud request failed (HTTP $status). $message");
    }
    array_push($issues, ...$data['issues']);
    $total = (int) ($data['paging']['total'] ?? 0);
    $page++;
} while (count($issues) < $total && $page <= 20);

if ($options['json']) {
    echo json_encode($issues, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(0);
}
foreach ($issues as $issue) {
    $file = preg_replace('/^' . preg_quote($projectKey, '/') . ':/', '', (string) $issue['component']);
    printf(
        "%-8s %-15s %s:%s  %s [%s]\n",
        $issue['severity'] ?? '?',
        $issue['type'] ?? '?',
        $file,
        $issue['line'] ?? '-',
        $issue['message'] ?? '',
        $issue['rule'] ?? ''
    );
}
echo count($issues), ' issue(s)', count($issues) < ($total ?? 0) ? " of $total (output capped)" : '', PHP_EOL;
