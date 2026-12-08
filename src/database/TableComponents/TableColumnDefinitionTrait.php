<?php

declare(strict_types=1);

namespace Gemvc\Database\TableComponents;

use PDOException;

/**
 * Column property builder, index/unique DDL mutations, and reflection-to-SQL type mapping
 * extracted from {@see \Gemvc\Database\TableGenerator} to follow Single Responsibility Principle.
 */
trait TableColumnDefinitionTrait
{
    /**
     * Make a column unique by creating a unique index on it
     *
     * @param string $tableName The name of the table
     * @param string $columnName The name of the column to make unique
     * @param bool $dropExistingIndex Whether to drop any existing index on this column first
     * @return bool True if successful, false otherwise
     */
    public function makeColumnUnique(string $tableName, string $columnName, bool $dropExistingIndex = true): bool
    {
        if (!$this->isValidTableName($tableName)) {
            $this->error = "Invalid table name format: $tableName";
            return false;
        }

        // Generate the index name
        $indexName = "uidx_{$tableName}_{$columnName}";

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

            // If requested, drop any existing indexes on this column
            if ($dropExistingIndex) {
                $indexes = $this->dialect->getIndexesForColumn($this->pdo, $tableName, $columnName);

                foreach ($indexes as $existingIndexName) {
                    if ($existingIndexName !== 'PRIMARY') {
                        $this->pdo->exec($this->dialect->dropIndexSql($tableName, $existingIndexName));
                    }
                }
            }

            // Create the unique index
            $this->pdo->exec($this->dialect->createUniqueIndexSql($tableName, $indexName, [$columnName]));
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
     * Set column properties like NOT NULL, DEFAULT value, CHECK constraints, etc.
     *
     * @param string $propertyName The name of the property
     * @param string $columnProperties SQL properties to add to the column definition
     * @return self For method chaining
     */
    public function setColumnProperties(string $propertyName, string $columnProperties): self
    {
        $this->columnProperties[$propertyName] = $columnProperties;
        return $this;
    }

    /**
     * Set a column as NOT NULL
     *
     * @param string $propertyName The name of the property
     * @return self For method chaining
     */
    public function setNotNull(string $propertyName): self
    {
        $properties = $this->columnProperties[$propertyName] ?? '';
        if (is_string($properties) && strpos($properties, 'NOT NULL') === false) {
            $this->columnProperties[$propertyName] = trim($properties . ' NOT NULL');
        } elseif (!is_string($properties)) {
            $this->columnProperties[$propertyName] = 'NOT NULL';
        }
        return $this;
    }

    /**
     * Set a default value for a column
     *
     * @param string $propertyName The name of the property
     * @param mixed $defaultValue The default value
     * @return self For method chaining
     */
    public function setDefault(string $propertyName, mixed $defaultValue): self
    {
        $properties = $this->columnProperties[$propertyName] ?? '';

        // Handle different types of default values
        if (is_string($defaultValue)) {
            if (
                strtoupper($defaultValue) === 'CURRENT_TIMESTAMP'
                || strtoupper($defaultValue) === 'CURRENT_TIMESTAMP()'
                || preg_match('/^[A-Z_]+\(\)$/', strtoupper($defaultValue))
            ) {
                $defaultSql = "DEFAULT " . $defaultValue;
            } else {
                $defaultSql = "DEFAULT '" . $this->escapeString($defaultValue) . "'";
            }
        } elseif (is_bool($defaultValue)) {
            $defaultSql = "DEFAULT " . ($defaultValue ? '1' : '0');
        } elseif (is_null($defaultValue)) {
            $defaultSql = "DEFAULT NULL";
        } else {
            $defaultSql = "DEFAULT " . var_export($defaultValue, true);
        }

        // Remove any existing DEFAULT clause
        if (is_string($properties)) {
            if (preg_match('/DEFAULT\s+[^,]+/', $properties)) {
                $properties = preg_replace('/DEFAULT\s+[^,]+/', $defaultSql, $properties);
            } else {
                $properties = trim($properties . ' ' . $defaultSql);
            }
        } else {
            $properties = $defaultSql;
        }

        $this->columnProperties[$propertyName] = $properties;
        return $this;
    }

    /**
     * Add a CHECK constraint to a column
     *
     * @param string $propertyName The name of the property
     * @param string $checkExpression The SQL expression for the check constraint
     * @return self For method chaining
     */
    public function addCheck(string $propertyName, string $checkExpression): self
    {
        $properties = $this->columnProperties[$propertyName] ?? '';
        $checkSql = "CHECK ($checkExpression)";

        if (is_string($properties)) {
            $this->columnProperties[$propertyName] = trim($properties . ' ' . $checkSql);
        } else {
            $this->columnProperties[$propertyName] = $checkSql;
        }
        return $this;
    }

    /**
     * Escape a string for SQL
     *
     * @param string $value The string to escape
     * @return string The escaped string
     */
    private function escapeString(string $value): string
    {
        return str_replace("'", "''", $value);
    }

    /**
     * Mark a property to be indexed in the database
     *
     * @param string $propertyName The name of the property to index
     * @param bool $unique Whether the index should be unique
     * @return self For method chaining
     */
    public function addIndex(string $propertyName, bool $unique = false): self
    {
        if ($unique) {
            $this->uniqueIndexedProperties[] = $propertyName;
        } else {
            $this->indexedProperties[] = $propertyName;
        }
        return $this;
    }

    /**
     * Remove indexing from a property
     *
     * @param string $propertyName The name of the property to remove indexing from
     * @return self For method chaining
     */
    public function removeIndex(string $propertyName): self
    {
        $this->indexedProperties = array_filter($this->indexedProperties, function ($prop) use ($propertyName) {
            return $prop !== $propertyName;
        });

        $this->uniqueIndexedProperties = array_filter($this->uniqueIndexedProperties, function ($prop) use ($propertyName) {
            return $prop !== $propertyName;
        });

        return $this;
    }

    /**
     * Check if a property should be skipped during table generation/update
     *
     * @param \ReflectionProperty $property The property to check
     * @return bool True if the property should be skipped
     */
    private function shouldSkipProperty(\ReflectionProperty $property): bool
    {
        if ($property->isStatic()) {
            return true;
        }

        if (str_starts_with($property->getName(), '_')) {
            return true;
        }

        if ($property->isReadOnly() && $property->isPublic()) {
            return true;
        }

        return false;
    }

    /**
     * Get the type of a property
     *
     * @param \ReflectionProperty $property The property to get the type of
     * @param object $object The object instance (for value type detection)
     * @return string The property type
     */
    private function getPropertyType(\ReflectionProperty $property, object $object): string
    {
        $propertyName = $property->getName();

        // FIRST: Check $_type_map if it exists (allows overriding PHP property types)
        try {
            $reflection = new \ReflectionClass($object);
            if ($reflection->hasProperty('_type_map')) {
                $typeMapProperty = $reflection->getProperty('_type_map');
                $typeMap = $typeMapProperty->getValue($object);
                if (is_array($typeMap) && isset($typeMap[$propertyName]) && is_string($typeMap[$propertyName])) {
                    return $typeMap[$propertyName];
                }
            }
        } catch (\Error | \Exception $e) {
            // Silently handle errors - fall through to PHP property type
        }

        // SECOND: Try to get type from PHP property type declaration
        if ($property->hasType()) {
            $type = $property->getType();
            if ($type instanceof \ReflectionNamedType) {
                return $type->getName();
            }
        }

        // THIRD: Fallback to runtime type detection if property is accessible and initialized
        try {
            if ($property->isInitialized($object)) {
                $value = $property->getValue($object);
                $type = gettype($value);

                if ($type === 'object' && $value instanceof \DateTime) {
                    return 'DateTime';
                }

                return $type;
            }
        } catch (\Error | \Exception $e) {
            // Silently handle errors from accessing uninitialized properties
        }

        return 'unknown';
    }

    /**
     * Map PHP type to SQL column type
     *
     * @param string $phpType The PHP type
     * @param string $propertyName The property name (for special handling)
     * @return string The SQL column type
     */
    private function mapTypeToSqlType(string $phpType, string $propertyName): string
    {
        $baseType = str_starts_with($phpType, '?') ? substr($phpType, 1) : $phpType;

        if (strtolower($propertyName) === 'id') {
            return $this->dialect->idColumnDefinition();
        }
        if (
            str_ends_with(strtolower($propertyName), '_id')
            && in_array(strtolower($baseType), ['int', 'integer'], true)
        ) {
            return $this->dialect->foreignKeyColumnType();
        }
        if (str_ends_with(strtolower($propertyName), 'email')) {
            return 'VARCHAR(320)';
        }

        return $this->dialect->toEngineType($baseType);
    }

    /**
     * Process schema constraints to apply DEFAULT CURRENT_TIMESTAMP for timestamp columns
     *
     * @param object $object The table object with defineSchema() method
     * @return array<string> Array of column names that should have DEFAULT CURRENT_TIMESTAMP
     */
    private function processSchemaConstraintsForDefaults(object $object): array
    {
        $timestampColumns = [];

        if (!method_exists($object, 'defineSchema')) {
            return $timestampColumns;
        }

        try {
            $schemaDefinition = $object->defineSchema();
            if (!is_array($schemaDefinition)) {
                return $timestampColumns;
            }

            foreach ($schemaDefinition as $constraint) {
                if (is_object($constraint) && method_exists($constraint, 'toArray')) {
                    $constraintData = $constraint->toArray();

                    if (
                        isset($constraintData['type']) && $constraintData['type'] === 'index'
                        && isset($constraintData['timestamp']) && !empty($constraintData['timestamp'])
                    ) {
                        $columns = $constraintData['columns'] ?? null;
                        if ($columns === null) {
                            continue;
                        }

                        $columnNames = is_array($columns) ? $columns : [$columns];

                        foreach ($columnNames as $columnName) {
                            if (is_string($columnName)) {
                                $this->setTimestampDefault($columnName);
                                $timestampColumns[] = $columnName;
                            }
                        }
                    }
                }
            }
        } catch (\Exception $e) {
            // Silently fail - schema processing errors shouldn't break table creation
        }

        return $timestampColumns;
    }

    /**
     * Set DEFAULT CURRENT_TIMESTAMP for a column
     *
     * @param string $propertyName The name of the property/column
     * @return void
     */
    private function setTimestampDefault(string $propertyName): void
    {
        $this->setDefault($propertyName, 'CURRENT_TIMESTAMP');
    }

    /**
     * Validate if the table name is in a valid format
     *
     * @param string $tableName The table name to validate
     * @return bool True if the table name is valid
     */
    private function isValidTableName(string $tableName): bool
    {
        return (bool) preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $tableName);
    }

