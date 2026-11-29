<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\support\stub;

use yii\base\Model;

/**
 * Supplies model-specific labels for the configured-grid test.
 */
final class LabelledExportRow extends Model
{
    public int $id = 100;
    public string $text = 'original';

    /**
     * @return array{text: string}
     */
    public function attributeLabels(): array
    {
        return ['text' => 'Row label'];
    }
}
