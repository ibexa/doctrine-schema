<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Validator\Mapping\Loader;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;
use Doctrine\DBAL\Types\StringType;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Contracts\DoctrineSchema\Validator\Constraints\SchemaColumn;
use Ibexa\Contracts\DoctrineSchema\Validator\Constraints\SchemaTable;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Exception\MappingException;
use Symfony\Component\Validator\Mapping\AutoMappingStrategy;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Mapping\GenericMetadata;
use Symfony\Component\Validator\Mapping\GetterMetadata;
use Symfony\Component\Validator\Mapping\Loader\AutoMappingTrait;
use Symfony\Component\Validator\Mapping\Loader\LoaderInterface;
use Symfony\Component\Validator\Mapping\PropertyMetadata;
use Symfony\Component\Validator\Mapping\PropertyMetadataInterface;

/**
 * Turns the schema columns mapped with {@see SchemaColumn} and {@see SchemaTable} into validation constraints.
 *
 * @internal
 */
final class SchemaLoader implements LoaderInterface
{
    use AutoMappingTrait;

    /**
     * The unsigned columns share the maximums, as PostgreSQL has no unsigned types.
     */
    private const array INTEGER_RANGES = [
        SmallIntType::class => [-32768, 32767],
        IntegerType::class => [-2147483648, 2147483647],
        BigIntType::class => [null, null],
    ];

    private ?Schema $schema = null;

    public function __construct(
        private readonly SchemaBuilderInterface $schemaBuilder,
        private readonly ?string $classValidatorRegexp = null,
    ) {}

    public function loadClassMetadata(ClassMetadata $metadata): bool
    {
        $tableName = $this->findTableName($metadata);
        $loaded = $this->loadMarkedColumns($metadata, $tableName);

        if ($tableName === null) {
            return $loaded;
        }

        return $this->loadAutoMappedColumns($metadata, $tableName) || $loaded;
    }

    private function loadMarkedColumns(
        ClassMetadata $metadata,
        ?string $tableName
    ): bool {
        $loaded = false;
        foreach ($metadata->getConstrainedProperties() as $propertyName) {
            foreach ($metadata->getPropertyMetadata($propertyName) as $memberMetadata) {
                $marker = $this->findMarker($memberMetadata);
                if ($marker === null) {
                    continue;
                }

                $constraint = $this->constrainToColumn(
                    $memberMetadata->getConstraints(),
                    $this->getColumn(
                        $metadata->getClassName(),
                        $propertyName,
                        $marker->table ?? $tableName,
                        $marker->column ?? self::toColumnName($propertyName)
                    ),
                    $marker->groups ?? [Constraint::DEFAULT_GROUP]
                );
                if ($constraint !== null && $memberMetadata instanceof GetterMetadata) {
                    $metadata->addGetterMethodConstraint($propertyName, $memberMetadata->getName(), $constraint);
                } elseif ($constraint !== null) {
                    $metadata->addPropertyConstraint($propertyName, $constraint);
                }

                $loaded = true;
            }
        }

        return $loaded;
    }

    private function loadAutoMappedColumns(
        ClassMetadata $metadata,
        string $tableName
    ): bool {
        $isClassAutoMapped = $this->isAutoMappingEnabledForClass($metadata, $this->classValidatorRegexp);

        $loaded = false;
        foreach ($metadata->getReflectionClass()->getProperties() as $property) {
            $propertyName = $property->getName();
            if ($property->isStatic()
                || $this->isMappedByParentClass($property, $metadata)
                || $this->isMarked($metadata, $propertyName)
                || !$this->isPropertyAutoMapped($metadata, $propertyName, $isClassAutoMapped)
            ) {
                continue;
            }

            $column = $this->findAutoMappedColumn(
                $metadata->getClassName(),
                $tableName,
                self::toColumnName($propertyName)
            );
            if ($column === null) {
                continue;
            }

            $constraint = $this->constrainToColumn(
                $this->getPropertyConstraints($metadata, $propertyName),
                $column,
                [Constraint::DEFAULT_GROUP]
            );
            if ($constraint !== null) {
                $metadata->addPropertyConstraint($propertyName, $constraint);
            }

            $loaded = true;
        }

        return $loaded;
    }

    private function findTableName(ClassMetadata $metadata): ?string
    {
        foreach ($metadata->getConstraints() as $constraint) {
            if ($constraint instanceof SchemaTable) {
                return $constraint->name;
            }
        }

        return $this->findTableNameInAttributes($metadata->getReflectionClass());
    }

    /**
     * Looks for {@see SchemaTable} on the class and its parents, whose metadata is merged only after the loaders run.
     *
     * @param \ReflectionClass<object> $class
     */
    private function findTableNameInAttributes(\ReflectionClass $class): ?string
    {
        do {
            $attributes = $class->getAttributes(SchemaTable::class);
            if ($attributes !== []) {
                return $attributes[0]->newInstance()->name;
            }
        } while ($class = $class->getParentClass());

        return null;
    }

    private function isMappedByParentClass(
        \ReflectionProperty $property,
        ClassMetadata $metadata
    ): bool {
        $declaringClass = $property->getDeclaringClass();

        return $declaringClass->getName() !== $metadata->getClassName()
            && $this->findTableNameInAttributes($declaringClass) !== null;
    }

    private function findMarker(PropertyMetadataInterface $memberMetadata): ?SchemaColumn
    {
        foreach ($memberMetadata->getConstraints() as $constraint) {
            if ($constraint instanceof SchemaColumn) {
                return $constraint;
            }
        }

        return null;
    }