    /**
     * Create a unique constraint across multiple columns
     *
     * @param string $tableName The name of the table
     * @param array<string> $columnNames Array of column names to include in the unique constraint
     * @param string|null $indexName Optional custom name for the index (defaults to auto-generated name)
     * @param bool $dropExistingIndexes Whether to drop any existing indexes on these columns
     * @return bool True if successful, false otherwise
     */
    public function makeColumnsUniqueTogether(string $tableName, array $columnNames, ?string $indexName = null, bool $dropExistingIndexes = true): bool
    {
        if (empty($columnNames)) {
            $this->error = "No column names provided for combined unique index";
            return false;
        }

        if (!$this->isValidTableName($tableName)) {
            $this->error = "Invalid table name format: $tableName";
            return false;
        }

        if ($indexName === null) {
            $columnsStr = implode('_', array_map(function ($col) {
                return substr($col, 0, 5);
            }, $columnNames));

            $indexName = "uidx_{$tableName}_{$columnsStr}";

            if (strlen($indexName) > 64) {
                $indexName = substr($indexName, 0, 60) . '_idx';
            }
        }

        try {
            if ($this->pdo === null) {
                $this->error = 'PDO connection is not available';
                return false;
            }

            $this->pdo->beginTransaction();
            foreach ($columnNames as $columnName) {
                if (!$this->dialect->columnExists($this->pdo, $tableName, $columnName)) {
                    $this->error = "Column '$columnName' does not exist in table '$tableName'";
                    $this->pdo->rollBack();
                    return false;
                }
            }

            if ($dropExistingIndexes) {
                $indexesToDrop = [];

                foreach ($columnNames as $columnName) {
                    $indexes = $this->dialect->getIndexesForColumn($this->pdo, $tableName, $columnName);

                    foreach ($indexes as $existingIndexName) {
                        if ($existingIndexName !== 'PRIMARY') {
                            $indexesToDrop[$existingIndexName] = true;
                        }
                    }
                }

                foreach (array_keys($indexesToDrop) as $indexToDrop) {
                    $this->pdo->exec($this->dialect->dropIndexSql($tableName, $indexToDrop));
                }
            }

            $this->pdo->exec($this->dialect->createUniqueIndexSql($tableName, $indexName, $columnNames));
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
}
