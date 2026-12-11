<?php

declare(strict_types=1);

namespace Gemvc\Database;

use PDO;
use PDOStatement;
use Throwable;
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Database\Connection\Contracts\ConnectionInterface;
use Gemvc\Database\Dialect\DialectResolver;
use Gemvc\Http\Request;
use Gemvc\Core\Apm\AbstractApm;
use Gemvc\Core\Apm\ApmFactory;
use Gemvc\Core\Apm\ApmInterface;
use Gemvc\Helper\ProjectHelper;

/**
 * Universal Query Executer for Multiple Web Server Environments
 * 
 * This class provides a unified interface for database query execution
 * across different web server environments:
 * - Apache PHP-FPM
 * - Nginx PHP-FPM  
 * - OpenSwoole
 * 
 * It automatically detects the environment and uses the appropriate
 * database manager implementation.
 */
class UniversalQueryExecuter
{
    private ?string $error = null;
    private int $affectedRows = 0;
    private string|false $lastInsertedId = false;
    private ?PDOStatement $statement = null;
    private float $startExecutionTime;
    private ?float $endExecutionTime = null;
    private string $query = '';
    /** @var array<string, mixed> */
    private array $bindings = [];
    private bool $inTransaction = false;

    /** @var \PDO|null The database connection */
    private ?PDO $db = null;

    /** @var ConnectionInterface|null The active connection interface */
    private ?ConnectionInterface $activeConnection = null;

    /** @var ConnectionManagerInterface The database manager */
    private ConnectionManagerInterface $dbManager;

    /** @var Request|null Request object for APM trace context propagation */
    private ?Request $_request = null;

    use \Gemvc\Core\Apm\ApmTracingTrait;

    /**
     * Constructor - automatically detects environment and uses appropriate manager
     * 
     * @param Request|null $request Optional Request object for APM trace context propagation
     */
    public function __construct(?Request $request = null)
    {
        $this->startExecutionTime = microtime(true);
        $this->dbManager = DatabaseManagerFactory::getManager();
        $this->_request = $request;
    }

    /** @var ApmInterface|null Cached standalone APM when no Request is attached */
    private ?ApmInterface $_executerStandaloneApm = null;

    /** @var bool Whether standalone APM lookup has already run on this executor */
    private bool $_executerStandaloneApmResolved = false;

    /**
     * Get APM instance (overrides Trait method to use $_request)
     * 
     * @return ApmInterface|null
     */
    protected function getApm(): ?ApmInterface
    {
        if ($this->_request !== null && $this->_request->apm !== null) {
            return $this->_request->apm;
        }

        if ($this->_executerStandaloneApmResolved) {
            return $this->_executerStandaloneApm;
        }

        $this->_executerStandaloneApmResolved = true;
        // Fallback: create standalone APM once per executor (for CLI/background jobs)
        $this->_executerStandaloneApm = ApmFactory::create(null);
        return $this->_executerStandaloneApm;
    }

    /**
     * Get a connection from the appropriate manager
     * 
     * @param string $poolName The connection pool name (default: 'default')
     * @return \PDO|null A PDO connection, or null on error
     */
    private function getConnection(string $poolName = 'default'): ?PDO
    {
        $this->activeConnection = $this->dbManager->getConnection($poolName);
        if ($this->activeConnection === null) {
            $this->setError('Connection error: ' . ($this->dbManager->getError() ?? 'Unknown error'));
            return null;
        }

        $driver = $this->activeConnection->getConnection();
        if ($driver instanceof PDO) {
            return $driver;
        }

        $this->setError('Connection did not return a PDO instance');
        // Release non-PDO connection
        $connection = $this->activeConnection;
        if ($connection !== null) {
            $this->dbManager->releaseConnection($connection);
        }
        $this->activeConnection = null;
        return null;
    }

    /**
     * Destructor ensures that resources are cleaned up
     */
    public function __destruct()
    {
        // Force rollback if a transaction is still open when the object is destroyed
        $this->secure(true);
    }

