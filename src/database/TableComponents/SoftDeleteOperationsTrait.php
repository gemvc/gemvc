<?php

declare(strict_types=1);

namespace Gemvc\Database\TableComponents;

/**
 * Soft delete / restore for tables that have a `deleted_at` column.
 *
 * Prefer `safeDeleteQuery()` over hard `deleteByIdQuery()` when soft delete is required.
 * `restoreQuery()` clears `deleted_at`. Also provides activate/deactivate when `is_active` exists.
 */
trait SoftDeleteOperationsTrait
{
    /**
     * Soft-delete: SET deleted_at = NOW() for the current primary key.
     *
     * @return static|null Current instance on success, null on error
     */
    public function safeDeleteQuery(): ?static
    {
        $pkColumn = $this->getPrimaryKeyColumn();
        $pkValue = $this->getPrimaryKeyValue();
        
        if ($pkValue === null) {
            $this->setError("Primary key '{$pkColumn}' must be set for safe delete");
            return null;
        }
        
        if (!$this->validatePrimaryKey($pkValue, 'safe delete')) {
            return null;
        }
        
        if (!$this->validateProperties(['deleted_at'])) {
            $this->setError("For safe delete, deleted_at must exist in the Database table and object");
            return null;
        }
        
        $binds = [":{$pkColumn}" => $pkValue];
        $query = "UPDATE {$this->getTable()} SET deleted_at = CURRENT_TIMESTAMP WHERE {$pkColumn} = :{$pkColumn}";
        
        $hasIsActive = property_exists($this, 'is_active');
        $isActiveBool = $hasIsActive && $this->isBooleanProperty('is_active');
        if ($hasIsActive) {
            $query = "UPDATE {$this->getTable()} SET deleted_at = CURRENT_TIMESTAMP, is_active = :is_active WHERE {$pkColumn} = :{$pkColumn}";
            $binds[':is_active'] = $isActiveBool ? false : 0;
        }
        
        $result = $this->getPdoQuery()->updateQuery($query, $binds);
        
        if ($result === null) {
            $currentError = $this->getError();
            $this->setError("Safe delete failed in {$this->getTable()}: {$currentError}");
            return null;
        }
        
        if (property_exists($this, 'deleted_at')) {
            $this->deleted_at = date('Y-m-d H:i:s');
        }
        
        // Only set is_active if the property exists
        if ($hasIsActive) {
            $this->is_active = $isActiveBool ? false : 0;
        }
        
        return $this;
    }

    /**
     * Restores a soft-deleted record
     * 
     * @return static|null Current instance on success, null on error
     */
    public function restoreQuery(): ?static
    {
        $pkColumn = $this->getPrimaryKeyColumn();
        $pkValue = $this->getPrimaryKeyValue();
        
        if ($pkValue === null) {
            $this->setError("Primary key '{$pkColumn}' must be set for restore");
            return null;
        }
        
        if (!$this->validatePrimaryKey($pkValue, 'restore')) {
            return null;
        }
        
        if (!$this->validateProperties(['deleted_at'])) {
            $this->setError("For restore operation, deleted_at must exist in the Database table and object");
            return null;
        }
        
        $query = "UPDATE {$this->getTable()} SET deleted_at = NULL WHERE {$pkColumn} = :{$pkColumn}";
               
        $result = $this->getPdoQuery()->updateQuery($query, [":{$pkColumn}" => $pkValue]);
        
        if ($result === null) {
            $currentError = $this->getError();
            $this->setError("Restore failed in {$this->getTable()}: {$currentError}");
            return null;
        }
        
        if (property_exists($this, 'deleted_at')) {
            $this->deleted_at = null;
        }       
        return $this;
    }

    /**
     * Sets is_active to 1/true (activate record)
     * 
     * @param int|string $id Record ID to activate
     * @return int|null Number of affected rows on success, null on error
     */
    public function activateQuery(int|string $id): ?int
    {
        if (!$this->validateProperties(['is_active'])) {
            $this->setError('is_active column is not present in the table');
            return null;
        }

        $pkColumn = $this->getPrimaryKeyColumn();
        
        if (!$this->validatePrimaryKey($id, 'activate')) {
            return null;
        }

        $activeVal = $this->isBooleanProperty('is_active') ? true : 1;
        $result = $this->getPdoQuery()->updateQuery(
            "UPDATE {$this->getTable()} SET is_active = :is_active WHERE {$pkColumn} = :{$pkColumn}", 
            [':is_active' => $activeVal, ":{$pkColumn}" => $id]
        );
        
        if ($result === null) {
            $currentError = $this->getError();
            $this->setError("Activate failed in {$this->getTable()}: {$currentError}");
            return null;
        }
        
        return $result;
    }

    /**
     * Sets is_active to 0/false (deactivate record)
     * 
     * @param int|string $id Record ID to deactivate
     * @return int|null Number of affected rows on success, null on error
     */
    public function deactivateQuery(int|string $id): ?int
    {
        if (!$this->validateProperties(['is_active'])) {
            $this->setError('is_active column is not present in the table');
            return null;
        }

        $pkColumn = $this->getPrimaryKeyColumn();
        
        if (!$this->validatePrimaryKey($id, 'deactivate')) {
            return null;
        }

        $inactiveVal = $this->isBooleanProperty('is_active') ? false : 0;
        $result = $this->getPdoQuery()->updateQuery(
            "UPDATE {$this->getTable()} SET is_active = :is_active WHERE {$pkColumn} = :{$pkColumn}", 
            [':is_active' => $inactiveVal, ":{$pkColumn}" => $id]
        );
        
        if ($result === null) {
            $currentError = $this->getError();
            $this->setError("Deactivate failed in {$this->getTable()}: {$currentError}");
            return null;
        }
        
        return $result;
    }

    /**
     * Check whether a declared property on this table is typed as bool.
     */
    private function isBooleanProperty(string $propertyName): bool
    {
        if (!property_exists($this, $propertyName)) {
            return false;
        }
        $ref = new \ReflectionProperty($this, $propertyName);
        $type = $ref->getType();
        return $type instanceof \ReflectionNamedType && $type->getName() === 'bool';
    }
}

