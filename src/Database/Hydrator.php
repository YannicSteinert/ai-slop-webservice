<?php

declare(strict_types=1);

namespace bapersbw\Database;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use LogicException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;

/**
 * Turns a database row into a typed, read-only entity through its constructor.
 *
 * An entity is a plain `final readonly class` whose promoted constructor
 * parameters are its fields. It holds data only: SQL stays in the repository,
 * HTTP in the webservice, rules in policies/services. That separation is what
 * keeps a module readable as it grows (rather than one base model that loads,
 * validates, saves and serialises itself).
 *
 *   final readonly class Product
 *   {
 *       public function __construct(
 *           public int $id,
 *           public string $name,
 *           public ?string $ownerId,          // column owner_id
 *           public DateTimeImmutable $createdAt,
 *           public Status $status,            // a backed enum
 *       ) {}
 *   }
 *
 * Columns map to parameters by name, snake_case → camelCase (`owner_id` →
 * `$ownerId`), or by the exact name. Values are cast to the declared type:
 * int/float/bool/string, DateTimeImmutable, and backed enums. Extra columns are
 * ignored; a missing column uses the parameter's default, else it is an error
 * (a typo should fail loudly, not yield a half-filled object).
 */
final class Hydrator
{
    /** @var array<class-string, list<array{name: string, column: string, type: ?ReflectionNamedType, nullable: bool, hasDefault: bool, default: mixed}>> */
    private static array $shapes = [];

    /**
     * @template T of object
     * @param class-string<T>      $class
     * @param array<string, mixed> $row
     * @return T
     */
    public static function hydrate(string $class, array $row): object
    {
        $arguments = [];

        foreach (self::shape($class) as $param) {
            if (array_key_exists($param['column'], $row)) {
                $value = $row[$param['column']];
            } elseif (array_key_exists($param['name'], $row)) {
                $value = $row[$param['name']];
            } elseif ($param['hasDefault']) {
                $arguments[$param['name']] = $param['default'];
                continue;
            } else {
                throw new LogicException("Cannot hydrate [$class]: no column [{$param['column']}] in the row.");
            }

            $arguments[$param['name']] = self::cast($value, $param['type'], $param['nullable'], $class, $param['name']);
        }

        /** @var T */
        return new $class(...$arguments);
    }

    /**
     * @template T of object
     * @param class-string<T>             $class
     * @param list<array<string, mixed>>  $rows
     * @return list<T>
     */
    public static function hydrateAll(string $class, array $rows): array
    {
        return array_map(static fn (array $row) => self::hydrate($class, $row), $rows);
    }

    private static function cast(mixed $value, ?ReflectionNamedType $type, bool $nullable, string $class, string $name): mixed
    {
        if ($value === null) {
            if (!$nullable) {
                throw new LogicException("Cannot hydrate [$class]: column for \${$name} is NULL but the field is not nullable.");
            }

            return null;
        }
        if ($type === null) {
            return $value;
        }

        $typeName = $type->getName();

        return match (true) {
            $typeName === 'int' => (int) $value,
            $typeName === 'float' => (float) $value,
            $typeName === 'bool' => (bool) (int) $value, // MSSQL BIT / sqlite INTEGER
            $typeName === 'string' => (string) $value,
            $typeName === DateTimeImmutable::class, $typeName === DateTimeInterface::class
                => $value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : new DateTimeImmutable((string) $value),
            is_subclass_of($typeName, BackedEnum::class) => $typeName::from(
                (string) (new ReflectionEnum($typeName))->getBackingType() === 'int' ? (int) $value : (string) $value,
            ),
            default => $value,
        };
    }

    /**
     * @param class-string $class
     * @return list<array{name: string, column: string, type: ?ReflectionNamedType, nullable: bool, hasDefault: bool, default: mixed}>
     */
    private static function shape(string $class): array
    {
        if (isset(self::$shapes[$class])) {
            return self::$shapes[$class];
        }

        $constructor = (new ReflectionClass($class))->getConstructor();
        $shape = [];

        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $name = $parameter->getName();
            $shape[] = [
                'name' => $name,
                'column' => strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name)),
                'type' => $type instanceof ReflectionNamedType ? $type : null,
                'nullable' => $type === null || $type->allowsNull(),
                'hasDefault' => $parameter->isDefaultValueAvailable(),
                'default' => $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
            ];
        }

        return self::$shapes[$class] = $shape;
    }
}
