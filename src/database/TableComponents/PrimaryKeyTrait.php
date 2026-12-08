<?php

declare(strict_types=1);

namespace Gemvc\Database\TableComponents;

/**
 * Primary key detection, configuration, UUID generation, and validation trait for Table.
 *
 * Extracted from {@see \Gemvc\Database\Table} to follow Single Responsibility Principle
 * with zero runtime delegation overhead.
 */
trait PrimaryKeyTrait
{
    /**
     * Detect and set primary key configuration
     *
     * Logic:
     * 1. If 'id' property exists in child class → use 'id' (int)
     * 2. Else if setPrimaryKey() was called → use configuration
     * 3. Else → default to 'id' (int) for backward compatibility
     *
     * @return void
     */
    private function _detectPrimaryKey(): void
    {
        // Step 1: Check if 'id' property exists in child class
        if (property_exists($this, 'id')) {
            $this->_primaryKeyColumn = 'id';
            $this->_primaryKeyType = 'int';
            $this->_primaryKeyAutoGenerate = false;
            return;
        }

        // Step 2: Check if setPrimaryKey() was called (configuration exists)
        if ($this->_primaryKeyConfig !== null) {
            /** @var array{column: string, type: string, auto_generate: bool} $config */
            $config = $this->_primaryKeyConfig;
            $this->_primaryKeyColumn = $config['column'];
            $this->_primaryKeyType = $config['type'];
            $this->_primaryKeyAutoGenerate = $config['auto_generate'];
            return;
        }

        // Step 3: Default to 'id' (int) for backward compatibility
        // Even if property doesn't exist, we default to 'id' for SQL queries
        $this->_primaryKeyColumn = 'id';
        $this->_primaryKeyType = 'int';
        $this->_primaryKeyAutoGenerate = false;
    }

    /**
     * Get primary key column name
     *
     * @return string Primary key column name
     */
    protected function getPrimaryKeyColumn(): string
    {
        return $this->_primaryKeyColumn ?? 'id';
    }

    /**
     * Get primary key type
     *
     * @return string Primary key type: 'int', 'string', 'uuid'
     */
    protected function getPrimaryKeyType(): string
    {
        return $this->_primaryKeyType ?? 'int';
    }

    /**
     * Check if primary key auto-generates (UUID)
     *
     * @return bool True if auto-generates
     */
    protected function isPrimaryKeyAutoGenerate(): bool
    {
        return $this->_primaryKeyAutoGenerate;
    }

    /**
     * Configure primary key column and type
     *
     * By default, tables use 'id' (int) as primary key. This method allows
     * you to configure a different column name and/or type.
     *
     * **Types:**
     * - `'int'` - Integer primary key (default, auto-increment)
     * - `'string'` - String primary key (must be set manually)
     * - `'uuid'` - UUID primary key (auto-generated if not set)
     *
     * @param string $column Column name (default: 'id')
     * @param string $type Type: 'int', 'string', 'uuid' (default: 'int')
     * @return self For method chaining
     */
    public function setPrimaryKey(string $column = 'id', string $type = 'int'): self
    {
        // Validate type
        if (!in_array($type, ['int', 'string', 'uuid'], true)) {
            $this->setError("Invalid primary key type: {$type}. Must be 'int', 'string', or 'uuid'");
            return $this;
        }

        // Validate column name
        if (empty(trim($column))) {
            $this->setError("Primary key column name cannot be empty");
            return $this;
        }

        $this->_primaryKeyConfig = [
            'column' => $column,
            'type' => $type,
            'auto_generate' => ($type === 'uuid'),
        ];

        // Update detected values immediately
        $this->_primaryKeyColumn = $column;
        $this->_primaryKeyType = $type;
        $this->_primaryKeyAutoGenerate = ($type === 'uuid');

        return $this;
    }

    /**
     * Get primary key configuration
     * Returns default ['id', 'int'] if not configured
     *
     * @return array{column: string, type: string, auto_generate: bool}
     */
    protected function getPrimaryKeyConfig(): array
    {
        if ($this->_primaryKeyConfig === null) {
            // Default: 'id' (int) - backward compatible
            /** @var array{column: string, type: string, auto_generate: bool} */
            return [
                'column' => 'id',
                'type' => 'int',
                'auto_generate' => false,
            ];
        }
        /** @var array{column: string, type: string, auto_generate: bool} */
        return $this->_primaryKeyConfig;
    }

    /**
     * Get primary key value from current object
     * Auto-generates UUID if needed and type is 'uuid'
     *
     * @return int|string|null Primary key value, or null if property doesn't exist
     */
    protected function getPrimaryKeyValue(): int|string|null
    {
        $column = $this->getPrimaryKeyColumn();

        // Check if property exists
        if (!property_exists($this, $column)) {
            return null;
        }

        // Safely read typed properties that may not be initialized yet (e.g. public string $uuid; or public int $id;)
        $reflection = new \ReflectionProperty($this, $column);
        $value = $reflection->isInitialized($this) ? $this->$column : null;

        // Auto-generate UUID if needed
        if ($this->getPrimaryKeyType() === 'uuid' && ($value === null || $value === '')) {
            $value = $this->generateUuid();
            $this->setPrimaryKeyValue($value);
        }

        return is_int($value) || is_string($value) ? $value : null;
    }

    /**
     * Set primary key value on current object
     *
     * @param int|string $value Primary key value
     * @return void
     */
    protected function setPrimaryKeyValue(int|string $value): void
    {
        $column = $this->getPrimaryKeyColumn();

        if (property_exists($this, $column)) {
            $this->$column = $value;
        }
    }

    /**
     * Generate a cryptographically secure UUID v4 string (RFC 4122)
     *
     * @return string UUID v4 string
     */
    protected function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40); // version 4
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80); // variant RFC 4122

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Validate primary key value
     *
     * Delegates to TableValidator for primary key validation.
     *
     * @param int|string|null $value Primary key value to validate
     * @param string $operation Operation name for error message
     * @return bool True if primary key is valid
     */
    protected function validatePrimaryKey(int|string|null $value, string $operation = 'operation'): bool
    {
        return $this->getTableValidator()->validatePrimaryKey(
            $value,
            $this->getPrimaryKeyColumn(),
            $this->getPrimaryKeyType(),
            $operation
        );
    }
}
