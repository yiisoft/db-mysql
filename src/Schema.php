<?php

declare(strict_types=1);

namespace Yiisoft\Db\Mysql;

use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Constant\ColumnInfoSource;
use Yiisoft\Db\Constant\ColumnType;
use Yiisoft\Db\Constant\ReferentialAction;
use Yiisoft\Db\Constraint\Check;
use Yiisoft\Db\Constraint\ForeignKey;
use Yiisoft\Db\Constraint\Index;
use Yiisoft\Db\Driver\Pdo\AbstractPdoSchema;
use Yiisoft\Db\Exception\Exception;
use Yiisoft\Db\Exception\NotSupportedException;
use Yiisoft\Db\Helper\DbArrayHelper;
use Yiisoft\Db\Schema\Column\ColumnInterface;
use Yiisoft\Db\Schema\SchemaInterface;
use Yiisoft\Db\Schema\TableSchema;
use Yiisoft\Db\Schema\TableSchemaInterface;

use function array_change_key_case;
use function array_column;
use function array_map;
use function array_values;
use function chr;
use function in_array;
use function is_array;
use function is_string;
use function ord;
use function preg_match;
use function preg_match_all;
use function preg_replace_callback;
use function str_contains;
use function str_ireplace;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function strtr;
use function substr;
use function substr_compare;
use function trim;
use function version_compare;

use const PHP_INT_SIZE;
use const PREG_SET_ORDER;

/**
 * Implements MySQL, MariaDB specific schema, supporting MySQL Server 5.7, MariaDB Server 10.4 and higher.
 *
 * @psalm-type ColumnArray = array{
 *   column_name: string,
 *   column_default: string|null,
 *   is_nullable: string,
 *   character_set_name: string|null,
 *   collation_name: string|null,
 *   column_type: string,
 *   column_key: string,
 *   extra: string,
 *   column_comment: string,
 *   schema: string,
 *   table: string
 * }
 * @phpstan-type ForeignKeysArray = array<
 *   array-key,
 *   array{
 *     name: string,
 *     column_name: string,
 *     type: string,
 *     foreign_table_schema: string,
 *     foreign_table_name: string,
 *     foreign_column_name: string,
 *     on_update: ReferentialAction::*,
 *     on_delete: ReferentialAction::*,
 *     check_expr: string
 *   }
 * >
 */
final class Schema extends AbstractPdoSchema
{
    /** @var array<string, string[]> */
    private array $tableColumnNames = [];

    public function __construct(
        ConnectionInterface $db,
        private readonly SchemaCache $schemaCache = new SchemaCache(),
    ) {
        parent::__construct($db, $schemaCache);
    }

    public function refresh(): void
    {
        parent::refresh();
        $this->tableColumnNames = [];
    }

    public function refreshTableSchema(string $name): void
    {
        parent::refreshTableSchema($name);
        unset($this->tableColumnNames[$this->clearFullName($name)]);
    }

    public function getTableChecks(string $name, bool $refresh = false): array
    {
        if ($refresh) {
            $rawName = $this->clearFullName($name);
            unset($this->tableColumnNames[$rawName]);

            // The cached table schema may hold outdated columns.
            if ($this->schemaCache->isEnabled()) {
                $this->schemaCache->remove($this->getCacheKey($rawName));
            }
        }

        return parent::getTableChecks($name, $refresh);
    }

