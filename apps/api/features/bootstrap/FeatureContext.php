<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Step\Given;
use Behat\Step\When;
use Behat\Step\Then;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;

/**
 * Sprint 1 HTTP acceptance tests against an isolated, seeded MaintainGov stack.
 * This context intentionally does not reset a database or stop a shared service.
 */
final class FeatureContext implements Context
{
    private Client $client;
    private CookieJar $cookies;
    private ?ResponseInterface $lastResponse = null;
    private ?int $batchId = null;
    private ?string $lastCsv = null;
    private ?string $lastKey = null;
    private array $savedIds = [];
    private array $batchData = [];
    private ?int $sprint2BacklogId = null;
    private ?string $sprint2EditedSummary = null;

    private function baseUrl(): string
    {
        return rtrim(getenv('MAINTAINGOV_API_URL') ?: 'http://127.0.0.1:8000/api/v1', '/') . '/';
    }

    private function httpClient(CookieJar $jar): Client
    {
        return new Client([
            'base_uri' => $this->baseUrl(),
            'cookies' => $jar,
            'http_errors' => false,
            'timeout' => 150,
            'connect_timeout' => 8,
        ]);
    }

    private function requireClient(): void
    {
        if (!isset($this->client)) {
            throw new RuntimeException('Start the scenario with a fresh API session.');
        }
    }

