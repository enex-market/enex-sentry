<?php

use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Diag\FileExceptionHandlerLog;
use enex\sentry\SentryException;
use EnexSentryTests\BitrixUser;
use EnexSentryTests\Calls;
use Sentry\CurrentScope;
use Sentry\State\Scope;

require __DIR__ . '/fixtures.php';
require __DIR__ . '/../src/sentry/SentryException.php';

function resetTestState(): void
{
    foreach (['APP_ENV', 'SENTRY_ENVIRONMENT', 'SENTRY_DSN', 'SENTRY_ATTACHSTACKTRACE', 'SENTRY_SEND_DEFAULT_PII'] as $name) {
        unset($_ENV[$name]);
        putenv($name);
    }

    $_ENV['APP_ENV'] = 'production';
    $_ENV['SENTRY_DSN'] = 'https://test@sentry.example.com/1';
    unset($GLOBALS['USER']);

    Configuration::$exceptionHandling = [];
    CurrentScope::$value = new Scope();
    Calls::$entries = [];
    Calls::$onInit = null;
    Calls::$onCapture = null;
}

function expectSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . PHP_EOL
            . 'Expected: ' . var_export($expected, true) . PHP_EOL
            . 'Actual:   ' . var_export($actual, true));
    }
}

function expectCalls(array $expected): void
{
    expectSame($expected, array_column(Calls::$entries, 0), 'Unexpected call order');
}

