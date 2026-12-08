<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Security;

use DH\Auditor\Attribute\Security;
use DH\Auditor\User\User as AuditorUser;
use DH\AuditorLaravel\Security\RoleChecker;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(RoleChecker::class)]
final class RoleCheckerTest extends TestCase
{
    #[DefineEnvironment('withoutRoles')]
    public function testGrantsAccessWhenNoRolesConfigured(): void
    {
        $this->assertTrue($this->check());
    }

    #[DefineEnvironment('withRolesOfAnotherScope')]
    public function testGrantsAccessWhenNoRolesConfiguredForTheScope(): void
    {
        $this->assertTrue($this->check());
    }

    #[DefineEnvironment('withViewRoles')]
    public function testGrantsAccessToAnUnknownEntity(): void
    {
        $this->assertTrue($this->app->make(RoleChecker::class)('App\Models\Unknown', Security::VIEW_SCOPE));
    }

    #[DefineEnvironment('withViewRoles')]
    public function testRefusesAccessWithoutUser(): void
    {
        Gate::define('admin', static fn (?User $user = null): bool => true);

        $this->assertFalse($this->check());
    }

    #[DefineEnvironment('withViewRolesAndAServiceUser')]
    public function testTheBlameUserProviderIsNotTheUserChecked(): void
    {
        Gate::define('admin', static fn (?User $user = null): bool => true);

        $this->assertFalse($this->check());
    }

    #[DefineEnvironment('withViewRolesAndNoBlameUser')]
    public function testTheAuthenticatedUserIsCheckedWhateverTheBlameUserProvider(): void
    {
        $this->actAsUser();
        Gate::define('admin', static fn (User $user): bool => 42 === $user->id);

        $this->assertTrue($this->check());
    }

    #[DefineEnvironment('withViewRoles')]
    public function testGrantsAccessWhenTheUserPassesOneAbility(): void
    {
        $this->actAsUser();
        Gate::define('admin', static fn (User $user): bool => false);
        Gate::define('auditor', static fn (User $user): bool => true);

        $this->assertTrue($this->check());
    }

    #[DefineEnvironment('withViewRoles')]
    public function testRefusesAccessWhenTheUserPassesNoAbility(): void
    {
        $this->actAsUser();
        Gate::define('admin', static fn (User $user): bool => false);

        $this->assertFalse($this->check());
    }

    #[DefineEnvironment('withEmptyRoles')]
    public function testRefusesAccessWhenTheScopeHasAnEmptyListOfRoles(): void
    {
        $this->actAsUser();

        $this->assertFalse($this->check());
    }

    protected function withViewRoles(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true, 'roles' => ['view' => ['admin', 'auditor']]]]);
    }

    protected function withViewRolesAndAServiceUser(Application $app): void
    {
        $this->withViewRoles($app);
        $app['config']->set('auditor.user_provider', static fn (): AuditorUser => new AuditorUser('1', 'service'));
    }

    protected function withViewRolesAndNoBlameUser(Application $app): void
    {
        $this->withViewRoles($app);
        $app['config']->set('auditor.user_provider', static fn (): null => null);
    }

    protected function withoutRoles(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true]]);
    }

    protected function withRolesOfAnotherScope(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true, 'roles' => ['edit' => ['admin']]]]);
    }

    protected function withEmptyRoles(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true, 'roles' => ['view' => []]]]);
    }

    private function check(): bool
    {
        return $this->app->make(RoleChecker::class)(Post::class, Security::VIEW_SCOPE);
    }

    private function actAsUser(): void
    {
        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;
        $this->actingAs($user);
    }
}
