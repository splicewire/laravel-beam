<?php

namespace Splicewire\Beam\Tests\Particle\Backing;

use LogicException;
use Splicewire\Beam\Particle\Backing\ActorOwnedParticleBacking;
use Splicewire\Beam\Particle\Backing\BackingResolver;
use Splicewire\Beam\Particle\Backing\CentralParticleBacking;
use Splicewire\Beam\Particle\Backing\ParticleOwnershipMode;
use Splicewire\Beam\Particle\Backing\ResourceBacking;
use Splicewire\Beam\Particle\Backing\WorkspaceSharedParticleBacking;
use Splicewire\Beam\Tests\TestCase;

class BackingResolverOwnershipModeTest extends TestCase
{
    public function test_actor_owned_backing_has_the_actor_mode(): void
    {
        $mode = (new BackingResolver)->ownershipModeOf(ActorOwnedParticleBacking::class);

        $this->assertSame(ParticleOwnershipMode::Actor, $mode);
        $this->assertSame('actor', $mode?->value);
    }

    public function test_workspace_backing_has_the_workspace_mode(): void
    {
        $mode = (new BackingResolver)->ownershipModeOf(WorkspaceSharedParticleBacking::class);

        $this->assertSame(ParticleOwnershipMode::Workspace, $mode);
        $this->assertSame('workspace', $mode?->value);
    }

    public function test_central_backing_has_the_central_mode(): void
    {
        $mode = (new BackingResolver)->ownershipModeOf(CentralParticleBacking::class);

        $this->assertSame(ParticleOwnershipMode::Central, $mode);
        $this->assertSame('central', $mode?->value);
    }

    public function test_a_non_owned_backing_has_no_ownership_mode(): void
    {
        $backing = new class implements ResourceBacking {};

        $this->assertNull((new BackingResolver)->ownershipModeOf($backing));
        $this->assertNull((new BackingResolver)->ownershipModeOf(\stdClass::class));
    }

    public function test_a_deep_central_subclass_keeps_the_most_specific_mode(): void
    {
        $this->assertSame(
            ParticleOwnershipMode::Central,
            (new BackingResolver)->ownershipModeOf(DeepCentralParticleBacking::class),
        );
    }

    public function test_a_deep_workspace_subclass_keeps_the_workspace_mode(): void
    {
        $this->assertSame(
            ParticleOwnershipMode::Workspace,
            (new BackingResolver)->ownershipModeOf(DeepWorkspaceParticleBacking::class),
        );
    }

    public function test_a_backing_instance_is_classified_without_invoking_it(): void
    {
        $backing = (new \ReflectionClass(UnresolvableActorOwnedBacking::class))->newInstanceWithoutConstructor();

        $this->assertSame(ParticleOwnershipMode::Actor, (new BackingResolver)->ownershipModeOf($backing));
    }

    public function test_a_class_string_is_classified_without_resolving_its_request_scoped_backing(): void
    {
        $this->assertSame(
            ParticleOwnershipMode::Actor,
            (new BackingResolver)->ownershipModeOf(UnresolvableActorOwnedBacking::class),
        );
    }
}

class DeepCentralParticleBacking extends CentralParticleBacking {}

class DeepWorkspaceParticleBacking extends WorkspaceSharedParticleBacking {}

class UnresolvableActorOwnedBacking extends ActorOwnedParticleBacking
{
    public function __construct()
    {
        throw new LogicException('ownership classification must not resolve a request-scoped backing');
    }
}
