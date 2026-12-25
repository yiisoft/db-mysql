<?php

declare(strict_types=1);

namespace Yiisoft\Db\Mysql\Column;

/**
 * Parses column definition string. For example, `string(255)` or `int unsigned`.
 *
 * @phpstan-type ExtraInfo = array{
 *     characterSet?: string,
 *     check?: string,
 *     collate?: string,
 *     comment?: string,
 *     defaultValueRaw?: string|null,
 *     extra?: string,
 *     notNull?: bool,
 *     unique?: bool,
 *     unsigned?: bool
 * }
 */
final class ColumnDefinitionParser extends \Yiisoft\Db\Syntax\ColumnDefinitionParser
{
    /**
     * @return ExtraInfo
     */
    protected function extraInfo(string $extra): array
    {
        $info = parent::extraInfo($extra);

        if (empty($info['extra'])) {
            return $info;
        }

        $extra = $this->parseStringValue($info['extra'], '/\s*\b(?:CHARACTER SET|CHARSET)\s+(\S+)/i', 'characterSet', $info);

        /** @var ExtraInfo $info */
        if (!empty($extra)) {
            $info['extra'] = $extra;
        } else {
            unset($info['extra']);
        }

        return $info;
    }
}
