<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Debugbar;

/**
 * What became of a write, as far as the audit log is concerned. The values are the labels of the Debugbar tab.
 *
 * @internal
 */
enum Outcome: string
{
    case Audited = 'audited';

    /** The configuration, or the application, explains that there is no entry. */
    case NotAudited = 'ignored';

    /** The entry is probably missing by mistake ("warning" has a color in the Debugbar). */
    case Missing = 'warning';
}
