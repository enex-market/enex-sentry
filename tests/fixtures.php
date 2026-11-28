<?php

namespace EnexSentryTests {
    final class Calls
    {
        public static array $entries = [];
        public static ?\Closure $onInit = null;
        public static ?\Closure $onCapture = null;
    }

    final class BitrixUser
    {
        public function __construct(private bool $authorized = true)
        {
        }

        public function IsAuthorized(): bool
        {
            return $this->authorized;
        }

        public function GetID(): string
        {
            return '42';
        }

        public function GetEmail(): string
        {
            return 'test@example.com';
        }

        public function GetLogin(): string
        {
            return 'test-user';
        }
    }
}

namespace Bitrix\Main\Config {
    final class Configuration
    {
        public static array $exceptionHandling = [];

        public static function getValue($name)
        {
            return $name === 'exception_handling' ? self::$exceptionHandling : null;
        }
    }
}

namespace Bitrix\Main\Diag {
    use EnexSentryTests\Calls;

    class FileExceptionHandlerLog
    {
        public const LOW_PRIORITY_ERROR = 1;
        public const UNCAUGHT_EXCEPTION = 2;

        public function initialize(array $options)
        {
            Calls::$entries[] = ['bitrix.initialize', $options];
        }

        public function write($exception, $logType)
        {
            Calls::$entries[] = ['bitrix.write', $exception, $logType];
        }
    }
}

namespace Sentry\State {
    final class Scope
    {
        public ?array $user = null;

        public function setUser(array $user): void
        {
            $this->user = $user;
        }
    }
}

namespace Sentry {
    use EnexSentryTests\Calls;
    use Sentry\State\Scope;

    final class CurrentScope
    {
        public static Scope $value;
    }

    function init(array $options): void
    {
        Calls::$entries[] = ['sentry.init', $options];
        Calls::$onInit?->__invoke();
    }

    function configureScope(callable $callback): void
    {
        $callback(CurrentScope::$value);
    }

    function withScope(callable $callback): void
    {
        $previous = CurrentScope::$value;
        CurrentScope::$value = clone $previous;
        try {
            $callback(CurrentScope::$value);
        } finally {
            CurrentScope::$value = $previous;
        }
    }

    function captureException(\Throwable $exception): void
    {
        Calls::$entries[] = ['sentry.capture', $exception, CurrentScope::$value->user];
        Calls::$onCapture?->__invoke();
    }
}
