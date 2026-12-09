<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Http\Controllers;

use DH\Auditor\Attribute\Security;
use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Export\AuditExporter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Retention\RetentionPruner;
use DH\AuditorLaravel\Helper\UrlHelper;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * /audit/export: audit entries streamed as NDJSON, JSON or CSV by the AuditExporter of the Eloquent provider, as the
 * export of auditor-bundle. The "view" roles of the models and the "read_scope" option apply: a model the user may not
 * view is refused, or left out when no model is given.
 *
 * The parameters are checked, and the queries built, before the response starts: once it has, an error (a database
 * failure) can only cut the stream.
 */
final readonly class ExportController
{
    public function __construct(
        private EloquentProvider $provider,
        private ResponseFactory $responseFactory,
    ) {}

    public function __invoke(Request $request): StreamedResponse
    {
        $format = $request->query->getString('format', 'ndjson');
        if (!\in_array($format, AuditExporter::FORMATS, true)) {
            throw new BadRequestHttpException(\sprintf("Invalid format '%s'. Allowed formats: %s.", $format, implode(', ', AuditExporter::FORMATS)));
        }

        // dates are read in the auditor timezone, as the audit:export command reads them
        $timezone = new \DateTimeZone($this->provider->getAuditor()->getConfiguration()->timezone);
        $from = $this->date($request, 'from', $timezone);
        $to = $this->date($request, 'to', $timezone);
        if ($from instanceof \DateTimeImmutable && $to instanceof \DateTimeImmutable && $from > $to) {
            throw new BadRequestHttpException("The 'from' date must not be later than the 'to' date.");
        }

        $entityParam = $request->query->getString('entity');
        $entity = '' === $entityParam ? null : UrlHelper::paramToNamespace($entityParam);
        if (null !== $entity) {
            $this->checkEntity($entity);
        }

        $this->checkQueries($entity);

        $id = $request->query->getString('id');
        $blameId = $request->query->getString('blame_id');
        $anonymize = $request->query->getBoolean('anonymize');

        $exporter = new AuditExporter($this->provider);
        $filename = \sprintf(
            'audit-export-%s-%s.%s',
            null === $entity ? 'all' : str_replace('\\', '_', $entity),
            new \DateTimeImmutable('now', $timezone)->format('Ymd-His'),
            $format,
        );

        return $this->responseFactory->streamDownload(
            static function () use ($exporter, $format, $entity, $id, $blameId, $from, $to, $anonymize): void {
                $exporter->export(
                    static function (string $data): void {
                        echo $data;
                    },
                    $format,
                    null === $entity ? [] : [$entity],
                    '' === $id ? null : $id,
                    $from,
                    $to,
                    '' === $blameId ? null : $blameId,
                    $anonymize,
                );
            },
            $filename,
            [
                'Content-Type' => match ($format) {
                    'json' => 'application/json',
                    'csv' => 'text/csv; charset=UTF-8',
                    default => 'application/x-ndjson',
                },
                // the entries reach the client as they are read, not once the whole export is buffered by a proxy
                'X-Accel-Buffering' => 'no',
            ],
        );
    }

    /**
     * The view role of the model is checked before the model itself, so that the models of the application are not
     * told to the users who may not view them.
     */
    private function checkEntity(string $entity): void
    {
        $roleChecker = $this->provider->getAuditor()->getConfiguration()->getRoleChecker();
        if (null !== $roleChecker && !$roleChecker($entity, Security::VIEW_SCOPE)) {
            throw new AccessDeniedHttpException(\sprintf("Access denied to the audit log of '%s'.", $entity));
        }

        if (!$this->provider->hasAuditTable($entity)) {
            throw new NotFoundHttpException(\sprintf("Model '%s' is not audited.", $entity));
        }
    }

    /**
     * Builds the queries of the export once before the download starts, as the exporter builds them, so that the read
     * scope refusing a model named (403), or failing, is an error response rather than a download cut short. Without
     * model, the exporter leaves out the models it may not read: so does this check.
     */
    private function checkQueries(?string $entity): void
    {
        $reader = new Reader($this->provider);
        foreach (null === $entity ? new RetentionPruner($this->provider)->getAuditableEntities() : [$entity] as $model) {
            try {
                $reader->createQuery($model, ['page_size' => null]);
            } catch (AccessDeniedException $exception) {
                if (null !== $entity) {
                    throw new AccessDeniedHttpException(\sprintf("Access denied to the audit log of '%s'.", $entity), $exception);
                }
            }
        }
    }

    private function date(Request $request, string $parameter, \DateTimeZone $timezone): ?\DateTimeImmutable
    {
        $value = $request->query->getString($parameter);
        if ('' === $value) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value, $timezone);
        } catch (\Exception) {
            throw new BadRequestHttpException(\sprintf("Invalid date for '%s': %s.", $parameter, $value));
        }
    }
}
