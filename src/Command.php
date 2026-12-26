<?php

declare(strict_types=1);

namespace Yiisoft\Db\Mysql;

use PDO;
use Throwable;
use Yiisoft\Db\Driver\Pdo\AbstractPdoCommand;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Exception\NotSupportedException;
use Yiisoft\Db\Query\QueryInterface;

use function in_array;
use function restore_error_handler;
use function set_error_handler;
use function str_starts_with;
use function substr;

use const E_WARNING;

/**
 * Implements a database command that can be executed with a PDO (PHP Data Object) database connection for MySQL,
 * MariaDB.
 */
final class Command extends AbstractPdoCommand
{
    /**
     * @var string|null The table that {@see dropTable()} was called for with `$cascade`.
     */
    private ?string $cascadeDropTable = null;

    /**
     * MySQL and MariaDB have no `DROP TABLE ... CASCADE`. With `$cascade` the command drops the table with
     * `FOREIGN_KEY_CHECKS` disabled and then drops the foreign keys of other tables that reference it. Each statement
     * is executed separately, and `FOREIGN_KEY_CHECKS` is set back to its previous value at the end.
     */
    public function dropTable(string $table, bool $ifExists = false, bool $cascade = false): static
    {
        parent::dropTable($table, $ifExists);

        $this->cascadeDropTable = $cascade ? $table : null;

        return $this;
    }

    public function insertReturningPks(string $table, array|QueryInterface $columns): array
    {
        $tableSchema = $this->db->getSchema()->getTableSchema($table);
        $primaryKeys = $tableSchema?->getPrimaryKey() ?? [];
        $tableColumns = $tableSchema?->getColumns() ?? [];

        foreach ($primaryKeys as $name) {
            $column = $tableColumns[$name];

            if ($column->isAutoIncrement()) {
                continue;
            }

            if ($columns instanceof QueryInterface) {
                throw new NotSupportedException(
                    __METHOD__ . '() is not supported by MySQL for tables without auto increment when inserting sub-query.',
                );
            }

            break;
        }

        $params = [];
        $insertSql = $this->db->getQueryBuilder()->insert($table, $columns, $params);
        $this->setSql($insertSql)->bindValues($params);

        $this->execute();

        if (empty($primaryKeys)) {
            return [];
        }

        $result = [];

        foreach ($primaryKeys as $name) {
            $column = $tableColumns[$name];

            if ($column->isAutoIncrement()) {
                $value = $this->db->getLastInsertId();
            } else {
                /** @var mixed[] $columns */
                $value = $columns[$name] ?? $column->getDefaultValue();
            }

            if ($this->phpTypecasting) {
                $value = $column->phpTypecast($value);
            }

            $result[$name] = $value;
        }

        return $result;
    }

    public function upsertReturning(
        string $table,
        array|QueryInterface $insertColumns,
        array|bool $updateColumns = true,
        ?array $returnColumns = null,
    ): array {
        $returnColumns ??= $this->db->getTableSchema($table)?->getColumnNames();

        if (empty($returnColumns)) {
            $this->upsert($table, $insertColumns, $updateColumns)->execute();
            return [];
        }

        $params = [];
        $sql = $this->getQueryBuilder()
            ->upsertReturning($table, $insertColumns, $updateColumns, $returnColumns, $params);

        $this->setSql($sql)->bindValues($params);
        $this->queryInternal(self::QUERY_MODE_EXECUTE);

        $this->pdoStatement->nextRowset(); // @phpstan-ignore method.nonObject
        /** @var array<string,mixed> $result */
        $result = $this->pdoStatement->fetch(PDO::FETCH_ASSOC); // @phpstan-ignore method.nonObject
        $this->pdoStatement->closeCursor(); // @phpstan-ignore method.nonObject

        if (!$this->phpTypecasting) {
            return $result;
        }

        $columns = $this->db->getTableSchema($table)?->getColumns();

        if (empty($columns)) {
            return $result;
        }

        foreach ($result as $name => &$value) {
            $value = $columns[$name]->phpTypecast($value);
        }

        return $result;
    }

