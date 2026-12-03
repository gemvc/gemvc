<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use Gemvc\Database\DatabaseManagerFactory;
use Gemvc\Database\Dialect\MysqlDialect;
use Gemvc\Database\Dialect\PostgresDialect;
use Gemvc\Database\PdoQuery;
use Gemvc\Database\Query\Delete;
use Gemvc\Database\Query\Insert;
use Gemvc\Database\Query\Select;
use Gemvc\Database\Query\Update;
use Gemvc\Database\Schema;
use Gemvc\Database\SchemaGenerator;
use Gemvc\Database\SqlEnumCondition;
use Gemvc\Database\Table;
use Gemvc\Database\TableComponents\ConnectionManager;
use Gemvc\Database\TableComponents\PropertyCaster;
use Gemvc\Database\TableGenerator;
use Gemvc\Database\UniversalQueryExecuter;
use Gemvc\Database\ViewTable;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Regression tests for database layer bug fixes.
 */
class DatabaseBugFixesTest extends TestCase
{
    private ?string $sqliteDbPath = null;

    protected function tearDown(): void
    {
        DatabaseManagerFactory::resetInstance();
        if ($this->sqliteDbPath !== null && file_exists($this->sqliteDbPath)) {
            @unlink($this->sqliteDbPath);
            $this->sqliteDbPath = null;
        }
        unset($_ENV['DB_DRIVER'], $_ENV['DB_NAME'], $_ENV['DB_HOST'], $_ENV['DB_USER'], $_ENV['DB_PASSWORD']);
        parent::tearDown();
    }

