<?php

declare(strict_types=1);

namespace Yiisoft\Db\Mysql\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\TestWith;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Constraint\Index;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Exception\NotSupportedException;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Db\Mysql\Column\ColumnBuilder;
use Yiisoft\Db\Mysql\Schema;
use Yiisoft\Db\Mysql\Tests\Provider\SchemaProvider;
use Yiisoft\Db\Mysql\Tests\Support\IntegrationTestTrait;
use Yiisoft\Db\Mysql\Tests\Support\TestConnection;
use Yiisoft\Db\Query\Query;
use Yiisoft\Db\Schema\Column\ColumnInterface;
use Yiisoft\Db\Tests\Common\CommonSchemaTest;
use Yiisoft\Db\Tests\Support\TestHelper;

use function array_keys;
use function array_map;
use function str_repeat;
use function strval;
use function version_compare;

/**
 * @group mysql
 */
final class SchemaTest extends CommonSchemaTest
{
    use IntegrationTestTrait;

    #[DataProviderExternal(SchemaProvider::class, 'columns')]
    public function testColumns(array $columns, string $tableName, ?string $dump = null): void
    {
        $serverVersion = TestConnection::getServerVersion();

        if (
            version_compare($serverVersion, '8.0.17', '>')
            && !str_contains($serverVersion, 'MariaDB')
        ) {
            if ($tableName === 'type') {
                $columns['int_col']->size(null);
                $columns['int_col2']->size(null);
                $columns['bigunsigned_col']->size(null);
                $columns['tinyint_col']->size(null);
                $columns['smallint_col']->size(null);
                $columns['mediumint_col']->size(null);
            }

            if ($tableName === 'animal') {
                $columns['id']->size(null);
            }

            if ($tableName === 'T_constraints_1') {
                $columns['C_id']->size(null);
                $columns['C_not_null']->size(null);
                $columns['C_unique']->size(null);
                $columns['C_default']->size(null);
            }
        }

        parent::testColumns($columns, $tableName, $dump);
    }

    #[DataProviderExternal(SchemaProvider::class, 'columnsTypeBit')]
    public function testColumnWithTypeBit(array $columns): void
    {
        $this->assertTableColumns($columns, 'type_bit');
    }

    public function testDefaultValueDatetimeColumn(): void
    {
        $tableName = '{{%datetime_test}}';
        $db = $this->getSharedConnection();
        $serverVersion = TestConnection::getServerVersion();

        $oldMySQL = !(
            version_compare($serverVersion, '8.0.0', '>')
            && !str_contains($serverVersion, 'MariaDB')
        );

        $utcTimezone = new DateTimeZone('UTC');
        $dbTimezone = new DateTimeZone($db->getServerInfo()->getTimezone());

        $columnsData = [
            'id' => ['int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY', ''],
            'd' => ['date DEFAULT \'2011-11-11\'', new DateTimeImmutable('2011-11-11', $utcTimezone)],
            'dt' => ['datetime NOT NULL DEFAULT CURRENT_TIMESTAMP', new Expression('CURRENT_TIMESTAMP')],
            'dt1' => ['datetime DEFAULT \'2011-11-11 00:00:00\'', new DateTimeImmutable('2011-11-11 00:00:00', $utcTimezone)],
            'dt2' => ['datetime DEFAULT CURRENT_TIMESTAMP', new Expression('CURRENT_TIMESTAMP')],
            'ts' => ['timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP', new Expression('CURRENT_TIMESTAMP')],
            'ts1' => ['timestamp DEFAULT \'2011-11-11 00:00:00\'', new DateTimeImmutable('2011-11-11 00:00:00', $dbTimezone)],
            'ts2' => ['timestamp DEFAULT CURRENT_TIMESTAMP', new Expression('CURRENT_TIMESTAMP')],
            'simple_col' => ['varchar(40) DEFAULT \'uuid()\'', 'uuid()'],
        ];
        if (!$oldMySQL) {
            $columnsData['ts4'] = ['date DEFAULT (CURRENT_DATE + INTERVAL 2 YEAR)', new Expression('(curdate() + interval 2 year)')];
            $columnsData['uuid_col'] = ['varchar(40) DEFAULT (uuid())', new Expression('(uuid())')];
        }

        $columns = [];
        foreach ($columnsData as $column => $columnData) {
            $columns[$column] = $columnData[0];
        }

        if ($db->getTableSchema($tableName, true) !== null) {
            $db->createCommand()->dropTable($tableName)->execute();
        }

        $db->createCommand()->createTable($tableName, $columns, 'ENGINE=InnoDB DEFAULT CHARSET=utf8')->execute();

        $tableSchema = $db->getTableSchema($tableName);
        $this->assertNotNull($tableSchema);

        foreach ($tableSchema->getColumns() as $column) {
            $columnName = $column->getName();
            $this->assertEquals($columnsData[$columnName][1], $column->getDefaultValue());
        }

        $db->close();
    }

