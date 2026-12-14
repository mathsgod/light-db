# Changelog

## v2.4.0 — 2026-12-14

### Added

- Added immutable computed model projections via `Query::withVirtualField()`, with optional filtering and ordering via the corresponding scalar SQL expression. Computed values are separate from mapped properties and available through `Model::getVirtualValue()`.
- Added `ScalarSqlExpression`, a bounded MySQL expression parser with a caller-supplied column allowlist and bound literals. Applications are responsible for authorizing the supplied column names.
- Added `Model::on($database)` for queries, lookups, and creation on an explicit database. Models loaded or created through it keep that database binding for subsequent saves and deletes.
- Added `Query::streamRows(...$columns)` for streaming selected columns as associative rows. It preserves filters, ordering, and pagination, and uses an unbuffered result on MySQL.
- Added MySQL benchmarks for single-record lookups and large CSV exports.

### Validation

- SQLite and MySQL passed 176 tests and 1,080 assertions each. PHPStan level 5 passed.
- GitHub Actions passed on PHP 8.3 through 8.6.

## v2.3.0 — 2026-11-09

### Added

- `Filter::expression(ValueExpression $expression, mixed $condition)` applies
  existing filter operators to SQL functions or other scalar expressions, for
  use in `where()` and custom filter callbacks. Expression parameters and filter
  values remain bound; wildcard escaping and invalid-operand checks match
  mapped-column filters.
- Share operator translation between Query's mapped fields and expression
  filters, retaining existing metadata checks and value conversion.

### Validation

- SQLite and MySQL: 172 tests, 1,064 assertions each, no skips.
- PHPStan level 5 passed.

## v2.2.1 — 2026-11-06

### Fixed

- Restore immediate `save()` / `delete()` inside `Database::transaction()`.
  Generated IDs/defaults and same-connection reads are available in the callback;
  Model, Query bulk, and raw PDO writes commit or roll back together.
- Revert the deferred-transaction regression introduced by `8b34f99` and shipped
  in v2.2.0. Keep v2.1/v2.2 query, projection, closure and LIKE improvements.
- Keep post-persistence hooks after the outer commit, and discard them on rollback.
  Previously accepted PHP Model state is not rewound by an outer rollback;
  discard/reload participating Models before retrying.

### Validation

- SQLite and MySQL: 129 tests, 988 assertions each, no skips.
- PHPStan level 5 passed.
- Application integration suite: 146 tests, 602 assertions, no skips.

## v2.2.0 — 2026-11-06

## Transaction behavior changes

`Database::transaction()` now queues Model writes and flushes them together
through one light-entity unit of work after the callback returns.

- `save()` and `delete()` inside the callback return `0`.
- New IDs/defaults become available after commit; queries in the callback do not
  see queued changes.
- Repeated writes to one Model use its final values and last operation.
- Saving then deleting a new Model cancels its insert.
- Callback errors discard queued writes; failed commits preserve edits for retry.
- Bulk Query writes are rejected inside a deferred Model transaction.
- Persistence hooks run after participating Models accept their committed state.
- Outside the callback, Model writes remain immediate.

Applications that use an inserted ID inside the transaction callback must adapt
before upgrading. See `docs/migration-v2.md` for the current contract.

## Validation

SQLite and MySQL: 125 tests and 955 assertions each, no skips. PHPStan level 5 passed.
Dependencies remain light-entity ^1.2 and its transitive light-linq ^1.2.

## v2.1.0 — 2026-11-06

- Require stable light-entity ^1.2, which supplies light-linq ^1.2 transitively.
  No development dependency alias is required.
- Accept translated closures in Model::Query(), Query::where() and single-selector
  Query::select(), preserving filters, pagination and Model materialization.
- Reuse light-linq 1.2 arithmetic, string, scalar, coalesce and conditional nodes.
- Use native LikeExpression for like/contains/startsWith/endsWith map filters,
  preserving escaping and applying mapped value conversion exactly once.
- Retain scalar/multi-column projections, cross-Model IN helpers and bound raw
  ordering introduced during the 2.1 release candidates.
- Add closure documentation and regression coverage.
