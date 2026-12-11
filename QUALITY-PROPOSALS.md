# Предложения по качеству (не сделаны в ветке CI)

Находки при настройке CI (`ci/modern-gates-and-deep-checks`). Каждая — отдельная задача;
в ветке CI они не исправлялись, чтобы не смешивать цели.

## 1. `OutboundExecutor` покрыт на 66 %

`packages/core/src/Application/Execution/OutboundExecutor.php` — 489 из 737 строк при
общих 86 % по `core`. Это основной путь отправки (permit → claim → wire → completion);
непокрытые ветки — отложенные/неизвестные исходы, редиректы и очистка артефактов.
Предложение: точечные тесты на каждую ветку исхода (по образцу
`FiniteOutboundExecutorTest`), затем поднять порог `Application/Execution` в
`tests/coverage-floors.json` (сейчас 77,4 %).

## 2. 70 замечаний Squawk в выпущенных миграциях

`tests/squawk-baseline.json` фиксирует их и только уменьшается: индексы без
`CONCURRENTLY` (23), constraints и foreign keys без `NOT VALID` (25 + 7), unique
constraints (5), `DROP CONSTRAINT` (8), `NOT NULL` на существующих таблицах (2).
Для установки с нуля это безвредно, для апгрейда живой базы — долгие блокировки.
Предложение для новых миграций 1.x: `CREATE INDEX CONCURRENTLY` вне транзакции,
`ADD CONSTRAINT … NOT VALID` и отдельный `VALIDATE CONSTRAINT`, а `lock_timeout` /
`statement_timeout` задавать в `ProxymaMigration` на время прогона (тогда можно включить
правила `require-lock-timeout` / `require-statement-timeout` в `.squawk.toml`).

## 3. Packman: пустой контейнер `fields` при всех заблокированных полях

Filament 5.12 (security-фиксы «disabled fields can still persist state») больше не
дегидрирует disabled-поля; когда заблокированы все поля, пропадает весь `fields`, и
`Packman\Filament\Forms\BindingEditor::prepareSave()` отвечает «invalid patch» раньше
проверки прав. В Proxyma это нормализовано в `Proxyma\Filament\BindingEditor::save()`;
правильное место — сам `prepareSave()` в Packman (отсутствие `fields` = `[]`).

## 4. Мутационное тестирование: выжившие мутанты

Профили `tests/mutation-profiles.json` (deep checks) стартуют с порогов чуть ниже
измеренных: `finite-executor` 84 %, `egress-guard` 65 %, `webhook-verifier` 98 %.
Выжившие мутанты лежат в артефакте `mutation-*` (`mutate.log`). Предложение: добить их
тестами (в первую очередь `DraftOnlyPayloadGuard`) и поднимать `min_score`.

## 5. Диапазон PHP в `composer.json`

Пакеты обещают `php >=8.4 <8.7`, но `composer.lock` корня не ставится на PHP 8.6
(`openspout/openspout` 4.32 разрешает только до 8.5), а CI квалифицирует 8.4 и в deep
checks — 8.5. Предложение: либо сузить диапазон до `<8.6` до появления зависимостей с 8.6,
либо добавить 8.6 в матрицу `compat`, когда lock это позволит.

## 6. Abandoned dev-зависимость

`symplify/rule-doc-generator-contracts` (abandoned, без замены) приходит транзитивно из
`driftingly/rector-laravel`. `composer audit` в CI выводит её, но не падает. Снять, когда
`rector-laravel` откажется от пакета.

## 7. `composer.lock` и `PACKMAN_REF`

Lock на `main` был собран против другой ревизии Packman, чем `PACKMAN_REF` в CI
(отличались `reference` path-пакетов и их метаданные); в этой ветке lock пересобран
против `PACKMAN_REF`. Предложение: обновлять lock в том же коммите, что и `PACKMAN_REF`,
и проверять это в CI (`composer update --lock --dry-run` без изменений).

## 8. Дублирование в `rig`

Шаг `make quality` в джобе `rig` повторяет Pint и PHPStan, которые теперь идут в
`preflight` / `static`, внутри контейнера (~35 с). Оставлен, чтобы не ослаблять
квалификационный прогон; убрать можно, если стенд перестанет быть отдельным доказательством.
