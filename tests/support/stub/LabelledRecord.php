<?php

declare(strict_types=1);

namespace yii2\extensions\csvexport\tests\support\stub;

use yii\db\ActiveRecord;

/**
 * Supplies record-specific labels for the `export_test` table.
 */
final class LabelledRecord extends ActiveRecord
{
    /**
     * @return array{id: string}
     */
    public function attributeLabels(): array
    {
        return ['id' => 'Record identifier'];
    }

    public static function tableName(): string
    {
        return 'export_test';
    }
}
