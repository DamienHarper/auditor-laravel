<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\History;

use DH\AuditorLaravel\History\Part\ObjectReference;

/**
 * Gives the URL of an object named by a phrase. The default resolver leads to the history of the object in the
 * viewer, for readers who may view the audits of its class; bind this interface to your own (wrapping
 * ViewerObjectUrlResolver) to send some classes to pages of the application.
 */
interface ObjectUrlResolverInterface
{
    /**
     * @return null|ObjectUrl the URL, or null to keep the reference as plain text
     */
    public function resolve(ObjectReference $reference): ?ObjectUrl;
}
