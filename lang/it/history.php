<?php

declare(strict_types=1);

// ICU MessageFormat: see docs/viewer/index.md
return [
    'default' => [
        'created' => 'ha creato {entity} «{label}»',
        'snapshot' => 'ha registrato lo stato iniziale di {entity} «{label}»',
        'deleted' => 'ha eliminato {entity} «{label}»',
        'set' => 'ha impostato {field}: {new}',
        'changed' => 'ha cambiato {field}: {old} → {new}',
        'edited' => 'ha modificato {field}',
        'cleared' => 'ha svuotato {field} ({old})',
        'added' => 'ha aggiunto a {field}: {names}',
        'removed' => 'ha rimosso da {field}: {names}',
        'json' => 'ha modificato {field} ({names})',
        'unknown' => 'ha modificato {entity} «{label}»',
        'bulk' => [
            'created' => 'ha creato {count} {entity}',
            'snapshot' => 'ha registrato lo stato iniziale di {count} {entity}',
            'deleted' => 'ha eliminato {count} {entity}',
            'set' => 'ha impostato {field} su {count} {entity}',
            'changed' => 'ha cambiato {field} su {count} {entity}',
            'cleared' => 'ha svuotato {field} su {count} {entity}',
            'added' => 'ha aggiunto a {field} su {count} {entity}',
            'removed' => 'ha rimosso da {field} su {count} {entity}',
            'json' => 'ha modificato {field} su {count} {entity}',
        ],
    ],
    'named' => '{summary}: {names}',
    'field_of' => '{field} di {entity} «{label}»',
    'value' => [
        'yes' => 'sì',
        'no' => 'no',
        'empty' => 'vuoto',
        'unreadable' => 'valore illeggibile',
    ],
    'list' => [
        'separator' => ', ',
        'and' => ' e ',
        'others' => '{count, plural, one {# altro} other {# altri}}',
    ],
    'author' => [
        'system' => 'Sistema',
        'console' => 'Riga di comando',
        'anonymous' => 'Utente anonimo',
        'deleted' => 'Utente eliminato',
        'unknown' => 'Utente {id}',
        'agent' => 'Agente «{agent}»',
        'agent_for' => 'Agente «{agent}» (per {user})',
    ],
    'context' => [
        'object' => 'su {entity} «{label}»',
    ],
    'more_changes' => '{count, plural, one {# altra modifica} other {# altre modifiche}}',
    'note' => [
        'direct' => '(query SQL eseguita senza gli eventi dei modelli)',
    ],
];