    /**
     * Returns the foreign keys of other tables that reference the table, including a table that was dropped with
     * `FOREIGN_KEY_CHECKS` disabled. Foreign keys of the table that reference the table itself are skipped.
     * `schemaName` is an empty string for tables of the current database.
     *
     * @internal
     *
     * @param string $tableName The name of the referenced table.
     *
     * @return list<array{schemaName: string, tableName: string, name: string}>
     */
    public function getForeignKeysReferencingTable(string $tableName): array
    {
        $sql = <<<SQL
        SELECT
            CASE WHEN `CONSTRAINT_SCHEMA` = DATABASE() THEN '' ELSE `CONSTRAINT_SCHEMA` END AS `schemaName`,
            `TABLE_NAME` AS `tableName`,
            `CONSTRAINT_NAME` AS `name`
        FROM `information_schema`.`REFERENTIAL_CONSTRAINTS`
        WHERE
            `UNIQUE_CONSTRAINT_SCHEMA` = COALESCE(:schemaName, DATABASE()) AND
            `REFERENCED_TABLE_NAME` = :tableName AND
            NOT (`CONSTRAINT_SCHEMA` = `UNIQUE_CONSTRAINT_SCHEMA` AND `TABLE_NAME` = `REFERENCED_TABLE_NAME`)
        ORDER BY `schemaName` ASC, `tableName` ASC, `name` ASC
        SQL;

        $quoter = $this->db->getQuoter();
        $nameParts = $quoter->getTableNameParts($quoter->getRawTableName($tableName));

        /** @var list<array{schemaName: string, tableName: string, name: string}> */
        return $this->db->createCommand($sql, [
            ':schemaName' => $nameParts['schemaName'] ?? null,
            ':tableName' => $nameParts['name'],
        ])->queryAll();
    }

    protected function findConstraints(TableSchemaInterface $table): void
    {
        $tableName = $this->resolveFullName($table->getName(), $table->getSchemaName());

        $table->foreignKeys(...$this->getTableMetadata($tableName, SchemaInterface::FOREIGN_KEYS));
        $table->indexes(...$this->getTableMetadata($tableName, SchemaInterface::INDEXES));
    }

    /**
     * Collects the metadata of table columns.
     *
     * @param TableSchemaInterface $table The table metadata.
     *
     * @return bool Whether the table exists in the database.
     */
    protected function findColumns(TableSchemaInterface $table): bool
    {
        $schemaName = $table->getSchemaName();
        $tableName = $table->getName();

        $columns = $this->db->createCommand(
            <<<SQL
            SELECT
                `COLUMN_NAME`,
                `COLUMN_DEFAULT`,
                `IS_NULLABLE`,
                `CHARACTER_SET_NAME`,
                `COLLATION_NAME`,
                `COLUMN_TYPE`,
                `COLUMN_KEY`,
                `EXTRA`,
                `COLUMN_COMMENT`
            FROM `INFORMATION_SCHEMA`.`COLUMNS`
            WHERE `TABLE_SCHEMA` = COALESCE(:schemaName, DATABASE())
                AND `TABLE_NAME` = :tableName
            ORDER BY `ORDINAL_POSITION`
            SQL,
            [
                ':schemaName' => $schemaName ?: null,
                ':tableName' => $tableName,
            ],
        )->queryAll();

        $fullName = $this->resolveFullName($tableName, $schemaName);

        if (empty($columns)) {
            unset($this->tableColumnNames[$fullName]);
            return false;
        }

        $jsonColumns = $this->getJsonColumns($table);
        $isMariaDb = str_contains($this->db->getServerInfo()->getVersion(), 'MariaDB');

        foreach ($columns as $info) {
            $info = array_change_key_case($info);

            $info['schema'] = $schemaName;
            $info['table'] = $tableName;

            if (in_array($info['column_name'], $jsonColumns, true)) {
                $info['column_type'] = ColumnType::JSON;
            }

            if ($isMariaDb && $info['column_default'] === 'NULL') {
                $info['column_default'] = null;
            }

            /** @psalm-var ColumnArray $info */
            $column = $this->loadColumn($info);
            $table->column($info['column_name'], $column);

            if ($column->isPrimaryKey() && $column->isAutoIncrement()) {
                $table->sequenceName('');
            }
        }

        $this->tableColumnNames[$fullName] = $table->getColumnNames();

        return true;
    }

    protected function findSchemaNames(): array
    {
        $sql = <<<SQL
        SELECT schema_name FROM information_schema.schemata WHERE schema_name NOT IN ('information_schema', 'mysql', 'performance_schema', 'sys')
        SQL;

        /** @var string[] */
        return $this->db->createCommand($sql)->queryColumn();
    }

