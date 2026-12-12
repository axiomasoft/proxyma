# Changelog

## 1.1.0

- Extended `CatalogQueries` with 7 additive query and batch lookup methods (`findProfileByKey`, `profilesForRoute`, `routesForEndpoint`, `routesForEndpoints`, `listActiveProfiles`, `listActiveRoutes`, `findEndpointsByIds`).
- Extended `DiagnosticsQueries` and `LazyDiagnosticsQueries` with transaction-safe `inspectRoutesHealth`.
- Added `Proxyma\Contracts\Execution\AttemptProofQueries` SPI and `DatabaseAttemptProofQueries` implementation (`isDispatchRefusedNotSent`, `hasAuthorizedAttempt`, `isPermitReservedUnclaimed`).

## Unreleased

- Migrated package onto `axiomasoft/packman` (`^0.1`) ecosystem foundation (`packman`, `packman-plugins`, `packman-panels`, `packman-schema`).
- Added immutable typed `ProxymaOptions`, `ProxymaCorePlugin`, `ProxymaSchemaSets`, `ProxymaPanelProvider`, `ProxymaDoctorCheck`, `ProxymaErrorCode`, and `ProxymaProblemDefinitions`.
- Regrouped `Proxyma\Contracts` into semantic domain subfolders with backward-compatible class aliases in `src/aliases.php`.
- Decomposed `ProxymaServiceProvider` into four focused registrars under `Proxyma\Laravel\Registrars`.
