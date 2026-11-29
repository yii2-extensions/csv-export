<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\support\stub;

use yii\db\QueryInterface;

/**
 * Declares a query whose `batch()` method has no typed return value.
 */
interface UncheckedBatchQuery extends QueryInterface
{
    public function batch(int $size): mixed;
}
