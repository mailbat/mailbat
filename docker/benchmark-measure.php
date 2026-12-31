<?php

/*
 * Measures Mailbat in the performance test environment (docker/benchmark.sh) and writes the results as a Markdown
 * table to docs/benchmarks. Run it through docker/benchmark.sh measure, after docker/benchmark.sh seed: it changes the
 * data (it imports subscribers and sends the benchmark broadcast), so seed again before the next measurement.
 *
 *   php docker/benchmark-measure.php [--repeat=5] [--import-rows=100000] [--send-window=120] [--only=pages]
 *
 * The worker and the scheduler are stopped, except while a step needs them.
 *
 * The steps, in this order (the read-only ones first):
 *   pages      the main pages of the interface, each loaded --repeat times after a first warm-up load
 *   send-due   campaigns:send-due with nothing new to do, --repeat times
 *   prune      mailbat:prune, which deletes the webhook log older than 30 days
 *   backup     mailbat:backup, with the size of the backup
 *   import     a CSV of --import-rows rows (a fifth of them already subscribed) through the queue worker
 *   broadcast  starting the benchmark broadcast, the first campaigns:send-due that queues it, and the sending speed
 *              of the worker into Mailpit over --send-window seconds, with the scheduler queueing the rest
 *
 * The artisan commands are timed in the app container, in a PHP process that boots the application the way artisan
 * does; their peak memory is that of the process.
 */

const PROJECT = 'mailbat-benchmark';
const BASE_URL = 'http://localhost:8000';
const PAGE_LIMIT_SECONDS = 1.0;

$options = getopt('', ['repeat:', 'import-rows:', 'send-window:', 'only:']);
$repeat = max(1, (int) ($options['repeat'] ?? 5));
$importRows = max(1, (int) ($options['import-rows'] ?? 100_000));
$sendWindow = max(10, (int) ($options['send-window'] ?? 120));
$onlySteps = isset($options['only']) ? explode(',', $options['only']) : null;
$projectRoot = dirname(__DIR__);
$environment = readEnvironmentFile("{$projectRoot}/docker/benchmark.env");

$database = new PDO(
    'mysql:host=127.0.0.1;port=33306;dbname='.$environment['DB_DATABASE'],
    $environment['DB_USERNAME'],
    $environment['DB_PASSWORD'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
);

$broadcast = $database->query("SELECT id, uuid, status FROM campaigns WHERE name = 'Benchmark broadcast'")->fetch();

if ($broadcast === false) {
    fail('The benchmark data is missing: run docker/benchmark.sh seed first.');
}

// Sending the broadcast changes the data, so the other steps can be measured again without a new seed.
if (runs('broadcast', $onlySteps) && $broadcast['status'] !== 'draft') {
    fail('The benchmark broadcast was already started: run docker/benchmark.sh seed first, or leave out the broadcast step with --only.');
}

$results = [
    'environment' => describeEnvironment($database, $projectRoot),
    'pages' => [],
    'commands' => [],
    'sending' => null,
    'slow_queries' => [],
];

compose(['stop', 'worker', 'scheduler']);
resetSlowLog($environment);

if (runs('pages', $onlySteps)) {
    step('Pages');
    $results['pages'] = measurePages($database, $environment, $repeat);
}

if (runs('send-due', $onlySteps)) {
    step('campaigns:send-due with nothing new to do');
    $runs = array_map(fn (): array => artisan('campaigns:send-due'), range(1, $repeat));
    $results['commands'][] = commandResult('campaigns:send-due, nothing new (median)', median($runs), 2.0, 128);
}

if (runs('prune', $onlySteps)) {
    step('mailbat:prune');
    $results['commands'][] = commandResult('mailbat:prune', artisan('mailbat:prune'), 60.0, 256);
}

if (runs('backup', $onlySteps)) {
    step('mailbat:backup');
    $backup = artisan('mailbat:backup', after: '$disk = Illuminate\\Support\\Facades\\Storage::disk("backups"); $latest = collect($disk->files())->sortByDesc(fn ($file) => $disk->lastModified($file))->first(); $extra = ["size" => $latest ? $disk->size($latest) : 0];');
    $results['commands'][] = commandResult('mailbat:backup', $backup, 300.0, 256, 'backup '.megabytes($backup['size'] ?? 0));
}

if (runs('import', $onlySteps)) {
    step("Import of {$importRows} rows");
    $results['commands'][] = measureImport($database, $importRows);
}

if (runs('broadcast', $onlySteps)) {
    step('Benchmark broadcast');
    [$startResult, $queueResult, $sending] = measureBroadcast($database, (int) $broadcast['id'], $sendWindow);
    $results['commands'][] = $startResult;
    $results['commands'][] = $queueResult;
    $results['sending'] = $sending;
}

$results['slow_queries'] = slowQueries($environment);

$report = renderReport($results, $repeat);
$reportPath = sprintf('%s/docs/benchmarks/%s-%sk.md', $projectRoot, date('Y-m-d-Hi'), intdiv($results['environment']['subscribers'], 1000));
@mkdir(dirname($reportPath), 0755, true);
file_put_contents($reportPath, $report);

echo PHP_EOL.$report.PHP_EOL.'Saved to '.$reportPath.PHP_EOL;

// ---------------------------------------------------------------------------------------------------------------

/**
 * The variables of an .env file (KEY=value lines; # starts a comment).
 *
 * @return array<string, string>
 */
function readEnvironmentFile(string $path): array
{
    $variables = [];

    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (preg_match('/^([A-Z0-9_]+)=(.*)$/', trim($line), $match)) {
            $variables[$match[1]] = trim($match[2], '"');
        }
    }

    return $variables;
}