    private function configureSqliteEnv(): PDO
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite driver not available');
        }

        $this->sqliteDbPath = tempnam(sys_get_temp_dir(), 'gemvc_bugfix_') . '.sqlite';
        DatabaseManagerFactory::resetInstance();
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_NAME'] = $this->sqliteDbPath;
        $_ENV['DB_HOST'] = '';
        $_ENV['DB_USER'] = '';
        $_ENV['DB_PASSWORD'] = '';

        $pdo = new PDO('sqlite:' . $this->sqliteDbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    // -------------------------------------------------------------------------
    // QueryBuilder / WhereTrait / Insert / Update / Select / Delete
    // -------------------------------------------------------------------------

    public function testWhereOrGeneratesValidSqlWithoutAndOr(): void
    {
        $select = (new Select(['*']))
            ->from('users')
            ->whereEqual('status', 'active')
            ->whereOr('status', 'pending');

        $sql = (string) $select;
        $this->assertStringNotContainsString('AND  OR', $sql);
        $this->assertStringNotContainsString('AND OR', $sql);
        $this->assertSame('SELECT * FROM users WHERE status = :status OR status = :status_or_1', $sql);
        $this->assertSame([':status' => 'active', ':status_or_1' => 'pending'], $select->arrayBindValues);

        $update = (new Update('users'))
            ->set('active', 0)
            ->whereEqual('role', 'guest')
            ->whereOr('role', 'banned');
        $this->assertSame(
            'UPDATE users SET active = :active_ToUpdate WHERE role = :role OR role = :role_or_1',
            (string) $update
        );

        $delete = (new Delete('users'))
            ->whereEqual('id', 1)
            ->whereOr('id', 2);
        $this->assertSame('DELETE FROM users WHERE id = :id OR id = :id_or_1', (string) $delete);
    }

    public function testWhereTraitPreventsBindCollisionOnSameColumn(): void
    {
        $select = (new Select(['*']))
            ->from('users')
            ->whereBigger('age', 18)
            ->whereLess('age', 65);

        $sql = (string) $select;
        $this->assertSame('SELECT * FROM users WHERE age > :age AND age < :age_1', $sql);
        $this->assertSame([':age' => 18, ':age_1' => 65], $select->arrayBindValues);
    }

    public function testWhereInEmptyArrayAndAssociativeKeys(): void
    {
        $emptyIn = (new Select(['*']))->from('users')->whereIn('id', []);
        $this->assertSame('SELECT * FROM users WHERE 1 = 0', (string) $emptyIn);

        $assocIn = (new Select(['*']))->from('users')->whereIn('id', ['a-b' => 10, 'c-d' => 20]);
        $this->assertSame('SELECT * FROM users WHERE id IN (:id_in_0, :id_in_1)', (string) $assocIn);
        $this->assertSame([':id_in_0' => 10, ':id_in_1' => 20], $assocIn->arrayBindValues);
    }

    public function testInsertColumnsResetAndValuesBeforeColumnsAndCountMismatch(): void
    {
        $insert = (new Insert('users'))
            ->columns('old_col')
            ->columns('name', 'email')
            ->values('Alice', 'alice@example.com');
        $this->assertSame('INSERT INTO users (name, email) VALUES (:name, :email)', (string) $insert);
        $this->assertSame([':name' => 'Alice', ':email' => 'alice@example.com'], $insert->getBindValues());

        $valuesFirst = (new Insert('users'))
            ->values('Bob', 'bob@example.com')
            ->columns('name', 'email');
        $this->assertSame([':name' => 'Bob', ':email' => 'bob@example.com'], $valuesFirst->getBindValues());

        $mismatch = (new Insert('users'))->columns('name', 'email')->values('OnlyOne');
        $this->assertNull($mismatch->run());
        $this->assertSame('Column count does not match value count for INSERT query', $mismatch->getError());
    }

    public function testUpdateSetSameColumnTwiceDoesNotDuplicateAssignment(): void
    {
        $update = (new Update('users'))
            ->set('name', 'First')
            ->set('name', 'Second')
            ->whereEqual('id', 1);

        $this->assertSame('UPDATE users SET name = :name_ToUpdate WHERE id = :id', (string) $update);
        $this->assertSame('Second', $update->arrayBindValues[':name_ToUpdate']);
    }

    public function testSelectObjectResetsPreviousResultsAndChecksFrom(): void
    {
        $selectNoFrom = new Select(['*']);
        $pdoQuery = $this->createMock(PdoQuery::class);
        $this->assertSame([], $selectNoFrom->object($pdoQuery));
        $this->assertNotNull($selectNoFrom->getError());

        $select = (new Select(['*']))->from('users');
        $pdoQuery->method('selectQuery')->willReturn([['id' => 1]]);
        $first = $select->object($pdoQuery);
        $second = $select->object($pdoQuery);
        $this->assertCount(1, $first);
        $this->assertCount(1, $second);
    }

    // -------------------------------------------------------------------------
    // Table / SoftDelete / ViewTable / PropertyCaster / SqlEnumCondition
    // -------------------------------------------------------------------------

    public function testTableOrderByChainingAndWhereMakerAndDottedColumns(): void
    {
        $table = new class extends Table {
            public int $id;
            public string $name;
            public function getTable(): string
            {
                return 'items';
            }
        };

        $table->select()
            ->whereEqual('items.name', 'foo')
            ->whereEqual('items.name', 'bar')
            ->orderBy('name', true)
            ->orderBy('id', false);

        $ref = new ReflectionClass(Table::class);
        $build = $ref->getMethod('buildCompleteSelectQuery');
        $build->invoke($table);

        $sql = (string) $table->getQuery();
        $this->assertStringContainsString('ORDER BY name ASC, id DESC', $sql);
        $this->assertStringNotContainsString('ORDER BY id DESC ORDER BY', $sql);
        $this->assertStringContainsString('items.name = :items_name AND items.name = :items_name_1', $sql);
        $this->assertSame([':items_name' => 'foo', ':items_name_1' => 'bar'], $table->getBind());

        // Empty whereMaker produces PostgreSQL-compatible WHERE 1 = 1
        $table2 = new class extends Table {
            public int $id;
            public function getTable(): string
            {
                return 'items';
            }
        };
        $whereMaker = $ref->getMethod('whereMaker');
        $this->assertSame(' WHERE 1 = 1 ', $whereMaker->invoke($table2));
    }

    public function testTableUninitializedUuidPrimaryKeyAndReuseAndPaginationAndSoftDeleteOnSqlite(): void
    {
        $pdo = $this->configureSqliteEnv();
        $pdo->exec('CREATE TABLE articles (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, is_active INTEGER DEFAULT 1, deleted_at TEXT NULL, updated_at TEXT NULL)');
        $pdo->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, article_id INTEGER, label TEXT)');

        for ($i = 1; $i <= 5; $i++) {
            $pdo->exec("INSERT INTO articles (title) VALUES ('Article {$i}')");
            $pdo->exec("INSERT INTO tags (article_id, label) VALUES ({$i}, 'tag{$i}')");
        }

        $articleTable = new class extends Table {
            public int $id;
            public string $title;
            public bool $is_active = true;
            public ?string $deleted_at = null;
            public ?string $updated_at = null;
            public function getTable(): string
            {
                return 'articles';
            }
        };

        // 1. Reuse same Table instance for multiple select()->run() calls
        $firstRun = $articleTable->select()->whereEqual('id', 1)->run();
        $this->assertIsArray($firstRun);
        $this->assertCount(1, $firstRun);
        $this->assertSame('Article 1', $firstRun[0]->title);

        $secondRun = $articleTable->select()->whereEqual('id', 2)->run();
        $this->assertIsArray($secondRun);
        $this->assertCount(1, $secondRun);
        $this->assertSame('Article 2', $secondRun[0]->title);

        // 2. Empty whereIn returns 0 rows instead of all rows
        $emptyInRun = $articleTable->select()->whereIn('id', [])->run();
        $this->assertSame([], $emptyInRun);

        // 3. Pagination on page 2 (partial last page: 2 items out of 5 with limit 3) reports totalCount = 5
        $articleTable->limit(3);
        $articleTable->setPage(2);
        $page2 = $articleTable->select()->orderBy('id', true)->run();
        $this->assertIsArray($page2);
        $this->assertCount(2, $page2);
        $this->assertSame(5, $articleTable->getTotalCounts());
        $this->assertSame(2, $articleTable->getCount());

        // 4. Joined query with pagination count includes JOIN in COUNT(*)
        $articleTable->limit(2);
        $articleTable->setPage(1);
        $joined = $articleTable->select('articles.*')
            ->join('tags', 'tags.article_id = articles.id')
            ->whereEqual('tags.label', 'tag1')
            ->run();
        $this->assertIsArray($joined);
        $this->assertCount(1, $joined);

        // 5. SoftDeleteOperationsTrait and setTimeNowQuery work on SQLite (CURRENT_TIMESTAMP)
        $articleTable->id = 1;
        $softDeleted = $articleTable->safeDeleteQuery();
        $this->assertNotNull($softDeleted, (string) $articleTable->getError());
        $this->assertFalse($articleTable->is_active);
        $this->assertNotNull($articleTable->deleted_at);

        $updatedNow = $articleTable->setTimeNowQuery('updated_at', 'id', 2);
        $this->assertSame(1, $updatedNow);

        // 6. Uninitialized typed UUID primary key auto-generates without throwing Error
        $uuidTable = new class extends Table {
            public string $uuid;
            public function __construct()
            {
                parent::__construct();
                $this->setPrimaryKey('uuid', 'uuid');
            }
            public function getTable(): string
            {
                return 'uuid_items';
            }
        };
        $ref = new ReflectionClass(Table::class);
        $getPk = $ref->getMethod('getPrimaryKeyValue');
        $generated = $getPk->invoke($uuidTable);
        $this->assertIsString($generated);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $generated);
    }

    public function testViewTableBlocksAllRowWriteMethods(): void
    {
        $view = new class extends ViewTable {
            public int $id;
            public function getTable(): string
            {
                return 'v_items';
            }
            public function defineView(): string
            {
                return 'SELECT 1 AS id';
            }
        };

        $this->assertNull($view->removeConditionalQuery('id', 1));
        $this->assertStringContainsString('read-only', (string) $view->getError());

        $this->assertNull($view->setNullQuery('name', 'id', 1));
        $this->assertStringContainsString('read-only', (string) $view->getError());

        $this->assertNull($view->setTimeNowQuery('updated_at', 'id', 1));
        $this->assertStringContainsString('read-only', (string) $view->getError());
    }

    public function testPropertyCasterJsonNullDefaultAndPostgresBool(): void
    {
        $caster = new PropertyCaster([
            'meta' => 'json',
            'extra' => 'jsonb',
            'active' => 'bool',
        ]);

        $this->assertSame([], $caster->castValue('meta', null));
        $this->assertSame([], $caster->castValue('extra', null));
        $this->assertTrue($caster->castValue('active', 't'));
        $this->assertFalse($caster->castValue('active', 'f'));
    }

    public function testSqlEnumConditionNotNullSpacing(): void
    {
        $this->assertSame(' IS NOT NULL ', SqlEnumCondition::NotNull->value);
    }

    // -------------------------------------------------------------------------
    // PdoQuery / ConnectionManager / UniversalQueryExecuter
    // -------------------------------------------------------------------------

    public function testPdoQueryAndConnectionManagerPreserveErrorsBeforeExecuterInit(): void
    {
        $pdoQuery = new PdoQuery();
        $this->assertFalse($pdoQuery->commit());
        $this->assertSame('No active transaction to commit', $pdoQuery->getError());

        $pdoQuery2 = new PdoQuery();
        $this->assertFalse($pdoQuery2->rollback());
        $this->assertSame('No active transaction to rollback', $pdoQuery2->getError());

        $cm = new ConnectionManager();
        $cm->setError('Stored validation error');
        $pq = $cm->getPdoQuery();
        $this->assertSame('Stored validation error', $pq->getError());
    }

    public function testUniversalQueryExecuterWithCteAndForeignKeyErrorAndTransactionRollback(): void
    {
        $pdo = $this->configureSqliteEnv();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL REFERENCES parents(id))');
        $pdo->exec('INSERT INTO parents (id) VALUES (1)');
        $pdo->exec('INSERT INTO children (id, parent_id) VALUES (10, 1)');

        // 1. CTE (WITH ...) query keeps connection open so fetchAll succeeds
        $pq = new PdoQuery();
        $rows = $pq->selectQuery('WITH cte AS (SELECT id FROM parents) SELECT id FROM cte');
        $this->assertSame([['id' => 1]], $rows);

        // 2. PRAGMA query keeps connection open so fetchAll succeeds
        $pragmaRows = $pq->selectQuery('PRAGMA table_info(parents)');
        $this->assertIsArray($pragmaRows);
        $this->assertNotEmpty($pragmaRows);

        // 3. Foreign key constraint violation on DELETE is NOT misclassified as duplicate entry
        $exec = new UniversalQueryExecuter();
        $ref = new ReflectionClass($exec);
        $queryProp = $ref->getProperty('query');
        $queryProp->setValue($exec, 'DELETE FROM parents WHERE id = :id');

        $fkException = new PDOException(
            'SQLSTATE[23000]: Integrity constraint violation: 1451 Cannot delete or update a parent row: a foreign key constraint fails',
            23000
        );
        $fkException->errorInfo = ['23000', 1451, 'Cannot delete or update a parent row: a foreign key constraint fails'];

        $detectDup = $ref->getMethod('detectAndSetDuplicateEntryError');
        $detectFk = $ref->getMethod('detectAndSetForeignKeyError');

        $this->assertNull($detectDup->invoke($exec, $fkException));
        $fkMsg = $detectFk->invoke($exec, $fkException);
        $this->assertIsString($fkMsg);
        $this->assertStringContainsString('related data in other tables', $fkMsg);

        // 4. Error inside a transaction rolls back the transaction before releasing the connection
        $pdo->exec('CREATE TABLE tx_items (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE)');
        $execTx = new UniversalQueryExecuter();
        $this->assertTrue($execTx->beginTransaction());
        $execTx->query('INSERT INTO tx_items (code) VALUES (:code)');
        $execTx->bind(':code', 'A1');
        $this->assertTrue($execTx->execute());

        // Trigger UNIQUE violation inside the same transaction — must rollback A1 and release cleanly
        $execTx->query('INSERT INTO tx_items (code) VALUES (:code)');
        $execTx->bind(':code', 'A1');
        $this->assertFalse($execTx->execute());
        $this->assertStringContainsString('unique information already exists', (string) $execTx->getError());

        // Verify A1 was rolled back (not left committed or locked)
        $count = (int) $pdo->query('SELECT COUNT(*) FROM tx_items')->fetchColumn();
        $this->assertSame(0, $count);
    }

    // -------------------------------------------------------------------------
    // Dialects / SchemaGenerator / TableGenerator
    // -------------------------------------------------------------------------

    public function testMysqlDialectEscapesBackticksAndPostgresDialectFormatsNumeric(): void
    {
        $mysql = new MysqlDialect();
        $this->assertSame('`my``table`', $mysql->quoteIdentifier('my`table'));

        $pg = new PostgresDialect();
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchAll')->willReturn([
            [
                'column_name' => 'price',
                'data_type' => 'numeric',
                'is_nullable' => 'NO',
                'column_default' => null,
                'numeric_precision' => 12,
                'numeric_scale' => 4,
            ],
        ]);
        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturn($stmt);

        $cols = $pg->getColumns($pdo, 'products');
        $this->assertSame('numeric(12,4)', $cols['price']['type']);
        $this->assertSame('decimal:12,4', $pg->toCanonicalType($cols['price']['type']));
    }

    public function testSchemaGeneratorPreservesCompositeIndexesAndValidatesForeignKeyRef(): void
    {
        $mockPdo = $this->createMock(PDO::class);
        $constraintsStmt = $this->createMock(PDOStatement::class);
        $constraintsStmt->method('execute')->willReturn(true);
        $constraintsStmt->method('fetchAll')->willReturn([]);
        $constraintsStmt->method('fetchColumn')->willReturn(0);

        $indexesStmt = $this->createMock(PDOStatement::class);
        $indexesStmt->method('fetchAll')->willReturn([
            ['Key_name' => 'idx_name_active', 'Column_name' => 'name'],
            ['Key_name' => 'idx_name_active', 'Column_name' => 'is_active'],
        ]);

        $mockPdo->method('prepare')->willReturn($constraintsStmt);
        $mockPdo->method('query')->willReturn($indexesStmt);
        // Composite index matches Schema::index(['name', 'is_active']), so DROP INDEX must NEVER be called
        $mockPdo->expects($this->never())->method('exec');

        $generator = new SchemaGenerator($mockPdo, 'users', [
            Schema::index(['name', 'is_active']),
        ], new MysqlDialect());

        $ref = new ReflectionClass($generator);
        $removeObsolete = $ref->getMethod('removeObsoleteConstraints');
        $process = $ref->getMethod('processSchemaConstraints');
        $removeObsolete->invoke($generator, $process->invoke($generator));

        // Malformed foreign key reference returns clean error instead of PHP warning
        $badGen = new SchemaGenerator($mockPdo, 'orders', [
            Schema::foreignKey('user_id', 'invalid_ref_without_dot'),
        ], new MysqlDialect());
        $this->assertFalse($badGen->applyConstraints());
        $this->assertStringContainsString('Invalid foreign key reference', $badGen->getError());
    }

    public function testTableGeneratorDefaultWithSpacesAndRollbackOnEarlyReturn(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $obj = new class {
            public int $id;
            public string $greeting;
            public function getTable(): string
            {
                return 'greetings';
            }
        };

        $gen = new TableGenerator($pdo);
        $gen->setDefault('greeting', 'hello world');
        $this->assertTrue($gen->createTableFromObject($obj), $gen->getError());

        $pdo->exec('INSERT INTO greetings DEFAULT VALUES');
        $val = $pdo->query('SELECT greeting FROM greetings')->fetchColumn();
        $this->assertSame('hello world', $val);

        // Early return when NULLs exist must roll back transaction
        $pdo->exec('CREATE TABLE nullable_test (id INTEGER PRIMARY KEY AUTOINCREMENT, note TEXT NULL)');
        $pdo->exec('INSERT INTO nullable_test (note) VALUES (NULL)');

        $nonNullObj = new class {
            public int $id;
            public string $note;
            public function getTable(): string
            {
                return 'nullable_test';
            }
        };

        $gen2 = new TableGenerator($pdo);
        $this->assertFalse($gen2->updateTable($nonNullObj, 'nullable_test', false, true, null));
        $this->assertFalse($pdo->inTransaction());
    }
}
