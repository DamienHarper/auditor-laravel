<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Http\Controllers;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\AuditorServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;

class AuditController extends Controller
{
    public function __construct(
        private readonly Reader $reader,
        private readonly EloquentProvider $provider,
    ) {}

    public function index(): View
    {
        // a model disabled by its configuration has no audit table with "skip_disabled_entities"
        $entities = array_filter($this->provider->getConfiguration()->getEntities(), $this->provider->hasAuditTable(...), ARRAY_FILTER_USE_KEY);

        $entitiesSummary = [];
        foreach (array_keys($entities) as $entity) {
            $entitiesSummary[] = [
                'fqcn' => $entity,
                'short_name' => class_basename($entity),
                'audit_table' => $entities[$entity]['computed_audit_table_name'] ?? '',
            ];
        }

        return view('auditor::index', [
            'entities' => $entitiesSummary,
        ]);
    }

    public function show(Request $request, string $entity): View
    {
        // Decode entity FQCN from URL-safe form (dots replaced with slashes in route)
        $entity = str_replace('-', '\\', $entity);

        $page = max(1, (int) $request->query('page', 1));
        $pageSize = AuditorServiceProvider::viewerOptions(config('auditor.viewer'))['page_size'];

        try {
            $query = $this->reader->createQuery($entity, [
                'page' => $page,
                'page_size' => $pageSize,
            ]);
            $pagination = $this->reader->paginate($query, $page, $pageSize);
        } catch (AccessDeniedException $e) {
            abort(403, $e->getMessage());
        } catch (InvalidArgumentException $e) {
            abort(404, $e->getMessage());
        }

        return view('auditor::show', [
            'entity' => $entity,
            'shortName' => class_basename($entity),
            'pagination' => $pagination,
        ]);
    }
}
