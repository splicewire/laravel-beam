<?php

namespace Splicewire\Beam\Config\Overrides;

use Illuminate\Validation\ValidationException;
use Splicewire\Beam\Config\ConfigSectionRefusal;
use Splicewire\Beam\Localization\CodedValidationException;

/**
 * A config override write the store refuses: an unknown section, a key above its tier ceiling, a value its section
 * schema rejects, an `extend` collision, or a pointer DataOverlay cannot address. It is a {@see ValidationException},
 * so an op answers 422 with the reason under the offending field, the way any particle write refuses.
 */
final class ConfigOverrideRefusal
{
    public static function because(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => [$message]]);
    }

    /**
     * The refusals a section's own check returned (config-sections 34, {@see \Splicewire\Beam\Config\Contracts\ChecksOverrides}):
     * a {@see CodedValidationException}, so a JSON request gets `{message, errors, codes}` with `errors` and `codes`
     * keyed by each refused pointer (`/require_distinct_approver`). A pointer key never collides with the `ops…`,
     * `root` or `version` keys {@see because()} uses, which never start with `/`. When two refusals name one pointer,
     * the first wins.
     *
     * @param  non-empty-list<ConfigSectionRefusal>  $refusals
     */
    public static function declared(array $refusals): CodedValidationException
    {
        $many = [];

        foreach ($refusals as $refusal) {
            $many[$refusal->pointer] ??= [$refusal->error, $refusal->params];
        }

        return CodedValidationException::many($many);
    }
}
