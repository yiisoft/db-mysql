<?php

declare(strict_types=1);

namespace Yiisoft\Db\Mysql\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\NotSupportedException;
use Yiisoft\Db\Expression\ExpressionInterface;
use Yiisoft\Db\Mysql\Tests\Provider\CommandProvider;
use Yiisoft\Db\Mysql\Tests\Support\IntegrationTestTrait;
use Yiisoft\Db\Mysql\Tests\Support\TestConnection;
use Yiisoft\Db\Query\Query;
use Yiisoft\Db\Tests\Common\CommonCommandTest;

use function str_starts_with;
use function version_compare;

/**
 * @group mysql
 */
final class CommandTest extends CommonCommandTest
{
    use IntegrationTestTrait;

    public function testAddCheck(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage(
            !TestConnection::isMariadb() && version_compare(TestConnection::getServerVersion(), '8.0.16', '<')
                ? 'Yiisoft\Db\Mysql\Schema::loadTableChecks is not supported by MySQL before 8.0.16.'
                : 'Yiisoft\Db\Mysql\DDLQueryBuilder::addCheck is not supported by MySQL.',
        );

        parent::testAddCheck();
    }

    public function testAddDefaultValue(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage('Yiisoft\Db\Mysql\Schema::loadTableDefaultValues is not supported by MySQL.');

        parent::testAddDefaultValue();
    }

    public function testAlterColumn(): void
    {
        $db = $this->getSharedConnection();
        $this->loadFixture();

        $command = $db->createCommand();
        $command->alterColumn('{{customer}}', 'email', 'text')->execute();
        $schema = $db->getSchema();
        $columns = $schema->getTableSchema('{{customer}}')?->getColumns();

        $this->assertArrayHasKey('email', $columns);
        $this->assertSame('text', $columns['email']->getDbType());

        $db->close();
    }

    #[DataProviderExternal(CommandProvider::class, 'batchInsert')]
    public function testBatchInsert(
        string $table,
        iterable $values,
        array $columns,
        string $expected,
        array $expectedParams = [],
        int $insertedRow = 1,
    ): void {
        parent::testBatchInsert($table, $values, $columns, $expected, $expectedParams, $insertedRow);
    }

    public function testDropCheck(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage(
            !TestConnection::isMariadb() && version_compare(TestConnection::getServerVersion(), '8.0.16', '<')
                ? 'Yiisoft\Db\Mysql\Schema::loadTableChecks is not supported by MySQL before 8.0.16.'
                : 'Yiisoft\Db\Mysql\DDLQueryBuilder::addCheck is not supported by MySQL.',
        );

        parent::testDropCheck();
    }

    public function testDropDefaultValue(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage('Yiisoft\Db\Mysql\Schema::loadTableDefaultValues is not supported by MySQL.');

        parent::testDropDefaultValue();
    }

