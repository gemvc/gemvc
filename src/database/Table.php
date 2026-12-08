<?php

declare(strict_types=1);

namespace Gemvc\Database;

use Gemvc\Database\PdoQuery;
use Gemvc\Database\TableComponents\PropertyCaster;
use Gemvc\Database\TableComponents\TableValidator;
use Gemvc\Database\TableComponents\PaginationManager;
use Gemvc\Database\TableComponents\ConnectionManager;
use Gemvc\Database\TableComponents\PayloadMetadata;
use Gemvc\Database\TableComponents\CrudOperationsTrait;
use Gemvc\Database\TableComponents\SoftDeleteOperationsTrait;
use Gemvc\Database\TableComponents\SelectQueryBuilderTrait;
use Gemvc\Database\TableComponents\PrimaryKeyTrait;
use Gemvc\Http\Request;

/**
 * Layer 4 physical database table base (`app/table/{Name}Table.php`).
 *
 * Conventions & contracts:
 * - Typed properties map 1:1 to DB columns; declare `protected array $_type_map` (e.g. `'price' => 'decimal'`).
 * - `_` prefixed properties (e.g. `$_orders`) are ignored in INSERT/UPDATE (use for Model aggregations).
 * - `protected` properties are DB columns omitted from default API payloads (`payloadFields()` / `createList()`).
 * - Money/precision: use `public string` + `$_type_map['col'] = 'decimal'` (never `float`).
 * - Primary key: `public int $id` creates PK/AI via `db:migrate`; call `setPrimaryKey('uuid', 'uuid')` for runtime ORM identity.
 * - `defineSchema(): array` returns `Schema::*` constraints (`unique`, `index`, `foreignKey`, `check`, `fullText`).
 * - Concurrent writes: `beginTransaction()` → `select()->...->forUpdate()->run()` → `$this->updateSingleQuery()` → `commit()`.
 * - For SQL views, extend {@see ViewTable} instead (never `db:migrate` a plain `Table` over a view).
 * - All subclasses must implement {@see getTable()}.
 */
abstract class Table
{
    use CrudOperationsTrait;
    use SoftDeleteOperationsTrait;
    use SelectQueryBuilderTrait;
    use PrimaryKeyTrait;
    
    /** @var ConnectionManager Lazy-loaded connection manager */
    private ?ConnectionManager $_connectionManager = null;

    /** @var Request|null Request object for APM trace context propagation */
    private ?Request $_request = null;

    /** @var string|null SQL query being built */
    private ?string $_query = null;
    
    /** @var bool Whether a SELECT query has been initiated */
    private bool $_isSelectSet = false;

    /** @var bool Whether the current SELECT query has already been executed */
    private bool $_queryExecuted = false;
    
    /** @var bool Whether to apply limits to the query */
    private bool $_no_limit = false;
    
    /** @var bool Whether to skip count queries for performance */
    private bool $_skip_count = false;
    
    /** @var array<string,mixed> Query parameter bindings */
    private array $_binds = [];
    
    /** @var string ORDER BY clause */
    private string $_orderBy = '';
    
    /** @var PaginationManager Lazy-loaded pagination manager */
    private ?PaginationManager $_paginationManager = null;
    
    /** @var array<string> WHERE clauses */
    private array $_arr_where = [];
    
    /** @var array<string> JOIN clauses */
    private array $_joins = [];

    /** @var bool Append FOR UPDATE on the next SELECT (pessimistic lock) */
    private bool $_forUpdate = false;
 
    /** @var array<string, string> Type mapping for property casting */
    protected array $_type_map = [];
    
    /** @var PropertyCaster|null Lazy-loaded property caster */
    private ?PropertyCaster $_propertyCaster = null;
    
    /** @var TableValidator|null Lazy-loaded table validator */
    private ?TableValidator $_tableValidator = null;

    /** @var array<string, mixed>|null Primary key configuration (set via setPrimaryKey()) */
    private ?array $_primaryKeyConfig = null;
    
