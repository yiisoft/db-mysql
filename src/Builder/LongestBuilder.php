<?php

declare(strict_types=1);

namespace Yiisoft\Db\Mysql\Builder;

use Yiisoft\Db\Expression\Function\Builder\MultiOperandFunctionBuilder;
use Yiisoft\Db\Expression\Function\Longest;
use Yiisoft\Db\Expression\Function\MultiOperandFunction;

/**
 * Builds SQL representation of function expressions which returns the longest string from a set of operands.
 *
 * ```SQL
 * (SELECT operand1 AS value
 * UNION SELECT operand2 AS value
 * ORDER BY LENGTH(value) DESC LIMIT 1)
 * ```
 *
 * @extends MultiOperandFunctionBuilder<Longest>
 */
final class LongestBuilder extends MultiOperandFunctionBuilder
{
    protected function buildFromExpression(MultiOperandFunction $expression, array &$params): string
    {
        $selects = [];

        foreach ($expression->getOperands() as $operand) {
            $selects[] = 'SELECT ' . $this->buildOperand($operand, $params) . ' AS value';
        }

        $unions = implode(' UNION ', $selects);

        return "($unions ORDER BY LENGTH(value) DESC LIMIT 1)";
    }
}
