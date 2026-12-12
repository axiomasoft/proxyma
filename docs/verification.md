# Квалификация пакета 0.1

Все команды выполняются из корня Proxyma. Единственная authority-среда —
Compose project `proxyma_test`, PostgreSQL 17, marker `proxyma_test_v1`,
database/user `proxyma_test`, internal fixture network без published ports.
`make test-env` проверяет identity, TLS/CONNECT fixture и запрет public egress до
записи данных. Тесты используют случайные отдельные SQL schemas; concurrency
использует независимые PHP workers/PG sessions и barriers, а не одну rollback
transaction. PHP 8.4/Laravel 13/Filament 5 — заявленная первая комбинация;
точные установленные версии подтверждает installation suite. Тестовый PHP image
задаёт `memory_limit=512M`, в том числе для PHPStan parallel workers.

## Выполнение и доказательства

Для проверки Packman-интеграции на локальном PostgreSQL из `phpunit.xml`
(`127.0.0.1:54329`, строго `proxyma_test`) доступен отдельный native-прогон.
Он не заменяет Docker-квалификацию транспорта выше. Временные файлы можно
оставить внутри checkout:

```bash
mkdir -p build/tmp
export TMPDIR="$PWD/build/tmp" COMPOSER_PROCESS_TIMEOUT=1800
./bin/php84 python3 scripts/install-fixture.py prepare --native
PROXYMA_INSTALL_NATIVE=1 ./bin/php84 vendor/bin/pest tests/Installation
./bin/php84 composer test
./bin/php84 composer test:pg
./bin/php84 composer test:coverage
```

Installation suite проверяет четыре copied-install lanes (`core`, `filament`,
`core-lowest`, `filament-lowest`) и два consumer lanes (`minimal`, `custom`).
Миграции запускаются через `packman:schema:migrate --scope=central --database=pgsql`;
обычный `artisan migrate` не выбирает зарегистрированные schema sets.

```bash
make test-up                       # build/setup, отдельно от qualification
make test-prepare                  # установка зависимостей до отключения сети в тестах
make test-env
make test-file TEST_FILE=tests/Contract/PackageAcceptanceTest.php
make quality
make test-all                     # один полный прогон финального дерева
make test-report                  # только сбор доказательств, тесты не запускает
```

Исполнитель P8.2 запускает только целевой файл один раз и Pint изменённых PHP
файлов. `quality`, `test-all`, `test-report` исполняет кондуктор в checks.1.
После исправления затронутые evidence надо обновить; наличие теста или старого
зелёного отчёта не является выполненной проверкой. Нельзя переносить зелёный
результат на другой HEAD или fingerprint.

`scripts/test-rig.py` сохраняет каждый действительный запуск в
`build/junit/<HEAD>/<source fingerprint>/<test-path SHA256>.{xml,json,log}`.
Receipt содержит command (`vendor/bin/pest … --log-junit …`), container cwd `/work`,
host cwd, exit, UTC start, monotonic elapsed time, JUnit digest и runtime:
PHP/cURL/TLS/extensions, PostgreSQL version, immutable Docker image IDs и
composer.lock digest. Неуспешный запуск сохраняет output, но не успешный receipt.
Исходники проверяются до/после запуска; build artifacts не входят в fingerprint.
Запуски и collector удерживают общий host `flock` в `build/.rig.lock` до записи
receipts. Параллельный collector ждёт завершения suite и не читает XML между
его созданием и публикацией metadata; одновременно запущенные file/suite команды
не смешивают wire receipts. Неполный или упавший suite по-прежнему закрывает gate.

`scripts/acceptance-report.py` (также `make test-report`) собирает
`build/test-report.json`. Он требует весь текущий inventory PHP test files всех
трёх roots (`tests`, `packages/core/tests`, `packages/filament/tests`), исключая
dependency trees `vendor`/`node_modules` и `__pycache__`, на одном
HEAD/fingerprint/runtime. Пропущенные файлы и объявленные Pest cases, неизвестные
имена, duplicate class/name, mismatched source file, failure/error/skip/warning,
нулевые assertions, нечисловое время и stale JUnit digest закрывают gate.
Dataset labels остаются частью executed identity. Python collector regressions
исполняются внутри `PackageAcceptanceTest`, а не выдаются за PHP сценарии.

