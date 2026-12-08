<?php

// Fixture: the host's copy of `nest`. It sets the child root's `inner` at its top level, so a parent read that did not
// know `nest.inner` is a root would mark that subtree host-owned in the parent (config-sections 13).
return [
    'label' => 'Host nest',
    'inner' => [
        'flag' => true,
    ],
];
