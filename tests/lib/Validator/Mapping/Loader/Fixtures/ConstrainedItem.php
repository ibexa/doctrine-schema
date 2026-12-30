<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\DoctrineSchema\Validator\Mapping\Loader\Fixtures;

use Ibexa\Contracts\DoctrineSchema\Validator\Constraints\SchemaColumn;
use Symfony\Component\Validator\Constraints as Assert;

final class ConstrainedItem
{
    #[Assert\Length(max: 20)]
    #[SchemaColumn(table: 'test_item')]
    public string $name = '';

    #[Assert\Length(max: 5)]
    #[SchemaColumn(column: 'name', table: 'test_item')]
    public string $shortName = '';

    #[Assert\Length(min: 3, groups: ['registration'])]
    #[SchemaColumn(column: 'name', table: 'test_item')]
    public string $login = '';

    #[SchemaColumn(column: 'name', table: 'test_item', groups: ['create'])]
    public string $identifier = '';

    #[Assert\Range(min: 1, minMessage: 'Too low')]
    #[SchemaColumn(table: 'test_item')]
    public int $position = 1;

    #[Assert\Range(min: -5, max: 40000)]
    #[SchemaColumn(table: 'test_item')]
    public int $priority = 0;

    #[Assert\Range(min: 1, max: 5)]
    #[SchemaColumn(column: 'priority', table: 'test_item')]
    public int $rating = 1;
}