    private function isMarked(
        ClassMetadata $metadata,
        string $propertyName
    ): bool {
        foreach ($metadata->getPropertyMetadata($propertyName) as $memberMetadata) {
            if ($this->findMarker($memberMetadata) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<Constraint>
     */
    private function getPropertyConstraints(
        ClassMetadata $metadata,
        string $propertyName
    ): array {
        $constraints = [];
        foreach ($metadata->getPropertyMetadata($propertyName) as $memberMetadata) {
            if ($memberMetadata instanceof PropertyMetadata) {
                array_push($constraints, ...$memberMetadata->getConstraints());
            }
        }

        return $constraints;
    }

    private function isPropertyAutoMapped(
        ClassMetadata $metadata,
        string $propertyName,
        bool $isClassAutoMapped
    ): bool {
        $isAutoMapped = $isClassAutoMapped;
        foreach ($metadata->getPropertyMetadata($propertyName) as $propertyMetadata) {
            if (!$propertyMetadata instanceof GenericMetadata) {
                continue;
            }

            $strategy = $propertyMetadata->getAutoMappingStrategy();
            if ($strategy !== AutoMappingStrategy::NONE) {
                $isAutoMapped = $strategy === AutoMappingStrategy::ENABLED;
            }
        }

        return $isAutoMapped;
    }

    private function findAutoMappedColumn(
        string $className,
        string $tableName,
        string $columnName
    ): ?Column {
        $schema = $this->getSchema();
        if (!$schema->hasTable($tableName)) {
            throw new MappingException(sprintf(
                'Table "%s" mapped to "%s" does not exist in the schema.',
                $tableName,
                $className
            ));
        }

        $table = $schema->getTable($tableName);

        return $table->hasColumn($columnName) ? $table->getColumn($columnName) : null;
    }

    private function getColumn(
        string $className,
        string $propertyName,
        ?string $tableName,
        string $columnName
    ): Column {
        if ($tableName === null) {
            throw new MappingException(sprintf(
                'The schema column of "%s::$%s" has no table: set it on the SchemaColumn constraint, or add a SchemaTable constraint to the class.',
                $className,
                $propertyName
            ));
        }

        $schema = $this->getSchema();
        if (!$schema->hasTable($tableName) || !$schema->getTable($tableName)->hasColumn($columnName)) {
            throw new MappingException(sprintf(
                'Column "%s.%s" mapped to "%s::$%s" does not exist in the schema.',
                $tableName,
                $columnName,
                $className,
                $propertyName
            ));
        }

        return $schema->getTable($tableName)->getColumn($columnName);
    }

    /**
     * Tightens the existing constraints to the column and returns the one to add for what they leave out.
     *
     * @param array<Constraint> $constraints
     * @param array<string> $groups
     */
    private function constrainToColumn(
        array $constraints,
        Column $column,
        array $groups
    ): ?Constraint {
        $type = $column->getType();
        if ($type instanceof StringType) {
            return $this->constrainLength($constraints, $column->getLength(), $groups);
        }

        foreach (self::INTEGER_RANGES as $typeClass => [$min, $max]) {
            if ($type instanceof $typeClass) {
                return $this->constrainRange($constraints, $column->getUnsigned() ? 0 : $min, $max, $groups);
            }
        }

        return null;
    }

    /**
     * @param array<Constraint> $constraints
     * @param array<string> $groups
     */
    private function constrainLength(
        array $constraints,
        ?int $length,
        array $groups
    ): ?Length {
        if ($length === null || $length <= 0) {
            return null;
        }

        $existingConstraint = $this->findConstraint($constraints, Length::class, $groups);
        if ($existingConstraint === null) {
            return new Length(max: $length, groups: $groups);
        }

        $existingConstraint->max = min($existingConstraint->max ?? $length, $length);

        return null;
    }

    /**
     * @param array<Constraint> $constraints
     * @param array<string> $groups
     */
    private function constrainRange(
        array $constraints,
        ?int $min,
        ?int $max,
        array $groups
    ): ?Range {
        $existingConstraint = $this->findConstraint($constraints, Range::class, $groups);
        if ($min !== null && is_numeric($existingConstraint?->min)) {
            $existingConstraint->min = max($existingConstraint->min, $min);
            $min = null;
        }

        if ($max !== null && is_numeric($existingConstraint?->max)) {
            $existingConstraint->max = min($existingConstraint->max, $max);
            $max = null;
        }

        return $min !== null || $max !== null ? new Range(min: $min, max: $max, groups: $groups) : null;
    }

    /**
     * Finds a constraint validated in all the given groups.
     *
     * @template T of Constraint
     *
     * @param array<Constraint> $constraints
     * @param class-string<T> $constraintClass
     * @param array<string> $groups
     *
     * @return T|null
     */
    private function findConstraint(
        array $constraints,
        string $constraintClass,
        array $groups
    ): ?Constraint {
        foreach ($constraints as $constraint) {
            if ($constraint instanceof $constraintClass && array_diff($groups, $constraint->groups ?? []) === []) {
                return $constraint;
            }
        }

        return null;
    }

    private function getSchema(): Schema
    {
        return $this->schema ??= $this->schemaBuilder->buildSchema();
    }

    private static function toColumnName(string $propertyName): string
    {
        return strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', $propertyName));
    }
}