    protected function findTableComment(TableSchemaInterface $tableSchema): void
    {
        $sql = <<<SQL
        SELECT `TABLE_COMMENT`
        FROM `INFORMATION_SCHEMA`.`TABLES`
        WHERE
              `TABLE_SCHEMA` = COALESCE(:schemaName, DATABASE()) AND
              `TABLE_NAME` = :tableName;
        SQL;

        $comment = $this->db->createCommand($sql, [
            ':schemaName' => $tableSchema->getSchemaName() ?: null,
            ':tableName' => $tableSchema->getName(),
        ])->queryScalar();

        $tableSchema->comment(is_string($comment) ? $comment : null);
    }

    protected function findTableNames(string $schema = ''): array
    {
        $sql = 'SHOW TABLES';

        if ($schema !== '') {
            $sql .= ' FROM ' . $this->db->getQuoter()->quoteSimpleTableName($schema);
        }

        /** @var string[] */
        return $this->db->createCommand($sql)->queryColumn();
    }

    protected function findViewNames(string $schema = ''): array
    {
        if ($schema === '') {
            $sql = <<<SQL
            SELECT table_name FROM information_schema.tables WHERE table_type = 'VIEW' AND table_schema != 'sys' order by table_name
            SQL;
            $params = [];
        } else {
            $sql = <<<SQL
            SELECT table_name FROM information_schema.tables WHERE table_type = 'VIEW' AND table_schema = :schemaName order by table_name
            SQL;
            $params = [':schemaName' => $schema];
        }

        /** @var string[] */
        return $this->db->createCommand($sql, $params)->queryColumn();
    }

    /**
     * Gets the `CREATE TABLE` SQL string.
     *
     * @param TableSchemaInterface $table The table metadata.
     *
     * @return string $sql The result of `SHOW CREATE TABLE`.
     */
    protected function getCreateTableSql(TableSchemaInterface $table): string
    {
        $tableName = $table->getFullName();

        try {
            /** @psalm-var array<array-key, string> $row */
            $row = $this->db->createCommand(
                'SHOW CREATE TABLE ' . $this->db->getQuoter()->quoteTableName($tableName),
            )->queryOne();

            if (isset($row['Create Table'])) {
                $sql = $row['Create Table'];
            } else {
                $row = array_values($row);
                $sql = $row[1];
            }
        } catch (Exception) {
            $sql = '';
        }

        return $sql;
    }

    /**
     * @psalm-param array{
     *     native_type: string,
     *     pdo_type: int,
     *     flags: string[],
     *     table: string,
     *     name: string,
     *     len: int,
     *     precision: int,
     * } $metadata
     *
     * @psalm-suppress MoreSpecificImplementedParamType
     */
    protected function loadResultColumn(array $metadata): ?ColumnInterface
    {
        if (empty($metadata['native_type']) || $metadata['native_type'] === 'NULL') {
            return null;
        }

        $dbType = match ($metadata['native_type']) {
            'TINY' => 'tinyint',
            'SHORT' => 'smallint',
            'INT24' => 'mediumint',
            'LONG' => 'int',
            'LONGLONG' => $metadata['len'] < 10 ? 'int' : 'bigint',
            'NEWDECIMAL' => 'decimal',
            'STRING' => 'char',
            'VAR_STRING' => 'varchar',
            'BLOB' => match ($metadata['len']) {
                255 => 'tinyblob',
                510, 765, 1020 => 'tinytext',
                // 65535 => 'blob',
                131070, 196605, 262140 => 'text',
                16777215 => 'mediumblob',
                33554430, 50331645, 67108860 => 'mediumtext',
                4294967295 => 'longblob',
                default => 'blob',
            },
            default => strtolower($metadata['native_type']),
        };

        $columnInfo = ['source' => ColumnInfoSource::QUERY_RESULT];

        if (!empty($metadata['table'])) {
            $columnInfo['table'] = $metadata['table'];
            $columnInfo['name'] = $metadata['name'];
        } elseif (!empty($metadata['name'])) {
            $columnInfo['name'] = $metadata['name'];
        }

        if (!empty($metadata['len'])) {
            $columnInfo['size'] = match ($dbType) {
                'decimal' => $metadata['len'] - ($metadata['precision'] === 0 ? 1 : 2),
                'time', 'datetime', 'timestamp' => $metadata['precision'],
                default => $metadata['len'],
            };
        }

        match ($dbType) {
            'float', 'double', 'decimal' => $columnInfo['scale'] = $metadata['precision'],
            'bigint' => $metadata['len'] === 20 ? $columnInfo['unsigned'] = true : null,
            'int' => $metadata['len'] === 10 && PHP_INT_SIZE !== 8 ? $columnInfo['unsigned'] = true : null,
            'timestamp' => $columnInfo['dbTimezone'] = $this->db->getServerInfo()->getTimezone(),
            default => null,
        };

        $columnInfo['notNull'] = in_array('not_null', $metadata['flags'], true);

        return $this->db->getColumnFactory()->fromDbType($dbType, $columnInfo);
    }