function runs(string $step, ?array $onlySteps): bool
{
    return is_null($onlySteps) || in_array($step, $onlySteps, true);
}

function step(string $title): void
{
    fwrite(STDERR, "\n== {$title}\n");
}

function fail(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

/**
 * Run docker compose for the benchmark stack and return its output.
 *
 * @param  list<string>  $arguments
 */
function compose(array $arguments, ?string $input = null): string
{
    $root = dirname(__DIR__);
    $command = ['docker', 'compose', '-p', PROJECT, '-f', "{$root}/docker-compose.yml", '-f', "{$root}/docker-compose.benchmark.yml", ...$arguments];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);

    if (! is_null($input)) {
        fwrite($pipes[0], $input);
    }

    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    if (proc_close($process) !== 0) {
        fail('docker compose '.implode(' ', $arguments)." failed:\n{$errors}{$output}");
    }

    return $output;
}

/**
 * Run PHP code in the app container, in the booted application (like an artisan command), and return the JSON it
 * printed after "BENCH:".
 *
 * @return array<string, mixed>
 */
function inApp(string $code): array
{
    $script = "<?php\nrequire 'vendor/autoload.php';\n\$app = require 'bootstrap/app.php';\n"
        ."\$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();\n{$code}\n";
    $output = compose(['exec', '-T', 'app', 'php'], $script);

    if (! preg_match('/^BENCH:(.*)$/m', $output, $match)) {
        fail("The measurement in the container printed no result:\n{$output}");
    }

    return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Time an artisan command in the app container. The code in $after may set $extra, which is added to the result.
 *
 * @param  array<string, mixed>  $parameters
 * @return array{seconds: float, memory: int, exit: int, output: string}
 */
function artisan(string $command, array $parameters = [], string $after = ''): array
{
    $parameters = var_export($parameters, true);

    return inApp(<<<PHP
        memory_reset_peak_usage();
        \$extra = [];
        \$started = hrtime(true);
        \$exitCode = Illuminate\\Support\\Facades\\Artisan::call('{$command}', {$parameters});
        \$seconds = (hrtime(true) - \$started) / 1e9;
        \$memory = memory_get_peak_usage(true);
        \$output = trim(Illuminate\\Support\\Facades\\Artisan::output());
        {$after}
        echo 'BENCH:'.json_encode(['seconds' => \$seconds, 'memory' => \$memory, 'exit' => \$exitCode, 'output' => \$output, ...\$extra]).PHP_EOL;
        PHP);
}

/**
 * The run with the median time.
 *
 * @param  list<array{seconds: float}>  $runs
 * @return array{seconds: float}
 */
function median(array $runs): array
{
    usort($runs, fn (array $first, array $second): int => $first['seconds'] <=> $second['seconds']);

    return $runs[intdiv(count($runs), 2)];
}

/**
 * @param  array{seconds: float, memory: int, exit: int, output: string}  $run
 * @return array<string, mixed>
 */
function commandResult(string $name, array $run, float $limitSeconds, int $limitMegabytes, ?string $result = null): array
{
    $output = preg_replace(['/\s+/', '/\.{3,}/'], [' ', ''], strip_tags($run['output'] ?? ''));
    $output = mb_strlen($output) > 120 ? mb_substr($output, 0, 120).'…' : $output;

    return [
        'name' => $name,
        'seconds' => $run['seconds'],
        'memory' => $run['memory'],
        'result' => $result ?? ($run['exit'] === 0 ? trim(preg_replace('/^(INFO|DONE)\s*/', '', $output)) : "exit {$run['exit']}: {$output}"),
        'limit' => sprintf('%s s, %d MB', rtrim(rtrim(number_format($limitSeconds, 1, '.', ''), '0'), '.'), $limitMegabytes),
        'passed' => ($run['exit'] ?? 0) === 0 && $run['seconds'] <= $limitSeconds && $run['memory'] <= $limitMegabytes * 1024 * 1024,
    ];
}

/**
 * @return array<string, mixed>
 */
function describeEnvironment(PDO $database, string $projectRoot): array
{
    $count = fn (string $table): int => (int) $database->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    $commit = trim((string) shell_exec('git -C '.escapeshellarg($projectRoot).' rev-parse --short HEAD 2>/dev/null'));
    $isDirty = trim((string) shell_exec('git -C '.escapeshellarg($projectRoot).' status --porcelain 2>/dev/null')) !== '';

    return [
        'date' => date('Y-m-d H:i'),
        'commit' => $commit.($isDirty ? ' (with uncommitted changes)' : ''),
        'database' => 'MariaDB '.$database->query('SELECT VERSION()')->fetchColumn(),
        'subscribers' => $count('subscribers'),
        'memberships' => $count('mailing_list_subscriber'),
        'recipients' => $count('campaign_recipients'),
        'deliveries' => $count('campaign_deliveries'),
        'clicks' => $count('campaign_clicks'),
    ];
}

/**
 * Sign in as the admin and load every page: once to warm up, then $repeat times.
 *
 * @param  array<string, string>  $environment
 * @return list<array<string, mixed>>
 */
function measurePages(PDO $database, array $environment, int $repeat): array
{
    $cookieFile = tempnam(sys_get_temp_dir(), 'mailbat-benchmark');
    $request = function (string $path, ?array $form = null) use ($cookieFile): array {
        $curl = curl_init(BASE_URL.$path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $cookieFile,
            CURLOPT_COOKIEJAR => $cookieFile,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 120,
        ]);

        if (! is_null($form)) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($form));
        }

        $body = (string) curl_exec($curl);
        $result = ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'seconds' => curl_getinfo($curl, CURLINFO_TOTAL_TIME), 'body' => $body];
        unset($curl);

        return $result;
    };

    $loginPage = $request('/login');
    preg_match('/name="_token"\s+value="([^"]+)"/', $loginPage['body'], $token) || preg_match('/<meta name="csrf-token" content="([^"]+)"/', $loginPage['body'], $token);
    $request('/login', ['_token' => $token[1] ?? '', 'email' => 'admin@admin.com', 'password' => 'admin']);

    if ($request('/dashboard')['status'] !== 200) {
        fail('Could not sign in as admin@admin.com.');
    }

    $uuid = fn (string $sql): string => (string) $database->query($sql)->fetchColumn();
    $lastNewsletter = $uuid("SELECT uuid FROM campaigns WHERE name LIKE 'Newsletter #%' ORDER BY started_at DESC LIMIT 1");
    $welcomeSeries = $uuid("SELECT uuid FROM campaigns WHERE name = 'Welcome series'");
    $newsletterList = $uuid("SELECT uuid FROM mailing_lists WHERE name = 'Newsletter'");
    $webhook = $uuid('SELECT uuid FROM webhooks LIMIT 1');
    $subscriber = $uuid("SELECT uuid FROM subscribers WHERE status = 'subscribed' ORDER BY id LIMIT 1");

    $pages = [
        'Dashboard (default period)' => '/dashboard',
        'Dashboard, 90 days' => '/dashboard?days=90',
        'Subscribers' => '/subscribers',
        'Subscribers, search "kovacs"' => '/subscribers?search=kovacs',
        'Subscribers, bounced' => '/subscribers?status=bounced',
        'Subscribers, by email' => '/subscribers?sortBy=email&sortDirection=asc',
        'One subscriber' => "/subscribers/{$subscriber}/edit",
        'Lists' => '/lists',
        'Members of the newsletter list' => "/lists/{$newsletterList}/subscribers",
        'Segments' => '/segments',
        'Campaigns' => '/campaigns',
        'Welcome series (sequence)' => "/campaigns/{$welcomeSeries}",
        'Welcome series (statistics)' => "/campaigns/{$welcomeSeries}/stats",
        'Last newsletter (statistics)' => "/campaigns/{$lastNewsletter}/stats",
        'Webhook with its log' => "/webhooks/{$webhook}/edit",
    ];

    foreach ($database->query('SELECT name, uuid FROM segments ORDER BY id') as $segment) {
        $pages["Segment preview: {$segment['name']}"] = "/segments/{$segment['uuid']}/edit";
    }

    $results = [];

    foreach ($pages as $name => $path) {
        fwrite(STDERR, "  {$name}\n");
        $request($path);
        $times = [];
        $statuses = [];

        for ($run = 0; $run < $repeat; $run++) {
            $response = $request($path);
            $times[] = $response['seconds'];
            $statuses[] = $response['status'];
        }

        sort($times);
        $median = $times[intdiv(count($times), 2)];
        $isOk = array_unique($statuses) === [200];

        $results[] = [
            'name' => $name,
            'median' => $median,
            'max' => max($times),
            'status' => implode(', ', array_unique($statuses)),
            'passed' => $isOk && $median <= PAGE_LIMIT_SECONDS,
        ];
    }

    @unlink($cookieFile);

    return $results;
}

