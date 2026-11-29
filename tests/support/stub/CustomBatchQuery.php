<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\support\stub;

use yii\db\QueryInterface;

/**
 * Declares a query whose `batch()` method yields typed row batches.
 */
interface CustomBatchQuery extends QueryInterface
{
    /**
     * @return iterable<iterable<array{id: int}>>
     */
    public function batch(int $size): iterable;
}
