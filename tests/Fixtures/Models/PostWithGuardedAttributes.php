<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Padmission\DataLens\Contracts\HasDataLensVirtualColumns;
use Padmission\DataLens\Data\VirtualColumnDefinition;

/**
 * A post with values a report must not reach through a column's own name.
 */
class PostWithGuardedAttributes extends Post implements HasDataLensVirtualColumns
{
    protected $table = 'posts';

    protected $casts = ['content' => 'encrypted'];

    public function getMaskedAttribute(): string
    {
        return 'masked';
    }

    public function getFallbackSecretAttribute(): string
    {
        return 'secret';
    }

    public static function dataLensVirtualColumns(): array
    {
        return [
            'secret' => VirtualColumnDefinition::make('secret')->expression(fn (string $table): string => "{$table}.content"),
            'empty' => VirtualColumnDefinition::make('empty'),
        ];
    }
}