    private function csrfToken(): string
    {
        $response = $this->client->get('auth/csrf', [
            'headers' => ['Accept' => 'application/json', 'Origin' => 'http://127.0.0.1:3000'],
        ]);
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('CSRF bootstrap failed: HTTP ' . $response->getStatusCode());
        }
        $token = json_decode((string) $response->getBody(), true)['token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new RuntimeException('The CSRF endpoint returned no session token.');
        }
        return $token;
    }

    private function send(string $method, string $path, ?array $json = null): void
    {
        $this->requireClient();
        $options = [
            'headers' => ['Accept' => 'application/json', 'Origin' => 'http://127.0.0.1:3000'],
        ];
        if ($json !== null) {
            $options['headers']['X-CSRF-TOKEN'] = $this->csrfToken();
            $options['json'] = $json;
        }
        $this->lastResponse = $this->client->request($method, $path, $options);
    }

    private function responseJson(): array
    {
        if ($this->lastResponse === null) {
            throw new RuntimeException('No HTTP response available.');
        }
        $decoded = json_decode((string) $this->lastResponse->getBody(), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Expected JSON; received: ' . substr((string) $this->lastResponse->getBody(), 0, 500));
        }
        return $decoded;
    }

    private function requireStatus(int $expected): void
    {
        $actual = $this->lastResponse?->getStatusCode() ?? 0;
        if ($actual !== $expected) {
            $body = $this->lastResponse ? substr((string) $this->lastResponse->getBody(), 0, 800) : 'No response';
            throw new RuntimeException(sprintf('Expected HTTP %d, received %d. %s', $expected, $actual, $body));
        }
    }

    private function upload(string $csv, ?string $key = null): void
    {
        $this->requireClient();
        $key ??= bin2hex(random_bytes(16));
        $this->lastKey = $key;
        $this->lastCsv = $csv;
        $this->lastResponse = $this->client->post('analysis-batches', [
            'headers' => [
                'Accept' => 'application/json',
                'Origin' => 'http://127.0.0.1:3000',
                'X-CSRF-TOKEN' => $this->csrfToken(),
                'Idempotency-Key' => $key,
            ],
            'multipart' => [[
                'name' => 'file',
                'contents' => $csv,
                'filename' => 'bdd-reviews.csv',
                'headers' => ['Content-Type' => 'text/csv'],
            ]],
        ]);
        if ($this->lastResponse->getStatusCode() === 202) {
            $this->batchId = (int) ($this->responseJson()['data']['batch_id'] ?? 0);
            if ($this->batchId <= 0) {
                throw new RuntimeException('Batch accepted without batch_id.');
            }
        }
    }

    #[Given('a fresh unauthenticated API session')]
    public function freshSession(): void
    {
        $this->cookies = new CookieJar();
        $this->client = $this->httpClient($this->cookies);
        $this->send('GET', 'auth/me');
        $this->requireStatus(401);
    }

    #[When('I log in as :role')]
    public function login(string $role): void
    {
        $email = match ($role) {
            'maintenance' => 'maintenance@maintaingov.test',
            'developer' => 'developer@maintaingov.test',
            default => throw new InvalidArgumentException('Unknown role: ' . $role),
        };
        $this->send('POST', 'auth/login', [
            'email' => $email,
            'password' => getenv('MAINTAINGOV_DEMO_PASSWORD') ?: 'password123',
        ]);
        $this->requireStatus(200);
    }

    #[When('I log in with an invalid password')]
    public function invalidPassword(): void
    {
        $this->send('POST', 'auth/login', [
            'email' => 'maintenance@maintaingov.test',
            'password' => 'this-is-not-the-password',
        ]);
    }

    #[Then('the HTTP response is :status')]
    public function httpStatus(string $status): void
    {
        $this->requireStatus((int) $status);
    }

    #[Then('my API role is :role')]
    public function role(string $role): void
    {
        $this->send('GET', 'auth/me');
        $this->requireStatus(200);
        $actual = $this->responseJson()['data']['role'] ?? null;
        if ($actual !== $role) {
            throw new RuntimeException(sprintf('Expected role %s, got %s', $role, var_export($actual, true)));
        }
    }

    #[Then('the login error does not reveal which credential was wrong')]
    public function genericLoginError(): void
    {
        $this->requireStatus(401);
        if (($this->responseJson()['message'] ?? null) !== 'Email atau password salah.') {
            throw new RuntimeException('Login failure message differs from the agreed API contract.');
        }
    }

    #[When('I log out and replay the old session cookie')]
    public function logoutOldCookie(): void
    {
        $this->requireClient();
        $stolenCookies = clone $this->cookies;
        $this->send('POST', 'auth/logout', []);
        $this->requireStatus(200);
        $stolenClient = $this->httpClient($stolenCookies);
        $this->lastResponse = $stolenClient->get('auth/me', ['headers' => ['Accept' => 'application/json']]);
    }

    #[When('I request the protected analysis endpoint')]
    public function requestProtectedAnalysis(): void
    {
        $this->send('GET', 'analysis-batches/999999/status');
    }

    #[When('I submit a CSV with missing required columns')]
    public function badCsv(): void
    {
        $this->upload("wrong,header\none,two\n");
    }

    #[When('I submit the valid feedback fixture')]
    public function validCsv(): void
    {
        $path = dirname(__DIR__, 4) . '/services/analysis/examples/reviews.csv';
        $csv = @file_get_contents($path);
        if ($csv === false) {
            throw new RuntimeException('Missing fixture: ' . $path);
        }
        $this->upload($csv);
    }

    #[Then('the batch eventually becomes :status')]
    public function batchEventually(string $status): void
    {
        $this->requireStatus(202);
        if ($this->batchId === null) {
            throw new RuntimeException('No accepted batch to poll.');
        }
        for ($n = 0; $n < 60; $n++) {
            $this->send('GET', 'analysis-batches/' . $this->batchId);
            $this->requireStatus(200);
            $this->batchData = $this->responseJson()['data'] ?? [];
            if (($this->batchData['status'] ?? null) !== 'Diproses') {
                if (($this->batchData['status'] ?? null) !== $status) {
                    throw new RuntimeException('Unexpected batch state: ' . json_encode($this->batchData));
                }
                return;
            }
            sleep(1);
        }
        throw new RuntimeException('Batch did not finish after 60 polling attempts. Is queue/model running?');
    }

    #[Then('Pending cases are linked to their source reviews')]
    public function linkedCases(): void
    {
        $cases = $this->batchData['cases'] ?? [];
        $reviews = $this->batchData['reviews'] ?? [];
        if (!$cases || !$reviews) {
            throw new RuntimeException('No persisted cases/reviews found: ' . json_encode($this->batchData));
        }
        $caseIds = array_map(static fn(array $c) => $c['case_id'], $cases);
        foreach ($cases as $case) {
            if (($case['status_validasi'] ?? null) !== 'Pending') {
                throw new RuntimeException('New case must remain Pending until validated.');
            }
            if (!array_filter($reviews, static fn(array $r) => ($r['case_id'] ?? null) === $case['case_id'])) {
                throw new RuntimeException('Case has no linked source reviews.');
            }
        }
        foreach ($reviews as $review) {
            if (!array_key_exists('analysis_result', $review) || $review['analysis_result'] === null) {
                throw new RuntimeException('Review analysis result is missing.');
            }
            if (($review['case_id'] ?? null) !== null && !in_array($review['case_id'], $caseIds, false)) {
                throw new RuntimeException('Orphan review/case relationship.');
            }
        }
        $this->savedIds = [
            'reviews' => array_column($reviews, 'review_id'),
            'cases' => array_column($cases, 'case_id'),
        ];
    }

    #[When('I upload the same CSV with the same idempotency key')]
    public function uploadAgain(): void
    {
        if ($this->lastCsv === null || $this->lastKey === null || $this->batchId === null) {
            throw new RuntimeException('No preceding valid batch available.');
        }
        $oldBatchId = $this->batchId;
        $this->upload($this->lastCsv, $this->lastKey);
        $this->requireStatus(202);
        if ($this->batchId !== $oldBatchId) {
            throw new RuntimeException('Duplicate upload created a second batch.');
        }
    }

    #[When('I validate the first newly generated case as Valid and edit the backlog')]
    public function validateNewCaseAndEdit(): void
    {
        $cases = $this->batchData['cases'] ?? [];
        if (!$cases) throw new RuntimeException('UC01 did not create cases');
        $caseId = (int) $cases[0]['case_id'];
        $this->send('GET', 'maintenance-cases/' . $caseId);
        $this->requireStatus(200);
        $sourceReviews = $this->responseJson()['data']['reviews'] ?? [];
        if (!$sourceReviews) throw new RuntimeException('UC02 case has no source reviews');
        $this->send('POST', 'maintenance-cases/' . $caseId . '/validate', ['keputusan' => 'Ya']);
        $this->requireStatus(200);
        $validated = $this->responseJson()['data'];
        if (($validated['status_validasi'] ?? '') !== 'Valid' || empty($validated['backlog_id']))
            throw new RuntimeException('UC02 did not create a Valid case/backlog');
        $this->sprint2BacklogId = (int) $validated['backlog_id'];
        $this->sprint2EditedSummary = 'BDD sprint2 persisted summary for backlog ' . $this->sprint2BacklogId;
        $this->send('PATCH', 'maintenance-backlog/' . $this->sprint2BacklogId,
            ['ringkasan_masalah' => $this->sprint2EditedSummary, 'priority_score' => 5.5]);
        $this->requireStatus(200);
    }

    #[Then('the sprint2 backlog persists with status :expected')]
    public function sprint2BacklogPersisted(string $expected): void
    {
        if ($this->sprint2BacklogId === null) throw new RuntimeException('No UC02 backlog');
        $this->send('GET', 'maintenance-backlog/' . $this->sprint2BacklogId);
        $this->requireStatus(200);
        $item = $this->responseJson()['data'];
        if (($item['status'] ?? '') !== $expected ||
            ($item['ringkasan_masalah'] ?? '') !== $this->sprint2EditedSummary)
            throw new RuntimeException('UC03 PATCH not persisted or status is incorrect');
    }

    #[When('I log out and log in as developer for sprint2')]
    public function switchToSprint2Developer(): void
    {
        $this->send('POST', 'auth/logout', []);
        $this->requireStatus(200);
        $this->login('developer');
    }

    #[When('I claim that sprint2 backlog')]
    public function claimSprint2Backlog(): void
    {
        if ($this->sprint2BacklogId === null) throw new RuntimeException('No backlog to claim');
        $this->send('POST', 'maintenance-backlogs/' . $this->sprint2BacklogId . '/claim', []);
        $this->requireStatus(200);
        $item = $this->responseJson()['data'];
        if (($item['status'] ?? '') !== 'Sedang Dikerjakan' || empty($item['assigned_to']['user_id']))
            throw new RuntimeException('UC04 claim did not persist');
    }

    #[Then('that sprint2 issue is assigned and awaiting GitHub push')]
    public function sprint2IssueAwaitingPush(): void
    {
        $this->send('GET', 'maintenance-backlogs/' . $this->sprint2BacklogId . '/push-status');
        $this->requireStatus(200);
        $item = $this->responseJson()['data'];
        if (($item['verified'] ?? true) !== false ||
            ($item['issue_status'] ?? '') !== 'Sedang Dikerjakan')
            throw new RuntimeException('Issue status falsely advanced before GitHub push');
    }

    #[Then('the persisted review and case identifiers remain unchanged')]
    public function persistentIds(): void
    {
        $this->send('GET', 'analysis-batches/' . $this->batchId);
        $this->requireStatus(200);
        $data = $this->responseJson()['data'];
        $current = [
            'reviews' => array_column($data['reviews'] ?? [], 'review_id'),
            'cases' => array_column($data['cases'] ?? [], 'case_id'),
        ];
        if ($current !== $this->savedIds) {
            throw new RuntimeException('Idempotent replay changed persisted identifiers.');
        }
    }

    // The original @http scenarios still exercise the running HTTP stack.
    // These @isolated scenarios reuse named Laravel feature-test contracts in
    // a separate PHP process, never the HTTP stack's database or credentials.
    private ?string $regressionClass = null;
    private ?string $regressionMethod = null;
    private int $regressionAssertions = 0;

    #[Given('the isolated regression :contract')]
    public function isolatedRegression(string $contract): void
    {
        if (!preg_match('/\A([A-Za-z][A-Za-z0-9]*Test)::(test_[A-Za-z0-9_]+)\z/', $contract, $parts)) {
            throw new RuntimeException('Invalid named feature-test contract.');
        }

        $root = dirname(__DIR__, 2);
        $file = $root . '/tests/Feature/' . $parts[1] . '.php';
        $source = is_file($file) ? file_get_contents($file) : false;

        if ($source === false || !preg_match('/\bfunction\s+' . preg_quote($parts[2], '/') . '\s*\(/', $source)) {
            throw new RuntimeException('Feature-test contract does not exist: ' . $contract);
        }

        $this->regressionClass = $parts[1];
        $this->regressionMethod = $parts[2];
        $this->regressionAssertions = 0;
    }

    /**
     * Use an argv array (not a shell string) on both Windows and Linux.
     * File-backed output avoids deadlocks on full stdout/stderr pipes.
     */
    private function regressionProcess(array $argv, array $env, string $root, string $log): void
    {
        $process = proc_open($argv, [
            0 => ['pipe', 'r'],
            1 => ['file', $log, 'w'],
            2 => ['file', $log . '.err', 'w'],
        ], $pipes, $root, $env, ['bypass_shell' => true]);

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start isolated PHP process.');
        }

        fclose($pipes[0]);
        $exit = proc_close($process);

        if ($exit !== 0) {
            $output = (string) @file_get_contents($log) . "\n" . (string) @file_get_contents($log . '.err');
            throw new RuntimeException('Isolated PHP process failed (exit ' . $exit . "):\n" . substr($output, -12000));
        }
    }

    #[When('I execute its Laravel feature test')]
    public function executeRegression(): void
    {
        if ($this->regressionClass === null || $this->regressionMethod === null) {
            throw new RuntimeException('No feature-test contract selected.');
        }

        $root = dirname(__DIR__, 2);
        $id = bin2hex(random_bytes(12));
        $env = getenv();
        if (!is_array($env)) {
            throw new RuntimeException('Process environment is unavailable.');
        }

        // Explicit overrides defeat inherited settings from the HTTP runner
        // and .env. The new config-cache path avoids any production cache.
        $overrides = [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
            'APP_LOCALE' => 'id',
            'APP_FALLBACK_LOCALE' => 'id',
            'APP_CONFIG_CACHE' => 'bootstrap/cache/bdd-regression-' . $id . '.php',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'DB_URL' => 'null',
            'DB_QUEUE_CONNECTION' => 'sqlite',
            'DB_CACHE_CONNECTION' => 'sqlite',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
            'SESSION_CONNECTION' => 'sqlite',
            'CACHE_STORE' => 'array',
            'MAIL_MAILER' => 'array',
            'BCRYPT_ROUNDS' => '4',
            'GITHUB_TOKEN' => 'null',
            'GITHUB_WEBHOOK_SECRET' => 'null',
            'GITHUB_API_URL' => 'https://api.github.test',
            'GITHUB_MOCK_ENABLED' => 'false',
            'ANALYSIS_SERVICE_URL' => 'http://127.0.0.1:1',
        ];
        // Avoid duplicate case-insensitive variable names on Windows.
        foreach (array_keys($env) as $key) {
            if (array_key_exists(strtoupper((string) $key), $overrides)) {
                unset($env[$key]);
            }
        }
        $env = array_merge($env, $overrides);

        $temp = tempnam(sys_get_temp_dir(), 'mg-bdd-');
        if ($temp === false) {
            throw new RuntimeException('Could not allocate test evidence file.');
        }

        $xml = $temp . '.xml';
        try {
            $guard = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== ':memory:'
    || config('database.connections.sqlite.url')
    || config('services.github.token')
    || config('services.github.webhook_secret')
    || config('queue.default') !== 'sync'
    || config('cache.default') !== 'array'
    || config('session.driver') !== 'array') {
    fwrite(STDERR, "Unsafe BDD regression configuration.\n");
    exit(1);
}
$db = Illuminate\Support\Facades\DB::connection();
if ($db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
    || $db->getDatabaseName() !== ':memory:') {
    fwrite(STDERR, "Actual test connection is not isolated SQLite.\n");
    exit(1);
}
PHP;
            $this->regressionProcess([PHP_BINARY, '-r', $guard], $env, $root, $temp);

            $filter = '/' . preg_quote('::' . $this->regressionMethod, '/') . '$/';
            $this->regressionProcess([
                PHP_BINARY, '-d', 'memory_limit=512M',
                'vendor/phpunit/phpunit/phpunit',
                '--configuration', 'phpunit.xml',
                '--do-not-cache-result',
                '--fail-on-risky', '--fail-on-warning', '--fail-on-incomplete', '--fail-on-skipped',
                '--filter', $filter,
                '--log-junit', $xml,
                'tests/Feature/' . $this->regressionClass . '.php',
            ], $env, $root, $temp);

            // A zero exit code alone is not a pass: require a matching, executed
            // test, at least one actual assertion and no failure/skip/error.
            $document = new DOMDocument();
            if (!is_file($xml) || !$document->load($xml, LIBXML_NONET)) {
                throw new RuntimeException('Missing or invalid PHPUnit JUnit evidence.');
            }
            $cases = $document->getElementsByTagName('testcase');
            if ($cases->length !== 1) {
                throw new RuntimeException('Expected exactly one named testcase, found ' . $cases->length);
            }

            $case = $cases->item(0);
            if ($case->getAttribute('name') !== $this->regressionMethod) {
                throw new RuntimeException('PHPUnit executed a different test contract.');
            }
            foreach (['failure', 'error', 'skipped'] as $status) {
                if ($case->getElementsByTagName($status)->length !== 0) {
                    throw new RuntimeException('Regression test contains ' . $status . ' evidence.');
                }
            }
            $this->regressionAssertions = (int) $case->getAttribute('assertions');
        } finally {
            foreach ([$temp, $temp . '.err', $xml, $root . '/' . $overrides['APP_CONFIG_CACHE']] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    #[Then('the regression passes with executed assertions and no skipped tests')]
    public function regressionPassed(): void
    {
        if ($this->regressionAssertions < 1) {
            throw new RuntimeException('No executed assertions were recorded; refusing to report PASS.');
        }
    }
}
