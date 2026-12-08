<?php

declare(strict_types=1);
namespace Gemvc\Database;

use Gemvc\Database\Dialect\DialectResolver;
use Gemvc\Database\Dialect\SqlDialectInterface;
use Gemvc\Database\TableComponents\TableColumnDefinitionTrait;
use PDO;
use PDOException;

/**
 * TableGenerator automatically creates database tables from PHP objects using reflection.
 * 
 * This class analyzes object properties and creates appropriate database tables with
 * column types determined by the PHP property types. It provides a simple ORM-like
 * functionality for schema generation.
 *
 * All engine-specific SQL (identifier quoting, type mapping, introspection, DDL syntax)
 * is delegated to a SqlDialectInterface implementation, so this class works unmodified
 * against MySQL, PostgreSQL, and SQLite.
 */
class TableGenerator {
    use TableColumnDefinitionTrait;

    private ?PDO $pdo = null;
    private SqlDialectInterface $dialect;
    /** @var array<string, mixed> */
    private array $columnProperties = [];
    /** @var array<int, string> */
    private array $indexedProperties = [];
    /** @var array<int, string> */
    private array $uniqueIndexedProperties = [];
    private string $error = '';

    public function __construct(PDO $pdo, ?SqlDialectInterface $dialect = null) {
        $this->pdo = $pdo;
        $this->dialect = $dialect ?? DialectResolver::resolve($pdo);
    }

    public function getError(): string {
        return $this->error;
    }

    /**
     * Create a table from an object
     * @param object $object The object to create a table from
     * @param string|null $tableName The name of the table to create
     * @return bool True if the table was created successfully, false otherwise
     */
    public function createTableFromObject(object $object, ?string $tableName = null): bool {
        if ($object instanceof ViewTable) {
            $this->error = 'Refusing to CREATE TABLE for ViewTable. Use ViewGenerator / db:migrate on the ViewTable class.';
            return false;
        }
        if (!$tableName) {
            if (!method_exists($object, 'getTable')) {
                $this->error = 'public function getTable() not found in object';
                return false;
            }
            $tableName = $object->getTable();
            if (!$tableName) {
                $this->error = 'function getTable() returned null string. Please define it and give table a name';
                return false;
            }
        }
        
        // Process schema constraints to apply timestamp defaults
        $timestampColumns = $this->processSchemaConstraintsForDefaults($object);
        
        $reflection = new \ReflectionClass($object);
        $properties = $reflection->getProperties();
        $columns = [];
        foreach ($properties as $property) {
            $propertyName = $property->getName();
            if ($this->shouldSkipProperty($property)) continue;
            $propertyType = $this->getPropertyType($property, $object);
            $sqlType = $this->mapTypeToSqlType($propertyType, $propertyName);

            // Determine nullability
            $isNullable = false;
            if ($property->hasType()) {
                $type = $property->getType();
                if ($type instanceof \ReflectionNamedType) {
                    $isNullable = $type->allowsNull();
                }
            }
            $nullSql = $isNullable ? 'NULL' : 'NOT NULL';

            // Separate DEFAULT clause from other column properties
            $defaultClause = '';
            $otherProperties = '';
            
            if (isset($this->columnProperties[$propertyName]) && is_string($this->columnProperties[$propertyName])) {
                $properties = $this->columnProperties[$propertyName];
                
                // Extract DEFAULT clause if present - handle CURRENT_TIMESTAMP, quoted strings (including spaces), and numeric literals
                if (preg_match('/DEFAULT\s+(CURRENT_TIMESTAMP|\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|[^\s,]+)/i', $properties, $matches)) {
                    $defaultClause = ' DEFAULT ' . $matches[1];
                    // Remove DEFAULT from other properties
                    $otherProperties = preg_replace('/DEFAULT\s+(?:CURRENT_TIMESTAMP|\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|[^\s,]+)/i', '', $properties);
                    $otherProperties = trim($otherProperties ?? '');
                } else {
                    $otherProperties = $properties;
                }
            }
            
            // Build column definition: TYPE [other properties] NOT NULL [DEFAULT]
            $columnDef = $this->dialect->quoteIdentifier($propertyName) . " $sqlType";
            if (!empty($otherProperties)) {
                $columnDef .= ' ' . $otherProperties;
            }
            $columnDef .= ' ' . $nullSql;
            if (!empty($defaultClause)) {
                $columnDef .= $defaultClause;
            }
            
            $columns[] = $columnDef;
        }
        if (empty($columns)) {
            $this->error = 'No valid properties found in object to create table columns';
            return false;
        }
        $query = $this->dialect->createTableSql($tableName, $columns);
        try {
            if ($this->pdo === null) {
                $this->error = 'PDO connection is not available';
                return false;
            }
            $this->pdo->exec($query);
            return true;
        } catch (PDOException $e) {
            $this->error = $e->getMessage();
            return false;
        }
    }
    