Матрица содержит invariant ID, смысл, provenance, exact source/test SHA256,
HEAD, actual JUnit class/name IDs, assertion counts, timing и пути raw reports.
`dirty_worktree=true` явно отмечает незакоммиченное дерево; fingerprint
идентифицирует проверенные исходники. После commit нужен новый прогон на новом SHA:
перепривязывать старый JUnit изменением metadata запрещено.

## Invariant → test → actual evidence

Нормативная машинная карта —
[`qualification-map.json`](../tests/Architecture/qualification-map.json).
В ней `sources` задаёт owning implementation, `tests` — behavioral cases.
Directories sources разворачиваются в точные digests при сборе. Actual executed
IDs находятся в `matrix[].executed_ids`, результаты — `cases[]`, окружение и
команды — `runs[]`. Карта сама по себе не утверждает green и не содержит
заготовленных «actual» чисел.

`inherited` означает сохранённый контракт поведения; `strengthened` — тот же
контракт с package-specific fencing и расширенным negative proof; `added` — новая
гарантия пакета. Это происхождение поведения, не утверждение побайтового копирования.
Метки и пути лежат в [`qualification-map.json`](../tests/Architecture/qualification-map.json);
исполняемые сценарии — в таблице ниже и в `matrix[].executed_ids`. JUnit пакета
не заменяет повтор сценариев в приложении-хосте.

| IDs | Проверяемое поведение | Owning tests |
| --- | --- | --- |
| P1.boundaries, P1.transactions | Dependency direction, one SQL connection, запрет I/O в transaction | DependencyBoundaryTest, TransactionCompositionTest |
| P2.catalog, P2.tenant | Revision/audit/replay/retirement, default deny, shared grants | CatalogCommandTest, CatalogSchemaTest, AdminAuditTest, TenantAuthorizationTest |
| P2.policy, P2.routing | Typed inheritance/null/empty, cache isolation, exact approved membership | SettingPatchTest, PolicyResolutionTest, PolicyCacheIsolationTest, RouteSelectionTest |
| audit.selection | Одинаковые <=12 SQL при 1/10/100 candidates | SelectionQueryBudgetTest |
| audit.provisioning | Materialization, shared-egress provisioning race, no late UPSERT | GcraReservationTest, AuthorityInterleavingTest, QuotaWindowTest |
| audit.cooldown | Pinned origin/egress, stale 429, retirement, нет global alternative heuristic | CooldownSnapshotTest, HealthProjectionTest, HealthCompletionTest |
| audit.metadata | Scope metadata не даёт route authority | TenantAuthorizationTest, RouteSelectionTest |
| audit.transport | Реальные HTTP/proxy/CONNECT/TLS/SOCKS5 и bounded response | PhysicalTransportTest, BoundedResponseTest |
| P3.fifo, P3.gcra | FIFO/cancel/lock-wait expiry; multi-scope debts, no subset spend | BoundedDemandTest, DemandFifoTest, MultiScopeReservationTest, GcraReservationTest |
| P3.quota | Last unit across scopes, midnight, lower limit, reserved/spent | QuotaWindowTest, QuotaBoundaryTest |
| P4.fencing, P4.locks | Credential/profile/owner interleavings, fresh SQL CAS, duplicate claim, finance rollback | ClaimSendFenceTest, SealedWireTest, AuthorityInterleavingTest |
| P4.recovery | SIGKILL phases, completion/reconcile, unknown retention, once-only release | RecoveryLifecycleTest, CompletionReconcileTest |
| P5.destination, P5.credentials | DNS/SSRF/pinning, rotation, encrypted secrets, trust/redaction | DestinationPolicyTest, RedirectPolicyTest, SecretRotationTest, TlsPolicyTest |
| P5.seal, P5.response | Post-commit one-use sealed capability, monotonic latestStart, bounded artifacts | SealedWireTest, DispatchDeadlineTest, BoundedResponseTest, ArtifactOwnershipTest |
| P5.executor | Bounded retry/redirect and technical policy precedence | ExecutorPolicyTest, RedirectPolicyTest |
| P6.health, P6.probes | Immutable facts, stale epochs/407, compound owner and ordinary-send interference | HealthProjectionTest, HealthCompletionTest, ProbeOwnershipTest, AuthorityInterleavingTest |
| P6.operations | Bounded diagnostics/dry-run/prune, secret-safe telemetry/reset | OperationsCommandTest, TelemetryRedactionTest |
| P7.extensions, P7.panels, P7.ui | Finite registry/freeze, mandatory limits, fixed tiers, after-commit, tenant/permission UI | ExtensionConformanceTest, PanelBindingTest, Filament tests |
| P8.install, P8.public | Copied offline consumers, locked/lowest, fresh/repeat migrations, public no-bypass | Installation tests, PackageAcceptanceTest |

