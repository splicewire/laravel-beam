<?php

namespace Splicewire\Beam\Tests\Fixtures\ReadGuard;

use Illuminate\Database\Eloquent\Builder;

class GadgetParentScope
{
    public static function via(Gadget $parent, Builder $query): Builder
    {
        return $query->where('user_id', $parent->user_id);
    }
}