    // makeColumnUnique(), setColumnProperties(), setNotNull(), setDefault(), addCheck(), addIndex(), removeIndex()
    // live in TableColumnDefinitionTrait.

    /**
     * Remove a column from an existing table
     * 
     * @param string $tableName The name of the table
     * @param string $columnName The name of the column to remove
     * @return bool True if successful, false otherwise
     */
    public function removeColumn(string $tableName, string $columnName): bool { 
        if (!$this->isValidTableName($tableName)) {
            $this->error = "Invalid table name format: $tableName";
            return false;
        }
        
        try {
            if ($this->pdo === null) {
                $this->error = 'PDO connection is not available';
                return false;
            }
            
            // Start transaction
            $this->pdo->beginTransaction();
            if (!$this->dialect->columnExists($this->pdo, $tableName, $columnName)) {
                $this->error = "Column '$columnName' does not exist in table '$tableName'";
                $this->pdo->rollBack();
                return false;
            }
            
            // Check if the column is part of any indexes and drop them first
            $indexes = $this->dialect->getIndexesForColumn($this->pdo, $tableName, $columnName);
            $processedIndexes = [];
            
            foreach ($indexes as $indexName) {
                // Skip already processed indexes and PRIMARY keys (dropping a primary key via
                // removeColumn() is not supported - preserved from historical behavior)
                if (in_array($indexName, $processedIndexes, true) || $indexName === 'PRIMARY') {
                    continue;
                }
                
                $this->pdo->exec($this->dialect->dropIndexSql($tableName, $indexName));
                
                $processedIndexes[] = $indexName;
            }
            
            // Remove the column
            $this->pdo->exec($this->dialect->dropColumnSql($tableName, $columnName));
            $this->pdo->commit();
            
            return true;
        } catch (PDOException $e) {
            try {
                $this->pdo->rollBack();
            } catch (\Throwable) {
                // Ignore if DDL already caused an implicit commit (e.g. MySQL)
            }
            $this->error = $e->getMessage();
            return false;
        }
    }

