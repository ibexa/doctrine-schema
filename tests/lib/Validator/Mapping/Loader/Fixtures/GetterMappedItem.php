<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\DoctrineSchema\Validator\Mapping\Loader\Fixtures;

use Ibexa\Contracts\DoctrineSchema\Validator\Constraints\SchemaColumn;

final readonly class GetterMappedItem
{
    public function __construct(
        private string $code,
    ) {}

    #[SchemaColumn(column: 'name', table: 'test_item')]
    public function getCode(): string
    {
        return trim($this->code);
    }

    #[SchemaColumn(column: 'name', table: 'test_item')]
    public function getLabel(): string
    {
        return $this->code;
    }
}
