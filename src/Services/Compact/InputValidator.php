<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Services\Compact;

use JsonSchema\Validator;

/** Checks the arguments of an operation against its own input schema. */
final class InputValidator
{
    private const MAX_ERRORS = 10;

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $schema
     * @return array<string, list<string>> argument => messages
     */
    public static function errors(array $arguments, array $schema): array
    {
        // A dialect URI is the only thing here the validator would try to load.
        unset($schema['$schema']);
        $schema = json_decode((string)json_encode($schema, JSON_UNESCAPED_SLASHES));
        if (!is_object($schema)) {
            return [];
        }

        $value = json_decode((string)json_encode(self::objects($arguments, $schema)));
        $validator = new Validator();
        $validator->validate($value, $schema);

        $errors = [];
        foreach (array_slice($validator->getErrors(), 0, self::MAX_ERRORS) as $error) {
            $errors[(string)$error['property'] ?: 'arguments'][] = (string)$error['message'];
        }

        return $errors;
    }

    /** `{}` arrives decoded as an empty array: make it an object again where the schema wants one. */
    private static function objects(mixed $value, mixed $schema): mixed
    {
        if (!is_array($value) || !is_object($schema)) {
            return $value;
        }

        $types = (array)($schema->type ?? []);
        if ($value === []) {
            return in_array('object', $types, true) && !in_array('array', $types, true) ? new \stdClass() : $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = self::objects($item, array_is_list($value) ? ($schema->items ?? null) : ($schema->properties->{$key} ?? null));
        }

        return $value;
    }
}
