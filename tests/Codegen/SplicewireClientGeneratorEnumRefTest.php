<?php

namespace Splicewire\Beam\Tests\Codegen;

use PHPUnit\Framework\TestCase;
use Rushing\Codegen\Model\CodegenModel;
use Rushing\Codegen\Model\Primitive;
use Rushing\Codegen\Model\RecordType;
use Rushing\Codegen\Model\Type;
use Splicewire\Beam\Codegen\SplicewireClientGenerator;

/**
 * owner-review-20261112 93: a request-body field that refs an enum component carries the enum's backing scalar.
 *
 * A host's Data class that types a closed vocabulary as a backed enum (tower's EvidenceCategory) publishes it in
 * the SDK spec as a `$ref` to a `type: string` enum component, not as an inline enum. The emitter typed every ref
 * as `array`, so the committed SDK would take `array $category` and a caller passing 'tax_receipt' would TypeError.
 * A ref to an enum resolves through the model's `enums` to its backing; a ref to an object (record) stays `array`.
 * Pure unit test (no Laravel boot), like SplicewireClientGeneratorTest.
 */
class SplicewireClientGeneratorEnumRefTest extends TestCase
{
    private function model(): CodegenModel
    {
        return (new CodegenModel)
            ->enum('EvidenceCategory', ['formation_charter', 'tax_receipt'], Primitive::String)
            ->enum('Priority', [1, 2, 3], Primitive::Int)
            ->record('AddressData', fn ($r) => $r->field('line1', Type::primitive(Primitive::String)))
            ->operation(
                name: 'postEntityEvidence',
                method: 'POST',
                path: '/api/v1/entity-evidence',
                methods: ['POST'],
                meta: ['tags' => ['Evidence']],
                body: (function () {
                    $b = new RecordType('EntityEvidenceBody');
                    $b->field('category', Type::ref('EvidenceCategory'), 'formation_charter | tax_receipt');
                    $b->field('priority', Type::ref('Priority'), 'An int-backed enum.');
                    $b->field('jurisdiction', Type::optional(Type::ref('EvidenceCategory')), 'An optional enum.');
                    $b->field('address', Type::ref('AddressData'), 'An object ref.');

                    return $b;
                })(),
            );
    }

    private function request(): string
    {
        $files = (new SplicewireClientGenerator)->invoke([
            'model' => $this->model()->toArray(),
            'options' => [
                'namespace' => 'Splicewire\\Client',
                'base_url' => 'https://app.splicewire.test',
                'domains' => ['Evidence' => ['POST /api/v1/entity-evidence']],
            ],
        ])['files'];

        $requests = array_filter($files, fn ($k) => str_starts_with($k, 'Requests/Evidence/'), ARRAY_FILTER_USE_KEY);
        $this->assertCount(1, $requests, 'expected one Evidence request, got: '.implode(', ', array_keys($files)));

        return (string) reset($requests);
    }

    public function test_a_ref_to_a_string_backed_enum_is_typed_string(): void
    {
        $request = $this->request();

        $this->assertMatchesRegularExpression('/protected\s+string\s+\$category\b/', $request);
        $this->assertMatchesRegularExpression('/@param\s+string\s+\$category\b/', $request);
    }

    public function test_a_ref_to_an_int_backed_enum_is_typed_int(): void
    {
        $request = $this->request();

        $this->assertMatchesRegularExpression('/protected\s+int\s+\$priority\b/', $request);
        $this->assertMatchesRegularExpression('/@param\s+int\s+\$priority\b/', $request);
    }

    public function test_an_optional_enum_ref_is_its_nullable_scalar(): void
    {
        $request = $this->request();

        $this->assertMatchesRegularExpression('/protected\s+\?string\s+\$jurisdiction\s*=\s*null\b/', $request);
        $this->assertMatchesRegularExpression('/@param\s+\?string\s+\$jurisdiction\b/', $request);
    }

    public function test_a_ref_to_an_object_component_stays_an_array(): void
    {
        $request = $this->request();

        $this->assertMatchesRegularExpression('/protected\s+array\s+\$address\b/', $request);
        $this->assertMatchesRegularExpression('/@param\s+array<string, mixed>\s+\$address\b/', $request);
    }
}
