<?php

declare(strict_types=1);

namespace Light\Db;

use Light\Entity\{DbSet, EntityMapping, SqlQueryProvider};
use Light\Entity\Sql\{NotExpression, RawSqlValueExpression, SqlQueryCompiler};
use Light\Db\Internal\FilterBuilder;
use Light\Linq\{Enumerable, Expr, IEnumerable};
use Light\Linq\Expressions\ValueExpression;

/** @template T of Model @implements \IteratorAggregate<int,T> */
final class Query implements \IteratorAggregate, \Countable
{
    private DbSet $set;
    // Bulk writes and aggregates use the entity set. Model reads can compose on named projections.
    private ?DbSet $projectionSource;
    /** @var (\Closure(ValueExpression, \Light\Linq\Expressions\ProjectionExpression): ValueExpression)|null */
    private readonly ?\Closure $resolveProjectionAliases;
    /** @var list<ValueExpression> */
    private array $projectionFilters = [];
    /** @var list<array{ValueExpression, bool}> */
    private array $projectionOrder = [];
    private EntityMapping $mapping;
    private ?int $limit = null;
    private int $offset = 0;
    private bool $ordered = false;
    private bool $readOnly = false;
    private ?array $ignoredFilters = [];
    /** @var array<string, array{ValueExpression, bool, bool, ?callable}> */
    private array $virtualFields = [];