    /**
     * @link https://github.com/yiisoft/db-mysql/issues/380
     */
    #[TestWith([true, 1])]
    #[TestWith([false, 1])]
    #[TestWith([false, 0])]
    public function testDropTableCascadeDropsReferencingForeignKeys(bool $emulatePrepare, int $foreignKeyChecks): void
    {
        $db = $this->createConnection();
        $db->setEmulatePrepare($emulatePrepare);
        $db->open();

        $command = $db->createCommand();
        $schema = $db->getSchema();
        $databaseName = TestConnection::databaseName();
        $otherDatabaseName = 'yii_drop_table_cascade';

        $command->setSql('SET FOREIGN_KEY_CHECKS = 0')->execute();
        $command->setSql("DROP DATABASE IF EXISTS `$otherDatabaseName`")->execute();
        $command->setSql('DROP TABLE IF EXISTS `drop_cascade_child`, `drop_cascade_parent`')->execute();
        $command->setSql('SET FOREIGN_KEY_CHECKS = 1')->execute();

        $command->setSql("CREATE DATABASE `$otherDatabaseName`")->execute();
        $command->setSql(
            <<<SQL
            CREATE TABLE `drop_cascade_parent` (
                `id` INT NOT NULL PRIMARY KEY,
                `parent_id` INT,
                CONSTRAINT `fk_self` FOREIGN KEY (`parent_id`) REFERENCES `drop_cascade_parent` (`id`)
            )
            SQL,
        )->execute();
        $command->setSql(
            <<<SQL
            CREATE TABLE `drop_cascade_child` (
                `parent_id` INT,
                CONSTRAINT `fk_child` FOREIGN KEY (`parent_id`) REFERENCES `drop_cascade_parent` (`id`)
            )
            SQL,
        )->execute();
        $command->setSql(
            <<<SQL
            CREATE TABLE `$otherDatabaseName`.`drop_cascade_child` (
                `parent_id` INT,
                CONSTRAINT `fk_other_child` FOREIGN KEY (`parent_id`)
                    REFERENCES `$databaseName`.`drop_cascade_parent` (`id`)
            )
            SQL,
        )->execute();
        $command->setSql("SET FOREIGN_KEY_CHECKS = $foreignKeyChecks")->execute();

        $command->dropTable('{{drop_cascade_parent}}', cascade: true);

        $this->assertSame('DROP TABLE `drop_cascade_parent`', $command->getSql());

        $command->execute();

        $this->assertNull($schema->getTableSchema('drop_cascade_parent', true));
        $this->assertSame([], $schema->getTableForeignKeys('drop_cascade_child', true));
        $this->assertSame([], $schema->getTableForeignKeys("$otherDatabaseName.drop_cascade_child", true));
        $this->assertSame(
            $foreignKeyChecks,
            (int) $command->setSql('SELECT @@FOREIGN_KEY_CHECKS')->queryScalar(),
        );

        $command->setSql("DROP DATABASE `$otherDatabaseName`")->execute();
        $command->setSql('DROP TABLE `drop_cascade_child`')->execute();
        $db->close();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDropTableCascadeKeepsForeignKeysWhenNoBaseTableIsDropped(bool $temporary): void
    {
        $db = $this->createConnection();
        $command = $db->createCommand();

        $command->setSql('SET FOREIGN_KEY_CHECKS = 0')->execute();
        $command->setSql('DROP TABLE IF EXISTS `drop_cascade_child`, `drop_cascade_parent`')->execute();
        $command->setSql(
            <<<SQL
            CREATE TABLE `drop_cascade_child` (
                `parent_id` INT,
                CONSTRAINT `fk_child` FOREIGN KEY (`parent_id`) REFERENCES `drop_cascade_parent` (`id`)
            )
            SQL,
        )->execute();

        if ($temporary) {
            $command->setSql('CREATE TABLE `drop_cascade_parent` (`id` INT NOT NULL PRIMARY KEY)')->execute();
            $command->setSql('CREATE TEMPORARY TABLE `drop_cascade_parent` (`id` INT)')->execute();
        }

        $command->setSql('SET FOREIGN_KEY_CHECKS = 1')->execute();

        $command->dropTable('drop_cascade_parent', ifExists: true, cascade: true)->execute();

        $this->assertArrayHasKey('fk_child', $db->getSchema()->getTableForeignKeys('drop_cascade_child', true));

        $command->setSql('DROP TABLE `drop_cascade_child`')->execute();
        $command->setSql('DROP TABLE IF EXISTS `drop_cascade_parent`')->execute();
        $db->close();
    }

    public function testDropTableCascadeRestoresForeignKeyChecksOnFailure(): void
    {
        $db = $this->createConnection();
        $command = $db->createCommand();

        $command->setSql('DROP TABLE IF EXISTS `drop_cascade_missing`')->execute();

        try {
            $command->dropTable('drop_cascade_missing', cascade: true)->execute();
            $this->fail('Dropping a missing table should fail.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('drop_cascade_missing', $e->getMessage());
        }

        $this->assertSame('1', (string) $command->setSql('SELECT @@FOREIGN_KEY_CHECKS')->queryScalar());

        $db->close();
    }

    public function testDropTableCascadeKeepsOriginalExceptionWhenForeignKeyChecksAreNotRestored(): void
    {
        $db = $this->createConnection();
        $otherDb = $this->createConnection();
        $connectionId = (int) $db->createCommand('SELECT CONNECTION_ID()')->queryScalar();

        /**
         * Kills the connection right before `DROP TABLE` is executed, so both `DROP TABLE` and the statement that
         * sets `FOREIGN_KEY_CHECKS` back fail.
         */
        $db->setLogger(
            new class ($otherDb, $connectionId) extends AbstractLogger {
                public function __construct(
                    private readonly ConnectionInterface $db,
                    private readonly int $connectionId,
                ) {}

                public function log($level, string|Stringable $message, array $context = []): void
                {
                    if (str_starts_with((string) $message, 'DROP TABLE')) {
                        $this->db->createCommand("KILL $this->connectionId")->execute();
                    }
                }
            },
        );

        /**
         * There is no reconnect in a transaction.
         */
        $db->beginTransaction();

        $exception = null;
        try {
            $db->createCommand()->dropTable('drop_cascade_missing', cascade: true)->execute();
        } catch (Throwable $exception) {
        }

        $this->assertInstanceOf(Throwable::class, $exception);
        $this->assertStringContainsString('DROP TABLE `drop_cascade_missing`', $exception->getMessage());

        $db->close();
        $otherDb->close();
    }

    public function testDropTableCascadeIsNotKeptForNextSql(): void
    {
        $db = $this->createConnection();
        $command = $db->createCommand();

        $command->setSql('DROP TABLE IF EXISTS `drop_cascade_child`, `drop_cascade_parent`')->execute();
        $command->setSql('CREATE TABLE `drop_cascade_parent` (`id` INT NOT NULL PRIMARY KEY)')->execute();
        $command->setSql(
            <<<SQL
            CREATE TABLE `drop_cascade_child` (
                `parent_id` INT,
                CONSTRAINT `fk_child` FOREIGN KEY (`parent_id`) REFERENCES `drop_cascade_parent` (`id`)
            )
            SQL,
        )->execute();

        $command->dropTable('drop_cascade_parent', cascade: true);
        $command->dropTable('drop_cascade_parent');

        try {
            $command->execute();
            $this->fail('Dropping a referenced table without cascade should fail.');
        } catch (Throwable) {
            $this->assertNotNull($db->getSchema()->getTableSchema('drop_cascade_parent', true));
        }

        $command->setSql('DROP TABLE `drop_cascade_child`, `drop_cascade_parent`')->execute();
        $db->close();
    }

    #[DataProviderExternal(CommandProvider::class, 'rawSql')]
    public function testGetRawSql(string $sql, array $params, string $expectedRawSql): void
    {
        parent::testGetRawSql($sql, $params, $expectedRawSql);
    }

    public function testInsertReturningPksWithSubqueryAndNoAutoincrement(): void
    {
        $db = $this->getSharedConnection();
        $this->loadFixture();

        $command = $db->createCommand();

        $query = (new Query($db))->select(['order_id' => 1, 'item_id' => 2, 'quantity' => 3, 'subtotal' => 4]);

        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage(
            'Yiisoft\Db\Mysql\Command::insertReturningPks() is not supported by MySQL for tables without auto increment when inserting sub-query.',
        );

        $command->insertReturningPks('order_item', $query);
    }

    #[DataProviderExternal(CommandProvider::class, 'update')]
    public function testUpdate(
        string $table,
        array $columns,
        array|ExpressionInterface|string $conditions,
        Closure|array|ExpressionInterface|string|null $from,
        array $params,
        array $expectedValues,
        int $expectedCount,
    ): void {
        parent::testUpdate($table, $columns, $conditions, $from, $params, $expectedValues, $expectedCount);
    }

    #[DataProviderExternal(CommandProvider::class, 'upsert')]
    public function testUpsert(Closure|array $firstData, Closure|array $secondData): void
    {
        parent::testUpsert($firstData, $secondData);
    }

    public function testShowDatabases(): void
    {
        $db = $this->getSharedConnection();

        $this->assertSame([TestConnection::databaseName()], $db->createCommand()->showDatabases());
    }

    #[DataProviderExternal(CommandProvider::class, 'createIndex')]
    public function testCreateIndex(array $columns, array $indexColumns, ?string $indexType, ?string $indexMethod): void
    {
        parent::testCreateIndex($columns, $indexColumns, $indexType, $indexMethod);
    }

    protected function getUpsertTestCharCast(): string
    {
        return 'CONVERT([[address]], CHAR)';
    }
}
