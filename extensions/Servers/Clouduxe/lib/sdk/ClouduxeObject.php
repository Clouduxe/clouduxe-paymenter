<?php

declare(strict_types=1);

namespace Clouduxe;

/**
 * An object the API answered. Read a field as a property ($action->status) or by key ($service->metadata['team']).
 *
 * Every field the API sent is kept, a field this release does not know and an enum value it does not know included
 * (spec 12, M8): nothing is validated or converted on the way in, so a newer API never breaks an older SDK. A field
 * that was not sent reads null. Fields are read-only.
 *
 * A model's PROPERTIES name each field the contract defines (whether it is required, and its shape); the shape says
 * where a nested object becomes a model class. The shapes:
 *   ['scalar', [types]]  ['const', value]  ['model', Class::class, nullable]  ['list', S, nullable]  ['map', S, nullable]
 *   ['object', [name => [required, S]], nullable, extra S or null]  ['union', property, [value => Class::class], nullable]
 *   ['oneOf', [S, ...]]  ['any']
 * EXTRA is the shape of a field the contract does not name (null when it names every one).
 *
 * @implements \ArrayAccess<string, mixed>
 * @implements \IteratorAggregate<string, mixed>
 */
class ClouduxeObject implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @var array<string, array{0: bool, 1: array<int, mixed>}> */
    public const PROPERTIES = [];

    /** @var array<int, mixed>|null */
    public const EXTRA = ['any'];

    /** @var array<array-key, mixed> */
    private array $values = [];

    final protected function __construct()
    {
    }

    /** Builds this class from a JSON object decoded without the associative flag (json_decode($text, false)). */
    public static function constructFrom(\stdClass $data): static
    {
        $o = new static();
        self::fill($o, $data, static::PROPERTIES, static::EXTRA);
        return $o;
    }

    /**
     * A decoded JSON value hydrated by a shape (see the class comment). A value that does not fit its shape is kept as
     * it came: the SDK never refuses an answer for its shape.
     *
     * @internal
     * @param array<int, mixed> $shape
     */
    public static function hydrate(mixed $value, array $shape): mixed
    {
        if ($value === null) {
            return null;
        }
        switch ($shape[0]) {
            case 'model':
                return $value instanceof \stdClass ? $shape[1]::constructFrom($value) : self::plain($value);
            case 'list':
                return is_array($value) ? array_map(static fn (mixed $v): mixed => self::hydrate($v, $shape[1]), $value) : self::plain($value);
            case 'map':
                return $value instanceof \stdClass ? self::fill(new self(), $value, [], $shape[1]) : self::plain($value);
            case 'object':
                return $value instanceof \stdClass ? self::fill(new self(), $value, $shape[1], $shape[3]) : self::plain($value);
            case 'union':
                if ($value instanceof \stdClass) {
                    $tag = $value->{$shape[1]} ?? null;
                    if (is_string($tag) && isset($shape[2][$tag])) {
                        return $shape[2][$tag]::constructFrom($value);
                    }
                }
                return self::plain($value);
            default:
                return self::plain($value);
        }
    }

    /**
     * @param array<string, array{0: bool, 1: array<int, mixed>}> $props
     * @param array<int, mixed>|null $extra
     */
    private static function fill(self $o, \stdClass $data, array $props, ?array $extra): self
    {
        foreach (get_object_vars($data) as $k => $v) {
            $k = (string) $k;
            if (isset($props[$k])) {
                $o->values[$k] = self::hydrate($v, $props[$k][1]);
            } else {
                $o->values[$k] = $extra === null ? self::plain($v) : self::hydrate($v, $extra);
            }
        }
        return $o;
    }

    /** A value with no shape: an object becomes a ClouduxeObject, a list keeps its items, a scalar stays. */
    private static function plain(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            return self::fill(new self(), $value, [], null);
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $v): mixed => self::plain($v), $value);
        }
        return $value;
    }

    public function __get(string $name): mixed
    {
        return $this->values[$name] ?? null;
    }

    public function __isset(string $name): bool
    {
        return isset($this->values[$name]);
    }

    public function __set(string $name, mixed $value): void
    {
        throw new \LogicException('An object the API answered is read-only.');
    }

    public function __unset(string $name): void
    {
        throw new \LogicException('An object the API answered is read-only.');
    }

    public function offsetExists(mixed $offset): bool
    {
        return (is_string($offset) || is_int($offset)) && isset($this->values[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return is_string($offset) || is_int($offset) ? ($this->values[$offset] ?? null) : null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('An object the API answered is read-only.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('An object the API answered is read-only.');
    }

    /** @return \ArrayIterator<array-key, mixed> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->values);
    }

    public function count(): int
    {
        return count($this->values);
    }

    /**
     * The fields as nested PHP arrays. An empty object and an empty list both become [] here; json_encode($object)
     * keeps the difference.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return array_map(static fn (mixed $v): mixed => self::export($v), $this->values);
    }

    private static function export(mixed $v): mixed
    {
        if ($v instanceof self) {
            return $v->toArray();
        }
        if (is_array($v)) {
            return array_map(static fn (mixed $x): mixed => self::export($x), $v);
        }
        return $v;
    }

    /** The object as the API sent it: json_encode($object) gives the same JSON back. */
    public function jsonSerialize(): \stdClass
    {
        return (object) $this->values;
    }
}