    /**
     * @throws NotSupportedException
     *
     * @return list<Check>
     */
    protected function loadTableChecks(string $tableName): array
    {
        $serverVersion = $this->db->getServerInfo()->getVersion();
        $isMariaDb = str_contains($serverVersion, 'MariaDB');

        /**
         * MySQL before 8.0.16 parses `CHECK` constraints and ignores them, and has no
         * `information_schema.CHECK_CONSTRAINTS` table.
         */
        if (!$isMariaDb && version_compare($serverVersion, '8.0.16', '<')) {
            throw new NotSupportedException(__METHOD__ . ' is not supported by MySQL before 8.0.16.');
        }

        /**
         * In MariaDB the name of a `CHECK` constraint is unique within a table and
         * `information_schema.CHECK_CONSTRAINTS` has a `TABLE_NAME` column. In MySQL the name is unique within a schema
         * and the table is found through `information_schema.TABLE_CONSTRAINTS`.
         */
        $sql = $isMariaDb
            ? <<<SQL
            SELECT
                `cc`.`CONSTRAINT_NAME` AS `name`,
                `cc`.`CHECK_CLAUSE` AS `expression`
            FROM `information_schema`.`CHECK_CONSTRAINTS` AS `cc`
            WHERE
                `cc`.`CONSTRAINT_SCHEMA` = COALESCE(:schemaName, DATABASE()) AND
                `cc`.`TABLE_NAME` = :tableName
            ORDER BY `name` ASC
            SQL
            : <<<SQL
            SELECT
                `tc`.`CONSTRAINT_NAME` AS `name`,
                `cc`.`CHECK_CLAUSE` AS `expression`
            FROM `information_schema`.`TABLE_CONSTRAINTS` AS `tc`
            JOIN `information_schema`.`CHECK_CONSTRAINTS` AS `cc` ON
                `cc`.`CONSTRAINT_SCHEMA` = `tc`.`CONSTRAINT_SCHEMA` AND
                `cc`.`CONSTRAINT_NAME` = `tc`.`CONSTRAINT_NAME`
            WHERE
                `tc`.`TABLE_SCHEMA` = COALESCE(:schemaName, DATABASE()) AND
                `tc`.`TABLE_NAME` = :tableName AND
                `tc`.`CONSTRAINT_TYPE` = 'CHECK'
            ORDER BY `name` ASC
            SQL;

        $nameParts = $this->db->getQuoter()->getTableNameParts($tableName);
        $params = [
            ':schemaName' => $nameParts['schemaName'] ?? null,
            ':tableName' => $nameParts['name'],
        ];

        $checks = $this->db->createCommand($sql, $params)->queryAll();

        if ($checks === []) {
            return [];
        }

        $tableColumnNames = $this->getTableColumnNames($params);

        /** @var list<array{name: string, expression: string}> $checks */
        $checks = array_map(array_change_key_case(...), $checks);
        $result = [];

        foreach ($checks as $check) {
            $expression = $isMariaDb
                ? $check['expression']
                : $this->decodeCheckClause($check['expression']);

            $result[] = new Check(
                $check['name'],
                $this->findCheckColumnNames($expression, $tableColumnNames),
                $expression,
            );
        }

        return $result;
    }

