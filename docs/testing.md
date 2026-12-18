# Изолированный test rig

Зависимости устанавливаются отдельно командой `php8.4 /usr/local/bin/composer install`.
`make test-up` собирает runtime и запускает проект Compose `proxyma_test`.
Перед `make test-install` или `make test-all` выполните `make test-prepare` с Composer 2.11.2 PHAR в PATH.
Эта команда загружает зависимости четырёх вариантов установки и двух тестовых приложений
в отдельном контейнере с сетью. Подготовку повторяют после изменения lock-файлов.
Сами проверки работают внутри закрытой сети fixture, без портов PostgreSQL на хосте.
`make test-env` проверяет сеть, том, идентичность базы и доступность fixture до тестов.
`make test-file TEST_FILE=tests/Installation/RigIsolationTest.php` запускает один файл;
`make test-all` запускает все файлы, `make test-report` собирает JUnit и SHA HEAD в build.
`python3 -B scripts/test-rig-selftest.py` проверяет локальные отказы до подключения к Docker.
Отчёт содержит SHA исходного дерева и признак незакоммиченных изменений; после изменения
исходников или HEAD старый JUnit считается устаревшим и должен быть собран заново.

Независимые worker-процессы конкурентных тестов должны использовать отдельные соединения
PostgreSQL и явную очистку только после preflight. Общая rollback-транзакция скрывает
изменения от других процессов и не доказывает поведение блокировок.

Сертификат и ключ в `scripts/test-fixture-*.pem` предназначены только для локального
fixture; runner доверяет сертификату явно и проверяет имя `fixture`.

## CI

`.github/workflows/quality.yml` — граф джоб, обязательная проверка одна: `CI gate`.

1. `preflight` (быстрый вход): контракт CI (`scripts/ci-contract.py`: нет `schedule:`
   и ботов обновлений, actions закреплены SHA, checkout без credentials, есть
   `permissions:` и `concurrency`), `actionlint` и `zizmor` по `.github/`, `composer validate`,
   `composer audit --locked`, Pint, unit-тесты Python-скриптов и проверка бюджетов,
   выбора прокси и состояния транзакций без БД и провайдеров
   (`vendor/bin/pest --no-configuration --fail-on-empty-test-suite packages/core/tests/Unit/AdmissionContractsTest.php`).
2. Параллельно после него:
   - `static` — PHPStan, Rector, `packman gate`, `php-api`, `error-codes`, `config-schema`;
   - `tests` — весь не-docker набор (unit + группа `pg`) против сервиса PostgreSQL 17
     с покрытием pcov и порогами по путям из `tests/coverage-floors.json`
     (`scripts/coverage-floors.py`); порог ниже измерения больше чем на 2 пункта тоже
     падает — рост покрытия закрепляется тем же коммитом;
   - `migrations` — `scripts/migration-sql.php` выполняет миграции во временной схеме,
     Squawk проверяет реальный SQL, `tests/squawk-baseline.json` только уменьшается;
   - `rig` — изолированный стенд (квалификационный прогон, как раньше).
3. `ci-gate` падает, если любая джоба упала, отменена или пропущена.

Локально те же шаги: `composer test:coverage` (нужен pcov и PostgreSQL из `phpunit.xml`),
`php scripts/migration-sql.php build/migration-sql && python3 scripts/squawk-migrations.py
build/migration-sql`, `python3 -B -m unittest tests/Architecture/test_ci_scripts.py`.

`.github/workflows/deep-checks.yml` запускается только вручную (Actions → Deep checks →
Run workflow), без cron: после перехода репозитория в private минуты платные. GitHub
запускает вручную только workflow, уже лежащие в `main`, поэтому ветка, меняющая deep checks,
гоняет свою копию через `quality` с входом `deep-checks`:
`gh workflow run quality.yml --ref <ветка> -f deep-checks=all`.

- `mutation` — `pest --mutate` по профилям `tests/mutation-profiles.json`
  (`scripts/mutation-run.py`). Последовательно: `--parallel` даёт ложный счёт. Скрипт
  отклоняет прогон, где тесты красные без мутаций, класс не мутировался, мутантов меньше
  `min_mutants` или дочерний процесс упал, — иначе плагин показывает ложные 100%.
- `flaky` — группа `pg` N раз подряд на одном коммите (`scripts/flaky-repeat.py`, JUnit
  каждого прогона в артефакте); тест с разным исходом между прогонами валит отчёт.
- `compat` — весь не-docker набор на PHP 8.5 с выводом notice и `--fail-on-deprecation`:
  `composer.json` обещает PHP < 8.7.
- `audit` — адвайзори, abandoned и устаревшие прямые зависимости `composer.lock`.

Dependabot и Renovate не используются: обновление зависимостей — отдельный осознанный коммит.
