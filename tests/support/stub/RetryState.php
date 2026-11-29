<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\support\stub;

/**
 * Holds whether the next attempt of a retried operation must fail.
 */
final class RetryState
{
    public bool $shouldFail = true;
}