    private function debug(string $message): void
    {
        if (($_ENV['APP_ENV'] ?? '') === 'dev') {
            // Use error_log instead of echo to avoid "headers already sent" errors
            error_log('[UniversalQueryExecuter] ' . $message);
        }
    }

    public function getQuery(): ?string
    {
        return $this->query ?: null;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function setError(?string $error, array $context = []): void
    {
        if ($error === null) {
            $this->error = null;
            return;
        }

        // Add context information to error message
        if (!empty($context)) {
            $contextStr = ' [Context: ' . json_encode($context) . ']';
            $this->error = $error . $contextStr;
        } else {
            $this->error = $error;
        }
    }

    /**
     * Detect duplicate entry/unique constraint violations and set appropriate error message
     * 
     * This is the ROOT level detection - all duplicate entry errors are handled here.
     * Other classes (PdoQuery, Table, Model) just check getError() and return it.
     * 
     * @param \PDOException $e The PDO exception
     * @return string|null The error message if it's a duplicate entry error, null otherwise
     */
    private function detectAndSetDuplicateEntryError(\PDOException $e): ?string
    {
        $sqlState = (string) $e->getCode();
        $errorInfo = $e->errorInfo ?? [];
        $driverCode = isset($errorInfo[1]) ? (int) $errorInfo[1] : null;
        $errorMessage = $e->getMessage();

        // Check for duplicate key/unique constraint violations
        // MySQL: SQLSTATE 23000, Error code 1062
        // PostgreSQL: SQLSTATE 23505 (unique_violation)
        // SQLite: SQLSTATE 23000, Error code 1555 (PRIMARY KEY), 2067 (UNIQUE),
        //         or 19 (SQLITE_CONSTRAINT) when message mentions UNIQUE / PRIMARY KEY.
        // Note: Generic SQLSTATE 23000 also covers FOREIGN KEY, NOT NULL, and CHECK violations,
        // so we must NOT classify all 23000 errors as duplicate entries.
        $isSqliteUnique = ($driverCode === 19 && (
            stripos($errorMessage, 'unique') !== false ||
            stripos($errorMessage, 'primary key') !== false
        ));

        $isDuplicate = (
            $sqlState === '23505' ||
            $driverCode === 1062 ||
            $driverCode === 1555 ||
            $driverCode === 2067 ||
            $isSqliteUnique ||
            stripos($errorMessage, 'duplicate') !== false ||
            stripos($errorMessage, 'unique constraint') !== false ||
            stripos($errorMessage, 'already exists') !== false
        );

        if (!$isDuplicate) {
            return null;
        }

        // Determine operation type from query
        $leadingKeyword = $this->extractQueryLeadingKeyword($this->query);
        $isInsert = $leadingKeyword === 'INSERT';
        $isUpdate = $leadingKeyword === 'UPDATE';

        // Set appropriate error message based on operation type
        if ($isInsert) {
            $duplicateError = 'This record cannot be created because a record with the same unique information already exists. Please use different values.';
        } elseif ($isUpdate) {
            $duplicateError = 'This record cannot be updated because another record with the same unique information already exists. Please use different values.';
        } else {
            // Generic duplicate entry error for other operations
            $duplicateError = 'This operation cannot be completed because a record with the same unique information already exists. Please use different values.';
        }

        $this->setError($duplicateError);
        return $duplicateError;
    }

    /**
     * Detect foreign key constraint violations and set a user-friendly error message
     *
     * @param \PDOException $e The PDO exception
     * @return string|null The error message if it's a foreign key error, null otherwise
     */
    private function detectAndSetForeignKeyError(\PDOException $e): ?string
    {
        $sqlState = (string) $e->getCode();
        $errorInfo = $e->errorInfo ?? [];
        $driverCode = isset($errorInfo[1]) ? (int) $errorInfo[1] : null;
        $errorMessage = $e->getMessage();

        // MySQL: 1451 (cannot delete/update parent), 1452 (cannot add/update child)
        // PostgreSQL: SQLSTATE 23503 (foreign_key_violation)
        // SQLite: 787 (SQLITE_CONSTRAINT_FOREIGNKEY) or message 'FOREIGN KEY constraint failed'
        $isForeignKey = (
            $sqlState === '23503' ||
            $driverCode === 1451 ||
            $driverCode === 1452 ||
            $driverCode === 787 ||
            stripos($errorMessage, 'foreign key constraint') !== false
        );

        if (!$isForeignKey) {
            return null;
        }

        $leadingKeyword = $this->extractQueryLeadingKeyword($this->query);
        if ($leadingKeyword === 'DELETE') {
            $fkError = 'This record cannot be deleted because it has related data in other tables. Please remove the related records first.';
        } else {
            $fkError = 'This operation violates a foreign key constraint. Please ensure referenced records exist.';
        }

        $this->setError($fkError);
        return $fkError;
    }

    /**
     * Extract the leading SQL keyword after stripping leading whitespace and SQL comments.
     */
    private function extractQueryLeadingKeyword(string $query): string
    {
        $trimmed = ltrim($query);
        while ($trimmed !== '') {
            if (str_starts_with($trimmed, '--')) {
                $newlinePos = strpos($trimmed, "\n");
                $trimmed = $newlinePos === false ? '' : ltrim(substr($trimmed, $newlinePos + 1));
            } elseif (str_starts_with($trimmed, '/*')) {
                $endPos = strpos($trimmed, '*/');
                $trimmed = $endPos === false ? '' : ltrim(substr($trimmed, $endPos + 2));
            } else {
                break;
            }
        }

        if ($trimmed === '') {
            return '';
        }

        if (preg_match('/^([A-Za-z]+)/', $trimmed, $matches) === 1) {
            return strtoupper($matches[1]);
        }

        return '';
    }

    /**
     * Determine whether a SQL statement returns a result set that must remain open for fetching.
     */
    private function queryReturnsResultSet(string $query, string $leadingKeyword): bool
    {
        if ($leadingKeyword === 'PRAGMA') {
            return !str_contains($query, '=');
        }

        if (in_array($leadingKeyword, ['SELECT', 'WITH', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'VALUES', 'TABLE'], true)) {
            return true;
        }

        return preg_match('/\bRETURNING\b/i', $query) === 1;
    }

    /**
     * Prepares a new SQL query for execution
     *
     * @param string $query The SQL query string
     */
    public function query(string $query): void
    {
        $this->setError(null);
        $this->startExecutionTime = microtime(true);
        $this->endExecutionTime = null;

        if (empty($query)) {
            $this->setError('Query cannot be empty');
            return;
        }

        if (strlen($query) > 1000000) { // 1MB limit
            $this->setError('Query exceeds maximum length');
            return;
        }

        if ($this->statement) {
            $this->statement->closeCursor();
            $this->statement = null;
        }
        $this->bindings = [];
        $this->query = $query;

        try {
            if (!$this->db) {
                $this->db = $this->getConnection();
                if ($this->db === null) {
                    // Error already set by getConnection()
                    return;
                }
            }
            $this->statement = $this->db->prepare($query);
        } catch (Throwable $e) {
            $this->setError('Error preparing statement: ' . $e->getMessage());
            $this->releaseConnection(true); // Release potentially broken connection
        }
    }

    /**
     * Binds a value to a corresponding named or question mark placeholder in the SQL statement
     *
     * @param string $param Parameter identifier
     * @param mixed $value The value to bind to the parameter
     */
    public function bind(string $param, mixed $value): void
    {
        $statement = $this->statement;
        if ($statement === null) {
            if ($this->error === null) {
                $this->setError('Cannot bind parameters: No statement prepared');
            }
            return;
        }

        $this->setError(null);

        $type = match (true) {
            is_int($value) => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            is_null($value) => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };

        try {
            $statement->bindValue($param, $value, $type);
            $this->bindings[$param] = $value;
        } catch (\PDOException $e) {
            $this->setError('Error binding parameter: ' . $e->getMessage());
            // Release connection on bind error since execution won't proceed
            $this->releaseConnection(true);
        }
    }



    /**
     * Executes the prepared statement
     *
     * @return bool Returns TRUE on success or FALSE on failure
     */
    public function execute(): bool
    {
        $this->setError(null);
        $this->affectedRows = 0;
        $this->lastInsertedId = false;
        $this->startExecutionTime = microtime(true);
        $this->endExecutionTime = null;

        if (!$this->statement) {
            $this->setError('No statement prepared to execute');
            $this->endExecutionTime = microtime(true);
            // Release connection if it was acquired but statement preparation failed
            if ($this->activeConnection !== null) {
                $this->releaseConnection();
            }
            return false;
        }

        $leadingKeyword = $this->extractQueryLeadingKeyword($this->query);

        // APM tracing for database queries
        $dbSpan = [];
        $shouldTrace = false;
        $apm = $this->getApm();

        // Check if tracing is enabled (no static cache - see Fix 1 in review)
        if ($apm !== null && $apm->isEnabled() && $apm->shouldTraceDbQuery()) {
            $shouldTrace = true;

            $queryType = match ($leadingKeyword) {
                'SELECT', 'WITH' => 'SELECT',
                'INSERT' => 'INSERT',
                'UPDATE' => 'UPDATE',
                'DELETE' => 'DELETE',
                'CREATE' => 'CREATE',
                'ALTER' => 'ALTER',
                'DROP' => 'DROP',
                default => 'UNKNOWN'
            };

            // Start database query span with error handling.
            // Driver detection stays inside this try so a tracing failure cannot fail the query.
            try {
                $dbSystem = $this->db instanceof PDO
                    ? DialectResolver::resolve($this->db)->getName()
                    : 'mysql';
                $dbSpan = $apm->startSpan('database-query', [
                    'db.system' => $dbSystem,
                    'db.operation' => $queryType,
                    'db.statement' => AbstractApm::limitStringForTracing($this->query),
                    'db.parameter_count' => (string) count($this->bindings),  // Performance: count only, not json_encode
                    'db.in_transaction' => $this->inTransaction ? 'true' : 'false',
                ], ApmInterface::SPAN_KIND_CLIENT);
            } catch (\Throwable $e) {
                // Graceful degradation - don't break queries if APM fails
                if (ProjectHelper::isDevEnvironment()) {
                    error_log("APM tracing error: " . $e->getMessage());
                }
                $dbSpan = [];
                $shouldTrace = false;
            }
        }

        try {
            $this->statement->execute();
            $this->affectedRows = $this->statement->rowCount();

            $isInsert = $leadingKeyword === 'INSERT';
            $returnsResultSet = $this->queryReturnsResultSet($this->query, $leadingKeyword);

            if ($isInsert && $this->db !== null) {
                $this->lastInsertedId = $this->db->lastInsertId();
            }
            $this->endExecutionTime = microtime(true);

            // APM: End span with success details (BEFORE connection release)
            if ($shouldTrace) {
                $executionTime = $this->getExecutionTime();
                $this->endApmSpan($dbSpan, [
                    'db.rows_affected' => (string) $this->affectedRows,
                    'db.execution_time_ms' => (string) $executionTime,
                    'db.last_insert_id' => $this->lastInsertedId !== false ? (string) $this->lastInsertedId : 'none',
                ], 'OK');
            }
            if (!$this->statement) {
                $this->setError('No statement prepared to execute');
                return false;
            }

            // PERFORMANCE: Release connection immediately after write statements
            // Don't wait for destructor - release as soon as we're done
            // Queries that return a result set (SELECT, WITH, SHOW, EXPLAIN, PRAGMA, RETURNING, etc.)
            // need to keep the connection open for fetching.
            if (!$this->inTransaction && !$returnsResultSet) {
                $this->statement->closeCursor();
                $this->releaseConnection();
            }

            return true;
        } catch (\PDOException $e) {
            $this->endExecutionTime = microtime(true);

            // APM: Record exception and end span with error
            if ($shouldTrace) {
                $this->recordApmException($dbSpan, $e);
                $executionTime = $this->getExecutionTime();
                $this->endApmSpan($dbSpan, [
                    'db.execution_time_ms' => (string) $executionTime,
                ], 'ERROR');
            }
            $context = [
                'query' => $this->query,
                'bindings' => $this->bindings,
                'execution_time' => $this->getExecutionTime(),
                'in_transaction' => $this->inTransaction,
                'error_code' => $e->getCode()
            ];

            // PERFORMANCE: Log errors only in dev mode
            if (($_ENV['APP_ENV'] ?? '') === 'dev') {
                $errorDetails = json_encode(['message' => $e->getMessage(), 'code' => $e->getCode(), 'query' => $this->query, 'bindings' => $this->bindings]);
                error_log("UniversalQueryExecuter::execute() - PDO Exception: " . $errorDetails);
            }

            // Detect duplicate entry and foreign key constraint violations at the root level
            // This ensures all classes that use UniversalQueryExecuter get proper error messages
            $errorMessage = $this->detectAndSetDuplicateEntryError($e)
                ?? $this->detectAndSetForeignKeyError($e);
            if ($errorMessage === null) {
                // Not a duplicate entry or FK error, use the original exception message
                $this->setError($e->getMessage(), $context);
            }

            // Release potentially broken connection (rolling back any open transaction first)
            $this->releaseConnection(true);
            return false;
        }
    }

    public function getAffectedRows(): int
    {
        return $this->affectedRows;
    }

    public function getLastInsertedId(): false|string
    {
        return $this->lastInsertedId;
    }

    public function getExecutionTime(): float
    {
        if ($this->endExecutionTime === null) {
            return 0;
        }
        return round(($this->endExecutionTime - $this->startExecutionTime) * 1000, 2);
    }

    /**
     * @return array<object>|false
     */
    public function fetchAllObjects(): array|false
    {
        if (!$this->statement) {
            $this->setError('No statement executed.');
            return false;
        }
        try {
            $result = $this->statement->fetchAll(PDO::FETCH_OBJ);
            $this->statement->closeCursor();

            // Auto-release connection if not in transaction
            if (!$this->inTransaction) {
                $this->releaseConnection();
            }

            return $result;
        } catch (\PDOException $e) {
            $this->setError('Error fetching objects: ' . $e->getMessage());
            if (!$this->inTransaction) {
                $this->releaseConnection();
            }
            return false;
        }
    }

    /**
     * @return array<array<string, mixed>>|false
     */
    public function fetchAll(): array|false
    {
        if (!$this->statement) {
            $this->setError('No statement executed.');
            return false;
        }
        try {
            $result = $this->statement->fetchAll(PDO::FETCH_ASSOC);
            $this->statement->closeCursor();

            // Auto-release connection if not in transaction
            if (!$this->inTransaction) {
                $this->releaseConnection();
            }

            return $result;
        } catch (\PDOException $e) {
            $this->setError('Error fetching results: ' . $e->getMessage());
            if (!$this->inTransaction) {
                $this->releaseConnection();
            }
            return false;
        }
    }

    public function fetchColumn(): mixed
    {
        if (!$this->statement) {
            $this->setError('No statement executed.');
            return false;
        }
        try {
            $result = $this->statement->fetchColumn();
            $this->statement->closeCursor();

            // Auto-release connection if not in transaction
            if (!$this->inTransaction) {
                $this->releaseConnection();
            }

            return $result;
        } catch (\PDOException $e) {
            $this->setError('Error fetching column: ' . $e->getMessage());
            if (!$this->inTransaction) {
                $this->releaseConnection();
            }
            return false;
        }
    }

    /**
     * Fetches a single row as an associative array
     *
     * @return array<string, mixed>|false Returns the row as an associative array, or false on failure
     */
    public function fetchOne(): array|false
    {
        if (!$this->statement) {
            $this->setError('No statement executed.');
            return false;
        }
        try {
            $result = $this->statement->fetch(PDO::FETCH_ASSOC);
            $this->statement->closeCursor();

            // Auto-release connection if not in transaction
            if (!$this->inTransaction) {
                $this->releaseConnection();
            }

            if ($result === false) {
                return false;
            }
            /** @var array<string, mixed> $result */
            return $result;
        } catch (\PDOException $e) {
            $this->setError('Error fetching row: ' . $e->getMessage());
            if (!$this->inTransaction) {
                $this->releaseConnection();
            }
            return false;
        }
    }

    public function beginTransaction(): bool
    {
        if ($this->inTransaction) {
            $this->setError('Already in transaction');
            return false;
        }
        if ($this->db) {
            $this->setError('Cannot start transaction, a connection is already active');
            return false;
        }

        try {
            $this->db = $this->getConnection();
            if ($this->db === null || $this->activeConnection === null) {
                // Error already set by getConnection()
                return false;
            }
            if (!$this->activeConnection->beginTransaction()) {
                $this->setError('Error starting transaction: ' . ($this->activeConnection->getError() ?? 'Unknown error'));
                $this->releaseConnection(true);
                return false;
            }
            $this->inTransaction = true;
            return true;
        } catch (Throwable $e) {
            $this->setError('Error starting transaction: ' . $e->getMessage());
            $this->releaseConnection(true);
            return false;
        }
    }

    public function commit(): bool
    {
        if (!$this->inTransaction || !$this->db || $this->activeConnection === null) {
            $this->setError('No active transaction to commit');
            return false;
        }
        try {
            if (!$this->activeConnection->commit()) {
                $this->setError('Error committing transaction: ' . ($this->activeConnection->getError() ?? 'Unknown error'));
                return false;
            }
            $this->inTransaction = false;
            return true;
        } catch (Throwable $e) {
            $this->setError('Error committing transaction: ' . $e->getMessage());
            return false;
        } finally {
            $this->releaseConnection();
        }
    }

    public function rollback(): bool
    {
        if (!$this->inTransaction || !$this->db || $this->activeConnection === null) {
            $this->setError('No active transaction to rollback');
            return false;
        }
        try {
            if (!$this->activeConnection->rollback()) {
                $this->setError('Error rolling back transaction: ' . ($this->activeConnection->getError() ?? 'Unknown error'));
                return false;
            }
            $this->inTransaction = false;
            return true;
        } catch (Throwable $e) {
            $this->setError('Error rolling back transaction: ' . $e->getMessage());
            return false;
        } finally {
            $this->releaseConnection();
        }
    }

    /**
     * Securely clean up database resources
     */
    public function secure(bool $forceRollback = false): void
    {
        if ($this->inTransaction && $this->activeConnection !== null && $forceRollback) {
            try {
                $this->activeConnection->rollback();
                $this->debug("Transaction rolled back in secure()");
            } catch (Throwable $e) {
                error_log('Error during forced rollback in secure(): ' . $e->getMessage());
            }
        }
        $this->releaseConnection();
    }

    /**
     * Release the current database connection back to the pool
     */
    private function releaseConnection(bool $isBroken = false): void
    {
        if ($this->statement) {
            $this->statement->closeCursor();
            $this->statement = null;
        }
        if ($this->inTransaction && $this->activeConnection !== null) {
            try {
                if ($this->activeConnection->inTransaction()) {
                    $this->activeConnection->rollback();
                    $this->debug("Rolled back active transaction before releasing connection.");
                }
            } catch (Throwable $e) {
                error_log('Error rolling back transaction during connection release: ' . $e->getMessage());
            }
            $this->inTransaction = false;
        }
        if ($this->activeConnection !== null) {
            try {
                /** @var ConnectionInterface $connection */
                $connection = $this->activeConnection;
                $this->dbManager->releaseConnection($connection, $isBroken);
                if ($isBroken) {
                    $this->debug("Broken connection discarded from pool.");
                }
            } catch (Throwable $e) {
                error_log('Error releasing connection: ' . $e->getMessage());
            }
            $this->activeConnection = null;
        }
        $this->db = null;
        $this->inTransaction = false;
    }

    /**
     * Get information about the current database manager
     * 
     * @return array<string, mixed> Manager information
     */
    public function getManagerInfo(): array
    {
        return DatabaseManagerFactory::getManagerInfo();
    }
}
