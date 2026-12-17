<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Exceptions\SchemaException;
use Opis\JsonSchema\Validator;
use stdClass;

/**
 * The structured output envelope from docs/PROTOCOLS.md section 4, wrapped around a step's own
 * `output` schema, and validation of a step's output against it (JSON Schema 2020-12).
 */
final class StructuredOutputSchema
{
    public const MAX_ERRORS = 20;

    /**
     * @param  array<string, mixed>  $outputSchema
     * @return array<string, mixed>
     */
    public static function envelope(array $outputSchema): array
    {
        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['summary_for_next_role', 'output', 'evidence', 'confidence', 'open_questions', 'requests'],
            'properties' => [
                'summary_for_next_role' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000],
                'output' => $outputSchema,
                'evidence' => [
                    'type' => 'array',
                    'maxItems' => 50,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['kind', 'id'],
                        'properties' => [
                            'kind' => ['enum' => ['fact', 'source', 'artifact', 'event']],
                            'id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                        ],
                    ],
                ],
                'confidence' => ['enum' => ['high', 'medium', 'low']],
                'open_questions' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string', 'maxLength' => 1000]],
                'requests' => [
                    'type' => 'array',
                    'maxItems' => 10,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['kind', 'to', 'payload'],
                        'properties' => [
                            'kind' => ['enum' => ['consult', 'approval', 'human_task']],
                            'to' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                            'payload' => ['type' => 'object', 'maxProperties' => 50],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Validates decoded JSON (objects as stdClass, so `{}` and `[]` stay distinct).
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, list<string>> errors by JSON pointer; empty when valid
     */
    public static function validate(mixed $data, array $schema): array
    {
        $validator = new Validator;
        $validator->setMaxErrors(self::MAX_ERRORS);
        $result = $validator->validate($data, self::toObject($schema));
        if ($result->isValid()) {
            return [];
        }
        $error = $result->error();
        if ($error === null) {
            return ['/' => ['Output does not match the step schema.']];
        }

        return self::normalizeErrors((new ErrorFormatter)->format($error, true));
    }

    /**
     * Errors as `pointer => messages`, from the formatter or from a stored step error.
     *
     * @return array<string, list<string>>
     */
    public static function normalizeErrors(mixed $errors): array
    {
        $normalized = [];
        foreach (is_array($errors) ? $errors : [] as $pointer => $messages) {
            $list = [];
            foreach (is_array($messages) ? $messages : [$messages] as $message) {
                if (is_string($message)) {
                    $list[] = $message;
                }
            }
            $normalized[(string) $pointer] = $list;
        }

        return $normalized;
    }

    /** Keywords whose value is one subschema, a list of subschemas, or a map of subschemas. */
    private const SINGLE = ['items', 'additionalProperties', 'not', 'if', 'then', 'else', 'contains', 'propertyNames', 'unevaluatedItems', 'unevaluatedProperties', 'additionalItems'];

    private const LISTS = ['prefixItems', 'allOf', 'anyOf', 'oneOf'];

    private const MAPS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];

    /**
     * Opis parses nested schemas only when data reaches them, so every subschema is compiled on
     * its own. References are refused: definitions are self-contained and never fetch anything.
     *
     * @param  array<string, mixed>  $schema
     *
     * @throws SchemaException when the schema or any subschema does not compile
     */
    public static function assertCompiles(array $schema): void
    {
        self::compile(new Validator, self::toObject($schema), '#');
    }

    private static function compile(Validator $validator, mixed $node, string $path): void
    {
        if (is_bool($node)) {
            return;
        }
        if (! $node instanceof stdClass) {
            throw new UnsupportedSchema("{$path} must be a schema object");
        }
        foreach (['$ref', '$dynamicRef', '$recursiveRef', '$id', '$anchor'] as $keyword) {
            if (property_exists($node, $keyword)) {
                throw new UnsupportedSchema("{$path} uses {$keyword}; definitions must be self-contained");
            }
        }
        // Throws the parser's SchemaException for an invalid keyword at this level.
        $validator->validate(new stdClass, $node);

        foreach (get_object_vars($node) as $keyword => $value) {
            if (in_array($keyword, self::SINGLE, true)) {
                self::compile($validator, $value, "{$path}/{$keyword}");
            } elseif (in_array($keyword, self::LISTS, true) && is_array($value)) {
                foreach ($value as $i => $sub) {
                    self::compile($validator, $sub, "{$path}/{$keyword}/{$i}");
                }
            } elseif (in_array($keyword, self::MAPS, true) && $value instanceof stdClass) {
                foreach (get_object_vars($value) as $name => $sub) {
                    self::compile($validator, $sub, "{$path}/{$keyword}/{$name}");
                }
            }
        }
    }

    /**
     * Keywords a step schema may not use because the Agent SDK validates `outputFormat` with JSON
     * Schema draft-07 (the agent service drops the top-level `$schema`; docs/WORKFLOWS.md): every
     * keyword introduced or changed by 2019-09 or 2020-12, and the draft-07 keywords that 2020-12
     * dropped or redefined (so Laravel's 2020-12 validation and the SDK's draft-07 one would differ).
     */
    public const NOT_DRAFT_07 = [
        'prefixItems', '$defs', 'dependentRequired', 'dependentSchemas', 'unevaluatedProperties', 'unevaluatedItems',
        'minContains', 'maxContains', '$anchor', '$dynamicRef', '$dynamicAnchor', '$recursiveRef', '$recursiveAnchor',
        '$vocabulary', 'contentSchema', 'dependencies', 'additionalItems', 'definitions',
    ];

    /**
     * Refuses a schema that the SDK's draft-07 validator would read differently (p1.roles_v0).
     * `items` must be one schema (the tuple form differs between the drafts).
     *
     * @param  array<string, mixed>  $schema
     *
     * @throws UnsupportedSchema
     */
    public static function assertDraft07Compatible(array $schema): void
    {
        self::draft07(self::toObject($schema), '#');
    }

    private static function draft07(mixed $node, string $path): void
    {
        if (! $node instanceof stdClass) {
            return;
        }
        foreach (get_object_vars($node) as $keyword => $value) {
            if (in_array($keyword, self::NOT_DRAFT_07, true)) {
                throw new UnsupportedSchema("{$path} uses {$keyword}, which JSON Schema draft-07 reads differently; the SDK validates draft-07");
            }
            if ($keyword === 'items' && is_array($value)) {
                throw new UnsupportedSchema("{$path}/items must be one schema, not a tuple");
            }
            if (in_array($keyword, self::SINGLE, true)) {
                self::draft07($value, "{$path}/{$keyword}");
            } elseif (in_array($keyword, self::LISTS, true) && is_array($value)) {
                foreach ($value as $i => $sub) {
                    self::draft07($sub, "{$path}/{$keyword}/{$i}");
                }
            } elseif (in_array($keyword, self::MAPS, true) && $value instanceof stdClass) {
                foreach (get_object_vars($value) as $name => $sub) {
                    self::draft07($sub, "{$path}/{$keyword}/{$name}");
                }
            }
        }
    }

    /** @param array<string, mixed> $schema */
    private static function toObject(array $schema): object
    {
        $object = json_decode((string) json_encode($schema, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), false, 512, JSON_THROW_ON_ERROR);
        assert($object instanceof stdClass);

        return $object;
    }
}
