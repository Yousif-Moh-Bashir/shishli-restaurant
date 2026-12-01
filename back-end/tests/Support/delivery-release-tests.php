<?php

// Guard before Laravel/PHPUnit can bootstrap or refresh any database.
$expected = ['APP_ENV' => 'testing', 'DB_HOST' => 'delivery-mysql-test',
    'DB_DATABASE' => 'shishli_delivery_release_test', 'DB_CONNECTION' => 'mysql', 'DB_USERNAME' => 'root'];
foreach ($expected as $key => $value) {
    if (getenv($key) !== $value) {
        throw new RuntimeException('Refusing non-isolated delivery test environment: '.$key);
    }
}
if (getenv('DB_URL') || is_file(dirname(__DIR__, 2).'/bootstrap/cache/config.php')) {
    throw new RuntimeException('Refusing connection URLs or cached application configuration.');
}
$pdo = new PDO('mysql:host=delivery-mysql-test;port=3306;dbname=shishli_delivery_release_test', 'root', getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (! str_starts_with((string) $pdo->query('SELECT VERSION()')->fetchColumn(), '8.4.')) {
    throw new RuntimeException('MySQL 8.4 is required.');
}
$pdo = null;
chdir(dirname(__DIR__, 2));
$suites = [
    'races' => ['tests/Feature/DeliveryExceptionsMysqlConcurrencyTest.php', 'tests/Feature/DriverAcceptanceConcurrencyTest.php'],
    'workflow' => ['--exclude-group=delivery-sqlite', 'tests/Feature/DeliveryExceptionsTest.php', 'tests/Feature/InternalDeliveryTest.php'],
    'sqlite' => ['--group=delivery-sqlite', 'tests/Feature/DeliveryExceptionsTest.php'],
];
$failed = false;
foreach ($suites as $suite => $arguments) {
    $environment = $suite === 'sqlite'
        ? array_replace(getenv(), ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => ''])
        : null;
    $command = [PHP_BINARY, 'vendor/bin/phpunit', '--no-progress', '--fail-on-empty-test-suite', '--fail-on-skipped',
        '--log-junit=/tmp/delivery-'.$suite.'-junit.xml', ...$arguments];
    $started = hrtime(true);
    file_put_contents('/tmp/delivery-suites-timing.txt', $suite.' started '.gmdate('c').PHP_EOL, FILE_APPEND);
    $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, $environment);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot launch isolated delivery tests.');
    }
    $exit = proc_close($process);
    $elapsed = (hrtime(true) - $started) / 1e9;
    file_put_contents('/tmp/delivery-suites-timing.txt', sprintf("%s %.3f seconds (exit %d)\n", $suite, $elapsed, $exit), FILE_APPEND);
    $failed = $failed || $exit !== 0;
}
exit($failed ? 1 : 0);
