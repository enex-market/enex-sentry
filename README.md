# BitrixCMS-Sentry

## Описание

Модуль для интеграции Bitrix CMS с Sentry. Позволяет отправлять PHP-ошибки и исключения из Bitrix напрямую в Sentry, а также вести локальный лог ошибок.

## Требования

- Composer
- PHP >= 8.0
- Bitrix Framework
- Sentry SDK `^4.5`

## Установка

```bash
composer require enex/sentry
```

## Настройка

### Подключение Composer и загрузка `.env`

Подключите Composer и загрузите `.env` до создания обработчика ошибок Bitrix. Используйте существующий ранний bootstrap приложения. Если такой точки входа нет, создайте файл `local/php_interface/sentry_bootstrap.php` и укажите его в `required_file`, как в примере ниже.

```php
<?php

$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';

if (is_file($root . '/.env')) {
    try {
        if (method_exists(\Dotenv\Dotenv::class, 'createImmutable')) {
            \Dotenv\Dotenv::createImmutable($root)->load(); // 4.x и 5.x
        } elseif (method_exists(\Dotenv\Dotenv::class, 'create')) {
            \Dotenv\Dotenv::create($root)->load(); // 3.x
        } else {
            (new \Dotenv\Dotenv($root))->load(); // 2.x
        }
    } catch (\Throwable) {
        error_log('Failed to load .env for Bitrix Sentry');
    }
}
```

### Переменные окружения

В проекте используются следующие переменные окружения:

| Переменная                | Описание                                                                                 | Пример значения                |
|---------------------------|----------------------------------------------------------------------------------------|-------------------------------|
| `SENTRY_ENVIRONMENT`      | Окружение событий Sentry. Значение `local` или пустая строка оставляют только запись в файл Bitrix. | `production`, `staging`, `local` |
| `APP_ENV`                 | Запасной вариант для существующих конфигураций. Используется, если `SENTRY_ENVIRONMENT` не задана. | `production`, `local` |
| `SENTRY_DSN`              | DSN проекта Sentry. При пустом значении обработчик пишет только в файл Bitrix.            | `https://<key>@sentry.io/<id>` |
| `SENTRY_ATTACHSTACKTRACE` | Значение параметра SDK `attach_stacktrace`. По умолчанию `true`.                          | `true`, `false`, `1`, `0` |
| `SENTRY_SEND_DEFAULT_PII` | Включает сбор персональных данных SDK и добавляет ID, email и логин авторизованного пользователя Bitrix к событию. По умолчанию `false`. | `true`, `false`, `1`, `0` |

Обработчик читает значения из `$_ENV`, затем из окружения процесса. Некорректные значения булевых параметров заменяются значениями по умолчанию.

### Настройка Bitrix

В файле `bitrix/.settings.php` в секции `[exception_handling][value][log]` укажите:

```php
'class_name' => '\\enex\\sentry\\SentryException'
```

Пример:

```php
'exception_handling' => [
    'value' => [
        'debug' => false,
        'handled_errors_types' => 4437, // пример маски Bitrix
        'exception_errors_types' => 4437,
        'ignore_silence' => true,
        'assertion_throws_exception' => true,
        'assertion_error_type' => 256,
        'log' => [
            'settings' => [
                'file' => 'bitrix/modules/error.log',
            ],
            'class_name' => '\\enex\\sentry\\SentryException',
            'required_file' => 'php_interface/sentry_bootstrap.php',
        ],
    ],
    'readonly' => false,
],
```

### Использование и особенности

- Класс `SentryException` наследует `Bitrix\Main\Diag\FileExceptionHandlerLog`. Запись в файл выполняется первой и доступна при сбое SDK.
- Обработчик принимает все типы, переданные Bitrix, включая `LOW_PRIORITY_ERROR`. Переопределение `shouldLogError(int $logType)` позволяет исключить выбранные типы из обоих каналов.
- Для параметра Sentry `error_types` обработчик берёт `handled_errors_types` из настроек Bitrix. Если настройка отсутствует, используется маска `7159`, которая включает следующие типы ошибок PHP.

```
E_ERROR             = 1
E_WARNING           = 2
E_PARSE             = 4
E_CORE_ERROR        = 16
E_CORE_WARNING      = 32
E_COMPILE_ERROR     = 64
E_COMPILE_WARNING   = 128
E_USER_ERROR        = 256
E_USER_WARNING      = 512
E_STRICT            = 2048
E_RECOVERABLE_ERROR = 4096
```

### Пример расширения фильтрации ошибок

```php
protected function shouldLogError(int $logType): bool
{
    return $logType !== \Bitrix\Main\Diag\ExceptionHandlerLog::LOW_PRIORITY_ERROR;
}
```

## Тесты

```bash
php tests/SentryExceptionTest.php
```

Для запуска нужен PHP 8.0 или новее. Тесты подменяют Bitrix и Sentry SDK, поэтому запускаются без Composer, установленного Bitrix и подключения к Sentry.

GitHub Actions проверяет синтаксис PHP-файлов и запускает тесты на PHP 8.0–8.5 при push и pull request.

## Лицензия

Apache License
