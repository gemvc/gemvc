<?php

declare(strict_types=1);

namespace Gemvc\Database\TableComponents;

/**
 * Fluent SELECT / JOIN / WHERE / ORDER / LIMIT query builder trait for Table.
 *
 * Extracted from {@see \Gemvc\Database\Table} to follow Single Responsibility Principle
 * with zero runtime delegation overhead.
 */
trait SelectQueryBuilderTrait
{
    /**
     * Reset fluent SELECT query state for a fresh query on the same Table instance.
     */
    private function resetSelectQueryState(): void
    {
        $this->_query = null;
        $this->_isSelectSet = false;
        $this->_queryExecuted = false;
        $this->_no_limit = false;
        $this->_binds = [];
        $this->_orderBy = '';
        $this->_arr_where = [];
        $this->_joins = [];
        $this->_forUpdate = false;
    }

    /**
     * Generate a unique bind parameter name (sanitizing dots for table.column syntax).
     */
    private function nextBindParamName(string $base): string
    {
        $sanitized = str_replace('.', '_', $base);
        if (!array_key_exists($sanitized, $this->_binds)) {
            return $sanitized;
        }

        $counter = 1;
        while (array_key_exists($sanitized . '_' . $counter, $this->_binds)) {
            $counter++;
        }

        return $sanitized . '_' . $counter;
    }

    /**
     * Initiates or appends columns to a fluent SELECT query.
     *
     * @param string|null $columns Columns to select (defaults to *)
     * @return self For method chaining
     */
    public function select(?string $columns = null): self
    {
        if ($this->_queryExecuted) {
            $this->resetSelectQueryState();
        }

        if (!$this->_isSelectSet) {
            $this->_query = $columns ? "SELECT $columns " : "SELECT * ";
            $this->_isSelectSet = true;
            $this->_forUpdate = false;
        } else {
            // If select is called again, append the new columns
            $this->_query .= $columns ? ", $columns" : "";
        }
        return $this;
    }

    /**
     * Adds a JOIN clause to the query
     *
     * @param string $table Table to join
     * @param string $condition Join condition (ON clause)
     * @param string $type Join type (INNER, LEFT, RIGHT, etc.)
     * @return self For method chaining
     */
    public function join(string $table, string $condition, string $type = 'INNER'): self
    {
        $this->_joins[] = strtoupper($type) . " JOIN $table ON $condition";
        return $this;
    }

    /**
     * Sets the results limit for pagination
     *
     * @param int $limit Maximum number of rows to return
     * @return self For method chaining
     */
    public function limit(int $limit): self
    {
        $this->getPaginationManager()->setLimit($limit);
        return $this;
    }

    /**
     * Append FOR UPDATE on the next SELECT (pessimistic row lock).
     * Call inside beginTransaction() / commit() / rollback() on the same Table instance.
     * Intended for MySQL InnoDB / PostgreSQL — not a SQLite row-lock recipe.
     *
     * @return self For method chaining
     */
    public function forUpdate(bool $enable = true): self
    {
        $this->_forUpdate = $enable;
        return $this;
    }

    /**
     * Disables pagination limits
     *
     * @return self For method chaining
     */
    public function noLimit(): self
    {
        $this->_no_limit = true;
        return $this;
    }

    /**
     * Alias for noLimit() - returns all results
     *
     * @return self For method chaining
     */
    public function all(): self
    {
        $this->_no_limit = true;
        return $this;
    }

    /**
     * Adds an ORDER BY clause to the query
     *
     * @param string|null $columnName Column to sort by (defaults to 'id')
     * @param bool|null $ascending Whether to sort in ascending order (true) or descending (false/null)
     * @return self For method chaining
     */
    public function orderBy(?string $columnName = null, ?bool $ascending = null): self
    {
        // Default to primary key column if not specified
        $columnName = $columnName ?: $this->getPrimaryKeyColumn();
        $direction = $ascending ? ' ASC ' : ' DESC ';
        if ($this->_orderBy === '') {
            $this->_orderBy = " ORDER BY {$columnName}{$direction}";
        } else {
            $this->_orderBy = rtrim($this->_orderBy) . ", {$columnName}{$direction}";
        }
        return $this;
    }

    /*
     * =============================================
     * WHERE CLAUSES
     * =============================================
     */

    /**
     * Adds a WHERE condition for equality comparison
     *
     * This is the preferred method for equality conditions. It's more explicit
     * than the deprecated where() method and aligns with QueryBuilder's WhereTrait.
     *
     * @param string $column Column name
     * @param mixed $value Value to match
     * @return self For method chaining
     */
    public function whereEqual(string $column, mixed $value): self
    {
        if (empty($column)) {
            $this->setError("Column name cannot be empty in WHERE clause");
            return $this;
        }

        $param = $this->nextBindParamName(':' . $column);
        $this->_arr_where[] = count($this->_arr_where)
            ? " AND {$column} = {$param} "
            : " WHERE {$column} = {$param} ";

        $this->_binds[$param] = $value;
        return $this;
    }