`SelectionQueryBudgetTest` выводит actual SQL counts 1/10/100 в raw `.log`;
JUnit хранит elapsed и assertions. Это fixture query bound, не latency benchmark
и не production throughput claim. Wire fixture пишет sanitized receipts в
`build/p53-wire.jsonl`; runner копирует только прирост данного запуска в
соседний `.wire.jsonl` и сохраняет его digest в `runs[].fixture_receipts`.
Collector проверяет digest и isolated-loopback scope. Assertions сопоставляют body digest/Host/SNI и отсутствие
origin bytes при отказах. Исторический файл может накапливаться, поэтому actual
verdict берётся из текущего JUnit, а не из числа строк этого журнала.

## Read-only checkpoint P1–P7

P8.2 сверяет публичную цепочку `OutboundClient → OutboundExecutor → reserve →
ClaimSend → post-commit capability → PhysicalHttpTransport → completion` с
owning behavioral tests карты. В просмотренных участках dependency direction
сохраняется: UI вызывает core commands; Domain/Contracts не импортируют SQL,
consumer, Process/LLM или Filament. Независимые copied consumers проверяются P8.1.

Safety services обязательны: selector/extension может сузить выбор, но не выдать
permit; final claim повторяет owner/tenant/policy/catalog/budget fencing.
DNS/secret/CA preparation находится вне SQL transaction. Durable deadlines
проверяются свежим `clock_timestamp()`, локальное ожидание — monotonic clock.
Physical transport фиксирует peer/host verification, address pinning, fresh
connection, запрет redirect/retry и environment proxy overrides.

При отказе claim нет bytes и partial finance/network spend; после authorization
неизвестность сохраняет consumed quota и durable attempt. Receipt/reconcile и
поздние health projections не требуют живого owner, не откатывают debt и не
стирают stale failure fact. Эти выводы требуют зелёного actual matrix; static
checkpoint не подменяет tests и отдельное cross-provider review кондуктора.
Новый unresolved data/fence/secret finding блокирует acceptance.

## Границы квалификации и передача P8.3

Coverage gate обеспечивается через `composer test:coverage` (`min_coverage: 90` в
`packman.json`). Вне объёма остаются live crawling/load, paid API и утверждения
exactly-once HTTP delivery. Прогон пакета не доказывает populated upgrade
приложения, согласие его lock или удаление прежнего runtime.
Предложения optional safety-off, произвольных model/hooks, generic durable
outbox и внешней доставки событий для 0.1 отклонены; принятый контракт событий —
durable audit плюс best-effort after-commit observers.

`build/test-report.json` действителен только для того SHA и fingerprint, на которых
он собран; наличие файла не является квалификацией. Lower lanes с security
advisories не становятся рекомендованным production lock. Документация установки
различает закреплённую квалификацию и нижнюю границу совместимости, приёмку
пакета и выкладку в приложение.
