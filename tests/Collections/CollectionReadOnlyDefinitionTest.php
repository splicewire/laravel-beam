<?php

namespace Splicewire\Beam\Tests\Collections;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Collections\CollectionDefinition;

/** AMA22 B4-1: the declaration owns the top-level read-only boundary. */
class CollectionReadOnlyDefinitionTest extends TestCase
{
    private function schema(array $properties): array
    {
        return [
            '$id' => 'https://example.test/schemas/articles/1',
            'type' => 'object',
            'x-beam-collection' => ['label' => 'Articles', 'nameField' => 'title'],
            'properties' => ['title' => ['type' => 'string'], ...$properties],
        ];
    }

    public function test_only_explicitly_true_top_level_fields_are_read_only(): void
    {
        $definition = new CollectionDefinition($this->schema([
            'code' => ['type' => 'string', 'readOnly' => true],
            'editable' => ['type' => 'string', 'readOnly' => false],
            'ordinary' => ['type' => 'string'],
            'rank' => ['type' => 'integer', 'readOnly' => true],
        ]));

        $this->assertSame(['code', 'rank'], $definition->readOnlyFields());
        $this->assertSame([], (new CollectionDefinition($this->schema([])))->readOnlyFields());
    }

    #[DataProvider('invalidFlags')]
    public function test_read_only_requires_a_boolean(mixed $flag): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('readOnly');
        new CollectionDefinition($this->schema(['code' => ['type' => 'string', 'readOnly' => $flag]]));
    }

    public static function invalidFlags(): array
    {
        return ['string' => ['true'], 'integer' => [1], 'null' => [null], 'list' => [[]]];
    }

    #[DataProvider('nestedDeclarations')]
    public function test_nested_read_only_is_refused_with_its_schema_path(array $property, string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($path);
        new CollectionDefinition($this->schema(['group' => $property]));
    }

    public static function nestedDeclarations(): array
    {
        $field = ['type' => 'string', 'readOnly' => true];

        return [
            'properties' => [
                ['type' => 'object', 'properties' => ['code' => $field]],
                'properties.group.properties.code.readOnly',
            ],
            'deeper properties' => [
                ['type' => 'object', 'properties' => ['nested' => ['type' => 'object', 'properties' => ['code' => $field]]]],
                'properties.group.properties.nested.properties.code.readOnly',
            ],
            'items' => [
                ['type' => 'array', 'items' => $field],
                'properties.group.items.readOnly',
            ],
            'tuple items' => [
                ['type' => 'array', 'items' => [['type' => 'string'], $field]],
                'properties.group.items.1.readOnly',
            ],
            'additionalProperties' => [
                ['type' => 'object', 'additionalProperties' => $field],
                'properties.group.additionalProperties.readOnly',
            ],
            'patternProperties' => [
                ['type' => 'object', 'patternProperties' => ['^code$' => $field]],
                'properties.group.patternProperties.^code$.readOnly',
            ],
            'nested false is still an unsupported declaration' => [
                ['type' => 'array', 'items' => ['type' => 'string', 'readOnly' => false]],
                'properties.group.items.readOnly',
            ],
        ];
    }
}
