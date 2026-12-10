<?php

declare(strict_types=1);

namespace Light\Db;

use Closure;
use Light\Linq\Expressions\ValueExpression;

/** @template T of Model */
final readonly class ModelConnection
{
    /** @param class-string<T> $class */
    public function __construct(private Database $database, private string $class)
    {
    }

    /** @return Query<T> */
    public function query(ValueExpression|array|Closure $where = []): Query
    {
        $query = new Query($this->database, $this->class);
        return $where === [] ? $query : $query->where($where);
    }

    /** @return T|null */
    public function get(int|string|array|null $key): ?Model
    {
        return $key === null ? null : $this->query()->find($key);
    }

    /** @return T */
    public function create(array $attributes = []): Model
    {
        $model = new ($this->class)();
        $model->attachRecord($this->database, $this->database->metadata($this->class), false);
        return $model->bind($attributes);
    }
}