    /** @var string|null Detected primary key column name (set in constructor) */
    private ?string $_primaryKeyColumn = null;
    
    /** @var string|null Detected primary key type: 'int', 'string', 'uuid' (set in constructor) */
    private ?string $_primaryKeyType = null;
    
    /** @var bool Whether primary key auto-generates (UUID) */
    private bool $_primaryKeyAutoGenerate = false;
    /**
     * Get the database table name
     * 
     * This method must be implemented by all child classes to return
     * the name of the database table this class represents.
     * 
     * @return string The database table name
     */
    abstract public function getTable(): string;

    /**
     * API-visible payload fields (public, non-static, not "_" prefixed).
     *
     * This is not SQL/select metadata. Protected columns (e.g. password) are omitted.
     * Uses class-default {@see $_type_map}; does not construct this table or open PDO.
     *
     * @return list<array{name: string, type: string, php_type: string, nullable: bool}>
     */
    public static function payloadFields(): array
    {
        return PayloadMetadata::fields(static::class);
    }

    /**
     * Names from {@see payloadFields()}.
     *
     * @return list<string>
     */
    public static function payloadFieldNames(): array
    {
        return PayloadMetadata::fieldNames(static::class);
    }

    /**
     * Initialize a new Table instance
     * No database connection is created here - lazy loading
     */
    public function __construct()
    {
        $defaultLimit = (isset($_ENV['QUERY_LIMIT']) && is_numeric($_ENV['QUERY_LIMIT']))  ? (int)$_ENV['QUERY_LIMIT'] : 10;
        $this->_paginationManager = new PaginationManager($defaultLimit);
        $this->_detectPrimaryKey();
    }

    /**
     * Get or create PropertyCaster instance
     * 
     * @return PropertyCaster The property caster instance
     */
    private function getPropertyCaster(): PropertyCaster
    {
        if ($this->_propertyCaster === null) {
            $this->_propertyCaster = new PropertyCaster($this->_type_map);
        }
        return $this->_propertyCaster;
    }

    /**
     * Get or create TableValidator instance
     * 
     * @return TableValidator The table validator instance
     */
    private function getTableValidator(): TableValidator
    {
        if ($this->_tableValidator === null) {
            $this->_tableValidator = new TableValidator($this);
        }
        return $this->_tableValidator;
    }

    /**
     * Get PaginationManager instance
     * 
     * @return PaginationManager The pagination manager instance
     */
    private function getPaginationManager(): PaginationManager
    {
        // PaginationManager is created in constructor, so it should never be null
        // But we check for safety
        if ($this->_paginationManager === null) {
            $defaultLimit = (isset($_ENV['QUERY_LIMIT']) && is_numeric($_ENV['QUERY_LIMIT']))  ? (int)$_ENV['QUERY_LIMIT'] : 10;
            $this->_paginationManager = new PaginationManager($defaultLimit);
        }
        return $this->_paginationManager;
    }

    /**
     * Set Request object for APM trace context propagation
     * 
     * @param Request|null $request Request object to pass to ConnectionManager
     * @return void
     */
    public function setRequest(?Request $request): void
    {
        $this->_request = $request;
        // If ConnectionManager already exists, update it
        if ($this->_connectionManager !== null) {
            $this->_connectionManager->setRequest($request);
        }
    }

    /**
     * Get or create ConnectionManager instance
     * 
     * @return ConnectionManager The connection manager instance
     */
    private function getConnectionManager(): ConnectionManager
    {
        if ($this->_connectionManager === null) {
            $this->_connectionManager = new ConnectionManager();
            // Set Request if available (for APM trace context propagation)
            if ($this->_request !== null) {
                $this->_connectionManager->setRequest($this->_request);
            }
        }
        return $this->_connectionManager;
    }

