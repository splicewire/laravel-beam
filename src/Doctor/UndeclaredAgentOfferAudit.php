<?php

namespace Splicewire\Beam\Doctor;

use Rushing\Doctor\DoctorAudit;
use Rushing\Doctor\Finding;
use Splicewire\Beam\Particle\ParticleOperation;
use Splicewire\Beam\Particle\ParticleOperationRegistry;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;

/**
 * **The `agent:` twin of {@see UndeclaredAffordanceAudit}** (ai-maturity-angle 09): it counts the declarations
 * that never said whether the generic record tools should offer them to agents.
 *
 * `agent:` is three-state for the reason `affordance:` is. `false` is a decision, `null` is not, and both offer
 * nothing, so only a count tells them apart. It is warn-level and never a gate: the whole population predates
 * the slot.
 *
 * Only an op that `agent: true` would ADMIT is counted (its {@see ParticleOperation::agentRefusals()} is empty).
 * An op the tools could never offer has no decision to make, and listing it would bury the ones that do. A
 * refused `agent: true` never reaches this audit: the declaration throws when it is registered.
 */
class UndeclaredAgentOfferAudit implements DoctorAudit
{
    /** An admissible op declaring no `agent:` at all. */
    public const CHECK_OPERATIONS = 'particle.operation-agent';

    /** A resource declaring no `agent:` at all. */
    public const CHECK_RESOURCES = 'particle.resource-agent';

    public function __construct(
        protected ParticleOperationRegistry $operations,
        protected ParticleResourceRegistry $resources,
    ) {}

    /** @return list<Finding> */
    public function run(): array
    {
        return [$this->operations(), $this->resources()];
    }

    private function operations(): Finding
    {
        /** @var list<ParticleOperation> $all */
        $all = $this->operations->unfiltered()->matches('beam.particle.operations');
        $admissible = array_values(array_filter($all, fn (ParticleOperation $op): bool => $op->agentRefusals() === []));

        if ($admissible === []) {
            return Finding::inconclusive(self::CHECK_OPERATIONS, 'No registered operation could be offered to '
                .'agents (none passes the `agent: true` admission rules), so there is nothing to declare. This is '
                .'not a clean reading of a populated axis.');
        }

        $undeclared = array_values(array_map(
            fn (ParticleOperation $op): string => $op->key(),
            array_filter($admissible, fn (ParticleOperation $op): bool => $op->agentUndeclared()),
        ));

        if ($undeclared === []) {
            return Finding::pass(self::CHECK_OPERATIONS, sprintf(
                'All %d operation%s that could be offered to agents declare `agent:`.',
                count($admissible),
                count($admissible) === 1 ? '' : 's',
            ));
        }

        return Finding::warn(self::CHECK_OPERATIONS, sprintf(
            '%d of %d operations that could be offered to agents declare no `agent:`, so whether the record '
            .'tools list them is undecided. Undeclared offers nothing, exactly as `false` does, which is why it '
            ."is counted.\n\nDeclare `agent: true` to offer it, or `agent: false`:\n%s",
            count($undeclared),
            count($admissible),
            implode("\n", array_map(fn (string $key): string => '  '.$key, $undeclared)),
        ));
    }

    private function resources(): Finding
    {
        $all = $this->resources->all();

        if ($all === []) {
            return Finding::inconclusive(self::CHECK_RESOURCES, 'No resource is registered in this host, so '
                .'there is nothing to declare.');
        }

        $undeclared = array_values(array_map(
            fn (ParticleResource $resource): string => $resource->key,
            array_filter($all, fn (ParticleResource $resource): bool => $resource->agent === null),
        ));

        if ($undeclared === []) {
            return Finding::pass(self::CHECK_RESOURCES, sprintf(
                'All %d resource%s declare `agent:`.',
                count($all),
                count($all) === 1 ? '' : 's',
            ));
        }

        return Finding::warn(self::CHECK_RESOURCES, sprintf(
            '%d of %d resources declare no `agent:`, so whether agents may read or write their records is '
            ."undecided. Declare `agent: AgentAccess::Read`, `AgentAccess::Write` or `false`:\n%s",
            count($undeclared),
            count($all),
            implode("\n", array_map(fn (string $key): string => '  '.$key, $undeclared)),
        ));
    }
}
