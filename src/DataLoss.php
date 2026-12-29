<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrivilegeStatement;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\Utils\Arr;
use Rak200\Utils\Iter;
use Throwable;

/**
 * Whether a step can erase data. It knows what erases none, and anything else counts, such as raw SQL.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class DataLoss
{
    /**
     * Whether what a step runs can erase data. One with nothing to run cannot.
     *
     * @param bool $isStrict whether the server refuses a value that does not fit. PostgreSQL always does
     */
    public static function isPossible(PlannedStep $step, Target $target, bool $isStrict): bool
    {
        $source = $step->source;

        return $step->statements !== [] && match (true) {
            $source instanceof Table => self::isPossibleIn($source, $target, $isStrict),
            $source instanceof Index, $source instanceof PrivilegeStatement => false,
            // Without CASCADE, the server refuses to drop what a table or a column needs.
            $source instanceof View, $source instanceof EnumType, $source instanceof Schema => $source->cascade,
            // The number that it is at is nowhere else.
            $source instanceof Sequence => $source->mode !== Sequence::MODE_CREATE,
            default => true,
        };
    }

    private static function isPossibleIn(Table $table, Target $target, bool $isStrict): bool
    {
        return match ($table->mode) {
            Table::MODE_CREATE => false,
            Table::MODE_ALTER => Iter::any($table->alterOperations, static fn (array $operation): bool => match ($operation['type']) {
                'ADD COLUMN', 'ADD CONSTRAINT', 'ADD INDEX', 'COMMENT', 'DROP CONSTRAINT', 'DROP INDEX', 'RENAME COLUMN', 'RENAME TO', 'VALIDATE CONSTRAINT' => false,
                'MODIFY COLUMN' => !isset($operation['from']) || !self::keepsValues($operation['from'], $operation['column'], $target, $isStrict),
                // A column that is dropped, and the character set, which a column of text can take from its table.
                default => true,
            }),
            default => true,
        };
    }

    /** Whether each value of a column is the same after a change, or the server refuses the change. */
    private static function keepsValues(Column $before, Column $after, Target $target, bool $isStrict): bool
    {
        try {
            // Of another type, it can lose digits or a part of a time, and no server says so.
            $isSame = $target->dialect->columnType($before) === $target->dialect->columnType($after);
        } catch (Throwable) {
            // The SQL for MariaDB does not have what the column was, so nothing found that wrong before.
            return false;
        }

        return $isSame
            && ($before->generatedAs === null) === ($after->generatedAs === null)
            // MariaDB gives a new number to each 0 and each NULL.
            && ($before->autoIncrement || !$after->autoIncrement)
            // Over a NULL, MariaDB writes the time of now, or a 0 or an empty string when it is not strict.
            && (!$before->nullable || $after->nullable || $target->engine === Engine::PostgreSQL
                || $isStrict && !Arr::contains([DataType::Timestamp, DataType::TimestampTz], $after->type));
    }
}