    protected function loadTableForeignKeys(string $tableName): array
    {
        $sql = <<<SQL
        SELECT
            `kcu`.`CONSTRAINT_NAME` AS `name`,
            `kcu`.`COLUMN_NAME` AS `column_name`,
        CASE
            WHEN :schemaName1 IS NULL AND `kcu`.`REFERENCED_TABLE_SCHEMA` = DATABASE() THEN ''
        ELSE `kcu`.`REFERENCED_TABLE_SCHEMA`
        END AS `foreign_table_schema`,
            `kcu`.`REFERENCED_TABLE_NAME` AS `foreign_table_name`,
            `kcu`.`REFERENCED_COLUMN_NAME` AS `foreign_column_name`,
            `rc`.`UPDATE_RULE` AS `on_update`,
            `rc`.`DELETE_RULE` AS `on_delete`,
            `kcu`.`ORDINAL_POSITION` AS `position`
        FROM `information_schema`.`KEY_COLUMN_USAGE` AS `kcu`
        JOIN `information_schema`.`REFERENTIAL_CONSTRAINTS` AS `rc` ON
            `rc`.`CONSTRAINT_SCHEMA` = `kcu`.`TABLE_SCHEMA` AND
            `rc`.`TABLE_NAME` = `kcu`.`TABLE_NAME` AND
            `rc`.`CONSTRAINT_NAME` = `kcu`.`CONSTRAINT_NAME`
        WHERE
            `kcu`.`TABLE_SCHEMA` = COALESCE(:schemaName2, DATABASE()) AND
            `kcu`.`TABLE_NAME` = :tableName
        ORDER BY `position` ASC
        SQL;

        $nameParts = $this->db->getQuoter()->getTableNameParts($tableName);
        $schemaName = $nameParts['schemaName'] ?? null;
        $foreignKeys = $this->db->createCommand($sql, [
            ':schemaName1' => $schemaName,
            ':schemaName2' => $schemaName,
            ':tableName' => $nameParts['name'],
        ])->queryAll();

        /** @psalm-var list<array<string,mixed>> $foreignKeys */
        $foreignKeys = array_map(array_change_key_case(...), $foreignKeys);
        $foreignKeys = DbArrayHelper::arrange($foreignKeys, ['name']);

        $result = [];

        /**
         * @var string $name
         * @var ForeignKeysArray $foreignKey
         */
        foreach ($foreignKeys as $name => $foreignKey) {
            $result[$name] = new ForeignKey(
                $name,
                array_column($foreignKey, 'column_name'),
                $foreignKey[0]['foreign_table_schema'],
                $foreignKey[0]['foreign_table_name'],
                array_column($foreignKey, 'foreign_column_name'),
                $foreignKey[0]['on_delete'],
                $foreignKey[0]['on_update'],
            );
        }

        return $result;
    }

    /**
     * @throws NotSupportedException
     */
    protected function loadTableDefaultValues(string $tableName): array
    {
        throw new NotSupportedException(__METHOD__ . ' is not supported by MySQL.');
    }