    /**
     * Lazy initialization of PdoQuery
     * Database connection is created only when this method is called
     * 
     * Delegates to ConnectionManager for PdoQuery lifecycle management.
     */
    private function getPdoQuery(): PdoQuery
    {
        return $this->getConnectionManager()->getPdoQuery();
    }

    /**
     * Set error message - optimized to avoid unnecessary connection creation
     * 
     * Delegates to ConnectionManager for error handling.
     */
    public function setError(?string $error): void
    {
        $this->getConnectionManager()->setError($error);
    }

    /**
     * Get error message
     * 
     * Delegates to ConnectionManager for error retrieval.
     */
    public function getError(): ?string
    {
        return $this->getConnectionManager()->getError();
    }

    /**
     * Check if we have an active connection
     * 
     * Delegates to ConnectionManager for connection status.
     */
    public function isConnected(): bool
    {
        return $this->getConnectionManager()->isConnected();
    }

    /**
     * Validate essential properties and show error if not valid
     * 
     * Delegates to TableValidator for property validation.
     * 
     * @param array<string> $properties Properties to validate
     * @return bool True if all properties exist
     */
    protected function validateProperties(array $properties): bool
    {
        return $this->getTableValidator()->validateProperties($properties);
    }

    /**
     * Validate ID parameter
     * 
     * @deprecated This method is kept for backward compatibility.
     *             Use validatePrimaryKey() instead for flexible primary key support.
     * 
     * @param int $id ID to validate
     * @param string $operation Operation name for error message
     * @return bool True if ID is valid
     */
    protected function validateId(int $id, string $operation = 'operation'): bool
    {
        // Use validatePrimaryKey() internally to avoid calling deprecated method
        return $this->validatePrimaryKey($id, $operation);
    }

    /*
     * =============================================
     * CRUD OPERATIONS
     * =============================================
     * 
     * CRUD operations are now provided by CrudOperationsTrait
     * Methods: insertSingleQuery(), updateSingleQuery(), deleteByIdQuery(), deleteSingleQuery()
     */

    /**
     * Marks a record as deleted (soft delete)
     * @return static|null Current instance on success, null on error
     */
    // Soft delete operations are now provided by SoftDeleteOperationsTrait
    // Methods: safeDeleteQuery(), restoreQuery(), activateQuery(), deactivateQuery()


    /**
     * Removes records based on conditional WHERE clauses
     * 
     * @param string $whereColumn Primary column for WHERE condition
     * @param mixed $whereValue Value to match in primary column
     * @param string|null $secondWhereColumn Optional second column for WHERE condition
     * @param mixed $secondWhereValue Value to match in second column
     * @return int|null Number of affected rows on success, null on error
     */
    public function removeConditionalQuery(
        string $whereColumn, 
        mixed $whereValue, 
        ?string $secondWhereColumn = null, 
        mixed $secondWhereValue = null
    ): ?int {
        // Validate input parameters
        if (empty($whereColumn)) {
            $this->setError("Where column cannot be empty");
            return null;
        }
        
        if ($whereValue === null || $whereValue === '') {
            $this->setError("Where value cannot be null or empty");
            return null;
        }
        
        $this->validateProperties([]);

        $query = "DELETE FROM {$this->getTable()} WHERE {$whereColumn} = :{$whereColumn}";
        $arrayBind = [':' . $whereColumn => $whereValue];
        
        if ($secondWhereColumn !== null) {
            if (empty($secondWhereColumn)) {
                $this->setError("Second where column cannot be empty");
                return null;
            }
            $query .= " AND {$secondWhereColumn} = :{$secondWhereColumn}";
            $arrayBind[':' . $secondWhereColumn] = $secondWhereValue;
        }
        
        $result = $this->getPdoQuery()->deleteQuery($query, $arrayBind);

        if ($result === null) { 
            $currentError = $this->getError();
            $this->setError("Conditional delete failed in {$this->getTable()}: {$currentError}");
            return null;
        }
       
        return $result;
    }
    
