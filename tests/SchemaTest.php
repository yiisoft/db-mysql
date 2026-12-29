<?php

declare(strict_types=1);

namespace Yiisoft\Db\Mysql\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\AbstractLogger;
use stdClass;
use Stringable;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Connection\ServerInfoInterface;
use Yiisoft\Db\Constraint\Check;
use Yiisoft\Db\Constraint\Index;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Driver\Pdo\PdoDriverInterface;
use Yiisoft\Db\Exception\Exception;
use Yiisoft\Db\Exception\NotSupportedException;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Db\Mysql\Column\ColumnBuilder;
use Yiisoft\Db\Mysql\Schema;
use Yiisoft\Db\Mysql\Tests\Provider\SchemaProvider;
use Yiisoft\Db\Mysql\Tests\Support\IntegrationTestTrait;
use Yiisoft\Db\Mysql\Tests\Support\TestConnection;
use Yiisoft\Db\Query\Query;
use Yiisoft\Db\Schema\Column\ColumnInterface;
use Yiisoft\Db\Schema\TableSchema;
use Yiisoft\Db\Tests\Common\CommonSchemaTest;
use Yiisoft\Db\Tests\Support\Assert;
use Yiisoft\Db\Tests\Support\TestHelper;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

use function array_keys;
use function array_map;
use function sort;
use function str_contains;
use function str_repeat;
use function strtolower;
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

    public function testGetSchemaChecks(): void
    {
        if (!$this->hasCheckConstraints()) {
            $this->expectException(NotSupportedException::class);
            $this->expectExceptionMessage(
                'Yiisoft\Db\Mysql\Schema::loadTableChecks is not supported by MySQL before 8.0.16.',
            );
        }

        parent::testGetSchemaChecks();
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

    public function testGetTableChecks(): void
    {
        if (!$this->hasCheckConstraints()) {
            $this->expectException(NotSupportedException::class);
            $this->expectExceptionMessage(
                'Yiisoft\Db\Mysql\Schema::loadTableChecks is not supported by MySQL before 8.0.16.',
            );
        }

        parent::testGetTableChecks();
    }

    #[TestWith(['8.0.15', false])]
    #[TestWith(['8.0.16', true])]
    #[TestWith(['5.5.5-10.4.34-MariaDB', true])]
    public function testGetTableChecksVersionBoundary(string $serverVersion, bool $supported): void
    {
        $sharedDb = $this->getSharedConnection();

        $serverInfo = $this->createMock(ServerInfoInterface::class);
        $serverInfo->method('getVersion')->willReturn($serverVersion);

        $driver = $this->createMock(PdoDriverInterface::class);
        $driver->method('getDsn')->willReturn('mysql:host=127.0.0.1;dbname=yiitest');
        $driver->method('getUsername')->willReturn('root');

        $command = $this->createMock(CommandInterface::class);
        $command->method('queryAll')->willReturn([]);

        $mockDb = $this->createMock(PdoConnectionInterface::class);
        $mockDb->method('getServerInfo')->willReturn($serverInfo);
        $mockDb->method('getQuoter')->willReturn($sharedDb->getQuoter());
        $mockDb->method('getDriver')->willReturn($driver);
        $mockDb->expects($supported ? $this->once() : $this->never())->method('createCommand')->willReturn($command);

        $schema = new Schema($mockDb, TestHelper::createMemorySchemaCache());

        if (!$supported) {
            $this->expectException(NotSupportedException::class);
            $this->expectExceptionMessage(
                'Yiisoft\Db\Mysql\Schema::loadTableChecks is not supported by MySQL before 8.0.16.',
            );
        }

        $this->assertSame([], $schema->getTableChecks('T_constraints_1', true));
    }

    public function testGetTableChecksWithNumericNameAndColumnNameInString(): void
    {
        if (!$this->hasCheckConstraints()) {
            $this->markTestSkipped('MySQL before 8.0.16 does not support CHECK constraints.');
        }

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

        $this->assertSame([0, 1], array_keys($checks));
        $this->assertSame('123', $checks[0]->name);
        $this->assertSame(['b'], $checks[0]->columnNames);
        $this->assertStringContainsString("'it\\'s `a` \\\\ x'", $checks[0]->expression);
        $this->assertSame('ck_both', $checks[1]->name);
        $this->assertSame(['a', 'b'], $checks[1]->columnNames);
    }

    public function testGetTableChecksWithSameColumnAndConstraintName(): void
    {
        if (!$this->hasCheckConstraints()) {
            $this->markTestSkipped('MySQL before 8.0.16 does not support CHECK constraints.');
        }

        $db = $this->getSharedConnection();
        $command = $db->createCommand();

        $command->setSql('DROP TABLE IF EXISTS `check_same_name`')->execute();

        try {
            $command->setSql(
                <<<'SQL'
                CREATE TABLE `check_same_name` (
                    `a` INT CHECK (`a` > 2),
                    CONSTRAINT `a` CHECK (`a` < 5)
                )
                SQL,
            )->execute();
        } catch (Exception $e) {
            if (str_contains($e->getMessage(), 'Duplicate CHECK constraint name')) {
                $this->markTestSkipped('MariaDB rejects duplicate CHECK constraint names.');
            }

            throw $e;
        }

        $checks = $db->getSchema()->getTableChecks('check_same_name', true);

        $command->setSql('DROP TABLE `check_same_name`')->execute();

        $this->assertSame([0, 1], array_keys($checks));
        $this->assertSame(['a'], $checks[0]->columnNames);
        $this->assertSame(['a'], $checks[1]->columnNames);

        if (TestConnection::isMariadb()) {
            $this->assertSame('a', $checks[0]->name);
            $this->assertSame('a', $checks[1]->name);
            $expressions = [$checks[0]->expression, $checks[1]->expression];
            sort($expressions);
            $this->assertSame(['`a` < 5', '`a` > 2'], $expressions);
        } else {
            $this->assertSame('a', $checks[0]->name);
            $this->assertStringContainsString('`a` < 5', $checks[0]->expression);
            $this->assertSame('check_same_name_chk_1', $checks[1]->name);
            $this->assertStringContainsString('`a` > 2', $checks[1]->expression);
        }
    }

    public function testGetTableChecksWithDoubleQuotedStringLiteral(): void
    {
        if (!$this->hasCheckConstraints()) {
            $this->markTestSkipped('MySQL before 8.0.16 does not support CHECK constraints.');
        }

        $db = $this->createConnection();
        $command = $db->createCommand();

        $command->setSql("SET SESSION sql_mode = ''")->execute();
        $command->setSql('DROP TABLE IF EXISTS `check_double_quoted`')->execute();
        $command->setSql(
            <<<'SQL'
            CREATE TABLE `check_double_quoted` (
                `status` VARCHAR(20),
                `active` VARCHAR(20),
                CONSTRAINT `ck_status` CHECK (`status` = "active")
            )
            SQL,
        )->execute();

        $checks = $db->getSchema()->getTableChecks('check_double_quoted', true);

        $command->setSql("SET SESSION sql_mode = CONCAT(@@sql_mode, ',ANSI_QUOTES')")->execute();
        $ansiChecks = $db->getSchema()->getTableChecks('check_double_quoted', true);

        $command->setSql('DROP TABLE "check_double_quoted"')->execute();
        $db->close();

        $this->assertCount(1, $checks);
        $this->assertSame('ck_status', $checks[0]->name);
        $this->assertSame(['status'], $checks[0]->columnNames);

        $this->assertCount(1, $ansiChecks);
        $this->assertSame('ck_status', $ansiChecks[0]->name);
        $this->assertSame(['status'], $ansiChecks[0]->columnNames);
    }

    public function testGetTableChecksWithSeveralColumns(): void
    {
        if (!$this->hasCheckConstraints()) {
            $this->markTestSkipped('MySQL before 8.0.16 does not support CHECK constraints.');
        }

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

        $this->assertSame(['ck_several', 'ck_single'], array_map(static fn(Check $check): string => $check->name, $checks));
        $this->assertSame(['a', 'c'], $checks[0]->columnNames);
        $this->assertStringContainsString('`c` > `a`', $checks[0]->expression);
        $this->assertSame(['b'], $checks[1]->columnNames);
        $this->assertStringContainsString('`b` > 0', $checks[1]->expression);

        $this->assertCount(1, $otherChecks);
        $this->assertSame($otherCheckName, $otherChecks[0]->name);
        $this->assertSame(['b'], $otherChecks[0]->columnNames);
        $this->assertStringContainsString('`b` < 0', $otherChecks[0]->expression);
    }

    public function testGetTableChecksWithUnusualColumnNames(): void
    {
        if (!$this->hasCheckConstraints()) {
            $this->markTestSkipped('MySQL before 8.0.16 does not support CHECK constraints.');
        }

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

        $this->assertSame(
            ['ck_backslash', 'ck_backtick', 'ck_case', 'ck_quote', 'ck_unicode'],
            array_map(static fn(Check $check): string => $check->name, $checks),
        );
        $this->assertSame(['back\slash'], $checks[0]->columnNames);
        $this->assertSame(['a`a'], $checks[1]->columnNames);
        $this->assertSame(['Col A', 'Other'], $checks[2]->columnNames);
        $this->assertSame(['a', "q'c"], $checks[3]->columnNames);
        $this->assertSame(['naïve'], $checks[4]->columnNames);
        $this->assertStringContainsString('`naïve`', $checks[4]->expression);
    }

    public function testGetTableChecksWithLongStringAndBinaryString(): void
    {
        if (!$this->hasCheckConstraints()) {
            $this->markTestSkipped('MySQL before 8.0.16 does not support CHECK constraints.');
        }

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

        $this->assertSame(
            ['ck_binary', 'ck_long', 'ck_long_unicode'],
            array_map(static fn(Check $check): string => $check->name, $checks),
        );
        $this->assertSame(['c', 'Naïve'], $checks[0]->columnNames);
        $this->assertStringContainsString('`Naïve`', $checks[0]->expression);
        $this->assertSame(['a', 'b'], $checks[1]->columnNames);
        $this->assertSame(['a', 'b'], $checks[2]->columnNames);
        $this->assertStringContainsString($longUnicodeString, $checks[2]->expression);
    }

    public function testGetTableChecksWithAnsiQuotes(): void
    {
        if (!$this->hasCheckConstraints()) {
            $this->markTestSkipped('MySQL before 8.0.16 does not support CHECK constraints.');
        }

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

        $this->assertCount(1, $checks);
        $this->assertSame('ck_ansi', $checks[0]->name);
        $this->assertSame(['a', 'b"c'], $checks[0]->columnNames);
    }

    public function testGetTableChecksSavesColumnNames(): void
    {
        if (!$this->hasCheckConstraints()) {
            $this->markTestSkipped('MySQL before 8.0.16 does not support CHECK constraints.');
        }

        $db = $this->createConnection();
        $command = $db->createCommand();

        $command->setSql('DROP TABLE IF EXISTS `check_saved_cols`')->execute();
        $command->setSql(
            'CREATE TABLE `check_saved_cols` (`a` INT, CONSTRAINT `ck_saved_a` CHECK (`a` > 0))',
        )->execute();

        $getSaved = static fn(Schema $schema): mixed => Assert::getPropertyValue($schema, 'tableColumnNames');

        $databaseName = TestConnection::databaseName();
        $schemaCache = TestHelper::createMemorySchemaCache();
        $schema = new Schema($db, $schemaCache);

        $schema->getTableChecks('`check_saved_cols`');
        $this->assertSame(['check_saved_cols' => ['a']], $getSaved($schema));

        $schema->getTableChecks("`$databaseName`.`check_saved_cols`");
        $this->assertSame(
            ['check_saved_cols' => ['a'], "$databaseName.check_saved_cols" => ['a']],
            $getSaved($schema),
        );

        $command->setSql(
            'ALTER TABLE `check_saved_cols` ADD `b` INT, ADD CONSTRAINT `ck_saved_b` CHECK (`b` > 0)',
        )->execute();

        $checks = $schema->getTableChecks('{{%check_saved_cols}}', true);
        $this->assertCount(2, $checks);
        $this->assertSame(['b'], $checks[1]->columnNames);

        $schema->refresh();
        $this->assertNotNull($schema->getTableSchema('check_saved_cols'));

        $cachedSchema = new Schema($db, $schemaCache);
        $cachedSchema->getTableChecks('check_saved_cols');
        $this->assertSame(['check_saved_cols' => ['a', 'b']], $getSaved($cachedSchema));

        $command->setSql(
            'ALTER TABLE `check_saved_cols` ADD `1` INT, ADD CONSTRAINT `ck_saved_c` CHECK (`1` > 0)',
        )->execute();

        $checks = $cachedSchema->getTableChecks('check_saved_cols', true);
        $this->assertCount(3, $checks);
        $this->assertSame(['1'], $checks[2]->columnNames);

        $this->assertNotNull($cachedSchema->getTableSchema('check_saved_cols', true));
        $this->assertSame(['1'], $cachedSchema->getTableChecks('check_saved_cols')[2]->columnNames);

        $command->setSql('DROP TABLE `check_saved_cols`')->execute();
        $db->close();
    }

    public function testGetTableChecksReusesLoadedColumns(): void
    {
        if (!$this->hasCheckConstraints()) {
            $this->markTestSkipped('MySQL before 8.0.16 does not support CHECK constraints.');
        }

        $db = $this->createConnection();
        $command = $db->createCommand();

        $command->setSql('DROP TABLE IF EXISTS `check_cached_cols`')->execute();
        $command->setSql(
            <<<'SQL'
            CREATE TABLE `check_cached_cols` (
                `a` INT,
                CONSTRAINT `ck_a` CHECK (`a` > 0)
            )
            SQL,
        )->execute();

        $columnsQueries = 0;
        $db->setLogger(
            new class ($columnsQueries) extends AbstractLogger {
                public function __construct(private int &$columnsQueries) {}

                public function log($level, string|Stringable $message, array $context = []): void
                {
                    if (str_contains(strtolower((string) $message), 'information_schema`.`columns`')) {
                        ++$this->columnsQueries;
                    }
                }
            },
        );

        $psrCache = new MemorySimpleCache();
        $schemaCache = new SchemaCache($psrCache);
        $schema = new Schema($db, $schemaCache);
        $schema->enableCache(false);

        $this->assertNotNull($schema->getTableSchema('check_cached_cols'));
        $columnsQueries = 0;
        $checks = $schema->getTableChecks('check_cached_cols');
        $this->assertSame(0, $columnsQueries);
        $this->assertSame(['a'], $checks[0]->columnNames);

        $schema->refreshTableSchema('{{%check_cached_cols}}');
        $columnsQueries = 0;
        $checks = $schema->getTableChecks('check_cached_cols');
        $this->assertSame(1, $columnsQueries);
        $this->assertSame(['a'], $checks[0]->columnNames);

        $this->assertNotNull($schema->getTableSchema('check_cached_cols'));
        $schema->refresh();
        $columnsQueries = 0;
        $this->assertSame(['a'], $schema->getTableChecks('check_cached_cols')[0]->columnNames);
        $this->assertSame(1, $columnsQueries);

        $this->assertNotNull($schema->getTableSchema('check_cached_cols'));
        $command->setSql('DROP TABLE `check_cached_cols`')->execute();
        $this->assertNull($schema->getTableSchema('check_cached_cols', true));
        $command->setSql(
            <<<'SQL'
            CREATE TABLE `check_cached_cols` (
                `b` INT,
                CONSTRAINT `ck_b` CHECK (`b` > 0)
            )
            SQL,
        )->execute();
        $columnsQueries = 0;
        $this->assertSame(['b'], $schema->getTableChecks('check_cached_cols', true)[0]->columnNames);
        $this->assertSame(1, $columnsQueries);

        $schema->enableCache(true);
        $this->assertNotNull($schema->getTableSchema('check_cached_cols', true));

        $cachedSchema = new Schema($db, $schemaCache);
        $columnsQueries = 0;
        $this->assertSame(['b'], $cachedSchema->getTableChecks('check_cached_cols')[0]->columnNames);
        $this->assertSame(0, $columnsQueries);

        $excludedCache = new SchemaCache($psrCache);
        $excludedCache->setExclude(['check_cached_cols']);
        $excludedSchema = new Schema($db, $excludedCache);
        $columnsQueries = 0;
        $this->assertSame(['b'], $excludedSchema->getTableChecks('check_cached_cols')[0]->columnNames);
        $this->assertSame(1, $columnsQueries);

        $disabledCache = new SchemaCache($psrCache);
        $disabledCache->setEnabled(false);
        $disabledSchema = new Schema($db, $disabledCache);
        $columnsQueries = 0;
        $this->assertSame(['b'], $disabledSchema->getTableChecks('check_cached_cols')[0]->columnNames);
        $this->assertSame(1, $columnsQueries);

        $invalidCache = new SchemaCache(new MemorySimpleCache());
        $invalidSchema = new Schema($db, $invalidCache);
        $cacheKey = Assert::invokeMethod($invalidSchema, 'getCacheKey', ['check_cached_cols']);
        $invalidCache->set($cacheKey, new stdClass());
        $columnsQueries = 0;
        $this->assertSame(['b'], $invalidSchema->getTableChecks('check_cached_cols', true)[0]->columnNames);
        $this->assertSame(1, $columnsQueries);

        $staleTable = (new TableSchema('check_cached_cols'))->column('a', ColumnBuilder::integer());
        $invalidCache->set($cacheKey, ['cacheVersion' => 999, 'schema' => $staleTable]);
        $columnsQueries = 0;
        $this->assertSame(['b'], $invalidSchema->getTableChecks('check_cached_cols', true)[0]->columnNames);
        $this->assertSame(1, $columnsQueries);

        $invalidCache->set($cacheKey, ['cacheVersion' => 1]);
        $columnsQueries = 0;
        $this->assertSame(['b'], $invalidSchema->getTableChecks('check_cached_cols', true)[0]->columnNames);
        $this->assertSame(1, $columnsQueries);

        $command->setSql('DROP TABLE `check_cached_cols`')->execute();
        $db->close();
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