    protected function loadTableIndexes(string $tableName): array
    {
        $sql = <<<SQL
        SELECT
            `s`.`INDEX_NAME` AS `name`,
            `s`.`COLUMN_NAME` AS `column_name`,
            `s`.`NON_UNIQUE` ^ 1 AS `is_unique`,
            `s`.`INDEX_NAME` = 'PRIMARY' AS `is_primary_key`
        FROM `information_schema`.`STATISTICS` AS `s`
        WHERE
            `s`.`TABLE_SCHEMA` = COALESCE(:schemaName, DATABASE()) AND
            `s`.`INDEX_SCHEMA` = `s`.`TABLE_SCHEMA` AND
            `s`.`TABLE_NAME` = :tableName
        ORDER BY `s`.`SEQ_IN_INDEX` ASC
        SQL;

        $nameParts = $this->db->getQuoter()->getTableNameParts($tableName);
        $indexes = $this->db->createCommand($sql, [
            ':schemaName' => $nameParts['schemaName'] ?? null,
            ':tableName' => $nameParts['name'],
        ])->queryAll();

        /** @psalm-var list<array<string,mixed>> $indexes */
        $indexes = array_map(array_change_key_case(...), $indexes);
        $indexes = DbArrayHelper::arrange($indexes, ['name']);
        $result = [];

        /**
         * @var string $name
         * @psalm-var list<array{name: string, column_name: string, is_unique: string, is_primary_key: string}> $index
         */
        foreach ($indexes as $name => $index) {
            $result[$name] = new Index(
                $name,
                array_column($index, 'column_name'),
                (bool) $index[0]['is_unique'],
                (bool) $index[0]['is_primary_key'],
            );
        }

        return $result;
    }

    protected function loadTableSchema(string $name): ?TableSchemaInterface
    {
        $table = new TableSchema(...$this->db->getQuoter()->getTableNameParts($name));
        $this->resolveTableCreateSql($table);

        if ($this->findColumns($table)) {
            $this->findTableComment($table);
            $this->findConstraints($table);

            return $table;
        }

        return null;
    }

    protected function resolveTableCreateSql(TableSchemaInterface $table): void
    {
        $sql = $this->getCreateTableSql($table);
        $table->createSql($sql);
    }

    /**
     * Loads the column information into a {@see ColumnInterface} object.
     *
     * @param array $info The column information.
     *
     * @return ColumnInterface The column object.
     *
     * @psalm-param ColumnArray $info The column information.
     */
    private function loadColumn(array $info): ColumnInterface
    {
        $extra = trim(str_ireplace('auto_increment', '', $info['extra'], $autoIncrement));
        $columnInfo = [
            'autoIncrement' => $autoIncrement > 0,
            'characterSet' => $info['character_set_name'],
            'collation' => $info['collation_name'],
            'comment' => $info['column_comment'] === '' ? null : $info['column_comment'],
            'defaultValueRaw' => $info['column_default'],
            'extra' => $extra === '' ? null : $extra,
            'name' => $info['column_name'],
            'notNull' => $info['is_nullable'] !== 'YES',
            'primaryKey' => $info['column_key'] === 'PRI',
            'schema' => $info['schema'],
            'source' => ColumnInfoSource::TABLE_SCHEMA,
            'table' => $info['table'],
            'unique' => $info['column_key'] === 'UNI',
        ];

        if (substr_compare($info['column_type'], 'timestamp', 0, 9, true) === 0) {
            $columnInfo['dbTimezone'] = $this->db->getServerInfo()->getTimezone();
        }

        /** @psalm-suppress InvalidArgument */
        $column = $this->db->getColumnFactory()->fromDefinition($info['column_type'], $columnInfo);

        if (str_starts_with($extra, 'DEFAULT_GENERATED')) {
            $extra = trim(substr($extra, 18));
            $column->extra($extra === '' ? null : $extra);
        }

        return $column;
    }

    /**
     * Returns the expression of a `CHECK` constraint as MySQL shows it in `SHOW CREATE TABLE`.
     *
     * `information_schema.CHECK_CONSTRAINTS.CHECK_CLAUSE` of MySQL holds the expression with `\` and `'` escaped by
     * a backslash, and with every byte of a non-ASCII character converted to a character of its own.
     */
    private function decodeCheckClause(string $clause): string
    {
        $clause = strtr($clause, [
            '\\\\' => '\\',
            "\\'" => "'",
            '\\"' => '"',
            '\\0' => "\0",
            '\\n' => "\n",
            '\\r' => "\r",
            '\\Z' => "\x1A",
        ]);

        /**
         * A run of the characters U+0080 to U+00FF is the bytes of other characters when these bytes are valid UTF-8.
         * A string with the `_binary` or `_latin1` introducer is not converted by MySQL, so each run is checked on
         * its own.
         */
        return preg_replace_callback(
            '/(?:[\xC2\xC3][\x80-\xBF])++/',
            static function (array $match): string {
                /** @var string $bytes */
                $bytes = preg_replace_callback(
                    '/[\xC2\xC3][\x80-\xBF]/',
                    static fn(array $char): string => chr(ord($char[0][1]) + ($char[0][0] === "\xC3" ? 0x40 : 0)),
                    $match[0],
                );

                return preg_match('//u', $bytes) === 1 ? $bytes : $match[0];
            },
            $clause,
        ) ?? $clause;
    }