    // Fluent SELECT / JOIN / WHERE / ORDER / LIMIT methods live in SelectQueryBuilderTrait.

    /*
     * =============================================
     * SPECIALIZED UPDATE OPERATIONS
     * =============================================
     */

    /**
     * Sets a column to NULL based on a WHERE condition
     * 
     * @param string $columnNameSetToNull Column to set to NULL
     * @param string $whereColumn WHERE condition column
     * @param mixed $whereValue WHERE condition value
     * @return int|null Number of affected rows on success, null on error
     */
    public function setNullQuery(string $columnNameSetToNull, string $whereColumn, mixed $whereValue): ?int
    {
        // Validate input parameters
        if (empty($columnNameSetToNull)) {
            $this->setError("Column name to set NULL cannot be empty");
            return null;
        }
        
        if (empty($whereColumn)) {
            $this->setError("Where column cannot be empty");
            return null;
        }
        
        if ($whereValue === null || $whereValue === '') {
            $this->setError("Where value cannot be null or empty");
            return null;
        }
        
        $this->validateProperties([]);

        $query = "UPDATE {$this->getTable()} SET {$columnNameSetToNull} = NULL WHERE {$whereColumn} = :whereValue";
        $result = $this->getPdoQuery()->updateQuery($query, [':whereValue' => $whereValue]);
        
        if ($result === null) {
            $currentError = $this->getError();
            $this->setError("Set NULL failed in {$this->getTable()}: {$currentError}");
            return null;
        }
        
        return $result;
    }

    /**
     * Sets a column to current timestamp based on a WHERE condition
     * 
     * @param string $columnNameSetToNowTomeStamp Column to set to NOW()
     * @param string $whereColumn WHERE condition column
     * @param mixed $whereValue WHERE condition value
     * @return int|null Number of affected rows on success, null on error
     */
    public function setTimeNowQuery(string $columnNameSetToNowTomeStamp, string $whereColumn, mixed $whereValue): ?int
    {
        // Validate input parameters
        if (empty($columnNameSetToNowTomeStamp)) {
            $this->setError("Column name to set timestamp cannot be empty");
            return null;
        }
        
        if (empty($whereColumn)) {
            $this->setError("Where column cannot be empty");
            return null;
        }
        
        if ($whereValue === null || $whereValue === '') {
            $this->setError("Where value cannot be null or empty");
            return null;
        }
        
        $this->validateProperties([]);

        $query = "UPDATE {$this->getTable()} SET {$columnNameSetToNowTomeStamp} = CURRENT_TIMESTAMP WHERE {$whereColumn} = :whereValue";
        $result = $this->getPdoQuery()->updateQuery($query, [':whereValue' => $whereValue]);
        
        if ($result === null) {
            $currentError = $this->getError();
            $this->setError("Set timestamp failed in {$this->getTable()}: {$currentError}");
            return null;
        }
        
        return $result;
    }

    
    /*
     * =============================================
     * FETCH OPERATIONS
     * =============================================
     */

    /**
     * Selects a single row by primary key
     * 
     * @param int|string $id Primary key value to select
     * @return static|null Found instance or null if not found
     */
    public function selectById(int|string $id): ?static
    {
        $pkColumn = $this->getPrimaryKeyColumn();
        
        if (!$this->validatePrimaryKey($id, 'select')) {
            return null;
        }
        
        $result = $this->select()->whereEqual($pkColumn, $id)->limit(1)->run();
        
        if ($result === null) {
            $currentError = $this->getError();
            $this->setError(get_class($this) . ": Select by ID failed: {$currentError}");
            return null;
        }
        
        if (count($result) === 0) {
            $this->setError('Record not found');
            return null;
        }
        
        /** @var static */
        return $result[0];
    }