$tests = [
    'Bitrix initializes and writes before Sentry' => static function (): void {
        Configuration::$exceptionHandling = ['handled_errors_types' => E_WARNING | E_ERROR];
        $options = ['file' => 'bitrix/modules/error.log'];
        $error = new RuntimeException('Application failure');
        $logType = FileExceptionHandlerLog::UNCAUGHT_EXCEPTION;
        $handler = new SentryException();
        $handler->initialize($options);
        $handler->write($error, $logType);

        expectSame([
            ['bitrix.initialize', $options],
            ['sentry.init', [
                'dsn' => $_ENV['SENTRY_DSN'],
                'environment' => $_ENV['APP_ENV'],
                'error_types' => E_WARNING | E_ERROR,
                'attach_stacktrace' => true,
                'send_default_pii' => false,
            ]],
            ['bitrix.write', $error, $logType],
            ['sentry.capture', $error, null],
        ], Calls::$entries, 'Both channels should receive the original exception');
    },
    'Disabled configurations only use the Bitrix log' => static function (): void {
        foreach ([
            ['APP_ENV', 'local'],
            ['APP_ENV', ''],
            ['SENTRY_ENVIRONMENT', 'local'],
            ['SENTRY_ENVIRONMENT', ''],
            ['SENTRY_DSN', ''],
        ] as [$name, $value]) {
            resetTestState();
            $_ENV[$name] = $value;
            \Sentry\init(['dsn' => 'https://external@sentry.example.com/2']);
            Calls::$entries = [];

            $handler = new SentryException();
            $handler->initialize([]);
            $handler->write(new RuntimeException('Application failure'), FileExceptionHandlerLog::UNCAUGHT_EXCEPTION);

            expectCalls(['bitrix.initialize', 'bitrix.write']);
        }
    },
    'Sentry environment takes precedence over the application environment' => static function (): void {
        $_ENV['APP_ENV'] = 'local';
        putenv('SENTRY_ENVIRONMENT=staging');

        (new SentryException())->initialize([]);

        expectCalls(['bitrix.initialize', 'sentry.init']);
        expectSame('staging', Calls::$entries[1][1]['environment'], 'Sentry environment should override APP_ENV');

        Calls::$entries = [];
        $_ENV['SENTRY_ENVIRONMENT'] = 'production';

        (new SentryException())->initialize([]);

        expectCalls(['bitrix.initialize', 'sentry.init']);
        expectSame('production', Calls::$entries[1][1]['environment'], '$_ENV should take precedence over getenv()');
    },
    'SDK initialization failure leaves Bitrix logging active' => static function (): void {
        $handler = new SentryException();
        $handler->initialize([]);
        Calls::$entries = [];
        Calls::$onInit = static function (): void {
            throw new Error('SDK initialization failed');
        };

        $handler->initialize([]);
        $handler->write(new RuntimeException('Application failure'), FileExceptionHandlerLog::UNCAUGHT_EXCEPTION);

        expectCalls(['bitrix.initialize', 'sentry.init', 'bitrix.write']);
    },
    'SDK capture failure leaves Bitrix logging active and allows a later capture' => static function (): void {
        $handler = new SentryException();
        $handler->initialize([]);
        Calls::$onCapture = static function (): void {
            throw new Error('Class "Sentry\\State\\Scope" not found');
        };

        $handler->write(new RuntimeException('First failure'), FileExceptionHandlerLog::UNCAUGHT_EXCEPTION);
        Calls::$onCapture = null;
        $handler->write(new RuntimeException('Second failure'), FileExceptionHandlerLog::UNCAUGHT_EXCEPTION);

        expectCalls(['bitrix.initialize', 'sentry.init', 'bitrix.write', 'sentry.capture', 'bitrix.write', 'sentry.capture']);
    },
    'SDK capture does not recursively send another event' => static function (): void {
        $handler = new SentryException();
        $handler->initialize([]);
        Calls::$onCapture = static function () use ($handler): void {
            Calls::$onCapture = null;
            $handler->write(new RuntimeException('SDK failure'), FileExceptionHandlerLog::LOW_PRIORITY_ERROR);
        };

        $handler->write(new RuntimeException('Application failure'), FileExceptionHandlerLog::UNCAUGHT_EXCEPTION);

        expectCalls(['bitrix.initialize', 'sentry.init', 'bitrix.write', 'sentry.capture', 'bitrix.write']);
    },
    'Process environment and explicit false values are respected' => static function (): void {
        unset($_ENV['APP_ENV'], $_ENV['SENTRY_DSN']);
        putenv('APP_ENV=staging');
        putenv('SENTRY_DSN=https://test@sentry.example.com/1');
        putenv('SENTRY_ATTACHSTACKTRACE=0');
        putenv('SENTRY_SEND_DEFAULT_PII=1');
        $_ENV['SENTRY_SEND_DEFAULT_PII'] = 'false';
        $GLOBALS['USER'] = new BitrixUser();

        $handler = new SentryException();
        $handler->initialize([]);
        $handler->write(new RuntimeException('Application failure'), FileExceptionHandlerLog::UNCAUGHT_EXCEPTION);

        expectSame([
            'dsn' => 'https://test@sentry.example.com/1',
            'environment' => 'staging',
            'error_types' => 7159,
            'attach_stacktrace' => false,
            'send_default_pii' => false,
        ], Calls::$entries[1][1], 'Unexpected SDK options');
        expectSame(null, Calls::$entries[3][2], 'Bitrix user data must be omitted');
    },
    'Invalid boolean settings fall back to defaults' => static function (): void {
        $_ENV['SENTRY_ATTACHSTACKTRACE'] = 'invalid';
        $_ENV['SENTRY_SEND_DEFAULT_PII'] = 'invalid';

        (new SentryException())->initialize([]);

        expectSame(true, Calls::$entries[1][1]['attach_stacktrace'], 'Unexpected stack trace default');
        expectSame(false, Calls::$entries[1][1]['send_default_pii'], 'Unexpected user data default');
    },
    'Opted-in user data is scoped to the current event' => static function (): void {
        $_ENV['SENTRY_SEND_DEFAULT_PII'] = 'true';
        $handler = new SentryException();
        $handler->initialize([]);

        $GLOBALS['USER'] = new BitrixUser();
        $handler->write(new RuntimeException('Authorized request'), FileExceptionHandlerLog::UNCAUGHT_EXCEPTION);
        $GLOBALS['USER'] = new BitrixUser(false);
        $handler->write(new RuntimeException('Anonymous request'), FileExceptionHandlerLog::UNCAUGHT_EXCEPTION);

        expectSame(true, Calls::$entries[1][1]['send_default_pii'], 'SDK opt-in flag should be enabled');
        expectSame([
            'id' => '42',
            'email' => 'test@example.com',
            'username' => 'test-user',
        ], Calls::$entries[3][2], 'Authorized user data should be present');
        expectSame(null, Calls::$entries[5][2], 'Anonymous event must not inherit user data');
        expectSame(null, CurrentScope::$value->user, 'User data must not modify the global scope');
    },
    'Default handler keeps low-priority and null log types' => static function (): void {
        $handler = new SentryException();
        $handler->initialize([]);
        $error = new RuntimeException('Application failure');

        $handler->write($error, FileExceptionHandlerLog::LOW_PRIORITY_ERROR);
        $handler->write($error, null);

        expectCalls(['bitrix.initialize', 'sentry.init', 'bitrix.write', 'sentry.capture', 'bitrix.write', 'sentry.capture']);
        expectSame(FileExceptionHandlerLog::LOW_PRIORITY_ERROR, Calls::$entries[2][2], 'Original log type must be kept');
        expectSame(null, Calls::$entries[4][2], 'Null log type must be kept');
    },
    'A typed custom filter applies to both channels' => static function (): void {
        $handler = new class extends SentryException {
            protected function shouldLogError(int $logType): bool
            {
                return $logType !== FileExceptionHandlerLog::LOW_PRIORITY_ERROR;
            }
        };
        $handler->initialize([]);
        $handler->write(new RuntimeException('Filtered failure'), FileExceptionHandlerLog::LOW_PRIORITY_ERROR);
        $handler->write(new RuntimeException('Application failure'), FileExceptionHandlerLog::UNCAUGHT_EXCEPTION);

        expectCalls(['bitrix.initialize', 'sentry.init', 'bitrix.write', 'sentry.capture']);
    },
];

$failures = 0;
foreach ($tests as $name => $test) {
    resetTestState();
    try {
        $test();
        fwrite(STDOUT, "PASS $name\n");
    } catch (Throwable $error) {
        ++$failures;
        fwrite(STDERR, "FAIL $name\n$error\n");
    }
}

fprintf(STDOUT, "%d tests, %d failures\n", count($tests), $failures);
exit($failures === 0 ? 0 : 1);