    /**
     * Update an existing table based on changes in object properties
     * 
     * This method compares the object's current properties with the existing table structure and:
     * - Adds columns for new properties
     * - Updates columns for properties with changed types
     * - Removes columns for properties that no longer exist (if removeExtraColumns is true)
     * 
     * @param object $object The object with updated properties
     * @param string|null $tableName The name of the table to update or null to use object's getTable() method
     * @param bool $removeExtraColumns Whether to remove columns that don't exist in the object
     * @param bool $enforceNotNull Whether to enforce NOT NULL constraints
     * @param mixed $defaultValue The default value to use if enforcing NOT NULL
     * @return bool True if the update was successful, false otherwise
     */
    public function updateTable(
        object $object,
        ?string $tableName = null,
        bool $removeExtraColumns = false,
        bool $enforceNotNull = false,
        $defaultValue = null
    ): bool {
        if ($object instanceof ViewTable) {
            $this->error = 'Refusing to update a physical table for ViewTable. Use ViewGenerator / db:migrate on the ViewTable class.';
            return false;
        }
        if (!$this->pdo) {
            $this->error = 'No PDO connection.';
            return false;
        }

        if (!$tableName) {
            if (!method_exists($object, 'getTable')) {
                $this->error = 'public function getTable() not found in object';
                return false;
            }
            $tableName = $object->getTable();
            if (!$tableName) {
                $this->error = 'function getTable() returned null string. Please define it and give table a name';
                return false;
            }
        }

        try {
            // @phpstan-ignore-next-line
            if ($this->pdo === null) {
                $this->error = 'PDO connection is not available';
                return false;
            }
            
            // Ensure we're not in a transaction
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            // Test connection before starting transaction
            $this->pdo->query('SELECT 1');
            
            // Start transaction
            $this->pdo->beginTransaction();

            // Get existing columns
            $columnMap = $this->dialect->getColumns($this->pdo, $tableName);
            if (empty($columnMap)) {
                $this->error = "Failed to describe table or table has no columns.";
                $this->pdo->rollBack();
                return false;
            }

            // Process schema constraints to apply timestamp defaults
            $timestampColumns = $this->processSchemaConstraintsForDefaults($object);
            
            $reflection = new \ReflectionClass($object);
            $properties = $reflection->getProperties();
            $objectPropertyNames = [];
            $columnsToAdd = [];
            $columnsToModify = [];
            $columnsToRemove = [];

            // Get all property names from the object
            foreach ($properties as $property) {
                $propertyName = $property->getName();
                if ($this->shouldSkipProperty($property)) continue;
                
                $objectPropertyNames[] = $propertyName;
                $propertyType = $this->getPropertyType($property, $object);
                $sqlType = $this->mapTypeToSqlType($propertyType, $propertyName);
                
                // Determine nullability
                $isNullable = false;
                if ($property->hasType()) {
                    $type = $property->getType();
                    if ($type instanceof \ReflectionNamedType) {
                        $isNullable = $type->allowsNull();
                    }
                }
                $nullSql = $isNullable ? 'NULL' : 'NOT NULL';

                // Separate DEFAULT clause from other column properties
                $defaultClause = '';
                $otherProperties = '';
                
                if (isset($this->columnProperties[$propertyName]) && is_string($this->columnProperties[$propertyName])) {
                    $properties = $this->columnProperties[$propertyName];
                    
                    // Extract DEFAULT clause if present - handle CURRENT_TIMESTAMP, quoted strings (including spaces), and numeric literals
                    if (preg_match('/DEFAULT\s+(CURRENT_TIMESTAMP|\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|[^\s,]+)/i', $properties, $matches)) {
                        $defaultClause = ' DEFAULT ' . $matches[1];
                        // Remove DEFAULT from other properties
                        $otherProperties = preg_replace('/DEFAULT\s+(?:CURRENT_TIMESTAMP|\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|[^\s,]+)/i', '', $properties);
                        $otherProperties = trim($otherProperties ?? '');
                    } else {
                        $otherProperties = $properties;
                    }
                }
                
                // Build column definition: TYPE [other properties] NOT NULL [DEFAULT]
                $columnDef = $sqlType;
                if (!empty($otherProperties)) {
                    $columnDef .= ' ' . $otherProperties;
                }
                $columnDef .= ' ' . $nullSql;
                if (!empty($defaultClause)) {
                    $columnDef .= $defaultClause;
                }

                if (!isset($columnMap[$propertyName])) {
                    $columnsToAdd[] = [
                        'name' => $propertyName,
                        'definition' => $columnDef
                    ];
                } else {
                    if ($propertyName === 'id') continue;
                    
                    // Compare types more accurately
                    $existingType = $this->dialect->toCanonicalType($columnMap[$propertyName]['type']);
                    $newTypeToken = strtolower(preg_replace('/\s+.*$/', '', $sqlType) ?? '');
                    $newType = $this->dialect->toCanonicalType($newTypeToken);
                    
                    $existingNull = $columnMap[$propertyName]['nullable'];
                    $newNull = $isNullable; // from Reflection
                    
                    // Check if DEFAULT value needs to be updated
                    $existingDefault = $columnMap[$propertyName]['default'];
                    $needsDefaultUpdate = false;
                    
                    // Check if this column should have DEFAULT CURRENT_TIMESTAMP based on schema constraints
                    $shouldHaveTimestampDefault = in_array($propertyName, $timestampColumns, true);
                    
                    if ($shouldHaveTimestampDefault) {
                        // This column should have DEFAULT CURRENT_TIMESTAMP
                        $hasCurrentTimestamp = $existingDefault !== null && (
                            stripos((string)$existingDefault, 'CURRENT_TIMESTAMP') !== false ||
                            $existingDefault === 'CURRENT_TIMESTAMP'
                        );
                        $needsDefaultUpdate = !$hasCurrentTimestamp;
                    } elseif (!empty($defaultClause)) {
                        // Check if we need DEFAULT CURRENT_TIMESTAMP from extracted clause
                        $wantsCurrentTimestamp = stripos($defaultClause, 'CURRENT_TIMESTAMP') !== false;
                        if ($wantsCurrentTimestamp) {
                            $hasCurrentTimestamp = $existingDefault !== null && (
                                stripos((string)$existingDefault, 'CURRENT_TIMESTAMP') !== false ||
                                $existingDefault === 'CURRENT_TIMESTAMP'
                            );
                            $needsDefaultUpdate = !$hasCurrentTimestamp;
                        }
                    }

                    if ($existingType !== $newType || $existingNull !== $newNull || $needsDefaultUpdate) {
                        // If changing from NULL to NOT NULL
                        if ($existingNull && !$newNull && $enforceNotNull) {
                            // Check for NULLs in the column
                            $q = $this->dialect->quoteIdentifier($tableName);
                            $qc = $this->dialect->quoteIdentifier($propertyName);
                            $stmt = $this->pdo->query("SELECT COUNT(*) FROM {$q} WHERE {$qc} IS NULL");
                            $nullCount = $stmt !== false ? $stmt->fetchColumn() : 0;
                            if ($nullCount > 0) {
                                if ($defaultValue !== null) {
                                    // Update NULLs to default value
                                    if (is_string($defaultValue)) {
                                        $defaultSql = $this->pdo->quote($defaultValue);
                                        $this->pdo->exec("UPDATE {$q} SET {$qc} = $defaultSql WHERE {$qc} IS NULL");
                                    } else {
                                        $defaultSql = var_export($defaultValue, true);
                                        $this->pdo->exec("UPDATE {$q} SET {$qc} = $defaultSql WHERE {$qc} IS NULL");
                                    }
                                } else {
                                    $this->error = "Cannot set `$propertyName` to NOT NULL: $nullCount NULL values exist. Use --default to set a value.";
                                    if ($this->pdo->inTransaction()) {
                                        $this->pdo->rollBack();
                                    }
                                    return false;
                                }
                            }
                            // Now safe to alter column
                            // Build the DEFAULT clause with proper ordering
                            $finalDefaultClause = null;
                            if (!empty($defaultClause)) {
                                $finalDefaultClause = $defaultClause;
                            } elseif ($needsDefaultUpdate && $shouldHaveTimestampDefault) {
                                $finalDefaultClause = ' DEFAULT CURRENT_TIMESTAMP';
                            }
                            $columnsToModify[] = [
                                'name' => $propertyName,
                                'sqlType' => $sqlType,
                                'otherProperties' => $otherProperties,
                                'nullable' => false,
                                'defaultClause' => $finalDefaultClause,
                            ];
                        } else {
                            // Build the DEFAULT clause with proper ordering
                            $finalDefaultClause = null;
                            if (!empty($defaultClause)) {
                                $finalDefaultClause = $defaultClause;
                            } elseif ($needsDefaultUpdate) {
                                // Add DEFAULT CURRENT_TIMESTAMP if needed (either from timestamp constraint or extracted clause)
                                if ($shouldHaveTimestampDefault) {
                                    $finalDefaultClause = ' DEFAULT CURRENT_TIMESTAMP';
                                } elseif (isset($this->columnProperties[$propertyName]) && 
                                         is_string($this->columnProperties[$propertyName]) &&
                                         stripos($this->columnProperties[$propertyName], 'DEFAULT CURRENT_TIMESTAMP') !== false) {
                                    // Fallback: check columnProperties directly
                                    $finalDefaultClause = ' DEFAULT CURRENT_TIMESTAMP';
                                }
                            }
                            $columnsToModify[] = [
                                'name' => $propertyName,
                                'sqlType' => $sqlType,
                                'otherProperties' => $otherProperties,
                                'nullable' => $newNull,
                                'defaultClause' => $finalDefaultClause,
                            ];
                        }
                    }
                }
            }

            // Find columns to remove if removeExtraColumns is true
            if ($removeExtraColumns) {
                foreach ($columnMap as $columnName => $column) {
                    // Skip 'id' column and columns that exist in the object
                    if ($columnName === 'id' || in_array($columnName, $objectPropertyNames)) {
                        continue;
                    }
                    $columnsToRemove[] = $columnName;
                }
            }

            // If no changes needed, commit and return
            if (empty($columnsToAdd) && empty($columnsToModify) && empty($columnsToRemove)) {
                $this->pdo->commit();
                return true;
            }

            // Execute all changes
            foreach ($columnsToAdd as $column) {
                $name = $column['name'];
                $definition = $column['definition'];
                $this->pdo->exec($this->dialect->addColumnSql($tableName, $name, $definition));
            }

            foreach ($columnsToModify as $column) {
                $statements = $this->dialect->alterColumnSql(
                    $tableName,
                    $column['name'],
                    $column['sqlType'],
                    $column['otherProperties'],
                    $column['nullable'],
                    $column['defaultClause']
                );
                if (empty($statements)) {
                    // Unsupported by this engine (e.g. SQLite can't ALTER COLUMN type/nullability
                    // without a full table rebuild) - skip with a clear signal rather than
                    // attempting invalid SQL.
                    $this->error = "Skipped altering column `{$column['name']}`: not supported by the '{$this->dialect->getName()}' dialect without a full table rebuild.";
                    continue;
                }
                foreach ($statements as $statement) {
                    $this->pdo->exec($statement);
                }
            }

            foreach ($columnsToRemove as $columnName) {
                $this->pdo->exec($this->dialect->dropColumnSql($tableName, $columnName));
            }

            // Commit the transaction
            $this->pdo->commit();
            return true;

        } catch (PDOException $e) {
            // Rollback on error
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->error = $e->getMessage();
            return false;
        }
    }

    // Reflection/type mapping helpers and makeColumnsUniqueTogether() live in TableColumnDefinitionTrait.
} 