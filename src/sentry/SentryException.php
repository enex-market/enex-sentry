<?php

namespace enex\sentry;

use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Diag\FileExceptionHandlerLog;
use Sentry\State\Scope;
use Throwable;

use function Sentry\captureException;
use function Sentry\configureScope;
use function Sentry\init;
use function Sentry\withScope;

/**
 * Класс для логирования ошибок и отправки их в Sentry
 */
class SentryException extends FileExceptionHandlerLog
{
    /** @var int */
    protected int $level;
    private bool $sentryReady = false;
    private bool $sendingToSentry = false;
    private bool $sendDefaultPii = false;

    /**
     * Запись ошибки в лог и отправка в Sentry
     *
     * @param Throwable $exception
     * @param int|null $logType
     * @return void
     */
    public function write($exception, $logType): void
    {
        if ($logType !== null && !$this->shouldLogError($logType)) {
            return;
        }

        try {
            parent::write($exception, $logType);
        } finally {
            if ($exception instanceof Throwable) {
                $this->captureSafely($exception);
            }
        }
    }

    private function captureSafely(Throwable $exception): void
    {
        if (!$this->sentryReady || $this->sendingToSentry) {
            return;
        }

        $this->sendingToSentry = true;
        try {
            $this->sendToSentry($exception);
        } catch (Throwable) {
            // Ошибка Sentry не должна прерывать обработку исходной ошибки Bitrix.
        } finally {
            $this->sendingToSentry = false;
        }
    }

    /**
     * Определяет, нужно ли логировать ошибку по её типу
     *
     * @param int $logType
     * @return bool
     */
    protected function shouldLogError(int $logType): bool
    {
        return true;
    }

    /**
     * Инициализация обработчика
     *
     * @param array $options
     * @return void
     */
    public function initialize(array $options): void
    {
        $this->sentryReady = false;
        parent::initialize($options);

        try {
            $this->level = $this->getSettingsErrorLevel();
            $this->initSentry();
        } catch (Throwable) {
            $this->sentryReady = false;
            // Файловый лог уже инициализирован и доступен без Sentry.
        }
    }

    /**
     * Устанавливает пользователя Bitrix в контекст Sentry
     *
     * @return void
     */
    protected function setSentryUser(): void
    {
        global $USER;
        if (!is_object($USER) || !method_exists($USER, 'IsAuthorized') || !$USER->IsAuthorized()) {
            return;
        }

        configureScope(static function (Scope $scope) use ($USER): void {
            $scope->setUser([
                'id' => $USER->GetID(),
                'email' => $USER->GetEmail(),
                'username' => $USER->GetLogin(),
            ]);
        });
    }

    /**
     * Инициализация подключения к Sentry
     *
     * @return void
     */
    protected function initSentry(): void
    {
        $environment = $_ENV['SENTRY_ENVIRONMENT'] ?? getenv('SENTRY_ENVIRONMENT');
        if ($environment === false) {
            $environment = $_ENV['APP_ENV'] ?? getenv('APP_ENV');
        }

        $dsn = $_ENV['SENTRY_DSN'] ?? getenv('SENTRY_DSN');

        if (!$environment || !$dsn || $environment === 'local' || !function_exists('Sentry\init')) {
            return;
        }

        $this->sendDefaultPii = $this->readBooleanEnv('SENTRY_SEND_DEFAULT_PII', false);
        init([
            'dsn' => $dsn,
            'environment' => $environment,
            'error_types' => $this->level,
            'attach_stacktrace' => $this->readBooleanEnv('SENTRY_ATTACHSTACKTRACE', true),
            'send_default_pii' => $this->sendDefaultPii,
        ]);
        $this->sentryReady = true;
    }

    private function readBooleanEnv(string $name, bool $default): bool
    {
        $value = $_ENV[$name] ?? getenv($name);
        if ($value === false && !isset($_ENV[$name])) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /**
     * Отправка уведомления в Sentry
     *
     * @param Throwable $exception
     * @return void
     */
    protected function sendToSentry(Throwable $exception): void
    {
        if (!$this->sendDefaultPii) {
            captureException($exception);
            return;
        }

        withScope(function () use ($exception): void {
            $this->setSentryUser();
            captureException($exception);
        });
    }

    /**
     * Получить битовую маску отлавливаемых ошибок из конфига Битрикс
     *
     * @return int
     */
    protected function getSettingsErrorLevel(): int
    {
        $exceptionHandling = Configuration::getValue('exception_handling');
        $default = E_ERROR | E_WARNING | E_PARSE | E_CORE_ERROR | E_CORE_WARNING
            | E_COMPILE_ERROR | E_COMPILE_WARNING | E_USER_ERROR | E_USER_WARNING
            | E_STRICT | E_RECOVERABLE_ERROR;
        return $exceptionHandling['handled_errors_types'] ?? $default;
    }
}
