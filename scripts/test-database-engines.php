<?php

use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';

/**
 * Optional local compatibility harness. Requires an already-running Docker daemon
 * and cached official images. Never mounts host data or uses application DB config.
 */
$root = dirname(__DIR__);
$options = getopt('', ['engine:', 'filter:']);
$selection = $options['engine'] ?? 'all';
if (! is_string($selection) || ! in_array($selection, ['all', 'mysql', 'mariadb'], true)) {
    fwrite(STDERR, "Use --engine=all|mysql|mariadb.\n");
    exit(1);
}
$filter = $options['filter'] ?? null;
if ($filter !== null && (! is_string($filter) || strlen($filter) > 256)) {
    fwrite(STDERR, "Invalid test filter.\n");
    exit(1);
}

$daemon = new Process(['docker', 'info', '--format', '{{.ServerVersion}}']);
$daemon->setTimeout(15);
if ($daemon->run() !== 0) {
    fwrite(STDERR, "Docker must already be running; no services were started.\n");
    exit(1);
}

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGINT, SIGTERM] as $signal) {
        pcntl_signal($signal, static function (): never {
            throw new RuntimeException('interrupted');
        });
    }
}

$failed = false;
foreach (['mysql' => 'mysql:8.4', 'mariadb' => 'mariadb:11.4'] as $engine => $image) {
    if ($selection !== 'all' && $selection !== $engine) {
        continue;
    }
    $container = null;
    $stage = 'image_check';
    // Secrets are generated before subprocesses and transferred only as environment.
    $environment = [
        'MYSQL_DATABASE' => 'aspekt_test',
        'MYSQL_USER' => 'aspekt_test',
        'MYSQL_PASSWORD' => bin2hex(random_bytes(24)),
        'MYSQL_ROOT_PASSWORD' => bin2hex(random_bytes(24)),
    ];
    try {
        $cached = new Process(['docker', 'image', 'inspect', '--format', '{{.Id}}', $image]);
        $cached->setTimeout(15);
        if ($cached->run() !== 0) {
            throw new RuntimeException('required_image_not_cached');
        }
        $name = 'aspekt-migration-'.$engine.'-'.bin2hex(random_bytes(4));
        $command = [
            'docker', 'run', '-d', '--rm', '--pull=never', '--name', $name,
            '--label', 'aspekt.synthetic-migration-test=8a0f1d1a',
            '--memory=2g', '--cpus=2',
            '--tmpfs', '/var/lib/mysql:rw,size=1536m',
            '-p', '127.0.0.1::3306',
        ];
        foreach (array_keys($environment) as $key) {
            $command = [...$command, '--env', $key];
        }
        $start = new Process([...$command, $image], $root, $environment);
        $stage = 'container_start';
        $start->setTimeout(60);
        if ($start->run() !== 0) {
            throw new RuntimeException('container_start_failed');
        }
        $container = trim($start->getOutput());
        if (! preg_match('/^[a-f0-9]{64}$/D', $container)) {
            throw new RuntimeException('unexpected_container_identity');
        }
        $client = $engine === 'mysql' ? 'mysql' : 'mariadb';
        $probeCommand = 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec '.$client.' --user=root --batch --skip-column-names --execute="SELECT 1"';
        $ready = false;
        $stage = 'engine_readiness';
        for ($attempt = 0; $attempt < 90; $attempt++) {
            $probe = new Process(['docker', 'exec', $container, 'sh', '-c', $probeCommand]);
            $probe->setTimeout(10);
            if ($probe->run() === 0 && trim($probe->getOutput()) === '1') {
                $ready = true;
                break;
            }
            sleep(2);
        }
        if (! $ready) {
            throw new RuntimeException('engine_not_ready');
        }

        // Static, synthetic fixture identities. Credentials expand only inside
        // the owned container into client stdin; never into host process arguments.
        $setupScript = <<<'SH'
MYSQL_PWD="$MYSQL_ROOT_PASSWORD" __CLIENT__ --user=root --batch <<SQL
CREATE DATABASE aspekt_legacy_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'aspekt_test'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE, ALTER, REFERENCES, INDEX, CREATE, DROP ON \`aspekt\_test\`.* TO 'aspekt_test'@'%';
CREATE USER 'aspekt_legacy_reader'@'%' IDENTIFIED BY '${MYSQL_PASSWORD}';
CREATE USER 'aspekt_legacy_writer'@'%' IDENTIFIED BY '${MYSQL_PASSWORD}';
CREATE USER 'aspekt_legacy_routine_reader'@'%' IDENTIFIED BY '${MYSQL_PASSWORD}';
GRANT SELECT ON \`aspekt\_legacy\_test\`.* TO 'aspekt_legacy_reader'@'%';
GRANT ALL PRIVILEGES ON \`aspekt\_legacy\_test\`.* TO 'aspekt_legacy_writer'@'%';
GRANT SELECT ON \`aspekt\_legacy\_test\`.* TO 'aspekt_legacy_routine_reader'@'%';
SQL
SH;
        $setup = new Process(['docker', 'exec', $container, 'sh', '-c', str_replace('__CLIENT__', $client, $setupScript)]);
        $stage = 'fixture_principals';
        $setup->setTimeout(30);
        if ($setup->run() !== 0) {
            if (preg_match('/ERROR ([0-9]+) \(([A-Z0-9]+)\)/', $setup->getErrorOutput(), $diagnostic)) {
                fwrite(STDERR, $engine.': fixture setup SQL error '.$diagnostic[1].' ('.$diagnostic[2].").\n");
            }
            throw new RuntimeException('fixture_principals_failed');
        }
        $listener = new Process(['docker', 'port', $container, '3306/tcp']);
        $stage = 'listener_check';
        $listener->setTimeout(15);
        if ($listener->run() !== 0 || ! preg_match('/^127\.0\.0\.1:([0-9]+)$/D', trim($listener->getOutput()), $matches)) {
            throw new RuntimeException('unexpected_listener');
        }
        $port = $matches[1];
        $version = new Process(['docker', 'exec', $container, 'sh', '-c', str_replace('SELECT 1', 'SELECT VERSION()', $probeCommand)]);
        $stage = 'version_probe';
        $version->setTimeout(15);
        if ($version->run() !== 0) {
            throw new RuntimeException('version_probe_failed');
        }
        fwrite(STDOUT, $engine.' '.trim($version->getOutput()).': isolated loopback port '.$port."\n");

        $testEnvironment = [
            'CI' => 'true',
            'TEST_DB_CONNECTION' => $engine,
            'TEST_DB_PORT' => $port,
            'TEST_DB_PASSWORD' => $environment['MYSQL_PASSWORD'],
            'TEST_LEGACY_DB_CONNECTION' => $engine,
            'TEST_LEGACY_DB_HOST' => '127.0.0.1',
            'TEST_LEGACY_DB_PORT' => $port,
            'TEST_LEGACY_DB_DATABASE' => 'aspekt_legacy_test',
            'TEST_LEGACY_DB_USERNAME' => 'aspekt_legacy_reader',
            'TEST_LEGACY_DB_PASSWORD' => $environment['MYSQL_PASSWORD'],
            'TEST_LEGACY_DB_WRITER_USERNAME' => 'aspekt_legacy_writer',
            'TEST_LEGACY_DB_WRITER_PASSWORD' => $environment['MYSQL_PASSWORD'],
            // Visible-routine rejection is deliberately conservative. Provision
            // that hostile fixture only after all ordinary positive cases finish.
            'TEST_LEGACY_DB_ROUTINE_USERNAME' => false,
            'TEST_LEGACY_DB_ROUTINE_PASSWORD' => false,
        ];
        $testCommand = ['composer', '--working-dir='.$root, 'test'];
        if ($filter !== null) {
            $testCommand = [...$testCommand, '--', '--filter='.$filter];
        }
        $test = new Process($testCommand, $root, $testEnvironment);
        $stage = 'test_execution';
        $test->setTimeout(900);
        $status = $test->run(static function (string $type, string $buffer): void {
            fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
        });
        $failed = $failed || $status !== 0;
        fwrite(STDOUT, $engine.': test exit code '.$status."\n");

        $stage = 'routine_fixture';
        $routineScript = <<<'SH'
MYSQL_PWD="$MYSQL_ROOT_PASSWORD" __CLIENT__ --user=root --batch <<SQL
CREATE DATABASE aspekt_routine_privilege_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE PROCEDURE aspekt_routine_privilege_test.probe() SELECT 1;
GRANT EXECUTE ON PROCEDURE aspekt_routine_privilege_test.probe TO 'aspekt_legacy_routine_reader'@'%';
SQL
SH;
        $routineSetup = new Process(['docker', 'exec', $container, 'sh', '-c', str_replace('__CLIENT__', $client, $routineScript)]);
        $routineSetup->setTimeout(30);
        if ($routineSetup->run() !== 0) {
            throw new RuntimeException('routine_fixture_failed');
        }
        $routineEnvironment = array_replace($testEnvironment, [
            'TEST_LEGACY_DB_ROUTINE_USERNAME' => 'aspekt_legacy_routine_reader',
            'TEST_LEGACY_DB_ROUTINE_PASSWORD' => $environment['MYSQL_PASSWORD'],
        ]);
        // Always prove privilege rejection, even when ordinary checks are filtered.
        $routineTest = new Process([
            'composer', '--working-dir='.$root, 'test', '--',
            '--filter=SqlSessionLossAssuranceTest::test_source_principal_with_cross_schema_routine_execute_is_rejected_before_any_domain_read',
        ], $root, $routineEnvironment);
        $stage = 'routine_privilege_test';
        $routineTest->setTimeout(120);
        $routineStatus = $routineTest->run(static function (string $type, string $buffer): void {
            fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
        });
        $failed = $failed || $routineStatus !== 0;
        fwrite(STDOUT, $engine.': separate routine-privilege test exit code '.$routineStatus."\n");
    } catch (Throwable) {
        // Never dump process environments, setup SQL, credentials or DB exceptions.
        fwrite(STDERR, $engine.': isolated compatibility run failed at '.$stage."; no application database was used.\n");
        $failed = true;
    } finally {
        if ($container !== null && preg_match('/^[a-f0-9]{64}$/D', $container)) {
            $stop = new Process(['docker', 'stop', '--time', '10', $container]);
            $stop->setTimeout(40);
            try {
                if ($stop->run() !== 0) {
                    $failed = true;
                    fwrite(STDERR, $engine.": verify cleanup of the owned synthetic container.\n");
                } else {
                    fwrite(STDOUT, $engine.": owned temporary container stopped and removed.\n");
                }
            } catch (Throwable) {
                $failed = true;
                fwrite(STDERR, $engine.": cleanup interrupted; inspect the synthetic-test container label.\n");
            }
        }
    }
}
exit($failed ? 1 : 0);