    /**
     * Returns the columns of the table that are referenced in the expression of a `CHECK` constraint.
     *
     * There is no table that lists the columns of a `CHECK` constraint. In the expression a string is always in single
     * quotes and a column name in backticks, or in double quotes when MariaDB runs with the `ANSI_QUOTES` SQL mode.
     *
     * @param string[] $tableColumnNames
     *
     * @return list<string>
     */
    private function findCheckColumnNames(string $expression, array $tableColumnNames): array
    {
        preg_match_all(
            '/\'[^\'\\\\]*+(?:(?:\\\\.|\'\')[^\'\\\\]*+)*+\'|`((?:[^`]++|``)+)`|"((?:[^"]++|"")+)"/s',
            $expression,
            $matches,
            PREG_SET_ORDER,
        );

        /**
         * MySQL keeps a column name as it is written in the expression, in any case. Only ASCII letters are compared
         * case-insensitively.
         */
        $identifiers = [];

        foreach ($matches as $match) {
            if (isset($match[2])) {
                $identifiers[strtolower(str_replace('""', '"', $match[2]))] = true;
            } elseif (isset($match[1])) {
                $identifiers[strtolower(str_replace('``', '`', $match[1]))] = true;
            }
        }

        $result = [];

        foreach ($tableColumnNames as $columnName) {
            // PHP converts a column name of digits to an integer when it is an array key.
            $columnName = (string) $columnName;

            if (isset($identifiers[strtolower($columnName)])) {
                $result[] = $columnName;
            }
        }

        return $result;
    }

    /**
     * @param array{':schemaName': string|null, ':tableName': string} $params
     *
     * @return string[]
     */
    private function getTableColumnNames(array $params): array
    {
        $fullName = $this->resolveFullName($params[':tableName'], $params[':schemaName'] ?? '');

        if (isset($this->tableColumnNames[$fullName])) {
            return $this->tableColumnNames[$fullName];
        }

        if ($this->schemaCache->isEnabled() && !$this->schemaCache->isExcluded($fullName)) {
            $metadata = $this->schemaCache->get($this->getCacheKey($fullName));

            if (
                is_array($metadata)
                && ($metadata[self::CACHE_VERSION] ?? null) === self::SCHEMA_CACHE_VERSION
                && ($metadata[SchemaInterface::SCHEMA] ?? null) instanceof TableSchemaInterface
            ) {
                return $this->tableColumnNames[$fullName] = $metadata[SchemaInterface::SCHEMA]->getColumnNames();
            }
        }

        $sql = <<<SQL
        SELECT `c`.`COLUMN_NAME`
        FROM `information_schema`.`COLUMNS` AS `c`
        WHERE
            `c`.`TABLE_SCHEMA` = COALESCE(:schemaName, DATABASE()) AND
            `c`.`TABLE_NAME` = :tableName
        ORDER BY `c`.`ORDINAL_POSITION` ASC
        SQL;

        /** @var string[] $columnNames */
        $columnNames = $this->db->createCommand($sql, $params)->queryColumn();

        return $this->tableColumnNames[$fullName] = $columnNames;
    }

    /**
     * @return list<string>
     */
    private function getJsonColumns(TableSchemaInterface $table): array
    {
        $sql = $this->getCreateTableSql($table);
        $result = [];
        $regexp = '/json_valid\([`"](.+)[`"]\s*\)/mi';

        if (preg_match_all($regexp, $sql, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $result[] = $match[1];
            }
        }

        return $result;
    }
}