    /**
     * Executes a SELECT query and returns results
     * 
     * @return array<static>|null Array of model instances on success, null on error
     */
    public function run(): ?array
    {
        $objectName = get_class($this);
        
        if (!$this->_isSelectSet) {
            $this->setError('Before any chain function you shall first use select()');
            return null;
        }

        // Don't check for existing errors here - let the query execute and handle its own errors
        $this->buildCompleteSelectQuery();
        $this->_queryExecuted = true;
        $queryResult = $this->executeSelectQuery();
        
        if ($queryResult === null) {
            // Error already set by executeSelectQuery
            return null;
        }
        
        if (!count($queryResult)) {
            return [];
        }
        
        return $this->hydrateResults($queryResult);
    }
    
    /*
     * =============================================
     * PAGINATION METHODS
     * =============================================
     */

    /**
     * Sets the current page for pagination
     * 
     * Delegates to PaginationManager for page calculation.
     * 
     * @param int $page Page number (1-based)
     * @return void
     */
    public function setPage(int $page): void
    {
        $this->getPaginationManager()->setPage($page);
    }

    /**
     * Gets the current page number
     * 
     * Delegates to PaginationManager for page calculation.
     * 
     * @return int Current page (1-based)
     */
    public function getCurrentPage(): int
    {
        return $this->getPaginationManager()->getCurrentPage();
    }

    /**
     * Gets the number of pages from the last query
     * 
     * Delegates to PaginationManager for page count.
     * 
     * @return int Page count
     */
    public function getCount(): int
    {
        return $this->getPaginationManager()->getCount();
    }

    /**
     * Gets the total number of records from the last query
     * 
     * Delegates to PaginationManager for total count.
     * Used by Controller::createList() for API responses.
     * 
     * @return int Total count
     */
    public function getTotalCounts(): int
    {
        return $this->getPaginationManager()->getTotalCounts();
    }

    /**
     * Gets the current limit per page
     * 
     * Delegates to PaginationManager for limit.
     * 
     * @return int Current limit
     */
    public function getLimit(): int
    {
        return $this->getPaginationManager()->getLimit();
    }
    
    /*
     * =============================================
     * HELPER METHODS
     * =============================================
     */

    /**
     * Gets the current query string
     * 
     * @return string|null Current query
     */
    public function getQuery(): string|null
    {
        return $this->_query;
    }

    /**
     * Gets the current parameter bindings
     * 
     * @return array<mixed> Current bindings
     */
    public function getBind(): array
    {
        return $this->_binds;
    }

    /**
     * Gets the current SELECT query string
     * 
     * @return string|null Current SELECT query
     */
    public function getSelectQueryString(): string|null
    {
        return $this->_query;
    }

    /**
     * Hydrates model properties from database row
     * 
     * @param array<mixed> $row Database row
     * @return void
     */
    /**
     * Hydrate model properties from database row
     * 
     * Delegates to PropertyCaster for type casting and property assignment.
     * 
     * @param array<string, mixed> $row Database row as associative array
     * @return void
     */
    protected function fetchRow(array $row): void
    {
        $this->getPropertyCaster()->fetchRow($this, $row);
    }
    
    /**
     * Cast database value to appropriate PHP type
     * 
     * Delegates to PropertyCaster for type casting.
     * 
     * @param string $property Property name
     * @param mixed $value Database value
     * @return mixed Properly typed value
     */
    protected function castValue(string $property, mixed $value): mixed
    {
        return $this->getPropertyCaster()->castValue($property, $value);
    }

    /**
     * Force connection cleanup
     * 
     * Delegates to ConnectionManager for connection cleanup.
     */
    public function disconnect(): void
    {
        if ($this->_connectionManager !== null) {
            $this->_connectionManager->disconnect();
        }
    }

    /**
     * Begin a database transaction
     * Connection is created only when this method is called
     * 
     * @return bool True on success, false on failure
     */
    public function beginTransaction(): bool
    {
        return $this->getPdoQuery()->beginTransaction();
    }