    public function showDatabases(): array
    {
        $sql = <<<SQL
        SHOW DATABASES WHERE `Database` NOT IN ('information_schema', 'mysql', 'performance_schema', 'sys')
        SQL;

        return $this->setSql($sql)->queryColumn(); // @phpstan-ignore return.type
    }

    protected function queryInternal(int $queryMode): mixed
    {
        if ($this->cascadeDropTable === null) {
            return $this->queryWithReconnect($queryMode);
        }

        return $this->queryCascadeDropTable($this->cascadeDropTable, $queryMode);
    }

    protected function reset(): void
    {
        parent::reset();

        $this->cascadeDropTable = null;
    }

    protected function pdoStatementExecute(): void
    {
        set_error_handler(
            static fn(int $errorNumber, string $errorString): bool
                => str_starts_with($errorString, 'Packets out of order. Expected '),
            E_WARNING,
        );

        try {
            $this->pdoStatement?->execute();
        } finally {
            restore_error_handler();
        }
    }

    private function baseTableExists(string $table): bool
    {
        $sql = <<<SQL
        SELECT 1
        FROM `information_schema`.`TABLES`
        WHERE
            `TABLE_SCHEMA` = COALESCE(:schemaName, DATABASE()) AND
            `TABLE_NAME` = :tableName AND
            `TABLE_TYPE` = 'BASE TABLE'
        SQL;

        $quoter = $this->db->getQuoter();
        $nameParts = $quoter->getTableNameParts($quoter->getRawTableName($table));

        return $this->db->createCommand($sql, [
            ':schemaName' => $nameParts['schemaName'] ?? null,
            ':tableName' => $nameParts['name'],
        ])->queryScalar() !== false;
    }

    private function dropForeignKeysReferencingTable(string $table): void
    {
        /** @var Schema $schema */
        $schema = $this->db->getSchema();

        foreach ($schema->getForeignKeysReferencingTable($table) as $foreignKey) {
            $referencingTable = $foreignKey['schemaName'] === ''
                ? $foreignKey['tableName']
                : $foreignKey['schemaName'] . '.' . $foreignKey['tableName'];

            $this->db->createCommand()->dropForeignKey($referencingTable, $foreignKey['name'])->execute();
        }
    }

    private function queryCascadeDropTable(string $table, int $queryMode): mixed
    {
        $existed = $this->baseTableExists($table);
        $foreignKeyChecks = (int) $this->db->createCommand('SELECT @@FOREIGN_KEY_CHECKS')->queryScalar();

        if ($foreignKeyChecks !== 0) {
            $this->setForeignKeyChecks(0);
        }

        try {
            /**
             * No reconnect here: a new connection would have `FOREIGN_KEY_CHECKS` enabled again.
             */
            $result = parent::queryInternal($queryMode);

            /**
             * Foreign keys are left alone when no base table was dropped: the table did not exist, or a temporary
             * table with the same name was dropped instead.
             */
            if ($existed && !$this->baseTableExists($table)) {
                $this->dropForeignKeysReferencingTable($table);
            }
        } catch (Throwable $e) {
            try {
                if ($foreignKeyChecks !== 0) {
                    $this->setForeignKeyChecks($foreignKeyChecks);
                }
            } catch (Throwable) {
                // The original exception is the one to report.
            }

            throw $e;
        }

        if ($foreignKeyChecks !== 0) {
            $this->setForeignKeyChecks($foreignKeyChecks);
        }

        return $result;
    }

    private function setForeignKeyChecks(int $value): void
    {
        $this->db->createCommand("SET FOREIGN_KEY_CHECKS = $value")->execute();
    }

    private function queryWithReconnect(int $queryMode): mixed
    {
        try {
            return parent::queryInternal($queryMode);
        } catch (IntegrityException $e) {
            if (
                str_starts_with($e->getMessage(), 'SQLSTATE[HY000]: General error: ')
                && in_array(substr($e->getMessage(), 32, 5), ['2006 ', '4031 '], true)
                && $this->db->getTransaction() === null
            ) {
                $this->cancel();
                $this->db->close();

                return parent::queryInternal($queryMode);
            }

            throw $e;
        }
    }
}
