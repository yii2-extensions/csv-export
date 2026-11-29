<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\support\stub;

use yii\log\Logger;

use function is_string;

/**
 * Counts executed SELECT messages separately from their profiling events.
 */
final class SelectCounter extends Logger
{
    public int $selects = 0;

    /**
     * @param mixed $message
     */
    public function log($message, $level, $category = 'application'): void
    {
        if ($level === self::LEVEL_INFO && $category === 'yii\db\Command::query'
            && is_string($message) && str_starts_with($message, 'SELECT')) {
            $this->selects++;
        }
    }
}