/**
 * Import a CSV the way the import page does: the file in the import folder, a queued ImportSubscribers job, and the
 * worker running it in its short runs. A fifth of the rows are subscribers already on the list (skipped).
 *
 * @return array<string, mixed>
 */
function measureImport(PDO $database, int $rowCount): array
{
    $existingEmails = $database->query('SELECT email FROM subscribers ORDER BY id LIMIT '.intdiv($rowCount, 5))->fetchAll(PDO::FETCH_COLUMN);
    $csv = "email,first_name,last_name,city\n";

    for ($row = 0; $row < $rowCount; $row++) {
        $email = $existingEmails[$row] ?? "imported.{$row}@example.net";
        $csv .= "{$email},Imported,Subscriber {$row},".(['Budapest', 'Szeged', 'Pécs'][$row % 3])."\n";
    }

    compose(['exec', '-T', 'app', 'sh', '-c', 'mkdir -p storage/app/private/subscriber-imports && cat > storage/app/private/subscriber-imports/benchmark.csv'], $csv);

    $import = inApp(<<<PHP
        \$import = App\\Models\\SubscriberImport::query()->forceCreate([
            'user_id' => App\\Models\\User::query()->where('email', 'admin@admin.com')->value('id'),
            'status' => App\\Enums\\SubscriberImportStatus::Queued,
            'file_name' => 'benchmark.csv',
            'file_path' => 'subscriber-imports/benchmark.csv',
            'delimiter' => ',',
            'columns' => [
                ['header' => 'email', 'target' => 'email'],
                ['header' => 'first_name', 'target' => 'first_name'],
                ['header' => 'last_name', 'target' => 'last_name'],
                ['header' => 'city', 'target' => 'attribute'],
            ],
            'mailing_list_ids' => [App\\Models\\MailingList::query()->where('name', 'Customers')->value('id')],
            'duplicate_strategy' => App\\Enums\\ImportDuplicateStrategy::Skip,
            'sends_confirmation' => false,
            'total_rows' => {$rowCount},
        ]);
        App\\Jobs\\ImportSubscribers::dispatch(\$import);
        echo 'BENCH:'.json_encode(['id' => \$import->id]).PHP_EOL;
        PHP);

    $started = microtime(true);
    compose(['start', 'worker']);
    $memorySamples = [];

    do {
        sleep(2);
        $state = $database->query("SELECT status, processed_rows, created_count, skipped_count, failed_count FROM subscriber_imports WHERE id = {$import['id']}")->fetch();
        $memorySamples[] = containerMemory('worker');
        fwrite(STDERR, "  {$state['processed_rows']} / {$rowCount} rows\r");
    } while (in_array($state['status'], ['queued', 'processing'], true) && microtime(true) - $started < 1800);

    $seconds = microtime(true) - $started;
    compose(['stop', 'worker']);
    fwrite(STDERR, PHP_EOL);

    return [
        'name' => "Import of {$rowCount} rows (queue worker)",
        'seconds' => $seconds,
        'memory' => max($memorySamples),
        'memory_note' => 'worker container',
        'result' => "{$state['status']}: {$state['created_count']} new, {$state['skipped_count']} skipped, {$state['failed_count']} failed",
        'limit' => '600 s',
        'passed' => $state['status'] === 'completed' && $seconds <= 600,
    ];
}

