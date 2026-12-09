<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\History;

use DH\Auditor\History\Change;
use DH\Auditor\History\HistoryItem;
use DH\AuditorLaravel\Attribute\AsChangeDescriber;

/**
 * Tells a change in the words of the application, when a translated phrase is not enough: the describer reads the
 * whole action (the other changes, the raw entries) through the history item.
 *
 * Mark it with #[AsChangeDescriber(entity: Post::class, field: 'status')] and list it in the "change_describers" option
 * (built by the container); without field, it describes every change of the model that no field describer tells (a
 * field describer returning null hands the change to it), the creation and the deletion included.
 *
 * A fragment tells the changes it lists, the described one when it lists none; the changes listed are not told again.
 * Between two describers listing the same change, the one telling the most changes wins.
 *
 * @see AsChangeDescriber
 */
interface ChangeDescriberInterface
{
    /**
     * @return null|Phrase the fragments telling the change, or null (or an empty phrase) to hand it on: to the describer
     *                     of the entity, then to the translated or default phrase
     */
    public function describe(Change $change, HistoryItem $item): ?Phrase;
}
