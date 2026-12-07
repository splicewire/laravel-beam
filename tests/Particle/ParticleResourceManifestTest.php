<?php

namespace Splicewire\Beam\Tests\Particle;

use RuntimeException;
use Schemastud\Frame\Registry\FormMode;
use Schemastud\Frame\Registry\ResourceDefinition;
use Schemastud\Frame\Registry\ResourceLayout;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Tests\Fixtures\WidgetGateData;
use Splicewire\Beam\Tests\TestCase;

/**
 * RDU-01 — {@see ParticleResource} now carries the manifest fields (previously on a separate
 * admin-resource subtype, deleted in RDU-07), knows whether it is {@see ParticleResource::isPresented() presented}, and projects
 * into Frame's agnostic {@see ResourceDefinition}. The `$realm` param on the projection is accepted but
 * ignored for now (identical output for every realm).
 */
class ParticleResourceManifestTest extends TestCase
{
    public function test_manifest_fields_round_trip_onto_particle_resource(): void
    {
        $resource = new ParticleResource(
            key: 'widgets',
            backing: 'App\\Models\\Widget',
            data: WidgetGateData::class,
            label: 'Widgets',
            form: FormMode::Enriched,
            editData: 'App\\Data\\WidgetEditData',
            policy: 'widget',
            query: 'App\\Queries\\WidgetQuery',
            group: 'Catalog',
            icon: 'cube',
            section: 'operator',
            navOrder: 7,
            routeName: 'widgets.index',
            layout: ResourceLayout::MasterDetail,
        );

        $this->assertSame('Widgets', $resource->label);
        $this->assertSame(FormMode::Enriched, $resource->form);
        $this->assertSame('App\\Data\\WidgetEditData', $resource->editData);
        $this->assertSame('widget', $resource->policy);
        $this->assertSame('App\\Queries\\WidgetQuery', $resource->query);
        $this->assertSame('Catalog', $resource->group);
        $this->assertSame('cube', $resource->icon);
        $this->assertSame('operator', $resource->section);
        $this->assertSame(7, $resource->navOrder);
        $this->assertSame('widgets.index', $resource->routeName);
        $this->assertSame(ResourceLayout::MasterDetail, $resource->layout);
    }

    public function test_a_labelled_resource_is_framed_and_a_bare_one_is_not(): void
    {
        $presented = new ParticleResource(key: 'w', backing: 'App\\Models\\Widget', data: WidgetGateData::class, label: 'Widgets');
        $bare = new ParticleResource(key: 'w', backing: 'App\\Models\\Widget');

        $this->assertTrue($presented->isPresented());
        $this->assertFalse($bare->isPresented());
    }

    public function test_framing_is_exactly_a_non_empty_label_with_no_override(): void
    {
        // Ticket 17 removed the `frame` switch: a typed resource is presented iff it is labelled.
        $labelled = new ParticleResource(key: 'w', backing: 'App\\Models\\Widget', data: WidgetGateData::class, label: 'Widgets');
        $typedButBare = new ParticleResource(key: 'w', backing: 'App\\Models\\Widget', data: WidgetGateData::class);

        $this->assertTrue($labelled->isPresented());
        $this->assertFalse($typedButBare->isPresented());
        $this->assertFalse(property_exists(ParticleResource::class, 'frame'));
    }

    public function test_to_resource_definition_projects_a_framed_resource(): void
    {
        $resource = new ParticleResource(
            key: 'widgets',
            backing: 'App\\Models\\Widget',
            data: WidgetGateData::class,
            label: 'Widgets',
            section: 'operator',
            navOrder: 2,
        );

        $def = $resource->toResourceDefinition();

        $this->assertInstanceOf(ResourceDefinition::class, $def);
        $this->assertSame('widgets', $def->key);
        $this->assertSame('App\\Models\\Widget', $def->model);
        $this->assertSame(WidgetGateData::class, $def->data);
        $this->assertSame('Widgets', $def->nav->label);
        $this->assertSame('operator', $def->nav->section);
        $this->assertSame(2, $def->nav->navOrder);
        $this->assertTrue($def->creatable);
    }

    public function test_the_realm_param_is_accepted_but_ignored(): void
    {
        $resource = new ParticleResource(
            key: 'widgets',
            backing: 'App\\Models\\Widget',
            data: WidgetGateData::class,
            label: 'Widgets',
        );

        $default = $resource->toResourceDefinition();
        $forRealm = $resource->toResourceDefinition('some-realm');

        $this->assertEquals($default, $forRealm, 'the projection is identical for every realm (RDU-01)');
    }

    public function test_the_data_guard_fires_for_a_framed_resource_without_a_data_class(): void
    {
        $resource = new ParticleResource(
            key: 'widgets',
            backing: 'App\\Models\\Widget',
            label: 'Widgets', // presented, but no data
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('presented but has no read Data class');

        $resource->toResourceDefinition();
    }
}