/**
 * Start the benchmark broadcast, queue it with campaigns:send-due, then let the worker send into Mailpit for a while.
 *
 * @return array{array<string, mixed>, array<string, mixed>, array<string, mixed>}
 */
function measureBroadcast(PDO $database, int $campaignId, int $sendWindow): array
{
    $start = inApp(<<<PHP
        memory_reset_peak_usage();
        \$started = hrtime(true);
        \$enrolled = App\\Models\\Campaign::query()->findOrFail({$campaignId})->start();
        echo 'BENCH:'.json_encode(['seconds' => (hrtime(true) - \$started) / 1e9, 'memory' => memory_get_peak_usage(true), 'exit' => 0, 'output' => "{\$enrolled} subscribers enrolled"]).PHP_EOL;
        PHP);
    $startResult = commandResult('Starting the benchmark broadcast', $start, 30.0, 128);

    $queue = artisan('campaigns:send-due');
    $queueResult = commandResult('campaigns:send-due queueing the broadcast (first run)', $queue, 30.0, 128);

    $sentCount = fn (): int => (int) $database->query("SELECT COUNT(*) FROM campaign_deliveries WHERE campaign_id = {$campaignId} AND status = 'sent'")->fetchColumn();
    $queuedJobs = fn (): int => (int) $database->query('SELECT COUNT(*) FROM jobs')->fetchColumn();

    // The scheduler queues the rest of the broadcast minute by minute, as on a server.
    compose(['start', 'worker', 'scheduler']);
    sleep(10);
    $sentBefore = $sentCount();
    $windowStarted = microtime(true);
    $workerMemory = [];
    $databaseMemory = [];

    while (microtime(true) - $windowStarted < $sendWindow) {
        sleep(5);
        $workerMemory[] = containerMemory('worker');
        $databaseMemory[] = containerMemory('db');
        fwrite(STDERR, '  '.($sentCount() - $sentBefore)." sent\r");
    }

    $sent = $sentCount() - $sentBefore;
    $minutes = (microtime(true) - $windowStarted) / 60;
    compose(['stop', 'worker', 'scheduler']);
    fwrite(STDERR, PHP_EOL);

    $perMinute = $sent / $minutes;
    $enrolled = (int) $database->query("SELECT COUNT(*) FROM campaign_recipients WHERE campaign_id = {$campaignId}")->fetchColumn();

    return [$startResult, $queueResult, [
        'per_minute' => $perMinute,
        'window' => $sendWindow,
        'sent' => $sent,
        'enrolled' => $enrolled,
        'left_in_queue' => $queuedJobs(),
        'minutes_for_all' => $perMinute > 0 ? $enrolled / $perMinute : null,
        'worker_memory' => max($workerMemory),
        'database_memory' => max($databaseMemory),
    ]];
}