    /**
     * Commit the current transaction
     * 
     * @return bool True on success, false on failure
     */
    public function commit(): bool
    {
        $connectionManager = $this->getConnectionManager();
        if (!$connectionManager->hasConnection()) {
            $this->setError('No active transaction to commit');
            return false;
        }
        return $connectionManager->getPdoQuery()->commit();
    }

    /**
     * Rollback the current transaction
     * 
     * @return bool True on success, false on failure
     */
    public function rollback(): bool
    {
        $connectionManager = $this->getConnectionManager();
        if (!$connectionManager->hasConnection()) {
            $this->setError('No active transaction to rollback');
            return false;
        }
        return $connectionManager->getPdoQuery()->rollback();
    }

    /**
     * Clean up resources
     */
    public function __destruct()
    {
        if ($this->_connectionManager !== null) {
            $this->_connectionManager->disconnect();
        }
    }
    
    /*
     * =============================================
     * PRIVATE HELPER METHODS
     * =============================================
     */
    
    // whereMaker() and buildCompleteSelectQuery() live in SelectQueryBuilderTrait.
    
    /**
     * Executes the SELECT query
     * 
     * @return array<mixed>|null Query results on success, null on error
     */
    private function executeSelectQuery(): ?array
    {
        if (!$this->_query) {
            $this->setError("Query string is empty or invalid");
            return null;
        }
        
        $queryResult = $this->getPdoQuery()->selectQuery($this->_query, $this->_binds);
        
        if ($queryResult === null) {
            $currentError = $this->getError();
            $this->setError("SELECT query failed for " . get_class($this) . ": {$currentError}");
            return null;
        }
        
        return $queryResult;
    }
    
    /**
     * Hydrates model instances from query results
     * 
     * Also calculates total count and page count if skipCount is not used
     * 
     * @param array<mixed> $queryResult Query results
     * @return array<static> Hydrated model instances
     */
    private function hydrateResults(array $queryResult): array
    {
        $object_result = [];
        
        if (!$this->_skip_count && !empty($queryResult)) {
            $pagination = $this->getPaginationManager();
            $limit = $pagination->getLimit();
            
            // Since we removed the subquery, calculate total count with a separate query if needed
            // @phpstan-ignore-next-line
            if (isset($queryResult[0]['_total_count'])) {
                $totalCount = $queryResult[0]['_total_count'];
                $pagination->setTotalCount(is_numeric($totalCount) ? (int)$totalCount : 0);
            } else {
                // Calculate total count with separate query to avoid parameter binding issues
                $totalCount = count($queryResult);
                
                // If we have a limit and either filled a full page or are past page 1,
                // run a separate COUNT(*) query (preserving JOINs) to get the accurate total
                if ($limit > 0 && (count($queryResult) >= $limit || $pagination->getOffset() > 0)) {
                    $joinClause = implode(' ', $this->_joins);
                    $countQuery = trim("SELECT COUNT(*) as total FROM {$this->getTable()} {$joinClause} " . $this->whereMaker());
                    $countResult = $this->getPdoQuery()->selectQuery($countQuery, $this->_binds);
                    if ($countResult && isset($countResult[0]['total'])) {
                        $totalCount = is_numeric($countResult[0]['total']) ? (int)$countResult[0]['total'] : 0;
                    }
                }
                $pagination->setTotalCount($totalCount);
            }
        }
        
        foreach ($queryResult as $item) {
            if (!$this->_skip_count && is_array($item) && isset($item['_total_count'])) {
                unset($item['_total_count']);
            }
            /** @var static $instance */
            $instance = new (static::class)();
            if (is_array($item)) {
                // Use PropertyCaster to hydrate the instance
                /** @var array<string, mixed> $item */
                $this->getPropertyCaster()->fetchRow($instance, $item);
            }
            $object_result[] = $instance;
        }
        
        return $object_result;
    }

    // Primary key configuration and UUID helpers live in PrimaryKeyTrait.
}
