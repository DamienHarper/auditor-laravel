<?php

declare(strict_types=1);

// ICU MessageFormat: see docs/viewer/index.md
return [
    'default' => [
        'created' => 'lõi {entity} „{label}“',
        'snapshot' => 'salvestas {entity} „{label}“ algoleku',
        'deleted' => 'kustutas {entity} „{label}“',
        'set' => 'määras {field}: {new}',
        'changed' => 'muutis {field}: {old} → {new}',
        'edited' => 'muutis {field}',
        'cleared' => 'tühjendas {field} ({old})',
        'added' => 'lisas {field}: {names}',
        'removed' => 'eemaldas {field}: {names}',
        'json' => 'muutis {field} ({names})',
        'unknown' => 'muutis {entity} „{label}“',
        'bulk' => [
            'created' => 'lõi {count} {entity}',
            'snapshot' => 'salvestas {count} {entity} algoleku',
            'deleted' => 'kustutas {count} {entity}',
            'set' => 'määras {field} {count} {entity} puhul',
            'changed' => 'muutis {field} {count} {entity} puhul',
            'cleared' => 'tühjendas {field} {count} {entity} puhul',
            'added' => 'lisas {field} {count} {entity} puhul',
            'removed' => 'eemaldas {field} {count} {entity} puhul',
            'json' => 'muutis {field} {count} {entity} puhul',
        ],
    ],
    'named' => '{summary}: {names}',
    'field_of' => '{entity} „{label}“ {field}',
    'value' => [
        'yes' => 'jah',
        'no' => 'ei',
        'empty' => 'tühi',
        'unreadable' => 'loetamatu väärtus',
    ],
    'list' => [
        'separator' => ', ',
        'and' => ' ja ',
        'others' => '{count, plural, one {# muu} other {# muud}}',
    ],
    'author' => [
        'system' => 'Süsteem',
        'console' => 'Käsurida',
        'anonymous' => 'Anonüümne kasutaja',
        'deleted' => 'Kustutatud kasutaja',
        'unknown' => 'Kasutaja {id}',
        'agent' => 'Agent „{agent}“',
        'agent_for' => 'Agent „{agent}“ (kasutaja {user} jaoks)',
    ],
    'context' => [
        'object' => '{entity} „{label}“ juures',
    ],
    'more_changes' => '{count, plural, one {# muu muudatus} other {# muud muudatust}}',
    'note' => [
        'direct' => '(SQL-päring, käivitatud ilma mudeli sündmusteta)',
    ],
];