    public function testDefaultValueDatetimeColumnWithMicrosecs(): void
    {
        $db = $this->getSharedConnection();

        $command = $db->createCommand();
        $schema = $db->getSchema();

        $sql = <<<SQL
        CREATE TABLE  IF NOT EXISTS `current_timestamp_test`  (
            `dt` datetime(2) NOT NULL DEFAULT CURRENT_TIMESTAMP(2),
            `ts` timestamp(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        SQL;

        $command->setSql($sql)->execute();

        $schema = $schema->getTableSchema('current_timestamp_test');

        $this->assertNotNull($schema);

        $dt = $schema->getColumn('dt');

        $this->assertNotNull($dt);

        $this->assertInstanceOf(Expression::class, $dt->getDefaultValue());
        $this->assertEquals('CURRENT_TIMESTAMP(2)', (string) $dt->getDefaultValue());

        $ts = $schema->getColumn('ts');

        $this->assertNotNull($ts);
        $this->assertInstanceOf(Expression::class, $ts->getDefaultValue());
        $this->assertEquals('CURRENT_TIMESTAMP(3)', (string) $ts->getDefaultValue());

        $db->close();
    }

    public function testGetSchemaDefaultValues(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage(
            'Yiisoft\Db\Mysql\Schema::loadTableDefaultValues is not supported by MySQL.',
        );

        parent::testGetSchemaDefaultValues();
    }

    public function testGetSchemaNames(): void
    {
        $db = $this->getSharedConnection();

        $schema = $db->getSchema();

        $this->assertSame([TestConnection::databaseName()], $schema->getSchemaNames());

        $db->close();
    }

    public function testGetTableChecksWithNumericNameAndColumnNameInString(): void
    {
        $db = $this->getSharedConnection();
        $command = $db->createCommand();

        $command->setSql('DROP TABLE IF EXISTS `check_string`')->execute();
        $command->setSql(
            <<<'SQL'
            CREATE TABLE `check_string` (
                `a` INT,
                `b` VARCHAR(50),
                CONSTRAINT `123` CHECK (`b` <> 'it''s `a` \\ x'),
                CONSTRAINT `ck_both` CHECK (`b` <> '`b`' AND `a` > 0)
            )
            SQL,
        )->execute();

        $checks = $db->getSchema()->getTableChecks('check_string', true);

        $command->setSql('DROP TABLE `check_string`')->execute();

        if (!$this->hasCheckConstraints()) {
            $this->assertSame([], $checks);
            return;
        }

        $this->assertSame(['123', 'ck_both'], array_map(strval(...), array_keys($checks)));
        $this->assertSame('123', $checks['123']->name);
        $this->assertSame(['b'], $checks['123']->columnNames);
        $this->assertStringContainsString("'it\\'s `a` \\\\ x'", $checks['123']->expression);
        $this->assertSame(['a', 'b'], $checks['ck_both']->columnNames);
    }

    public function testGetTableChecksWithSeveralColumns(): void
    {
        $db = $this->getSharedConnection();
        $command = $db->createCommand();

        /**
         * In MariaDB the name of a `CHECK` constraint is unique within a table, in MySQL within a schema.
         */
        $otherCheckName = TestConnection::isMariadb() ? 'ck_several' : 'ck_several_other';

        $command->setSql('DROP TABLE IF EXISTS `check_several`, `check_several_other`')->execute();
        $command->setSql(
            <<<SQL
            CREATE TABLE `check_several` (
                `a` INT,
                `b` INT,
                `c` INT,
                CONSTRAINT `ck_several` CHECK (`c` > `a`),
                CONSTRAINT `ck_single` CHECK (`b` > 0)
            )
            SQL,
        )->execute();
        $command->setSql(
            <<<SQL
            CREATE TABLE `check_several_other` (
                `b` INT,
                CONSTRAINT `$otherCheckName` CHECK (`b` < 0)
            )
            SQL,
        )->execute();

        $checks = $db->getSchema()->getTableChecks('check_several', true);
        $otherChecks = $db->getSchema()->getTableChecks('check_several_other', true);

        $command->setSql('DROP TABLE `check_several`, `check_several_other`')->execute();

        if (!$this->hasCheckConstraints()) {
            $this->assertSame([], $checks);
            $this->assertSame([], $otherChecks);
            return;
        }

        $this->assertSame(['ck_several', 'ck_single'], array_keys($checks));
        $this->assertSame(['a', 'c'], $checks['ck_several']->columnNames);
        $this->assertStringContainsString('`c` > `a`', $checks['ck_several']->expression);
        $this->assertSame(['b'], $checks['ck_single']->columnNames);
        $this->assertStringContainsString('`b` > 0', $checks['ck_single']->expression);

        $this->assertSame([$otherCheckName], array_keys($otherChecks));
        $this->assertSame(['b'], $otherChecks[$otherCheckName]->columnNames);
        $this->assertStringContainsString('`b` < 0', $otherChecks[$otherCheckName]->expression);
    }

    public function testGetTableChecksWithUnusualColumnNames(): void
    {
        $db = $this->getSharedConnection();
        $command = $db->createCommand();

        $command->setSql('DROP TABLE IF EXISTS `check_names`')->execute();
        $command->setSql(
            <<<'SQL'
            CREATE TABLE `check_names` (
                `a` INT,
                `Col A` INT,
                `Other` INT,
                `q'c` INT,
                `a``a` INT,
                `back\slash` INT,
                `naïve` INT,
                CONSTRAINT `ck_backslash` CHECK (`back\slash` > 0),
                CONSTRAINT `ck_backtick` CHECK (`a``a` > 1),
                CONSTRAINT `ck_case` CHECK (`col a` > 1 AND OTHER < 5),
                CONSTRAINT `ck_quote` CHECK (`q'c` > 0 AND `a` <> `q'c`),
                CONSTRAINT `ck_unicode` CHECK (`naïve` > 0)
            ) DEFAULT CHARSET = utf8mb4
            SQL,
        )->execute();

        $checks = $db->getSchema()->getTableChecks('check_names', true);

        $command->setSql('DROP TABLE `check_names`')->execute();

        if (!$this->hasCheckConstraints()) {
            $this->assertSame([], $checks);
            return;
        }

        $this->assertSame(['back\slash'], $checks['ck_backslash']->columnNames);
        $this->assertSame(['a`a'], $checks['ck_backtick']->columnNames);
        $this->assertSame(['Col A', 'Other'], $checks['ck_case']->columnNames);
        $this->assertSame(['a', "q'c"], $checks['ck_quote']->columnNames);
        $this->assertSame(['naïve'], $checks['ck_unicode']->columnNames);
        $this->assertStringContainsString('`naïve`', $checks['ck_unicode']->expression);
    }

    public function testGetTableChecksWithLongStringAndBinaryString(): void
    {
        $db = $this->getSharedConnection();
        $command = $db->createCommand();
        $longString = str_repeat('x', 20000);
        $longUnicodeString = str_repeat('ж', 15000);

        $command->setSql('DROP TABLE IF EXISTS `check_long`')->execute();
        $command->setSql(
            <<<SQL
            CREATE TABLE `check_long` (
                `a` INT,
                `b` TEXT,
                `c` VARBINARY(9),
                `Naïve` INT,
                CONSTRAINT `ck_binary` CHECK (`c` <> _binary x'FF' AND `Naïve` > 0),
                CONSTRAINT `ck_long` CHECK (`b` <> '$longString' AND `a` > 0),
                CONSTRAINT `ck_long_unicode` CHECK (`b` <> '$longUnicodeString' AND `a` > 0)
            ) DEFAULT CHARSET = utf8mb4
            SQL,
        )->execute();

        $checks = $db->getSchema()->getTableChecks('check_long', true);

        $command->setSql('DROP TABLE `check_long`')->execute();

        if (!$this->hasCheckConstraints()) {
            $this->assertSame([], $checks);
            return;
        }

        $this->assertSame(['c', 'Naïve'], $checks['ck_binary']->columnNames);
        $this->assertStringContainsString('`Naïve`', $checks['ck_binary']->expression);
        $this->assertSame(['a', 'b'], $checks['ck_long']->columnNames);
        $this->assertSame(['a', 'b'], $checks['ck_long_unicode']->columnNames);
        $this->assertStringContainsString($longUnicodeString, $checks['ck_long_unicode']->expression);
    }

    public function testGetTableChecksWithAnsiQuotes(): void
    {
        $db = $this->createConnection();
        $command = $db->createCommand();

        $command->setSql('DROP TABLE IF EXISTS `check_ansi`')->execute();
        $command->setSql(
            'CREATE TABLE `check_ansi` (`a` INT, `b"c` INT, CONSTRAINT `ck_ansi` CHECK (`b"c` > `a`))',
        )->execute();
        $command->setSql("SET SESSION sql_mode = CONCAT(@@sql_mode, ',ANSI_QUOTES')")->execute();

        $checks = $db->getSchema()->getTableChecks('check_ansi', true);

        $command->setSql('DROP TABLE "check_ansi"')->execute();
        $db->close();

        if (!$this->hasCheckConstraints()) {
            $this->assertSame([], $checks);
            return;
        }

        $this->assertSame(['a', 'b"c'], $checks['ck_ansi']->columnNames);
    }

    /**
     * @link https://github.com/yiisoft/db-mysql/issues/380
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testGetForeignKeysReferencingTable(bool $withSchema): void
    {
        $db = $this->createConnection();
        $command = $db->createCommand();
        $schema = $db->getSchema();

        $command->setSql('DROP TABLE IF EXISTS `fk_referencing_b`, `fk_referencing_a`, `fk_referenced`')->execute();
        $command->setSql(
            <<<SQL
            CREATE TABLE `fk_referenced` (
                `id` INT NOT NULL PRIMARY KEY,
                `parent_id` INT,
                CONSTRAINT `fk_referenced_self` FOREIGN KEY (`parent_id`) REFERENCES `fk_referenced` (`id`)
            )
            SQL,
        )->execute();

        foreach (['a', 'b'] as $suffix) {
            $command->setSql(
                <<<SQL
                CREATE TABLE `fk_referencing_$suffix` (
                    `id` INT NOT NULL PRIMARY KEY,
                    `referenced_id` INT,
                    CONSTRAINT `fk_referencing_$suffix` FOREIGN KEY (`referenced_id`) REFERENCES `fk_referenced` (`id`)
                )
                SQL,
            )->execute();
        }

        $tableName = $withSchema ? TestConnection::databaseName() . '.fk_referenced' : '{{fk_referenced}}';

        $this->assertInstanceOf(Schema::class, $schema);
        $this->assertSame(
            [
                ['schemaName' => '', 'tableName' => 'fk_referencing_a', 'name' => 'fk_referencing_a'],
                ['schemaName' => '', 'tableName' => 'fk_referencing_b', 'name' => 'fk_referencing_b'],
            ],
            $schema->getForeignKeysReferencingTable($tableName),
        );
        $this->assertSame([], $schema->getForeignKeysReferencingTable('fk_referencing_a'));

        $command->setSql('DROP TABLE `fk_referencing_b`, `fk_referencing_a`, `fk_referenced`')->execute();
        $db->close();
    }

    /**
     * @link https://github.com/yiisoft/db-mysql/issues/458
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testGetTableForeignKeysWithoutEmulatedPrepares(bool $withSchema): void
    {
        $this->loadFixture();

        $db = $this->createConnection();
        $db->setEmulatePrepare(false);
        $db->open();

        $schemaName = $withSchema ? TestConnection::databaseName() : '';
        $tableName = $withSchema ? "$schemaName.order_item" : 'order_item';
        $foreignKeys = $db->getSchema()->getTableForeignKeys($tableName);

        $this->assertArrayHasKey('FK_order_item_order_id', $foreignKeys);

        $foreignKey = $foreignKeys['FK_order_item_order_id'];
        $this->assertSame('order', $foreignKey->foreignTableName);
        $this->assertSame(['id'], $foreignKey->foreignColumnNames);
        $this->assertSame($schemaName, $foreignKey->foreignSchemaName);

        $db->close();
    }

    public function testGetTableNamesWithSchema(): void
    {
        $db = $this->getSharedConnection();
        $this->loadFixture();

        $schema = $db->getSchema();
        $tablesNames = $schema->getTableNames(TestConnection::databaseName());

        $expectedTableNames = [
            'alpha',
            'animal',
            'animal_view',
            'beta',
            'bit_values',
            'category',
            'comment',
            'composite_fk',
            'constraints',
            'customer',
            'default_pk',
            'department',
            'document',
            'dossier',
            'employee',
            'item',
            'negative_default_values',
            'null_values',
            'order',
            'order_item',
            'order_item_with_null_fk',
            'order_with_null_fk',
            'profile',
            'quoter',
            'storage',
            'T_constraints_1',
            'T_constraints_2',
            'T_constraints_3',
            'T_constraints_4',
            'T_upsert',
            'T_upsert_1',
            'type',
        ];

        foreach ($expectedTableNames as $tableName) {
            $this->assertContains($tableName, $tablesNames);
        }

        $db->close();
    }

    public function testGetViewNames(): void
    {
        $db = $this->getSharedConnection();
        $this->loadFixture();

        $schema = $db->getSchema();
        $views = $schema->getViewNames();

        $viewExpected = match (str_contains(TestConnection::getServerVersion(), 'MariaDB')) {
            true => ['animal_view', 'user'],
            default => ['animal_view'],
        };

        $this->assertSame($viewExpected, $views);
    }

    public function testGetViewNamesWithSchema(): void
    {
        $db = TestConnection::create();

        $schema1 = 'test_get_view_names_with_schema1';
        $schema2 = 'test_get_view_names_with_schema2';

        try {
            $db->createCommand("CREATE DATABASE IF NOT EXISTS `$schema1`")->execute();
            $db->createCommand("CREATE DATABASE IF NOT EXISTS `$schema2`")->execute();

            $db->createCommand("CREATE OR REPLACE VIEW `$schema1`.`view_a` AS SELECT 1")->execute();
            $db->createCommand("CREATE OR REPLACE VIEW `$schema1`.`view_b` AS SELECT 1")->execute();
            $db->createCommand("CREATE OR REPLACE VIEW `$schema2`.`view_c` AS SELECT 1")->execute();

            $schema = $db->getSchema();

            $this->assertSame(['view_a', 'view_b'], $schema->getViewNames($schema1));
            $this->assertSame(['view_c'], $schema->getViewNames($schema2));
        } finally {
            $db->createCommand("DROP DATABASE IF EXISTS `$schema1`")->execute();
            $db->createCommand("DROP DATABASE IF EXISTS `$schema2`")->execute();
            $db->close();
        }
    }

    public function testGetViewNamesSqlInjection(): void
    {
        $db = $this->getSharedConnection();
        $this->loadFixture();

        $schema = $db->getSchema();
        $views = $schema->getViewNames("' OR ''='");

        $this->assertSame([], $views);
    }

    #[DataProviderExternal(SchemaProvider::class, 'constraints')]
    public function testTableSchemaConstraints(string $tableName, string $type, mixed $expected): void
    {
        parent::testTableSchemaConstraints($tableName, $type, $expected);
    }

    #[DataProviderExternal(SchemaProvider::class, 'constraints')]
    public function testTableSchemaConstraintsWithPdoLowercase(string $tableName, string $type, mixed $expected): void
    {
        parent::testTableSchemaConstraintsWithPdoLowercase($tableName, $type, $expected);
    }

    #[DataProviderExternal(SchemaProvider::class, 'constraints')]
    public function testTableSchemaConstraintsWithPdoUppercase(string $tableName, string $type, mixed $expected): void
    {
        parent::testTableSchemaConstraintsWithPdoUppercase($tableName, $type, $expected);
    }

    #[DataProviderExternal(SchemaProvider::class, 'tableSchemaWithDbSchemes')]
    public function testTableSchemaWithDbSchemes(
        string $tableName,
        string $expectedTableName,
        string $expectedSchemaName = '',
    ): void {
        $db = $this->getSharedConnection();

        $commandMock = $this->createMock(CommandInterface::class);
        $commandMock->method('queryAll')->willReturn([]);
        $mockDb = $this->createMock(PdoConnectionInterface::class);
        $mockDb->method('getQuoter')->willReturn($db->getQuoter());
        $mockDb
            ->method('createCommand')
            ->with(
                self::callback(static fn($sql) => true),
                self::callback(
                    function ($params) use ($expectedTableName, $expectedSchemaName) {
                        $this->assertEquals($expectedTableName, $params[':tableName']);
                        $this->assertEquals($expectedSchemaName, $params[':schemaName']);

                        return true;
                    },
                ),
            )
            ->willReturn($commandMock);

        $schema = new Schema($mockDb, TestHelper::createMemorySchemaCache());
        $schema->getTablePrimaryKey($tableName, true);

        $db->close();
    }

    public function testWorkWithCheckConstraint(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage(
            'Yiisoft\Db\Mysql\DDLQueryBuilder::addCheck is not supported by MySQL.',
        );

        parent::testWorkWithCheckConstraint();
    }

    public function testWorkWithDefaultValueConstraint(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage(
            'Yiisoft\Db\Mysql\DDLQueryBuilder::addDefaultValue is not supported by MySQL.',
        );

        parent::testWorkWithDefaultValueConstraint();
    }

    public function testWorkWithPrimaryKeyConstraint(): void
    {
        $tableName = 'test_table_with';
        $constraintName = 't_constraint';
        $columnName = 't_field';

        $db = $this->getSharedConnection();

        $this->createTableForIndexAndConstraintTests($db, $tableName, $columnName);
        $db->createCommand()->addPrimaryKey($tableName, $constraintName, $columnName)->execute();

        $this->assertEquals(
            new Index('PRIMARY', [$columnName], true, true),
            $db->getSchema()->getTablePrimaryKey($tableName),
        );

        $db->createCommand()->dropPrimaryKey($tableName, $constraintName)->execute();

        $constraints = $db->getSchema()->getTablePrimaryKey($tableName, true);

        $this->assertNull($constraints);

        $this->dropTableForIndexAndConstraintTests($db, $tableName);

        $db->close();
    }

    public function testTinyInt1()
    {
        $db = $this->getSharedConnection();
        $this->loadFixture();

        $tableName = '{{%tinyint}}';

        if ($db->getTableSchema($tableName)) {
            $db->createCommand()->dropTable($tableName)->execute();
        }

        $db->createCommand()->createTable(
            $tableName,
            [
                'id' => ColumnBuilder::primaryKey(),
                'bool_col' => ColumnBuilder::boolean(),
                'status' => ColumnBuilder::tinyint(),
            ],
        )->execute();

        $status = 2;
        $insertedRow = $db->createCommand()->insertReturningPks($tableName, ['status' => $status, 'bool_col' => true]);
        $selectedRow = $db->createCommand('SELECT * FROM ' . $tableName . ' WHERE id=:id', ['id' => $insertedRow['id']])->queryOne();

        $this->assertEquals($status, $selectedRow['status']);
        $this->assertEquals(true, $selectedRow['bool_col']);

        $db->close();
    }

    public function testNotConnectionPDO(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $schema = new Schema($db, TestHelper::createMemorySchemaCache());

        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage('Only PDO connections are supported.');

        $schema->refresh();
    }

    public function testInsertDefaultValues()
    {
        $db = $this->getSharedConnection();
        $this->loadFixture();

        $command = $db->createCommand();

        $command->insert('negative_default_values', [])->execute();

        $row = (new Query($db))->from('negative_default_values')->one();

        $this->assertSame([
            'tinyint_col' => '-123',
            'smallint_col' => '-123',
            'int_col' => '-123',
            'bigint_col' => '-123',
            'float_col' => '-12345.6789',
            'numeric_col' => '-33.22',
        ], $row);

        $db->close();
    }

    #[DataProviderExternal(SchemaProvider::class, 'resultColumns')]
    public function testGetResultColumn(?ColumnInterface $expected, array $metadata): void
    {
        parent::testGetResultColumn($expected, $metadata);
    }

    /**
     * MySQL before 8.0.16 parses `CHECK` constraints and ignores them.
     */
    private function hasCheckConstraints(): bool
    {
        return TestConnection::isMariadb() || version_compare(TestConnection::getServerVersion(), '8.0.16', '>=');
    }
}
