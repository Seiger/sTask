<?php namespace Seiger\sTask\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Refuses to save a value longer than its indexed column.
 *
 * The indexed string columns are sized so their keys fit the MyISAM limit of 1000 bytes in utf8mb4
 * (see the create migrations). A longer value would be cut silently by a non-strict MySQL session,
 * and the worker or task it names would no longer be found. Only values being written are checked, so a
 * row stored before the limit (a 255-character column left as it was) can still be updated.
 *
 * The model lists its columns in INDEXED_LENGTHS (column => characters).
 *
 * @since 2.3.3
 */
trait FitsIndexedColumns
{
    protected static function bootFitsIndexedColumns(): void
    {
        static::saving(static function (Model $model): void {
            foreach (static::INDEXED_LENGTHS as $column => $length) {
                $value = $model->getAttribute($column);
                if ($model->isDirty($column) && is_string($value) && mb_strlen($value) > $length) {
                    throw new InvalidArgumentException(sprintf(
                        '%s.%s holds at most %d characters, %d given.',
                        $model->getTable(),
                        $column,
                        $length,
                        mb_strlen($value)
                    ));
                }
            }
        });
    }
}
