<?php

namespace App\Domain\Ai;

use LogicException;

/**
 * Fits a structured-answer schema inside the API's limits, and turns the answer back into the shape the schema
 * describes.
 *
 * The API compiles each answer schema and refuses one with more than 16 fields that can hold more than one type (a
 * type list such as ["string", "null"], or an anyOf): every document read failed with that 400 while the document
 * schema had 47 of them. So a text field that may be empty is sent as a plain string, with "" meaning "not stated",
 * and restore() turns "" back into null before anything reads the answer. Number fields and whole blocks that may be
 * missing keep their null, which is what keeps them apart from a real 0 or an empty block.
 */
final class AnswerForm
{
    /** The API's limit on fields that can hold more than one type, across one request's answer schema. */
    public const MAX_UNIONS = 16;

    public const BLANK = 'Empty string "" when there is nothing to give.';

    /** The schema to send: each nullable text field becomes a plain string. Throws if it still has too many unions. */
    public static function wire(array $schema): array
    {
        $wire = self::toWire($schema);
        $unions = self::unions($wire);
        if ($unions > self::MAX_UNIONS) {
            throw new LogicException("This answer form has {$unions} fields that can hold more than one type; the API allows ".self::MAX_UNIONS.'.');
        }

        return $wire;
    }

    /** The answer as the full schema describes it: "" (or only spaces) in a nullable text field becomes null. */
    public static function restore(array $schema, mixed $data): mixed
    {
        if (isset($schema['anyOf'])) {
            if ($data === null) {
                return null;
            }
            foreach ($schema['anyOf'] as $branch) {
                if (($branch['type'] ?? null) !== 'null') {
                    return self::restore($branch, $data);
                }
            }

            return $data;
        }
        if (self::isNullableText($schema)) {
            return is_string($data) && trim($data) === '' ? null : $data;
        }
        if (isset($schema['properties']) && is_array($data)) {
            foreach ($schema['properties'] as $key => $property) {
                if (array_key_exists($key, $data)) {
                    $data[$key] = self::restore($property, $data[$key]);
                }
            }

            return $data;
        }
        if (isset($schema['items']) && is_array($data) && array_is_list($data)) {
            return array_map(fn ($item) => self::restore($schema['items'], $item), $data);
        }

        return $data;
    }

    /** How many fields can hold more than one type: a type list, or an anyOf. */
    public static function unions(array $schema): int
    {
        $count = (is_array($schema['type'] ?? null) && count($schema['type']) > 1 ? 1 : 0) + (isset($schema['anyOf']) ? 1 : 0);
        foreach ($schema['anyOf'] ?? [] as $branch) {
            $count += self::unions($branch);
        }
        foreach ($schema['properties'] ?? [] as $property) {
            $count += self::unions($property);
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            $count += self::unions($schema['items']);
        }

        return $count;
    }

    private static function toWire(array $schema): array
    {
        if (self::isNullableText($schema)) {
            $schema['type'] = 'string';
            $schema['description'] = isset($schema['description']) ? rtrim($schema['description']).' '.self::BLANK : self::BLANK;

            return $schema;
        }
        if (isset($schema['anyOf'])) {
            $schema['anyOf'] = array_map(fn ($branch) => self::toWire($branch), $schema['anyOf']);
        }
        if (isset($schema['properties'])) {
            $schema['properties'] = array_map(fn ($property) => self::toWire($property), $schema['properties']);
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = self::toWire($schema['items']);
        }

        return $schema;
    }

    private static function isNullableText(array $schema): bool
    {
        $type = $schema['type'] ?? null;

        return is_array($type) && count($type) === 2 && in_array('string', $type, true) && in_array('null', $type, true);
    }
}
