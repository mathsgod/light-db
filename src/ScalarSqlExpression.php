<?php

declare(strict_types=1);

namespace Light\Db;

use Light\Entity\Sql\RawSqlValueExpression;

/** Parses a bounded MySQL scalar expression against a caller-supplied column allowlist. */
final class ScalarSqlExpression
{
    private const FUNCTIONS = ['ROUND' => [1, 2], 'COALESCE' => [2, 16], 'CONCAT' => [1, 16], 'DATEDIFF' => [2, 2]];
    private const PRECEDENCE = [
        'OR' => 1, 'AND' => 2,
        '=' => 4, '<>' => 4, '!=' => 4, '<' => 4, '>' => 4, '<=' => 4, '>=' => 4, 'IS' => 4,
        '+' => 5, '-' => 5, '*' => 6, '/' => 6, '%' => 6,
    ];

    private int $position = 0;
    private array $parameters = [];

    private function __construct(private readonly array $tokens, private readonly array $columns)
    {
    }

    /** @param list<string> $columns Approved physical column names from metadata */
    public static function compile(string $source, array $columns): RawSqlValueExpression
    {
        if (strlen($source) > 4096) {
            throw self::invalid();
        }
        $tokens = [];
        $offset = 0;
        while ($offset < strlen($source)) {
            if (preg_match('/\G[ \r\n\t]+/', $source, $match, 0, $offset)) {
                $offset += strlen($match[0]);
                continue;
            }
            if (count($tokens) >= 160 || in_array(substr($source, $offset, 2), ['--', '/*', '*/'], true)
                || !preg_match("~\\G(?:[A-Za-z_][A-Za-z0-9_]*|[0-9]+(?:\\.[0-9]+)?|'(?:''|[^'\\\\\\x00])*'|<=|>=|<>|!=|[-+*/%=<>,()])~", $source, $match, 0, $offset)) {
                throw self::invalid();
            }
            $tokens[] = $match[0];
            $offset += strlen($match[0]);
        }

        $parser = new self($tokens, array_fill_keys($columns, true));
        $sql = $parser->expression(1, 0);
        if ($parser->peek() !== '') {
            throw self::invalid();
        }
        return new RawSqlValueExpression($sql, $parser->parameters);
    }

    /** Binds a decimal string as an exact numeric value, including when used in a filter. */
    public static function decimal(string $value): RawSqlValueExpression
    {
        if (!preg_match('/\A[+-]?([0-9]{1,65})(?:\.([0-9]{1,30}))?\z/', $value, $parts)
            || ($precision = strlen($parts[1]) + ($scale = strlen($parts[2] ?? ''))) > 65) {
            throw self::invalid();
        }
        return new RawSqlValueExpression("CAST(? AS DECIMAL($precision, $scale))", [$value]);
    }

    private function peek(): string
    {
        return strtoupper($this->tokens[$this->position] ?? '');
    }

    private function accept(string $token): bool
    {
        if ($this->peek() !== $token) {
            return false;
        }
        ++$this->position;
        return true;
    }

    private function expect(string $token): void
    {
        if (!$this->accept($token)) {
            throw self::invalid();
        }
    }

    // Each parsed subtree emits SQL from fixed grammar tokens and quoted metadata only.
    private function expression(int $minimum, int $depth): string
    {
        if ($depth > 20) {
            throw self::invalid();
        }
        $left = $this->primary($depth);
        while (($precedence = self::PRECEDENCE[$operator = $this->peek()] ?? 0) >= $minimum) {
            ++$this->position;
            if ($operator === 'IS') {
                $operator = $this->accept('NOT') ? 'IS NOT' : 'IS';
                $this->expect('NULL');
                $right = 'NULL';
            } else {
                $right = $this->expression($precedence + 1, $depth + 1);
            }
            $left = "($left $operator $right)";
        }
        return $left;
    }

    private function primary(int $depth): string
    {
        $token = $this->tokens[$this->position++] ?? '';
        $keyword = strtoupper($token);
        if ($token === '(') {
            $value = $this->expression(1, $depth + 1);
            $this->expect(')');
            return $value;
        }
        if (in_array($keyword, ['+', '-', 'NOT'], true)) {
            $value = $this->expression($keyword === 'NOT' ? 3 : 7, $depth + 1);
            return "($keyword $value)";
        }
        if ($keyword === 'CASE') {
            return $this->conditional($depth + 1);
        }
        if (in_array($keyword, ['NULL', 'TRUE', 'FALSE', 'CURRENT_DATE'], true)) {
            return $keyword;
        }
        if (str_starts_with($token, "'")) {
            $this->parameters[] = str_replace("''", "'", substr($token, 1, -1));
            return '?';
        }
        if ($token !== '' && ctype_digit($token[0])) {
            $literal = self::decimal($token);
            $this->parameters[] = $token;
            return $literal->sql;
        }
        if ($this->accept('(')) {
            [$min, $max] = self::FUNCTIONS[$keyword] ?? throw self::invalid();
            $arguments = [];
            do {
                $arguments[] = $this->expression(1, $depth + 1);
            } while ($this->accept(','));
            $this->expect(')');
            if (count($arguments) < $min || count($arguments) > $max) {
                throw self::invalid();
            }
            return $keyword . '(' . implode(', ', $arguments) . ')';
        }
        if (!isset($this->columns[$token]) || !preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $token)) {
            throw self::invalid();
        }
        return '`' . $token . '`';
    }

    private function conditional(int $depth): string
    {
        $sql = '(CASE';
        $this->expect('WHEN');
        do {
            $test = $this->expression(1, $depth);
            $this->expect('THEN');
            $value = $this->expression(1, $depth);
            $sql .= " WHEN $test THEN $value";
        } while ($this->accept('WHEN'));
        if ($this->accept('ELSE')) {
            $sql .= ' ELSE ' . $this->expression(1, $depth);
        }
        $this->expect('END');
        return $sql . ' END)';
    }

    private static function invalid(): \InvalidArgumentException
    {
        return new \InvalidArgumentException('Invalid expression or unavailable column reference.');
    }
}
