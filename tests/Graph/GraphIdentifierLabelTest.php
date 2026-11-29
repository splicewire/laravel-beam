<?php

namespace Splicewire\Beam\Tests\Graph;

use ReflectionClass;
use Schemastud\DataSchemas\Attributes\Title;
use Schemastud\DataSchemas\Contracts\ProvidesEnumLabel;
use Splicewire\Beam\Tests\TestCase;

/**
 * Launch 291 (APP-09b): the graph operations' input and output classes are reachable from a particle in every host, and
 * a host's IdentifierLabelTest (`schema.identifier-label`) named each for rendering an identifier as its label. Each
 * declares its own: a #[Title] on Data, or ProvidesEnumLabel on an enum, with a label for every case.
 */
class GraphIdentifierLabelTest extends TestCase
{
    private const CLASSES = [
        'Splicewire\\Beam\\Graph\\Data\\GraphCyclesData',
        'Splicewire\\Beam\\Graph\\Data\\GraphCyclesInput',
        'Splicewire\\Beam\\Graph\\Data\\GraphNeighboursInput',
        'Splicewire\\Beam\\Graph\\Data\\GraphPathData',
        'Splicewire\\Beam\\Graph\\Data\\GraphPathInput',
        'Splicewire\\Beam\\Graph\\Data\\GraphSliceData',
        'Splicewire\\Beam\\Graph\\Data\\GraphSliceInput',
        'Splicewire\\Beam\\Graph\\GraphDirection',
    ];

    public function test_each_graph_class_declares_its_rendered_label(): void
    {
        foreach (self::CLASSES as $class) {
            $reflection = new ReflectionClass($class);

            if (! $reflection->isEnum()) {
                $this->assertNotEmpty($reflection->getAttributes(Title::class), "{$class} has no #[Title]");

                continue;
            }

            $this->assertTrue($reflection->implementsInterface(ProvidesEnumLabel::class), "{$class} has no ProvidesEnumLabel");
            foreach ($class::cases() as $case) {
                $this->assertNotSame($case->value, $case->label(), "{$class}::{$case->name} renders its value");
            }
        }
    }
}