/**
 * The memory a container of the stack uses now, in bytes.
 */
function containerMemory(string $service): int
{
    $output = trim((string) shell_exec('docker stats --no-stream --format "{{.MemUsage}}" '.escapeshellarg(PROJECT."-{$service}-1").' 2>/dev/null'));

    if (! preg_match('/^([\d.]+)\s*([KMG]i?B)/', $output, $match)) {
        return 0;
    }

    return (int) ($match[1] * ['KiB' => 1024, 'KB' => 1000, 'MiB' => 1048576, 'MB' => 1e6, 'GiB' => 1073741824, 'GB' => 1e9][$match[2]]);
}

/**
 * @param  array<string, string>  $environment
 */
function resetSlowLog(array $environment): void
{
    compose(['exec', '-T', 'db', 'mariadb', '-uroot', '-p'.$environment['MARIADB_ROOT_PASSWORD'], '-e',
        "SET GLOBAL slow_query_log = 0; TRUNCATE mysql.slow_log; SET GLOBAL log_output = 'TABLE', long_query_time = 0.2, slow_query_log = 1;"]);
}

/**
 * The slowest queries of the measurement, the same query (with other values) only once.
 *
 * @param  array<string, string>  $environment
 * @return list<array{seconds: float, rows: int, count: int, query: string}>
 */