    /**
     * @deprecated Use whereEqual() instead.
     * @param string $column Column name
     * @param mixed $value Value to match
     * @return self For method chaining
     */
    public function where(string $column, mixed $value): self
    {
        return $this->whereEqual($column, $value);
    }

    /**
     * Adds a LIKE condition with wildcard after the value
     *
     * @param string $column Column name
     * @param string $value Value to match (% will be appended)
     * @return self For method chaining
     */
    public function whereLike(string $column, string $value): self
    {
        if (empty($column)) {
            $this->setError("Column name cannot be empty in WHERE LIKE clause");
            return $this;
        }

        $param = $this->nextBindParamName(':' . $column);
        $this->_arr_where[] = count($this->_arr_where)
            ? " AND {$column} LIKE {$param} "
            : " WHERE {$column} LIKE {$param} ";

        $this->_binds[$param] = $value . '%';
        return $this;
    }

    /**
     * Adds a LIKE condition with wildcard before the value
     *
     * @param string $column Column name
     * @param string $value Value to match (% will be prepended)
     * @return self For method chaining
     */
    public function whereLikeLast(string $column, string $value): self
    {
        if (empty($column)) {
            $this->setError("Column name cannot be empty in WHERE LIKE clause");
            return $this;
        }

        $param = $this->nextBindParamName(':' . $column);
        $this->_arr_where[] = count($this->_arr_where)
            ? " AND {$column} LIKE {$param} "
            : " WHERE {$column} LIKE {$param} ";

        $this->_binds[$param] = '%' . $value;
        return $this;
    }

    /**
     * Adds a BETWEEN condition
     *
     * @param string $columnName Column name
     * @param int|string|float $lowerBand Lower bound value
     * @param int|string|float $higherBand Upper bound value
     * @return self For method chaining
     */
    public function whereBetween(
        string $columnName,
        int|string|float $lowerBand,
        int|string|float $higherBand
    ): self {
        if (empty($columnName)) {
            $this->setError("Column name cannot be empty in WHERE BETWEEN clause");
            return $this;
        }

        $colLower = $this->nextBindParamName(':' . $columnName . 'lowerBand');
        $colHigher = $this->nextBindParamName(':' . $columnName . 'higherBand');

        $this->_arr_where[] = count($this->_arr_where)
            ? " AND {$columnName} BETWEEN {$colLower} AND {$colHigher} "
            : " WHERE {$columnName} BETWEEN {$colLower} AND {$colHigher} ";

        $this->_binds[$colLower] = $lowerBand;
        $this->_binds[$colHigher] = $higherBand;
        return $this;
    }

    /**
     * Adds a WHERE IS NULL condition
     *
     * @param string $column Column name
     * @return self For method chaining
     */
    public function whereNull(string $column): self
    {
        if (empty($column)) {
            $this->setError("Column name cannot be empty in WHERE IS NULL clause");
            return $this;
        }

        $this->_arr_where[] = count($this->_arr_where)
            ? " AND {$column} IS NULL "
            : " WHERE {$column} IS NULL ";

        return $this;
    }

    /**
     * Adds a WHERE IS NOT NULL condition
     *
     * @param string $column Column name
     * @return self For method chaining
     */
    public function whereNotNull(string $column): self
    {
        if (empty($column)) {
            $this->setError("Column name cannot be empty in WHERE IS NOT NULL clause");
            return $this;
        }

        $this->_arr_where[] = count($this->_arr_where)
            ? " AND {$column} IS NOT NULL "
            : " WHERE {$column} IS NOT NULL ";

        return $this;
    }

    /**
     * Adds a WHERE column IN (value1, value2, ...) condition with bound parameters.
     *
     * Mirrors Gemvc\Database\Query\WhereTrait::whereIn() so Table fluent selects
     * and QueryBuilder share the same capability.
     *
     * @param string $column Column name
     * @param array<int|string|float|bool> $values Values for the IN list (empty array matches zero rows via 1 = 0)
     * @return self For method chaining
     */
    public function whereIn(string $column, array $values): self
    {
        if (empty($column)) {
            $this->setError("Column name cannot be empty in WHERE IN clause");
            return $this;
        }

        if (count($values) === 0) {
            $this->_arr_where[] = count($this->_arr_where)
                ? " AND 1 = 0 "
                : " WHERE 1 = 0 ";
            return $this;
        }

        $columnBase = str_replace('.', '_', $column);
        $placeholders = [];
        $suffix = count($this->_arr_where);

        foreach (array_values($values) as $index => $value) {
            $paramName = $this->nextBindParamName(':' . $columnBase . '_in_' . $suffix . '_' . $index);
            $placeholders[] = $paramName;
            $this->_binds[$paramName] = $value;
        }

        $inClause = "{$column} IN (" . implode(', ', $placeholders) . ")";
        $this->_arr_where[] = count($this->_arr_where)
            ? " AND {$inClause} "
            : " WHERE {$inClause} ";

        return $this;
    }