    /** @return self<T> */
    public function withVirtualField(
        string $name,
        ValueExpression $expression,
        bool $filterable = true,
        bool $sortable = true,
        ?callable $convertFilterOperand = null,
    ): self {
        if (!preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name)
            || in_array(strtolower($name), array_map('strtolower', $this->mapping->properties), true)) {
            throw new \InvalidArgumentException('Invalid or conflicting computed field alias.');
        }
        $copy = clone $this;
        if (isset($this->virtualFields[$name])) {
            // Existing conditions can still refer to the previous formula.
            $copy->projectionSource = null;
        }
        $copy->virtualFields[$name] = [$expression, $filterable, $sortable, $convertFilterOperand];
        return $copy;
    }

    private function modelRows(): \Light\Linq\Queryable
    {
        $members = [];
        foreach ($this->mapping->properties as $name) {
            $members[$name] = Expr::field($name);
        }
        foreach ($this->virtualFields as $name => [$expression]) {
            $members[$name] = $expression;
        }
        $projection = Expr::projection($members);
        if ($this->projectionSource === null) {
            return $this->page()->select($projection);
        }

        $rows = $this->projectionSource->select($projection);
        foreach ($this->projectionFilters as $predicate) {
            $rows = $rows->where($predicate);
        }
        foreach ($this->projectionOrder as $index => [$value, $descending]) {
            $rows = $index === 0
                ? ($descending ? $rows->orderByDescending($value) : $rows->orderBy($value))
                : ($descending ? $rows->thenByDescending($value) : $rows->thenBy($value));
        }
        if ($this->offset > 0) {
            $rows = $rows->skip($this->offset);
        }
        return $this->limit === null ? $rows : $rows->take($this->limit);
    }

    /** @return T */
    private function hydrateVirtualRow(array $row): Model
    {
        /** @var T $model */
        $model = $this->mapping->hydrate($row);
        $model->attachVirtualValues(array_intersect_key($row, $this->virtualFields));
        return $this->attach($model);
    }

    /** @param class-string<T> $class */
    public function __construct(private readonly Database $database, private readonly string $class)
    {
        $this->mapping = $database->metadata($class);
        $this->set = $database->set($class);
        $resolver = SqlQueryCompiler::class . '::resolveProjectionAliases';
        // The method is optional when running with a pre-1.5 light-entity.
        $this->resolveProjectionAliases = $this->optionalAliasResolver($resolver);
        $this->projectionSource = $this->resolveProjectionAliases === null ? null : $this->set;
    }

    /** @return (\Closure(ValueExpression, \Light\Linq\Expressions\ProjectionExpression): ValueExpression)|null */
    private function optionalAliasResolver(string $resolver): ?\Closure
    {
        if (!is_callable($resolver)) {
            return null;
        }
        /** @var \Closure(ValueExpression, \Light\Linq\Expressions\ProjectionExpression): ValueExpression $callback */
        $callback = \Closure::fromCallable($resolver);
        return $callback;
    }

    /** Skip Model snapshots and prohibit persistence through this query and its results. @return self<T> */
    public function asReadOnly(): self
    {
        $copy = clone $this; $copy->readOnly = true; return $copy;
    }

    /** Disable all global query filters, or only the supplied names. @return self<T> */
    public function ignoreQueryFilters(?array $names = null): self
    {
        $copy = clone $this;
        $copy->set = $this->set->ignoreQueryFilters($names);
        $copy->projectionSource = $this->projectionSource?->ignoreQueryFilters($names);
        $copy->ignoredFilters = $names === null || $this->ignoredFilters === null ? null : array_values(array_unique([...$this->ignoredFilters, ...$names]));
        return $copy;
    }

    public function getClassName(): string { return $this->class; }
    /** @return self<T> */
    public function where(ValueExpression|array|\Closure $condition): self
    {
        $copy = clone $this;
        if (is_array($condition) && $this->projectionSource !== null && $this->resolveProjectionAliases !== null && $this->virtualFields !== []) {
            $predicate = $this->expression($condition, useAliases: true);
            $copy->projectionFilters[] = $this->mapping->convertPredicate($predicate);
            $members = array_map(static fn (array $field): ValueExpression => $field[0], $this->virtualFields);
            $copy->set = $this->set->where(($this->resolveProjectionAliases)($predicate, Expr::projection($members)));
        } else {
            $predicate = is_array($condition) ? $this->expression($condition) : $condition;
            $copy->set = $this->set->where($predicate);
            $copy->projectionSource = $this->projectionSource?->where($predicate);
        }
        return $copy;
    }
    /** @return self<T> */
    public function whereRaw(string $sql, array $parameters = []): self
    {
        $copy = clone $this; $copy->set = $this->set->whereRaw($sql, $parameters);
        $copy->projectionSource = $this->projectionSource?->whereRaw($sql, $parameters);
        return $copy;
    }

    /** @return self<T> */
    public function whereIn(string $field, array|\Light\Linq\IQueryable $values): self
    {
        if (is_array($values)) { return $this->where([$field => ['in' => $values]]); }
        $copy = clone $this;
        $copy->set = $this->set->whereIn($this->field($field), $values);
        $copy->projectionSource = $this->projectionSource?->whereIn($this->field($field), $values);
        return $copy;
    }

    /** @return self<T> */
    public function whereNotIn(string $field, array|\Light\Linq\IQueryable $values): self
    {
        if (is_array($values)) { return $this->where([$field => ['notIn' => $values]]); }
        $copy = clone $this;
        $copy->set = $this->set->whereNotIn($this->field($field), $values);
        $copy->projectionSource = $this->projectionSource?->whereNotIn($this->field($field), $values);
        return $copy;
    }

    /** @return self<T> */
    public function filters(?array $filters): self
    {
        $query = $this;
        if ($filters !== null && array_is_list($filters)) {
            foreach ($filters as $group) {
                if (!is_array($group)) { throw new \InvalidArgumentException('Filter lists require condition maps.'); }
                $query = $query->filters($group);
            }
            return $query;
        }
        foreach ($filters ?? [] as $name => $value) {
            $callback = $this->class::registered('filter', (string)$name);
            if ($callback === null) { $query = $query->where([$name=>$value]); continue; }
            $result = $callback($value, $query);
            $query = match (true) {
                $result instanceof self => $query->checkCustomQuery($result),
                $result instanceof ValueExpression || is_array($result) => $query->where($result),
                default => throw new \LogicException('Registered filters must return a Query, expression or condition map.'),
            };
        }
        return $query;
    }

    private function checkCustomQuery(self $query): self
    {
        if ($query->database !== $this->database || $query->class !== $this->class) {
            throw new \LogicException('A registered callback must return a query for the same Model and Database.');
        }
        if ($this->ignoredFilters === null || $this->ignoredFilters !== []) { $query = $query->ignoreQueryFilters($this->ignoredFilters); }
        if ($this->virtualFields !== []) {
            $query = clone $query;
            $query->virtualFields += $this->virtualFields;
        }
        return $this->readOnly ? $query->asReadOnly() : $query;
    }

    /** @return self<T> */
    public function orderBy(string|ValueExpression $field, bool $descending = false): self
    {
        $value = is_string($field)
            ? (($this->virtualFields[$field][2] ?? false) ? $this->virtualFields[$field][0] : $this->field($field))
            : $field;
        $copy = clone $this;
        $copy->set = $this->ordered
            ? ($descending ? $this->set->thenByDescending($value) : $this->set->thenBy($value))
            : ($descending ? $this->set->orderByDescending($value) : $this->set->orderBy($value));
        if ($this->projectionSource !== null) {
            $copy->projectionOrder[] = [is_string($field) ? Expr::field($field) : $value, $descending];
        }
        $copy->ordered = true;
        return $copy;
    }

    /** @return self<T> */
    public function orderByRaw(string $sql, array $parameters = [], bool $descending = false): self
    {
        $copy = clone $this;
        $copy->set = $this->ordered
            ? $this->set->thenByRaw($sql, $parameters, $descending)
            : $this->set->orderByRaw($sql, $parameters, $descending);
        if ($this->projectionSource !== null) {
            $copy->projectionOrder[] = [new RawSqlValueExpression($sql, $parameters), $descending];
        }
        $copy->ordered = true;
        return $copy;
    }
    /** @return self<T> */
    public function order(string|array $order): self
    {
        $query = $this;
        foreach (is_array($order) ? $order : explode(',', $order) as $name => $direction) {
            $spec = is_string($name) ? $name.' '.$direction : str_replace(':', ' ', trim($direction));
            if ($spec === '') { continue; }
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)(?:\s+(asc|desc))?$/iD', $spec, $match)) {
                throw new \InvalidArgumentException('Use field:asc/desc or field ASC/DESC ordering.');
            }
            $descending = strtolower($match[2] ?? 'asc') === 'desc';
            $callback = $this->class::registered('order', $match[1]);
            if ($callback === null) { $query = $query->orderBy($match[1], $descending); continue; }
            $result = $callback($descending ? 'desc' : 'asc', $query);
            $query = $result instanceof self ? $query->checkCustomQuery($result)
                : ($result instanceof ValueExpression ? $query->orderBy($result, $descending)
                    : throw new \LogicException('Registered orders must return a Query or expression.'));
        }
        return $query;
    }
    /** @return self<T> */
    public function sort(?string $order): self { return $order === null ? $this : $this->order($order); }
    /** @return self<T> */
    public function limit(int $count): self
    {
        if ($count < 0) { throw new \InvalidArgumentException('Limit cannot be negative.'); }
        $copy = clone $this; $copy->limit = $count; return $copy;
    }
    /** @return self<T> */
    public function offset(int $count): self
    {
        if ($count < 0) { throw new \InvalidArgumentException('Offset cannot be negative.'); }
        $copy = clone $this; $copy->offset = $count; return $copy;
    }
    /** @return self<T> */
    public function take(int $count): self { return $this->limit($count); }
    /** @return self<T> */
    public function skip(int $count): self { return $this->offset($count); }
    /**
     * Project named columns, a single value expression, or a translated closure.
     * Returns an untracked query that can also be used as an IN subquery.
     */
    public function select(string|ValueExpression|\Closure ...$columns): \Light\Linq\Queryable
    {
        if ($columns === []) {
            throw new \InvalidArgumentException('select() requires at least one column or expression.');
        }
        if (count($columns) === 1 && ($columns[0] instanceof ValueExpression || $columns[0] instanceof \Closure)) {
            return $this->page()->select($columns[0]);
        }
        $names = [];
        foreach ($columns as $column) {
            if (!is_string($column)) {
                throw new \InvalidArgumentException('Pass column names or a single projection expression or closure to select().');
            }
            $this->field($column);
            $names[] = $column;
        }
        $selector = count($names) === 1 ? $this->field($names[0]) : Expr::fields(...$names);
        return $this->page()->select($selector);
    }

    /**
     * Stream selected columns as associative rows of database values.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function streamRows(string ...$columns): \Generator
    {
        foreach ($columns as $column) {
            $this->field($column);
        }
        $projection = $this->page()->select(Expr::fields(...$columns));
        $provider = $projection->provider();
        if (!$provider instanceof SqlQueryProvider) {
            throw new \LogicException('Streaming projected rows requires the SQL query provider.');
        }

        return $provider->streamRows($projection->expression());
    }

    private function page(): DbSet
    {
        $set = $this->offset > 0 ? $this->set->skip($this->offset) : $this->set;
        return $this->limit === null ? $set : $set->take($this->limit);
    }
    /** @param T $model @return T */
    private function attach(Model $model): Model
    {
        $model->attachRecord($this->database, $this->mapping, readOnly: $this->readOnly);
        return $model;
    }
    /** @internal Shared by the default and explicitly bound Model lookups. @return T|null */
    public function find(int|string|array $key): ?Model
    {
        if (!is_array($key)) {
            $keys = $this->mapping->keys;
            if (count($keys) !== 1) {
                throw new \InvalidArgumentException('Composite keys require a named condition map.');
            }
            $key = [$keys[0] => $key];
        }
        if ($key === []) {
            throw new \InvalidArgumentException('Get() requires a key or non-empty condition map.');
        }
        return $this->where($key)->first();
    }

    /** @return T|null */
    public function first(): ?Model
    {
        if ($this->virtualFields !== []) {
            $row = $this->modelRows()->firstOrDefault();
            return $row === null ? null : $this->hydrateVirtualRow($row);
        }
        $model = $this->page()->firstOrDefault();
        return $model === null ? null : $this->attach($model);
    }
    /** Counts matching records before pagination, suitable for GraphQL meta.total. */
    public function count(): int { return $this->set->count(); }
    public function any(): bool { return $this->page()->any(); }
    public function getIterator(): \Traversable
    {
        // Finish the database result before application code can issue nested queries/writes.
        yield from $this->toArray();
    }
    public function cursor(): \Generator
    {
        if ($this->virtualFields !== []) {
            $rows = $this->modelRows();
            $provider = $rows->provider();
            $stream = $provider instanceof SqlQueryProvider
                ? $provider->streamRows($rows->expression())
                : $rows;
            foreach ($stream as $row) { yield $this->hydrateVirtualRow($row); }
            return;
        }
        foreach ($this->page() as $model) { yield $this->attach($model); }
    }
    public function toArray(): array
    {
        if ($this->virtualFields !== []) {
            return array_map($this->hydrateVirtualRow(...), $this->modelRows()->toArray());
        }
        $models = $this->page()->toArray();
        foreach ($models as $model) { $this->attach($model); }
        return $models;
    }
    public function asEnumerable(): IEnumerable { return Enumerable::from($this); }
    public function sum(string $field): int|float|string { return $this->set->asQueryable()->sum($this->field($field)); }
    public function avg(string $field): int|float|string|null { return $this->set->asQueryable()->average($this->field($field)); }
    public function min(string $field): mixed { return $this->set->asQueryable()->min($this->field($field)); }
    public function max(string $field): mixed { return $this->set->asQueryable()->max($this->field($field)); }
    private function validateWrite(): void
    {
        if ($this->readOnly) { throw new \LogicException('A read-only Query cannot update or delete records.'); }
        if ($this->limit !== null || $this->offset !== 0) { throw new \LogicException('Bulk writes do not support pagination.'); }
    }
    public function update(array $values): int { $this->validateWrite(); return $this->set->executeUpdate($values); }
    public function delete(): int { $this->validateWrite(); return $this->set->executeDelete(); }

    private function field(string $name): ValueExpression
    {
        if (!in_array($name, $this->mapping->properties, true)) { throw new \InvalidArgumentException('Unknown column: '.$name); }
        return Expr::field($name);
    }
    private function expression(array $filter, bool $useAliases = false): ValueExpression
    {
        $parts = [];
        foreach ($filter as $name => $condition) {
            if (in_array($name, ['_and','_or'], true)) {
                if (!is_array($condition) || !array_is_list($condition)) { throw new \InvalidArgumentException('Logical groups require a list of condition maps.'); }
                $parts[] = FilterBuilder::combine(array_map(fn (array $f) => $this->expression($f, $useAliases), $condition), $name === '_and');
                continue;
            }
            if ($name === '_not') {
                if (!is_array($condition)) { throw new \InvalidArgumentException('_not requires a condition map.'); }
                $parts[] = new NotExpression($this->expression($condition, $useAliases)); continue;
            }
            if ($this->virtualFields[$name][1] ?? false) {
                $parts[] = Filter::expression($useAliases ? Expr::field($name) : $this->virtualFields[$name][0], $condition, $this->virtualFields[$name][3]);
                continue;
            }
            $field = $this->field((string)$name);
            $parts[] = FilterBuilder::expression(
                $field,
                $condition,
                fn (string $pattern) => $this->mapping->toProviderValue($name, $pattern),
            );
        }
        return FilterBuilder::combine($parts,true);
    }
}