function slowQueries(array $environment): array
{
    $output = compose(['exec', '-T', 'db', 'mariadb', '-uroot', '-p'.$environment['MARIADB_ROOT_PASSWORD'], '--batch', '--raw', '--skip-column-names', '-e',
        "SELECT TIME_TO_SEC(query_time), rows_examined, REPLACE(REPLACE(CONVERT(sql_text USING utf8mb4), '\\n', ' '), '\\t', ' ') FROM mysql.slow_log ORDER BY query_time DESC"]);
    $queries = [];

    foreach (array_filter(explode("\n", $output)) as $line) {
        [$seconds, $rows, $sql] = array_pad(explode("\t", $line, 3), 3, '');
        $shape = preg_replace(["/'[^']*'/", '/\b\d+\b/'], ['?', '?'], $sql);

        if (isset($queries[$shape])) {
            $queries[$shape]['count']++;

            continue;
        }

        $queries[$shape] = ['seconds' => (float) $seconds, 'rows' => (int) $rows, 'count' => 1, 'query' => $sql];
    }

    return array_slice(array_values($queries), 0, 15);
}

function megabytes(int|float $bytes): string
{
    return number_format($bytes / 1024 / 1024, 0).' MB';
}

function seconds(float $seconds): string
{
    return $seconds < 10 ? number_format($seconds, 2).' s' : number_format($seconds, 1).' s';
}