    /**
     * Adds a WHERE column NOT IN (value1, value2, ...) condition with bound parameters.
     *
     * Mirrors Gemvc\Database\Query\WhereTrait::whereNotIn().
     *
     * @param string $column Column name
     * @param array<int|string|float|bool> $values Values for the NOT IN list (empty array = no clause added)
     * @return self For method chaining
     */
    public function whereNotIn(string $column, array $values): self
    {
        if (empty($column)) {
            $this->setError("Column name cannot be empty in WHERE NOT IN clause");
            return $this;
        }

        if (count($values) === 0) {
            return $this;
        }

        $columnBase = str_replace('.', '_', $column);
        $placeholders = [];
        $suffix = count($this->_arr_where);

        foreach (array_values($values) as $index => $value) {
            $paramName = $this->nextBindParamName(':' . $columnBase . '_not_in_' . $suffix . '_' . $index);
            $placeholders[] = $paramName;
            $this->_binds[$paramName] = $value;
        }

        $notInClause = "{$column} NOT IN (" . implode(', ', $placeholders) . ")";
        $this->_arr_where[] = count($this->_arr_where)
            ? " AND {$notInClause} "
            : " WHERE {$notInClause} ";

        return $this;
    }

    /**
     * Adds a WHERE condition using OR operator (if not the first condition)
     *
     * Note: If this is the first condition in the query, it behaves like a regular WHERE
     * since there's no previous condition to join with OR.
     *
     * @param string $column Column name
     * @param mixed $value Value to match
     * @return self For method chaining
     */
    public function whereOr(string $column, mixed $value): self
    {
        if (empty($column)) {
            $this->setError("Column name cannot be empty in WHERE OR clause");
            return $this;
        }

        if (count($this->_arr_where) == 0) {
            // If this is the first condition, use WHERE instead of OR
            return $this->whereEqual($column, $value);
        }

        $param = $this->nextBindParamName(':' . $column . '_or_' . count($this->_arr_where));
        $this->_arr_where[] = " OR {$column} = {$param} ";
        $this->_binds[$param] = $value;
        return $this;
    }

    /**
     * Adds a WHERE condition for greater than comparison
     *
     * @param string $column Column name
     * @param int|float $value Value to compare against
     * @return self For method chaining
     */
    public function whereBiggerThan(string $column, int|float $value): self
    {
        if (empty($column)) {
            $this->setError("Column name cannot be empty in WHERE > clause");
            return $this;
        }

        $param = $this->nextBindParamName(':' . $column . '_gt_' . count($this->_arr_where));
        $this->_arr_where[] = count($this->_arr_where)
            ? " AND {$column} > {$param} "
            : " WHERE {$column} > {$param} ";

        $this->_binds[$param] = $value;
        return $this;
    }

    /**
     * Adds a WHERE condition for less than comparison
     *
     * @param string $column Column name
     * @param int|float $value Value to compare against
     * @return self For method chaining
     */
    public function whereLessThan(string $column, int|float $value): self
    {
        if (empty($column)) {
            $this->setError("Column name cannot be empty in WHERE < clause");
            return $this;
        }

        $param = $this->nextBindParamName(':' . $column . '_lt_' . count($this->_arr_where));
        $this->_arr_where[] = count($this->_arr_where)
            ? " AND {$column} < {$param} "
            : " WHERE {$column} < {$param} ";

        $this->_binds[$param] = $value;
        return $this;
    }

    /**
     * Alias for whereOr() for backward compatibility
     *
     * @deprecated Use whereOr() instead for clearer semantics
     * @param string $column Column name
     * @param mixed $value Value to match
     * @return self For method chaining
     */
    public function orWhere(string $column, mixed $value): self
    {
        return $this->whereOr($column, $value);
    }

    /**
     * Builds a complete WHERE clause from stored conditions
     *
     * @return string WHERE clause
     */
    private function whereMaker(): string
    {
        if (!count($this->_arr_where)) {
            return ' WHERE 1 = 1 ';
        }

        $query = ' ';

        foreach ($this->_arr_where as $value) {
            $query .= ' ' . $value . ' ';
        }

        return trim($query);
    }

    /**
     * Builds the complete SELECT query
     *
     * @return void
     */
    private function buildCompleteSelectQuery(): void
    {
        $joinClause = implode(' ', $this->_joins);
        $whereClause = $this->whereMaker();

        $this->_query = $this->_query .
            "FROM {$this->getTable()} $joinClause $whereClause ";

        if (!$this->_no_limit) {
            $limit = $this->getPaginationManager()->getLimit();
            $offset = $this->getPaginationManager()->getOffset();
            $this->_query .= $this->_orderBy . " LIMIT {$limit} OFFSET {$offset} ";
        } else {
            $this->_query .= $this->_orderBy;
        }

        if ($this->_forUpdate) {
            $this->_query .= ' FOR UPDATE';
        }

        $this->_query = trim($this->_query);
        $this->_query = preg_replace('/\s+/', ' ', $this->_query);

        if (!$this->_query) {
            $this->setError("Given query-string is not acceptable: " . $this->getError());
            return;
        }
    }
}
