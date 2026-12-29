<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Http\Controllers;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\RevertException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\RevertPlan;
use DH\AuditorLaravel\Tests\Http\RevertControllerTest;
use DH\AuditorLaravel\Viewer\ActionReverts;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Revert of an action from its page ("viewer.revert_ability"), as auditor-bundle's: what it would do, then the revert
 * once confirmed.
 *
 * @see RevertControllerTest
 */
final readonly class RevertController
{
    /**
     * Key of the message flashed to the session.
     */
    public const string FLASH = 'dh_auditor_revert';

    public function __construct(
        private Factory $views,
        private Reader $reader,
        private ActionReverts $reverts,
    ) {}

    /**
     * The plan is computed again when it is confirmed: what is written is what the user saw, or nothing.
     */
    public function __invoke(Request $request, string $hash): RedirectResponse|Response
    {
        if (!$this->reverts->isGranted()) {
            throw new AccessDeniedHttpException('You are not allowed to revert actions.');
        }

        /** @var array<string, list<Entry>> $visible */
        $visible = $this->reader->getAuditsByTransactionId($hash);
        if ([] === $visible) {
            throw new NotFoundHttpException('Action not found.');
        }

        if (!$this->reverts->isRevertible($hash, $visible)) {
            throw new AccessDeniedHttpException('This action cannot be reverted: a part of it is hidden from you, or its audit entries have the format of an older version.');
        }

        $isConfirmed = $request->isMethod('POST');
        $parameters = $isConfirmed ? $request->request : $request->query;
        $strategy = ConflictStrategy::tryFrom($parameters->getString('conflict', ConflictStrategy::Refuse->value))
            ?? throw new BadRequestHttpException(\sprintf('The "conflict" parameter must be one of: %s.', implode(', ', array_column(ConflictStrategy::cases(), 'value'))));

        // checked here too: the middleware of the viewer are an option, which may leave out the "web" group
        if ($isConfirmed && (!$request->hasSession() || !hash_equals($request->session()->token(), $parameters->getString('_token')))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        try {
            $plan = $this->reverts->plan($hash, $strategy);
            if (!$isConfirmed) {
                return $this->page($request, $hash, $strategy, $plan);
            }

            if ($plan->isExecutable() && hash_equals($this->reverts->fingerprint($plan), $parameters->getString('plan'))) {
                $this->reverts->revert($hash, $strategy);

                return new RedirectResponse(route('auditor.transaction', ['hash' => $hash]), Response::HTTP_SEE_OTHER)
                    ->setSession($request->session())
                    ->with(self::FLASH, __('auditor::viewer.audit.revert.done'))
                ;
            }
        } catch (RevertException $revertException) {
            // refused by the database, or changed between the two readings
            $plan = $revertException->plan;
        } catch (InvalidArgumentException $invalidArgumentException) {
            return $this->page($request, $hash, $strategy, null, $invalidArgumentException->getMessage());
        }

        return $this->page($request, $hash, $strategy, $plan, isChanged: true);
    }

    /**
     * @param null|string $error     why there is no plan
     * @param bool        $isChanged whether the revert was confirmed, and not done
     */
    private function page(Request $request, string $hash, ConflictStrategy $strategy, ?RevertPlan $plan, ?string $error = null, bool $isChanged = false): Response
    {
        $notices = $plan->notices ?? [];
        $overwritten = ConflictStrategy::Overwrite === $strategy
            ? array_values(array_filter($notices, static fn (Obstacle $notice): bool => ObstacleKind::Conflict === $notice->kind))
            : [];
        $notices = array_values(array_filter($notices, static fn (Obstacle $notice): bool => !\in_array($notice, $overwritten, true)));

        return new Response($this->views->make('auditor::audit.revert', [
            'hash' => $hash,
            'strategy' => $strategy->value,
            'strategies' => array_column(ConflictStrategy::cases(), 'value'),
            'operations' => $plan instanceof RevertPlan ? $this->reverts->operations($plan) : [],
            'obstacles' => $plan instanceof RevertPlan ? $this->reverts->obstacles($plan->obstacles, $this->reader) : [],
            'overwritten' => $this->reverts->obstacles($overwritten, $this->reader),
            'notices' => $this->reverts->obstacles($notices, $this->reader),
            'fingerprint' => $plan instanceof RevertPlan && $plan->isExecutable() ? $this->reverts->fingerprint($plan) : null,
            'token' => $request->hasSession() ? $request->session()->token() : '',
            'error' => $error,
            'isChanged' => $isChanged,
        ])->render(), $isChanged || null !== $error ? Response::HTTP_CONFLICT : Response::HTTP_OK);
    }
}
