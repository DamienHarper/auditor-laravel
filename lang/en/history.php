<?php

declare(strict_types=1);

// ICU MessageFormat: see docs/viewer/index.md
return [
    'default' => [
        'created' => 'created {entity} “{label}”',
        'snapshot' => 'recorded the initial state of {entity} “{label}”',
        'deleted' => 'deleted {entity} “{label}”',
        'set' => 'set {field}: {new}',
        'changed' => 'changed {field}: {old} → {new}',
        'edited' => 'edited {field}',
        'cleared' => 'cleared {field} ({old})',
        'added' => 'added to {field}: {names}',
        'removed' => 'removed from {field}: {names}',
        'json' => 'edited {field} ({names})',
        'unknown' => 'changed {entity} “{label}”',
        'bulk' => [
            'created' => 'created {count} {entity}',
            'snapshot' => 'recorded the initial state of {count} {entity}',
            'deleted' => 'deleted {count} {entity}',
            'set' => 'set {field} on {count} {entity}',
            'changed' => 'changed {field} on {count} {entity}',
            'cleared' => 'cleared {field} on {count} {entity}',
            'added' => 'added to {field} on {count} {entity}',
            'removed' => 'removed from {field} on {count} {entity}',
            'json' => 'edited {field} on {count} {entity}',
        ],
    ],
    'named' => '{summary}: {names}',
    'field_of' => '{field} of {entity} “{label}”',
    'value' => [
        'yes' => 'yes',
        'no' => 'no',
        'empty' => 'empty',
        'unreadable' => 'unreadable value',
    ],
    'list' => [
        'separator' => ', ',
        'and' => ' and ',
        'others' => '{count, plural, one {# other} other {# others}}',
    ],
    'author' => [
        'system' => 'System',
        'console' => 'Command line',
        'anonymous' => 'Anonymous user',
        'deleted' => 'Deleted user',
        'unknown' => 'User {id}',
        'agent' => 'Agent “{agent}”',
        'agent_for' => 'Agent “{agent}” (for {user})',
    ],
    'context' => [
        'object' => 'on {entity} “{label}”',
    ],
    'more_changes' => '{count, plural, one {# other change} other {# other changes}}',
    // an action made by an INSERT, UPDATE or DELETE that fires no model event (direct_queries), after its phrase
    'note' => [
        'direct' => '(SQL query run without model events)',
    ],
];