function cell(string $text): string
{
    return str_replace(['|', "\n"], ['\\|', ' '], $text);
}

/**
 * @param  array<string, mixed>  $results
 */
function renderReport(array $results, int $repeat): string
{
    $environment = $results['environment'];
    $mark = fn (bool $passed): string => $passed ? '✓' : '✗';
    $lines = [
        "# Mailbat benchmark, {$environment['date']}",
        '',
        'Measured with `docker/benchmark.sh measure` on the performance test stack: 1 CPU core shared by the web server, the queue worker, the scheduler and the database, 960 MB of memory between them.',
        '',
        '| | |',
        '| --- | --- |',
        "| Commit | {$environment['commit']} |",
        "| Database | {$environment['database']} |",
        '| Subscribers / list memberships | '.number_format($environment['subscribers']).' / '.number_format($environment['memberships']).' |',
        '| Campaign recipients / deliveries / clicks | '.number_format($environment['recipients']).' / '.number_format($environment['deliveries']).' / '.number_format($environment['clicks']).' |',
        '',
    ];

    if ($results['pages'] !== []) {
        $lines[] = "## Pages (median and slowest of {$repeat} loads, limit ".PAGE_LIMIT_SECONDS.' s)';
        $lines[] = '';
        $lines[] = '| Page | Median | Slowest | HTTP | |';
        $lines[] = '| --- | ---: | ---: | --- | --- |';

        foreach ($results['pages'] as $page) {
            $lines[] = '| '.cell($page['name']).' | '.seconds($page['median']).' | '.seconds($page['max'])." | {$page['status']} | {$mark($page['passed'])} |";
        }

        $lines[] = '';
    }

    if ($results['commands'] !== []) {
        $lines[] = '## Commands and background work';
        $lines[] = '';
        $lines[] = '| Measurement | Time | Peak memory | Result | Limit | |';
        $lines[] = '| --- | ---: | ---: | --- | --- | --- |';

        foreach ($results['commands'] as $command) {
            $memory = megabytes($command['memory']).(isset($command['memory_note']) ? " ({$command['memory_note']})" : '');
            $lines[] = '| '.cell($command['name']).' | '.seconds($command['seconds'])." | {$memory} | ".cell($command['result'])." | {$command['limit']} | {$mark($command['passed'])} |";
        }

        $lines[] = '';
    }

    if (! is_null($sending = $results['sending'])) {
        $lines[] = '## Sending speed (one queue worker, into Mailpit)';
        $lines[] = '';
        $lines[] = '| | |';
        $lines[] = '| --- | --- |';
        $lines[] = '| Emails per minute | '.number_format($sending['per_minute'], 0)." ({$sending['sent']} in {$sending['window']} s) |";
        $lines[] = '| The whole broadcast ('.number_format($sending['enrolled']).' recipients) at this speed | '.(is_null($sending['minutes_for_all']) ? '–' : number_format($sending['minutes_for_all'], 0).' minutes').' |';
        $lines[] = '| Peak memory of the worker / the database | '.megabytes($sending['worker_memory']).' / '.megabytes($sending['database_memory']).' |';
        $lines[] = '';
    }

    $lines[] = '## Slowest queries (over 0.2 s)';
    $lines[] = '';

    if ($results['slow_queries'] === []) {
        $lines[] = 'None.';
    } else {
        $lines[] = '| Time | Rows examined | Times | Query |';
        $lines[] = '| ---: | ---: | ---: | --- |';

        foreach ($results['slow_queries'] as $query) {
            $query['query'] = str_replace('`', '', $query['query']);
            $text = mb_strlen($query['query']) > 400 ? mb_substr($query['query'], 0, 400).'…' : $query['query'];
            $lines[] = '| '.seconds($query['seconds']).' | '.number_format($query['rows'])." | {$query['count']} | `".cell($text).'` |';
        }
    }

    return implode("\n", $lines)."\n";
}
